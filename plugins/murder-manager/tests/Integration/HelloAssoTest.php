<?php
namespace MurderManager\Tests\Integration;

use MurderManager\HelloAsso\Adhesions;
use MurderManager\HelloAsso\Client;
use MurderManager\HelloAsso\Contributions;
use MurderManager\Membership;
use MurderManager\Mj\Actions;
use MurderManager\Organisation\Parties;
use MurderManager\PostTypes\Partie;
use MurderManager\Recruitment\Repository;
use MurderManager\Recruitment\Service;
use MurderManager\Roles;
use MurderManager\Settings;
use MurderManager\Tests\TestCase;

/** HelloAsso simulé : aucun appel réseau. */
class HelloAssoTest extends TestCase {

	/** @var array[] */
	private array $calls = array();
	/** @var callable(string,string,array):array{0:int,1:array} */
	private $responder;

	public function set_up(): void {
		parent::set_up();
		update_option( 'timezone_string', 'Europe/Paris' );
		Settings::set( 'helloasso_client_id', 'id' );
		Settings::set( 'helloasso_client_secret', 'secret' );
		Settings::set( 'helloasso_org', 'mon-asso' );
		Settings::set( 'helloasso_sandbox', 1 );
		Settings::set( 'helloasso_forms_adhesion', 'adhesion-saison' );
		Settings::set( 'helloasso_saison_debut', '01/09' );
		Settings::set( 'helloasso_grace_jours', 30 );
		Settings::set( 'helloasso_url_publique', 'https://murders.example.org' );
		Client::forget_token();
		$this->calls     = array();
		$this->responder = static fn() => array( 404, array() );
		add_filter( 'pre_http_request', array( $this, 'fake_http' ), 10, 3 );
	}

	public function tear_down(): void {
		remove_filter( 'pre_http_request', array( $this, 'fake_http' ), 10 );
		parent::tear_down();
	}

	public function fake_http( $pre, array $args, string $url ) {
		$method        = $args['method'] ?? 'GET';
		$this->calls[] = array( 'method' => $method, 'url' => $url, 'body' => $args['body'] ?? null );
		if ( str_ends_with( $url, '/oauth2/token' ) ) {
			[ $code, $body ] = array( 200, array( 'access_token' => 'jeton', 'expires_in' => 1800 ) );
		} else {
			[ $code, $body ] = ( $this->responder )( $method, $url, $args );
		}
		return array(
			'headers'  => array(),
			'body'     => wp_json_encode( $body ),
			'response' => array( 'code' => $code, 'message' => '' ),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	private function nb_appels( string $fin ): int {
		return count( array_filter( $this->calls, static fn( $c ) => str_contains( $c['url'], $fin ) ) );
	}

	private static function item( string $id, string $email, string $date, string $state = 'Processed', array $custom = array() ): array {
		return array(
			'id'           => $id,
			'state'        => $state,
			'name'         => 'Adhésion annuelle',
			'order'        => array( 'date' => $date ),
			'payer'        => array( 'email' => $email, 'firstName' => 'Prénom', 'lastName' => 'Nom' ),
			'customFields' => $custom,
		);
	}

	/* ---------- Connexion ---------- */

	public function test_connection_uses_sandbox_and_caches_token(): void {
		$this->responder = static fn( $m, $url ) => str_ends_with( $url, '/v5/organizations/mon-asso' ) ? array( 200, array( 'name' => 'Mon Asso' ) ) : array( 404, array() );
		$this->assertSame( 'Mon Asso', Client::test() );
		Client::request( 'GET', '/organizations/mon-asso' );
		$this->assertSame( 1, $this->nb_appels( '/oauth2/token' ), 'jeton réutilisé' );
		$this->assertStringStartsWith( 'https://api.helloasso-sandbox.com/', $this->calls[0]['url'] );
		$this->assertTrue( Client::is_helloasso_url( 'https://www.helloasso-sandbox.com/checkout/x' ) );
		$this->assertFalse( Client::is_helloasso_url( 'https://helloasso.com.pirate.net/x' ) );
		$this->assertFalse( Client::is_helloasso_url( 'http://www.helloasso.com/x' ) );
	}

	/* ---------- Adhésions ---------- */

	public function test_season_boundaries(): void {
		$this->assertSame( '2025-09-01', Adhesions::debut_saison( strtotime( '2026-08-31 12:00 Europe/Paris' ) )->format( 'Y-m-d' ) );
		$this->assertSame( '2026-09-01', Adhesions::debut_saison( strtotime( '2026-09-01 08:00 Europe/Paris' ) )->format( 'Y-m-d' ) );
		$this->assertSame( '2027-08-31 23:59:59', Adhesions::fin_saison( strtotime( '2026-10-15 Europe/Paris' ) ) );
	}

	public function test_sync_matches_accounts_by_email(): void {
		$payeur  = self::factory()->user->create( array( 'role' => 'subscriber', 'user_email' => 'payeur@exemple.fr' ) );
		$benef   = self::factory()->user->create( array( 'role' => 'subscriber', 'user_email' => 'benef@exemple.fr' ) );
		$rembour = self::factory()->user->create( array( 'role' => 'subscriber', 'user_email' => 'rembourse@exemple.fr' ) );
		$recent  = gmdate( 'c', time() - 5 * DAY_IN_SECONDS );
		$items   = array(
			self::item( '1', 'PAYEUR@exemple.fr', $recent ),
			self::item( '2', 'parent@exemple.fr', $recent, 'Processed', array( array( 'name' => 'Adresse e-mail', 'answer' => 'benef@exemple.fr' ) ) ),
			self::item( '3', 'rembourse@exemple.fr', $recent, 'Refunded' ),
			self::item( '4', 'inconnu@exemple.fr', $recent ),
		);
		$this->responder = static fn( $m, $url ) => str_contains( $url, '/forms/Membership/adhesion-saison/items' ) ? array( 200, array( 'data' => $items, 'pagination' => array() ) ) : array( 404, array() );

		$r = Adhesions::sync();
		$this->assertSame( array(), $r['erreurs'] );
		$this->assertSame( 3, $r['lues'] );
		$this->assertTrue( Membership::is_adherent( $payeur ) );
		$this->assertTrue( Membership::is_adherent( $benef ), 'e-mail du champ personnalisé' );
		$this->assertFalse( Membership::is_adherent( $rembour ) );
		$this->assertNotEmpty( get_user_meta( $payeur, Adhesions::META_FIN, true ) );
		$this->assertSame( array( 'inconnu@exemple.fr' ), wp_list_pluck( Adhesions::non_reliees(), 'email' ) );

		// Le compte créé plus tard avec la même adresse est adhérent tout de suite.
		$nouveau = self::factory()->user->create( array( 'role' => 'subscriber', 'user_email' => 'inconnu@exemple.fr' ) );
		$this->assertTrue( Membership::is_adherent( $nouveau ) );
		$this->assertSame( array(), Adhesions::non_reliees() );
	}

	public function test_expiry_removes_only_the_role_given_by_helloasso(): void {
		global $wpdb;
		$donne  = self::factory()->user->create( array( 'role' => 'subscriber', 'user_email' => 'a@exemple.fr' ) );
		$manuel = self::factory()->user->create( array( 'role' => Roles::ROLE_ADHERENT, 'user_email' => 'b@exemple.fr' ) );
		$grace  = self::factory()->user->create( array( 'role' => 'subscriber', 'user_email' => 'c@exemple.fr' ) );
		$ligne  = static fn( $id, $email, $fin ) => $wpdb->insert(
			\MurderManager\Schema::table( 'adhesions' ),
			array( 'item_id' => $id, 'form_slug' => 'x', 'email' => $email, 'date_adhesion' => '2020-01-01 00:00:00', 'fin' => $fin, 'updated_at' => '2020-01-01 00:00:00' )
		);
		$ligne( 'a', 'a@exemple.fr', wp_date( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ) );
		$ligne( 'b', 'b@exemple.fr', wp_date( 'Y-m-d H:i:s', time() - 60 * DAY_IN_SECONDS ) );
		$ligne( 'c', 'c@exemple.fr', wp_date( 'Y-m-d H:i:s', time() - 10 * DAY_IN_SECONDS ) );
		Adhesions::apply_all();
		$this->assertTrue( Membership::is_adherent( $donne ) );
		$this->assertTrue( Membership::is_adherent( $grace ), 'délai de grâce' );

		// Fin de saison passée, délai de grâce compris.
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . \MurderManager\Schema::table( 'adhesions' ) . ' SET fin = %s', wp_date( 'Y-m-d H:i:s', time() - 60 * DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB
		Adhesions::apply_all();
		$this->assertFalse( Membership::is_adherent( $donne ) );
		$this->assertSame( array( 'subscriber' ), array_values( get_userdata( $donne )->roles ) );
		$this->assertTrue( Membership::is_adherent( $manuel ), 'adhérent déclaré à la main : jamais retiré' );
	}

	/* ---------- Contributions ---------- */

	/** @return array{0:int,1:int,2:int} partie, joueur, candidature retenue */
	private function partie_payante( int $prix = 800, string $moment = 'retenu' ): array {
		[ $pid ] = $this->make_partie();
		update_post_meta( $pid, 'contribution', $prix );
		update_post_meta( $pid, 'contribution_moment', $moment );
		$joueur = $this->make_joueur();
		Service::add_player( $pid, $joueur, true );
		return array( $pid, $joueur, (int) Repository::find( $pid, $joueur )->id );
	}

	private function checkout( array $intent, array $verif ): void {
		$this->responder = static function ( $m, $url, $args ) use ( $intent, $verif ) {
			if ( 'POST' === $m && str_ends_with( $url, '/organizations/mon-asso/checkout-intents' ) ) {
				return array( 200, $intent );
			}
			if ( 'GET' === $m && str_contains( $url, '/checkout-intents/' ) ) {
				return $verif;
			}
			return array( 404, array() );
		};
	}

	public function test_player_pays_and_payment_is_checked_with_helloasso(): void {
		[ $pid, $joueur, $cid ] = $this->partie_payante();
		$this->assertTrue( Contributions::doit_payer( Repository::get( $cid ) ) );

		$this->checkout( array( 'id' => 42, 'redirectUrl' => 'https://www.helloasso-sandbox.com/checkout/42' ), array( 200, array( 'id' => 42 ) ) );
		$url = Contributions::demarrer( $cid, $joueur );
		$this->assertSame( 'https://www.helloasso-sandbox.com/checkout/42', $url );
		$posts = array_values( array_filter( $this->calls, static fn( $c ) => 'POST' === $c['method'] && str_contains( $c['url'], 'checkout-intents' ) ) );
		$envoi = json_decode( (string) $posts[0]['body'], true );
		$this->assertSame( 800, $envoi['totalAmount'] );
		foreach ( array( 'backUrl', 'returnUrl', 'errorUrl' ) as $champ ) {
			$this->assertStringStartsWith( 'https://murders.example.org/', $envoi[ $champ ] );
		}
		$paiement = (int) $envoi['metadata']['mm_paiement'];

		// Le joueur revient sans avoir payé : rien n'est validé.
		$this->assertSame( Contributions::EN_COURS, Contributions::verifier( $paiement ) );
		$this->assertTrue( Contributions::doit_payer( Repository::get( $cid ) ) );

		// Montant inférieur ou paiement d'un autre : refusé.
		$this->checkout( array(), array( 200, array( 'metadata' => array( 'mm_paiement' => $paiement ), 'order' => array( 'id' => 7, 'payments' => array( array( 'amount' => 100, 'state' => 'Authorized' ) ) ) ) ) );
		$this->assertSame( Contributions::EN_COURS, Contributions::verifier( $paiement ) );
		$this->checkout( array(), array( 200, array( 'metadata' => array( 'mm_paiement' => $paiement + 1 ), 'order' => array( 'id' => 7, 'payments' => array( array( 'amount' => 800, 'state' => 'Authorized' ) ) ) ) ) );
		$this->assertSame( Contributions::EN_COURS, Contributions::verifier( $paiement ) );
		$this->checkout( array(), array( 200, array( 'metadata' => array( 'mm_paiement' => $paiement ), 'order' => array( 'id' => 7, 'payments' => array( array( 'amount' => 800, 'state' => 'Refused' ) ) ) ) ) );
		$this->assertSame( Contributions::EN_COURS, Contributions::verifier( $paiement ) );

		// Paiement confirmé par HelloAsso.
		$this->checkout( array(), array( 200, array( 'metadata' => array( 'mm_paiement' => $paiement ), 'order' => array( 'id' => 7, 'payments' => array( array( 'amount' => 800, 'state' => 'Authorized' ) ) ) ) ) );
		$this->assertSame( Contributions::PAYE, Contributions::verifier( $paiement ) );
		$this->assertFalse( Contributions::doit_payer( Repository::get( $cid ) ) );
		$this->assertWPError( Contributions::demarrer( $cid, $joueur ), 'déjà payé' );
	}

	public function test_no_payment_without_public_https_address(): void {
		[ , $joueur, $cid ] = $this->partie_payante();
		foreach ( array( '', 'http://murders.example.org', 'https://localhost:8090', 'https://127.0.0.1', 'https://site.local' ) as $adresse ) {
			Settings::set( 'helloasso_url_publique', $adresse );
			if ( '' === $adresse ) {
				update_option( 'home', 'http://localhost:8090' );
			}
			$this->assertNotSame( '', Client::probleme_retour(), $adresse );
			$this->assertWPError( Contributions::demarrer( $cid, $joueur ) );
		}
		$this->assertSame( array(), array_filter( $this->calls, static fn( $c ) => str_contains( $c['url'], 'checkout-intents' ) ), 'rien envoyé à HelloAsso' );
		$this->assertNull( Contributions::pour( $cid ) );
		Settings::set( 'helloasso_url_publique', 'https://abc.trycloudflare.com' );
		$this->assertSame( '', Client::probleme_retour() );
	}

	public function test_only_the_player_can_pay_and_only_to_helloasso(): void {
		[ , $joueur, $cid ] = $this->partie_payante();
		$this->assertWPError( Contributions::demarrer( $cid, $this->make_joueur() ) );
		$this->checkout( array( 'id' => 1, 'redirectUrl' => 'https://pirate.example.com/paye' ), array( 404, array() ) );
		$this->assertWPError( Contributions::demarrer( $cid, $joueur ) );
		$this->assertNull( Contributions::pour( $cid ), 'paiement abandonné' );
	}

	public function test_contribution_after_casting(): void {
		[ $pid, , $cid ] = $this->partie_payante( 1500, 'casting' );
		$this->assertFalse( Contributions::doit_payer( Repository::get( $cid ) ) );
		update_post_meta( $pid, 'casting_publie', 1 );
		$this->assertTrue( Contributions::doit_payer( Repository::get( $cid ) ) );
	}

	public function test_refunds_on_withdrawal_cancellation_and_retake(): void {
		[ $pid, , $cid ] = $this->partie_payante();
		$this->assertTrue( Contributions::marquer_liquide( $cid ) );
		$this->assertWPError( Contributions::marquer_liquide( $cid ), 'pas deux fois' );

		Service::set_status( $cid, Repository::STATUT_REFUSE );
		$this->assertSame( Contributions::A_REMBOURSER, Contributions::pour( $cid )->statut );
		Service::set_status( $cid, Repository::STATUT_RETENU );
		$this->assertSame( Contributions::PAYE, Contributions::pour( $cid )->statut, 'repris avant remboursement' );

		Partie::set_statut( $pid, Partie::STATUT_ANNULEE );
		$p = Contributions::pour( $cid );
		$this->assertSame( Contributions::A_REMBOURSER, $p->statut );
		$this->assertWPError( Contributions::marquer_rembourse( (int) $p->id, $this->make_joueur() ) );
		$this->assertTrue( Contributions::marquer_rembourse( (int) $p->id, (int) get_post( $pid )->post_author ), 'le MJ rend l\'argent liquide' );
		$this->assertSame( Contributions::REMBOURSE, Contributions::pour( $cid )->statut );

		// Partie supprimée par un admin : la trace de l'argent reste.
		wp_delete_post( $pid, true );
		$this->assertNotNull( Contributions::get( (int) $p->id ) );
	}

	public function test_mj_actions_stay_within_their_partie(): void {
		[ $pid, , $cid ]   = $this->partie_payante();
		[ $autre ]         = $this->make_partie();
		$mj_autre          = (int) get_post( $autre )->post_author;
		$_POST             = array( 'cand' => $cid );
		$this->assertWPError( Actions::run( 'paiement_liquide', $autre, $mj_autre )[0] );
		$this->assertSame( 'mm_droit', Actions::run( 'paiement_liquide', $pid, $mj_autre )[0]->get_error_code() );
		$this->assertTrue( Actions::run( 'paiement_liquide', $pid, (int) get_post( $pid )->post_author )[0] );
		$_POST = array();
	}

	public function test_amount_is_validated_and_kept_by_admin_screen(): void {
		$mj  = $this->make_joueur();
		$pid = Parties::save( 0, $mj, array( 'nouveau_scenario' => 'X', 'contribution' => '8,50' ), array() );
		$this->assertSame( 850, Contributions::montant( $pid ) );
		$this->assertWPError( Parties::save( $pid, $mj, array( 'nouveau_scenario' => '', 'scenario_id' => Partie::scenario_id( $pid ), 'contribution' => 'huit' ), array() ) );
		Parties::save_reglages( $pid, array( 'scenario_id' => Partie::scenario_id( $pid ) ) );
		$this->assertSame( 850, Contributions::montant( $pid ), 'écran sans le champ' );
		$this->assertSame( '8,50 €', Contributions::euros( 850 ) );
		$this->assertSame( '8 €', Contributions::euros( 800 ) );
	}

	/** La notification HelloAsso ne fait que déclencher une vérification. */
	public function test_notification_triggers_a_check(): void {
		[ , $joueur, $cid ] = $this->partie_payante();
		$this->checkout( array( 'id' => 9, 'redirectUrl' => 'https://www.helloasso-sandbox.com/c/9' ), array( 200, array() ) );
		Contributions::demarrer( $cid, $joueur );
		$paiement = (int) Contributions::pour( $cid )->id;

		$faux = new \WP_REST_Request( 'POST', '/mm/v1/helloasso' );
		$faux->set_header( 'Content-Type', 'application/json' );
		$faux->set_body( wp_json_encode( array( 'eventType' => 'Order', 'metadata' => array( 'mm_paiement' => $paiement ), 'data' => array( 'amount' => array( 'total' => 800 ) ) ) ) );
		$this->assertSame( 200, rest_do_request( $faux )->get_status() );
		$this->assertSame( Contributions::EN_COURS, Contributions::pour( $cid )->statut, 'une notification inventée ne valide rien' );

		$this->checkout( array(), array( 200, array( 'metadata' => array( 'mm_paiement' => $paiement ), 'order' => array( 'id' => 3, 'payments' => array( array( 'amount' => 800, 'state' => 'Authorized' ) ) ) ) ) );
		rest_do_request( $faux );
		$this->assertSame( Contributions::PAYE, Contributions::pour( $cid )->statut );
	}

	public function test_player_page_shows_payment(): void {
		[ $pid, $joueur, $cid ] = $this->partie_payante();
		$html = \MurderManager\Front\Templates::render( 'contribution', array( 'candidature' => Repository::get( $cid ) ) );
		$this->assertStringContainsString( 'Payer 8 € sur HelloAsso', $html );
		Contributions::marquer_liquide( $cid );
		$this->assertStringContainsString( 'Tu as payé ta contribution', \MurderManager\Front\Templates::render( 'contribution', array( 'candidature' => Repository::get( $cid ) ) ) );
	}
}

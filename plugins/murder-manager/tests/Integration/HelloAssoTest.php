<?php
namespace MurderManager\Tests\Integration;

use MurderManager\HelloAsso\Adhesions;
use MurderManager\HelloAsso\Billetterie;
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

	/* ---------- Billetteries ---------- */

	private function admin(): int {
		return self::factory()->user->create( array( 'role' => 'administrator' ) );
	}

	/** @return array{0:int,1:int,2:int} partie, joueur adhérent, candidature retenue */
	private function partie_payante( string $moment = 'retenu', bool $adherent = true ): array {
		[ $pid ] = $this->make_partie();
		update_post_meta( $pid, 'billet_slug', 'ma-partie' );
		update_post_meta( $pid, 'billet_url', 'https://www.helloasso.com/associations/mon-asso/evenements/ma-partie' );
		update_post_meta( $pid, 'billet_tarifs', array( 'tiers' => self::tiers( array( 'Non adhérent' => 1000, 'Adhérent' => 800, 'MJ adhérent' => 500 ) ), 'lu' => '2026-01-01 00:00:00' ) );
		update_post_meta( $pid, 'billet_moment', $moment );
		$joueur = $this->make_joueur( $adherent );
		Service::add_player( $pid, $joueur, true );
		return array( $pid, $joueur, (int) Repository::find( $pid, $joueur )->id );
	}

	private static function tiers( array $prix ): array {
		return array_map( static fn( $l, $p ) => array( 'label' => $l, 'price' => $p ), array_keys( $prix ), $prix );
	}

	private static function billet( string $id, string $email, int $amount, string $state = 'Processed', string $type = 'Registration' ): array {
		return array(
			'id'     => $id,
			'type'   => $type,
			'state'  => $state,
			'amount' => $amount,
			'name'   => 'Tarif ' . $amount,
			'order'  => array( 'id' => 'C' . $id, 'date' => gmdate( 'c' ) ),
			'payer'  => array( 'email' => $email ),
			'user'   => array( 'firstName' => 'Prénom', 'lastName' => 'Nom' ),
		);
	}

	private function billets( array $items ): void {
		$this->responder = static fn( $m, $url ) => str_contains( $url, '/forms/Event/ma-partie/items' ) ? array( 200, array( 'data' => $items, 'pagination' => array() ) ) : array( 404, array() );
	}

	public function test_tarif_depends_on_membership_and_mj_this_season(): void {
		$simple   = $this->make_joueur( false );
		$adherent = $this->make_joueur();
		$mj       = $this->make_joueur();
		$ancien   = $this->make_joueur();
		$this->assertSame( 'non_adherent', Billetterie::tarif_joueur( $simple ) );
		$this->assertSame( 'adherent', Billetterie::tarif_joueur( $adherent ) );

		// MJ d'une partie jouée cette saison.
		[ $jouee ] = $this->make_partie( array( 'mj' => $mj, 'statut' => Partie::STATUT_JOUEE, 'nb_dates' => 0 ) );
		Partie::save_dates( $jouee, array( array( 'debut' => wp_date( 'Y-m-d 20:00:00', time() - DAY_IN_SECONDS ) ) ) );
		$this->assertSame( 'mj_adherent', Billetterie::tarif_joueur( $mj ) );

		// Partie de la saison dernière, ou pas encore jouée : pas de tarif MJ.
		[ $vieille ] = $this->make_partie( array( 'mj' => $ancien, 'statut' => Partie::STATUT_JOUEE, 'nb_dates' => 0 ) );
		Partie::save_dates( $vieille, array( array( 'debut' => wp_date( 'Y-m-d 20:00:00', strtotime( '-14 months' ) ) ) ) );
		$this->make_partie( array( 'mj' => $ancien ) );
		$this->assertSame( 'adherent', Billetterie::tarif_joueur( $ancien ) );

		// MJ non adhérent : tarif non adhérent.
		$mj_simple = $this->make_joueur( false );
		[ $autre ] = $this->make_partie( array( 'mj' => $mj_simple, 'statut' => Partie::STATUT_JOUEE, 'nb_dates' => 0 ) );
		Partie::save_dates( $autre, array( array( 'debut' => wp_date( 'Y-m-d 20:00:00', time() - DAY_IN_SECONDS ) ) ) );
		$this->assertSame( 'non_adherent', Billetterie::tarif_joueur( $mj_simple ) );
	}

	public function test_tier_labels_are_recognised(): void {
		$attendus = array(
			'Non adhérent'           => 'non_adherent',
			'Non-adhérent·e'         => 'non_adherent',
			'NON ADHERENTS'          => 'non_adherent',
			'Adhérent'               => 'adherent',
			'Tarif adhérent·e'       => 'adherent',
			'MJ adhérent'            => 'mj_adherent',
			'Non adhérent·e'         => 'non_adherent',
			'Adhérent·e'             => 'adherent',
			'MJ adhérent·e'          => 'mj_adherent',
			'Adhérente'              => 'adherent',
			'Adhérent MJ'            => 'mj_adherent',
			'Place'                  => null,
		);
		foreach ( $attendus as $label => $tarif ) {
			$this->assertSame( $tarif, Billetterie::tarif_du_label( $label ), $label );
		}
	}

	public function test_prices_come_from_the_helloasso_billetterie(): void {
		$mj  = $this->make_joueur();
		$pid = Parties::save( 0, $mj, array( 'nouveau_scenario' => 'X', 'contribution' => '8,50' ), array() );
		$this->assertNull( Billetterie::prix( $pid ), 'le MJ ne fixe pas de prix' );
		$this->assertSame( 'a_lier', Billetterie::etat( $pid ) );
		$this->assertContains( $pid, Billetterie::a_preparer() );

		$tiers           = array(
			array( 'label' => 'Non adhérent', 'price' => 1000, 'tierType' => 'Registration' ),
			array( 'label' => 'Adhérent', 'price' => 850, 'tierType' => 'Registration' ),
			array( 'label' => 'Don libre', 'price' => 0, 'tierType' => 'Donation' ),
		);
		$this->responder = static function ( $m, $url ) use ( &$tiers ) {
			return str_ends_with( $url, '/organizations/mon-asso/forms/Event/ma-partie/public' ) ? array( 200, array( 'tiers' => $tiers ) ) : array( 404, array() );
		};

		$this->assertWPError( Billetterie::save_reglages( $pid, array( 'billet_url' => 'https://pirate.example.com/associations/mon-asso/evenements/x' ) ) );
		$this->assertWPError( Billetterie::save_reglages( $pid, array( 'billet_url' => 'https://www.helloasso.com/associations/autre-asso/evenements/x' ) ) );
		$r = Billetterie::save_reglages( $pid, array( 'billet_url' => 'https://www.helloasso-sandbox.com/beta/associations/mon-asso/evenements/ma-partie?utm=1', 'billet_moment' => 'casting' ) );
		$this->assertStringContainsString( 'Billetterie liée', $r );
		$this->assertStringContainsString( '« MJ adhérent·e »', $r, 'tarif manquant signalé' );
		$this->assertSame( 'ma-partie', Billetterie::slug( $pid ) );
		$this->assertSame( 'https://www.helloasso-sandbox.com/beta/associations/mon-asso/evenements/ma-partie', Billetterie::url( $pid ) );
		$this->assertSame( 'ouverte', Billetterie::etat( $pid ) );
		$this->assertSame( 'casting', Billetterie::moment( $pid ) );
		$this->assertCount( 2, Billetterie::tiers( $pid ), 'le don est ignoré' );
		$this->assertSame( array( 'non_adherent' => 1000, 'adherent' => 850, 'mj_adherent' => 850 ), Billetterie::prix( $pid ), 'MJ adhérent → tarif adhérent' );
		$this->assertNotContains( $pid, Billetterie::a_preparer() );

		// Le MJ réenregistre sa partie : rien ne change.
		Parties::save_reglages( $pid, array( 'scenario_id' => Partie::scenario_id( $pid ), 'contribution' => '1' ) );
		$this->assertSame( 850, Billetterie::prix( $pid )['adherent'] );

		// Prix changé dans HelloAsso : relu.
		$tiers[1]['price'] = 700;
		$this->assertTrue( Billetterie::lire_tarifs( $pid ) );
		$this->assertSame( 700, Billetterie::prix( $pid )['adherent'] );

		// Tarif unique : vaut pour tous.
		$tiers = array( array( 'label' => 'Place', 'price' => 1200 ) );
		Billetterie::lire_tarifs( $pid );
		$this->assertSame( array( 'non_adherent' => 1200, 'adherent' => 1200, 'mj_adherent' => 1200 ), Billetterie::prix( $pid ) );

		// Billetterie introuvable (brouillon) : message clair, anciens tarifs gardés.
		$this->responder = static fn() => array( 404, array() );
		$e               = Billetterie::lire_tarifs( $pid );
		$this->assertWPError( $e );
		$this->assertStringContainsString( 'publiée', $e->get_error_message() );
		$this->assertSame( 1200, Billetterie::prix( $pid )['adherent'] );

		// Partie gratuite : la billetterie est détachée.
		Billetterie::save_reglages( $pid, array( 'gratuite' => 1, 'billet_url' => Billetterie::url( $pid ) ) );
		$this->assertSame( 'gratuite', Billetterie::etat( $pid ) );
		$this->assertSame( '', Billetterie::slug( $pid ) );
		$this->assertNull( Billetterie::prix( $pid ) );

		$this->assertSame( '8,50 €', Contributions::euros( 850 ) );
		$this->assertSame( '8 €', Contributions::euros( 800 ) );
	}

	public function test_player_without_known_price_still_gets_the_link(): void {
		[ $pid, , $cid ] = $this->partie_payante();
		delete_post_meta( $pid, 'billet_tarifs' );
		$this->assertNull( Contributions::a_payer( Repository::get( $cid ) ) );
		$this->assertTrue( Contributions::doit_payer( Repository::get( $cid ) ), 'tarifs pas encore relus : le lien reste proposé' );
		$rendu = \MurderManager\Front\Templates::render( 'contribution', array( 'candidature' => Repository::get( $cid ) ) );
		$this->assertStringContainsString( 'Ton tarif : <strong>Adhérent·e</strong>', $rendu );
		$this->assertStringContainsString( 'Payer mon PAF sur HelloAsso', $rendu );

		// Billet gratuit pour son tarif : rien à payer.
		update_post_meta( $pid, 'billet_tarifs', array( 'tiers' => self::tiers( array( 'Non adhérent' => 500, 'Adhérent' => 0 ) ), 'lu' => '2026-01-01 00:00:00' ) );
		$this->assertFalse( Contributions::doit_payer( Repository::get( $cid ) ) );
	}

	public function test_reading_tickets_links_players_and_flags_wrong_tariff(): void {
		[ $pid, $adherent, $cid_a ] = $this->partie_payante();
		$simple = self::factory()->user->create( array( 'role' => 'subscriber', 'user_email' => 'simple@exemple.fr' ) );
		Service::add_player( $pid, $simple, true );
		$cid_s = (int) Repository::find( $pid, $simple )->id;
		$email = get_userdata( $adherent )->user_email;

		$items = array(
			self::billet( '1', strtoupper( $email ), 800 ),
			self::billet( '2', 'simple@exemple.fr', 800 ),
			self::billet( '3', 'inconnu@exemple.fr', 1000 ),
			self::billet( '4', 'simple@exemple.fr', 300, 'Processed', 'Donation' ),
			self::billet( '5', 'simple@exemple.fr', 1000, 'Refused' ),
		);
		$this->billets( $items );
		$r = Billetterie::relire( $pid );
		$this->assertSame( array( 'lus' => 3, 'relies' => 2, 'orphelins' => 1 ), $r );
		$this->assertTrue( Contributions::est_paye( $cid_a ) );
		$this->assertTrue( Contributions::est_paye( $cid_s ), 'payé, même au mauvais tarif' );
		$this->assertFalse( Contributions::doit_payer( Repository::get( $cid_s ) ) );
		$this->assertSame( array( $simple ), array_map( static fn( $p ) => (int) $p->user_id, Billetterie::tarifs_a_verifier() ) );
		$this->assertCount( 1, Billetterie::orphelins() );

		// Relire ne duplique rien.
		Billetterie::relire( $pid );
		global $wpdb;
		$this->assertSame( 3, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . \MurderManager\Schema::table( 'paiements' ) ) ); // phpcs:ignore WordPress.DB

		// Le titulaire du billet orphelin a maintenant un compte et une place : relié à la relecture suivante.
		$nouveau = self::factory()->user->create( array( 'role' => 'subscriber', 'user_email' => 'inconnu@exemple.fr' ) );
		Service::add_player( $pid, $nouveau, true );
		Billetterie::relire( $pid );
		$this->assertTrue( Contributions::est_paye( (int) Repository::find( $pid, $nouveau )->id ) );
		$this->assertSame( array(), Billetterie::orphelins() );

		// Un second billet du même joueur est à rembourser.
		$items[] = self::billet( '6', $email, 800 );
		$this->billets( $items );
		Billetterie::relire( $pid );
		$this->assertSame( 'PAF payé en double', Contributions::par_item( '6' )->note );
		$this->assertSame( Contributions::A_REMBOURSER, Contributions::par_item( '6' )->statut );

		// Billet remboursé dans HelloAsso.
		$items[0]['state'] = 'Refunded';
		$this->billets( $items );
		Billetterie::relire( $pid );
		$this->assertSame( Contributions::REMBOURSE, Contributions::par_item( '1' )->statut );

		// L'admin accepte le tarif de l'autre joueur.
		$p = Billetterie::tarifs_a_verifier()[0];
		Contributions::modifier( (int) $p->id, array( 'tarif_attendu' => '' ) );
		$this->assertSame( array(), Billetterie::tarifs_a_verifier() );
	}

	public function test_ticket_without_place_must_be_refunded(): void {
		[ $pid, , $cid ] = $this->partie_payante();
		$refuse = self::factory()->user->create( array( 'role' => 'subscriber', 'user_email' => 'refuse@exemple.fr' ) );
		Service::add_player( $pid, $refuse, false );
		Service::set_status( (int) Repository::find( $pid, $refuse )->id, Repository::STATUT_REFUSE );
		$this->billets( array( self::billet( '7', 'refuse@exemple.fr', 1000 ) ) );
		Billetterie::relire( $pid );
		$this->assertSame( Contributions::A_REMBOURSER, Contributions::par_item( '7' )->statut );
		$this->assertNotNull( $cid );
	}

	public function test_payment_after_casting(): void {
		[ $pid, , $cid ] = $this->partie_payante( 'casting' );
		$this->assertFalse( Contributions::doit_payer( Repository::get( $cid ) ) );
		update_post_meta( $pid, 'casting_publie', 1 );
		$this->assertTrue( Contributions::doit_payer( Repository::get( $cid ) ) );
		$this->assertSame( 800, Contributions::a_payer( Repository::get( $cid ) ), 'tarif adhérent' );
	}

	public function test_refunds_on_withdrawal_cancellation_and_retake(): void {
		[ $pid, , $cid ] = $this->partie_payante();
		$admin           = $this->admin();
		$this->assertWPError( Contributions::marquer_liquide( $cid, (int) get_post( $pid )->post_author ), 'pas le MJ' );
		$this->assertTrue( Contributions::marquer_liquide( $cid, $admin ) );
		$this->assertWPError( Contributions::marquer_liquide( $cid, $admin ), 'pas deux fois' );

		Service::set_status( $cid, Repository::STATUT_REFUSE );
		$this->assertSame( Contributions::A_REMBOURSER, Contributions::pour( $cid )->statut );
		Service::set_status( $cid, Repository::STATUT_RETENU );
		$this->assertSame( Contributions::PAYE, Contributions::pour( $cid )->statut, 'repris avant remboursement' );

		Partie::set_statut( $pid, Partie::STATUT_ANNULEE );
		$p = Contributions::pour( $cid );
		$this->assertSame( Contributions::A_REMBOURSER, $p->statut );
		$this->assertWPError( Contributions::marquer_rembourse( (int) $p->id, (int) get_post( $pid )->post_author ), 'le MJ ne note pas les remboursements' );
		$this->assertTrue( Contributions::marquer_rembourse( (int) $p->id, $admin ) );
		$this->assertSame( Contributions::REMBOURSE, Contributions::pour( $cid )->statut );

		// Partie supprimée par un admin : la trace de l'argent reste.
		wp_delete_post( $pid, true );
		$this->assertNotNull( Contributions::get( (int) $p->id ) );
	}

	public function test_mj_actions_stay_within_their_partie(): void {
		[ $pid, , $cid ] = $this->partie_payante();
		[ $autre ]       = $this->make_partie();
		$mj_autre        = (int) get_post( $autre )->post_author;
		$_POST           = array( 'cand' => $cid );
		$this->assertWPError( Actions::run( 'paiement_liquide', $autre, $mj_autre )[0] );
		$this->assertSame( 'mm_droit', Actions::run( 'paiement_liquide', $pid, $mj_autre )[0]->get_error_code() );
		$this->assertSame( 'mm_droit', Actions::run( 'paiement_liquide', $pid, (int) get_post( $pid )->post_author )[0]->get_error_code(), 'le MJ ne note plus les paiements' );
		$this->assertTrue( Actions::run( 'paiement_liquide', $pid, $this->admin() )[0] );
		$_POST = array();
	}

	public function test_billetteries_a_traiter(): void {
		$avant = \MurderManager\Admin\HelloAssoAdmin::nb_a_traiter();
		[ $a_lier ] = $this->make_partie();
		$this->assertContains( $a_lier, Billetterie::a_preparer() );
		[ $pid ] = $this->partie_payante();
		$this->billets( array( self::billet( '1', 'inconnu@exemple.fr', 1000 ) ) );
		Billetterie::relire( $pid );
		$this->assertSame( $avant + 2, \MurderManager\Admin\HelloAssoAdmin::nb_a_traiter(), 'une billetterie à lier + un PAF sans joueureuse' );

		update_post_meta( $a_lier, 'billet_gratuite', 1 );
		$this->assertSame( $avant + 1, \MurderManager\Admin\HelloAssoAdmin::nb_a_traiter() );
	}

	public function test_mj_verifie_les_paiements(): void {
		[ $pid, $joueur, $cid ] = $this->partie_payante();
		$mj                     = (int) get_post( $pid )->post_author;
		[ $autre ]              = $this->make_partie();
		$this->billets( array( self::billet( '1', get_userdata( $joueur )->user_email, 800 ) ) );

		$this->assertSame( 'mm_droit', Actions::run( 'paiements_verifier', $pid, $joueur )[0]->get_error_code(), 'joueureuse' );
		$this->assertSame( 'mm_droit', Actions::run( 'paiements_verifier', $pid, (int) get_post( $autre )->post_author )[0]->get_error_code(), 'MJ d\'une autre partie' );
		$this->assertFalse( Contributions::est_paye( $cid ) );

		[ $ok, $message ] = Actions::run( 'paiements_verifier', $pid, $mj );
		$this->assertTrue( $ok );
		$this->assertStringContainsString( '1 relié', $message );
		$this->assertTrue( Contributions::est_paye( $cid ) );
		$this->assertNotEmpty( get_post_meta( $pid, 'billet_lu', true ) );

		$appels = $this->nb_appels( '/items' );
		$this->assertWPError( Actions::run( 'paiements_verifier', $pid, $mj )[0], 'une fois par minute' );
		$this->assertSame( $appels, $this->nb_appels( '/items' ), 'HelloAsso pas rappelé' );

		$this->assertSame( 'mm_billet', Actions::run( 'paiements_verifier', $autre, $this->admin() )[0]->get_error_code(), 'sans billetterie' );
	}

	/** La notification HelloAsso ne fait que programmer une relecture de la billetterie. */
	public function test_notification_schedules_a_read(): void {
		[ $pid, , $cid ] = $this->partie_payante();
		update_post_meta( $pid, 'billet_slug', 'ma-partie' );
		$faux = new \WP_REST_Request( 'POST', '/mm/v1/helloasso' );
		$faux->set_header( 'Content-Type', 'application/json' );
		$faux->set_body( wp_json_encode( array( 'eventType' => 'Order', 'data' => array( 'formType' => 'Event', 'formSlug' => 'ma-partie', 'amount' => array( 'total' => 800 ) ) ) ) );
		$this->assertSame( 200, rest_do_request( $faux )->get_status() );
		$this->assertFalse( Contributions::est_paye( $cid ), 'une notification inventée ne valide rien' );
		$this->assertNotFalse( wp_next_scheduled( Billetterie::HOOK_PARTIE, array( $pid ) ) );
	}

	public function test_player_page_shows_tariff_and_link(): void {
		[ $pid, $joueur, $cid ] = $this->partie_payante();
		$rendu = static fn() => \MurderManager\Front\Templates::render( 'contribution', array( 'candidature' => Repository::get( $cid ) ) );
		$this->assertStringContainsString( 'Adhérent·e — 8 €', $rendu() );
		$this->assertStringContainsString( 'Payer mon PAF sur HelloAsso', $rendu() );
		Contributions::marquer_liquide( $cid, $this->admin() );
		$this->assertStringContainsString( 'Tu as payé ton PAF', $rendu() );
		$this->assertNotNull( $joueur );
	}

	public function test_default_names_become_inclusive(): void {
		$page = self::factory()->post->create( array( 'post_type' => 'page', 'post_title' => 'Appels à joueurs' ) );
		Settings::set( 'page_appels', $page );
		wp_roles()->add_role( 'adherent', 'Adhérent' );
		$m = new \ReflectionMethod( \MurderManager\Schema::class, 'migrer_inclusif' );
		$m->setAccessible( true );
		$m->invoke( null );
		$this->assertSame( 'Appels à joueureuses', get_the_title( $page ) );
		$this->assertSame( 'Adhérent·e', wp_roles()->roles['adherent']['name'] );

		// Un nom changé à la main n'est pas touché.
		wp_update_post( array( 'ID' => $page, 'post_title' => 'Nos parties' ) );
		$m->invoke( null );
		$this->assertSame( 'Nos parties', get_the_title( $page ) );
	}

	public function test_old_prices_are_dropped_free_parties_stay_free(): void {
		[ $payante ] = $this->make_partie();
		[ $gratuite ] = $this->make_partie();
		update_post_meta( $payante, 'billet_prix', array( 'non_adherent' => 700, 'adherent' => 0, 'mj_adherent' => 0 ) );
		update_post_meta( $gratuite, 'billet_prix', array( 'non_adherent' => 0, 'adherent' => 0, 'mj_adherent' => 0 ) );
		update_option( 'mm_settings', array_merge( (array) get_option( 'mm_settings' ), array( 'billet_prix_adherent' => '8', 'helloasso_creation_api' => 1 ) ) );
		$m = new \ReflectionMethod( \MurderManager\Schema::class, 'migrer_prix_billetterie' );
		$m->setAccessible( true );
		$m->invoke( null );
		$this->assertSame( 'a_lier', Billetterie::etat( $payante ) );
		$this->assertSame( '', get_post_meta( $payante, 'billet_prix', true ) );
		$this->assertSame( 'gratuite', Billetterie::etat( $gratuite ) );
		$this->assertArrayNotHasKey( 'billet_prix_adherent', get_option( 'mm_settings' ) );
		$this->assertArrayNotHasKey( 'helloasso_creation_api', get_option( 'mm_settings' ) );
	}

}

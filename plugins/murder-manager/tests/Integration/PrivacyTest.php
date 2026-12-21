<?php
namespace MurderManager\Tests\Integration;

use MurderManager\Forms\FormSchema;
use MurderManager\HelloAsso\Contributions;
use MurderManager\PostTypes\Partie;
use MurderManager\Privacy;
use MurderManager\Recruitment\Repository;
use MurderManager\Schema;
use MurderManager\Tests\TestCase;
use MurderManager\Util;

/**
 * RGPD : export, effacement, suppression de compte, purge.
 */
class PrivacyTest extends TestCase {

	/** Joueureuse avec candidature, dispos, réponses, PAF, téléchargement, adhésion et message Discord. */
	private function personne( string $email = 'rgpd@example.org' ): array {
		global $wpdb;
		[ $pid, $dates, $persos ] = $this->make_partie();
		$uid = self::factory()->user->create( array( 'user_email' => $email ) );
		update_user_meta( $uid, 'mm_discord_id', '9090' );
		update_user_meta( $uid, 'mm_discord_username', 'rgpd' );
		$cid = Repository::insert( array( 'partie_id' => $pid, 'user_id' => $uid, 'statut' => Repository::STATUT_RETENU, 'commentaire' => 'J\'ai le vertige' ) );
		Repository::save_dispos( $cid, $pid, array( $dates[0] => Repository::DISPO_OUI ) );
		FormSchema::save_responses( $cid, array( 'voeux' => array( 'choix' => array( $persos[0] ), 'eviter' => array( $persos[1] ) ), 'envies' => 'Un rôle discret' ) );
		Contributions::ajouter( array( 'partie_id' => $pid, 'candidature_id' => $cid, 'user_id' => $uid, 'montant' => 500, 'statut' => Contributions::PAYE, 'order_id' => '42', 'paye_le' => Util::now() ) );
		Contributions::ajouter( array( 'partie_id' => $pid, 'candidature_id' => 0, 'montant' => 500, 'statut' => Contributions::PAYE, 'item_id' => 'orph', 'note' => "PAF payé par $email" ) );
		$wpdb->insert( Schema::table( 'telechargements' ), array( 'document_id' => 1, 'user_id' => $uid, 'created_at' => Util::now() ) );
		$wpdb->insert( Schema::table( 'adhesions' ), array( 'item_id' => 'a' . $uid, 'form_slug' => 'adh', 'email' => $email, 'nom' => 'Camille R.', 'date_adhesion' => Util::now(), 'fin' => '2099-01-01 00:00:00', 'updated_at' => Util::now() ) );
		$wpdb->insert( Schema::table( 'discord_imports' ), array( 'message_id' => 'm' . $uid, 'channel_id' => '1', 'auteur_discord_id' => '9090', 'auteur_nom' => 'rgpd', 'contenu' => 'Murder chez moi, 12 rue des Lilas', 'poste_le' => Util::now(), 'created_at' => Util::now() ) );
		return array( $uid, $cid, $pid );
	}

	private function lignes( string $table, string $where ): int {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Schema::table( $table ) . ' WHERE ' . $where ); // phpcs:ignore WordPress.DB
	}

	public function test_export_contient_les_donnees_du_plugin(): void {
		$this->personne();
		$export = Privacy::exporter( 'rgpd@example.org' );
		$this->assertTrue( $export['done'] );
		$groupes = array_count_values( array_column( $export['data'], 'group_id' ) );
		foreach ( array( 'mm-compte', 'mm-candidatures', 'mm-paiements', 'mm-telechargements', 'mm-adhesions', 'mm-discord' ) as $g ) {
			$this->assertArrayHasKey( $g, $groupes, $g );
		}
		$texte = wp_json_encode( $export['data'], JSON_UNESCAPED_UNICODE );
		$this->assertStringContainsString( 'Un rôle discret', $texte );
		$this->assertStringContainsString( 'à éviter : Perso 2', $texte );
		$this->assertStringContainsString( 'J\'ai le vertige', $texte );
		$this->assertStringContainsString( '5,00 €', $texte );
		$this->assertArrayHasKey( 'murder-manager', apply_filters( 'wp_privacy_personal_data_exporters', array() ) );
	}

	public function test_effacement_supprime_et_anonymise_les_paiements(): void {
		[ $uid, $cid ] = $this->personne();
		$r = Privacy::effacer( 'rgpd@example.org' );
		$this->assertTrue( $r['items_removed'] );
		$this->assertTrue( $r['items_retained'], 'paiements gardés pour la comptabilité' );
		$this->assertNull( Repository::get( $cid ) );
		$this->assertSame( 0, $this->lignes( 'disponibilites', "candidature_id = $cid" ) );
		$this->assertSame( 0, $this->lignes( 'reponses', "candidature_id = $cid" ) );
		$this->assertSame( 0, $this->lignes( 'telechargements', "user_id = $uid" ) );
		$this->assertSame( 0, $this->lignes( 'adhesions', "email = 'rgpd@example.org'" ) );
		$this->assertSame( 0, $this->lignes( 'paiements', "user_id = $uid OR note LIKE '%rgpd@example.org%'" ) );
		$this->assertSame( 2, $this->lignes( 'paiements', "note = 'Données personnelles effacées'" ) );
		$this->assertSame( 0, $this->lignes( 'discord_imports', "contenu LIKE '%Lilas%'" ) );
		$this->assertSame( '', get_user_meta( $uid, 'mm_discord_id', true ) );
		$this->assertSame( array(), Privacy::exporter( 'rgpd@example.org' )['data'], 'plus rien à exporter' );
	}

	public function test_suppression_du_compte_nettoie_les_tables(): void {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		[ $uid, $cid ] = $this->personne( 'parti@example.org' );
		wp_delete_user( $uid );
		$this->assertNull( Repository::get( $cid ) );
		$this->assertSame( 0, $this->lignes( 'reponses', "candidature_id = $cid" ) );
		$this->assertSame( 0, $this->lignes( 'paiements', "user_id = $uid" ) );
		$this->assertSame( 0, $this->lignes( 'adhesions', "email = 'parti@example.org'" ) );
	}

	public function test_purge_selon_les_durees(): void {
		global $wpdb;
		[ $uid, $cid, $pid ] = $this->personne();
		[ $recente ]         = $this->make_partie();
		$c2                  = Repository::insert( array( 'partie_id' => $recente, 'user_id' => $uid ) );
		FormSchema::save_responses( $c2, array( 'envies' => 'gardé' ) );
		Partie::set_statut( $pid, Partie::STATUT_JOUEE );
		Partie::set_statut( $recente, Partie::STATUT_JOUEE );
		Partie::save_dates( $pid, array( array( 'debut' => gmdate( 'Y-m-d 20:00:00', strtotime( '-8 months' ) ) ) ) );
		Partie::save_dates( $recente, array( array( 'debut' => gmdate( 'Y-m-d 20:00:00', strtotime( '-2 months' ) ) ) ) );

		$vieux = gmdate( 'Y-m-d H:i:s', strtotime( '-13 months' ) );
		$wpdb->update( Schema::table( 'discord_imports' ), array( 'poste_le' => $vieux ), array( 'auteur_discord_id' => '9090' ) );
		$wpdb->update( Schema::table( 'telechargements' ), array( 'created_at' => $vieux ), array( 'user_id' => $uid ) );
		$wpdb->insert( Schema::table( 'adhesions' ), array( 'item_id' => 'vieille', 'form_slug' => 'adh', 'email' => 'old@example.org', 'date_adhesion' => $vieux, 'fin' => $vieux, 'updated_at' => $vieux ) );

		$bilan = Privacy::purger();
		$this->assertSame( 1, $bilan['parties'] );
		$this->assertSame( 0, $this->lignes( 'reponses', "candidature_id = $cid" ) );
		$this->assertNull( Repository::get( $cid )->commentaire );
		$this->assertSame( Repository::STATUT_RETENU, Repository::get( $cid )->statut, 'l\'historique reste' );
		$this->assertSame( 1, $this->lignes( 'reponses', "candidature_id = $c2" ), 'partie récente gardée' );
		$this->assertSame( 0, $this->lignes( 'discord_imports', "contenu <> ''" ) );
		$this->assertSame( 1, $this->lignes( 'discord_imports', "auteur_discord_id = '9090'" ), 'la ligne reste contre la réimportation' );
		$this->assertSame( 0, $this->lignes( 'telechargements', "user_id = $uid" ) );
		$this->assertSame( 0, $this->lignes( 'adhesions', "item_id = 'vieille'" ) );
		$this->assertSame( 1, $this->lignes( 'adhesions', "email = 'rgpd@example.org'" ), 'adhésion en cours gardée' );

		$this->assertSame( 0, Privacy::purger()['parties'], 'une seule fois par partie' );
	}

	/** D4 : la ville est publique, l'adresse précise réservée aux MJ et aux retenu·es. */
	public function test_adresse_precise_reservee(): void {
		reset_phpmailer_instance();
		[ $pid, $dates ] = $this->make_partie();
		update_post_meta( $pid, 'ville', 'Rennes centre' );
		update_post_meta( $pid, 'lieu', '12 rue des Lilas, 3e étage' );
		$mj       = (int) get_post_field( 'post_author', $pid );
		$candidat = $this->make_joueur();
		$retenu   = $this->make_joueur();
		Repository::insert( array( 'partie_id' => $pid, 'user_id' => $candidat ) );
		$cid = Repository::insert( array( 'partie_id' => $pid, 'user_id' => $retenu ) );

		$this->assertSame( 'Rennes centre', Partie::lieu_pour( $pid, 0 ), 'visiteur·se' );
		$this->assertSame( 'Rennes centre', Partie::lieu_pour( $pid, $candidat ), 'simple candidat·e' );
		$this->assertSame( 'Rennes centre — 12 rue des Lilas, 3e étage', Partie::lieu_pour( $pid, $mj ) );

		wp_set_current_user( 0 );
		$page = \MurderManager\Front\PartieView::render( $pid );
		$this->assertStringContainsString( 'Rennes centre', $page );
		$this->assertStringNotContainsString( 'rue des Lilas', $page );
		$this->assertStringContainsString( 'communiquée aux joueureuses retenu·es', $page );
		$champs = wp_json_encode( \MurderManager\Discord\Publisher::embed( $pid ), JSON_UNESCAPED_UNICODE );
		$this->assertStringContainsString( 'Rennes centre', $champs );
		$this->assertStringNotContainsString( 'rue des Lilas', $champs, 'jamais sur Discord' );

		\MurderManager\Recruitment\Service::fix_date( $pid, $dates[0] );
		\MurderManager\Recruitment\Service::set_status( $cid, Repository::STATUT_RETENU );
		$this->assertSame( 'Rennes centre — 12 rue des Lilas, 3e étage', Partie::lieu_pour( $pid, $retenu ) );
		$mails = tests_retrieve_phpmailer_instance()->mock_sent;
		$selection = array_values( array_filter( $mails, static fn( $m ) => str_contains( $m['subject'], 'retenu' ) ) );
		$this->assertNotEmpty( $selection );
		$this->assertStringContainsString( 'rue des Lilas', $selection[0]['body'] );

		wp_set_current_user( $retenu );
		$this->assertStringContainsString( 'rue des Lilas', \MurderManager\Front\PartieView::render( $pid ) );
	}

	/** S4 : la liste des utilisateurs de l'API REST n'est pas publique. */
	public function test_api_utilisateurs_reservee(): void {
		wp_set_current_user( 0 );
		$routes = rest_get_server()->get_routes();
		$this->assertArrayNotHasKey( '/wp/v2/users', $routes );
		$this->assertArrayHasKey( '/wp/v2/posts', $routes );
		wp_set_current_user( $this->make_joueur() );
		$this->assertArrayNotHasKey( '/wp/v2/users', rest_get_server()->get_routes() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertArrayHasKey( '/wp/v2/users', rest_get_server()->get_routes(), 'éditeur de blocs des admins' );
	}

	/** S5 : recherches de membres limitées. */
	public function test_recherche_de_membres_limitee(): void {
		self::factory()->user->create( array( 'user_email' => 'cible@example.org' ) );
		wp_set_current_user( $this->make_joueur() );
		for ( $i = 0; $i < Util::RECHERCHES_PAR_HEURE; $i++ ) {
			Util::find_member( "inconnu$i@example.org" );
		}
		$r = Util::find_member( 'cible@example.org' );
		$this->assertWPError( $r );
		$this->assertStringContainsString( 'Trop de recherches', $r->get_error_message() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertIsInt( Util::find_member( 'cible@example.org' ), 'les admins ne sont pas limité·es' );
	}

	/** D5 : le tarif des adhésions n'est plus conservé. */
	public function test_adhesion_sans_tarif(): void {
		global $wpdb;
		\MurderManager\HelloAsso\Adhesions::store( 'adh', array( 'id' => 'it1', 'state' => 'Processed', 'name' => 'Tarif solidaire', 'order' => array( 'date' => gmdate( 'c' ) ), 'payer' => array( 'email' => 'Adh@Example.org', 'firstName' => 'Lou', 'lastName' => 'R' ) ) );
		$row = $wpdb->get_row( 'SELECT * FROM ' . Schema::table( 'adhesions' ) . " WHERE item_id = 'it1'" ); // phpcs:ignore WordPress.DB
		$this->assertSame( 'adh@example.org', $row->email );
		$this->assertSame( 'Lou R', $row->nom, 'nom gardé pour la liste à inviter' );
		$this->assertSame( '', $row->tarif );
	}
}

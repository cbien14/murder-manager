<?php
namespace MurderManager\Tests\Integration;

use MurderManager\Discord\Importer;
use MurderManager\Forms\FormSchema;
use MurderManager\Front\AdminAccess;
use MurderManager\Mj\Actions;
use MurderManager\Mj\Router;
use MurderManager\Organisation\Parties;
use MurderManager\Organisation\Scenarios;
use MurderManager\PostTypes\Partie;
use MurderManager\PostTypes\Personnage;
use MurderManager\PostTypes\Scenario;
use MurderManager\Recruitment\Repository;
use MurderManager\Recruitment\Service;
use MurderManager\Roles;
use MurderManager\Settings;
use MurderManager\Tests\TestCase;
use MurderManager\Util;

/** Un simple membre propose une partie et en devient le MJ, pour celle-là seulement. */
class OrganiserTest extends TestCase {

	public function tear_down(): void {
		$_POST = array();
		parent::tear_down();
	}

	private function proposer( int $user, array $data = array() ): int {
		$id = Parties::save( 0, $user, $data + array( 'nouveau_scenario' => 'Ma murder', 'places_max' => '4' ), array( array( 'debut' => '2031-03-01T20:00' ) ) );
		$this->assertIsInt( $id );
		return $id;
	}

	public function test_member_becomes_mj_of_proposed_partie_only(): void {
		$membre     = $this->make_joueur( false );
		[ $autre ]  = $this->make_partie();
		$pid        = $this->proposer( $membre );

		$this->assertSame( 'draft', get_post_status( $pid ) );
		$this->assertSame( Partie::STATUT_BROUILLON, Partie::statut( $pid ) );
		$this->assertStringContainsString( 'Ma murder', get_the_title( $pid ) );
		$this->assertTrue( Roles::can_manage_partie( $membre, $pid ) );
		$this->assertFalse( Roles::can_manage_partie( $membre, $autre ) );
		$this->assertFalse( user_can( $membre, 'edit_post', $pid ), 'aucun droit dans l\'admin WordPress' );
		$this->assertWPError( Service::can_apply( $pid, $membre ) );
	}

	public function test_proposal_restricted_to_adherents_by_setting(): void {
		Settings::set( 'proposer_partie', 'adherents' );
		$non = $this->make_joueur( false );
		$this->assertWPError( Parties::save( 0, $non, array( 'nouveau_scenario' => 'X' ), array() ) );
		$this->assertWPError( Scenarios::save( 0, $non, array( 'titre' => 'X' ) ) );
		$this->assertWPError( Router::resolve( 'nouvelle', $non ) );
		$this->assertIsArray( Router::resolve( 'nouvelle', $this->make_joueur( true ) ) );
	}

	public function test_admin_choisit_l_auteur_de_la_partie(): void {
		Settings::set( 'proposer_partie', 'adherents' );
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$non   = $this->make_joueur( false );
		$autre = $this->make_joueur( false );

		// Création au nom d'un membre non adhérent·e : il ou elle gère la partie.
		$pid = $this->proposer( $admin, array( 'auteur' => (string) $non ) );
		$this->assertSame( $non, (int) get_post( $pid )->post_author );
		$this->assertTrue( Roles::can_manage_partie( $non, $pid ) );

		// Changement d'auteur·ice ; l'ancien·ne co-MJ devenu·e auteur·ice n'est plus en double.
		Parties::ajouter_mj( $pid, get_userdata( $autre )->user_login );
		$this->assertIsInt( Parties::save( $pid, $admin, array( 'scenario_id' => Partie::scenario_id( $pid ), 'auteur' => (string) $autre ), array() ) );
		$this->assertSame( $autre, (int) get_post( $pid )->post_author );
		$this->assertNotContains( $autre, Partie::mj_ids( $pid ) );

		// Compte inexistant refusé ; un membre ne peut pas choisir l'auteur·ice.
		$this->assertWPError( Parties::save( $pid, $admin, array( 'scenario_id' => Partie::scenario_id( $pid ), 'auteur' => '999999' ), array() ) );
		$this->assertIsInt( Parties::save( $pid, $autre, array( 'scenario_id' => Partie::scenario_id( $pid ), 'auteur' => (string) $admin ), array() ) );
		$this->assertSame( $autre, (int) get_post( $pid )->post_author );

		// Sans choix, l'admin reste auteur·ice.
		$this->assertSame( $admin, (int) get_post( $this->proposer( $admin ) )->post_author );
	}

	public function test_open_call_publishes_partie(): void {
		$mj  = $this->make_joueur();
		$pid = $this->proposer( $mj );
		$this->assertWPError( Service::can_apply( $pid, $this->make_joueur() ) );
		$this->assertIsString( Parties::ouvrir( $pid, $mj ) );
		$this->assertSame( 'publish', get_post_status( $pid ) );
		$this->assertSame( Partie::STATUT_APPEL, Partie::statut( $pid ) );
		$this->assertTrue( Service::can_apply( $pid, $this->make_joueur() ) );
	}

	public function test_validation_cannot_be_bypassed(): void {
		Settings::set( 'validation_requise', 1 );
		$mj    = $this->make_joueur();
		$pid   = $this->proposer( $mj );
		$dates = Partie::dates( $pid );

		Parties::ouvrir( $pid, $mj );
		$this->assertSame( Partie::STATUT_BROUILLON, Partie::statut( $pid ) );
		$this->assertContains( $pid, Parties::a_valider() );

		// Fixer la date n'ouvre pas les candidatures en douce.
		$this->assertTrue( Service::fix_date( $pid, (int) $dates[0]->id ) );
		$this->assertWPError( Service::can_apply( $pid, $this->make_joueur() ) );

		$this->assertTrue( Parties::repondre_validation( $pid, true ) );
		$this->assertSame( Partie::STATUT_APPEL, Partie::statut( $pid ) );
		$this->assertTrue( Service::can_apply( $pid, $this->make_joueur() ) );
		$this->assertWPError( Parties::repondre_validation( $pid, true ), 'déjà traitée' );
	}

	public function test_scenario_rights(): void {
		$auteur  = $this->make_joueur();
		$partage = $this->make_joueur();
		$comj    = $this->make_joueur();
		$autre   = $this->make_joueur();
		$admin   = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$sid     = Scenarios::save( 0, $auteur, array( 'titre' => 'Secret' ) );
		$perso   = Scenarios::save_personnage( 0, $sid, $auteur, array( 'nom' => 'Le coupable' ) );
		get_userdata( $partage )->display_name;
		$this->assertIsString( Scenarios::partager( $sid, $auteur, get_userdata( $partage )->user_email ) );
		$pid = Parties::save( 0, $auteur, array( 'scenario_id' => $sid ), array() );
		Parties::ajouter_mj( $pid, get_userdata( $comj )->user_login );

		//                          lire   modifier  posséder
		$attendu = array(
			$auteur  => array( true, true, true ),
			$partage => array( true, true, false ),
			$comj    => array( true, false, false ),
			$autre   => array( false, false, false ),
			$admin   => array( true, true, true ),
			0        => array( false, false, false ),
		);
		foreach ( $attendu as $u => $droits ) {
			$this->assertSame( $droits, array( Roles::can_read_scenario( $u, $sid ), Roles::can_edit_scenario( $u, $sid ), Roles::owns_scenario( $u, $sid ) ), "utilisateur $u" );
			$this->assertSame( $droits[0], is_array( Router::resolve( "scenario/$sid", $u ) ) );
			$this->assertSame( $droits[1], is_array( Router::resolve( "scenario/$sid/personnage/$perso", $u ) ) );
		}
		$this->assertWPError( Scenarios::save_personnage( $perso, $sid, $comj, array( 'nom' => 'Piraté' ) ) );
		$this->assertWPError( Scenarios::partager( $sid, $partage, get_userdata( $autre )->user_email ) );
		$this->assertWPError( Scenarios::delete( $sid, $auteur ), 'utilisé par une partie' );
	}

	public function test_scenario_genre_free_text(): void {
		$auteur = $this->make_joueur();
		wp_insert_term( 'Policier', Scenario::TAXONOMY );
		$sid = Scenarios::save( 0, $auteur, array( 'titre' => 'Brume', 'genre' => ' policier ,  Steampunk victorien, steampunk victorien,, ' ) );
		$this->assertIsInt( $sid );
		$noms = wp_get_post_terms( $sid, Scenario::TAXONOMY, array( 'fields' => 'names' ) );
		sort( $noms );
		$this->assertSame( array( 'Policier', 'Steampunk victorien' ), $noms, 'genre existant repris, nouveau créé, doublon ignoré' );
		$this->assertCount( 1, get_terms( array( 'taxonomy' => Scenario::TAXONOMY, 'name' => 'Policier', 'hide_empty' => false ) ) );

		Scenarios::save( $sid, $auteur, array( 'titre' => 'Brume', 'genre' => '' ) );
		$this->assertSame( array(), wp_get_post_terms( $sid, Scenario::TAXONOMY, array( 'fields' => 'names' ) ), 'genre vidé' );
	}

	public function test_trigger_warnings_saisis_et_affiches(): void {
		[ $pid ] = $this->make_partie();
		$sid     = Partie::scenario_id( $pid );
		$auteur  = (int) get_post_field( 'post_author', $sid );
		wp_insert_term( 'Violence', Scenario::TAXONOMY_TW );
		Scenarios::save( $sid, $auteur ?: 1, array( 'titre' => 'Scénario test', 'trigger_warnings' => 'violence, Mort d\'un proche , mort d\'un proche' ) );
		$tw = Scenario::trigger_warnings( $sid );
		sort( $tw );
		$this->assertSame( array( "Mort d'un proche", 'Violence' ), $tw, 'existant repris, doublon ignoré' );

		$html = Scenario::trigger_warnings_html( $sid );
		$this->assertStringContainsString( 'Trigger warnings', $html );
		$this->assertStringContainsString( 'Violence', $html );
		$this->assertStringContainsString( 'Trigger warnings', \MurderManager\Front\PartieView::render( $pid ) );

		$champs = array_column( \MurderManager\Discord\Publisher::embed( $pid )['fields'], 'value', 'name' );
		$this->assertStringContainsString( 'Violence', $champs['⚠️ Trigger warnings'] ?? '' );

		Scenarios::save( $sid, $auteur ?: 1, array( 'titre' => 'Scénario test', 'trigger_warnings' => '' ) );
		$this->assertSame( '', Scenario::trigger_warnings_html( $sid ) );
		$this->assertArrayNotHasKey( '⚠️ Trigger warnings', array_column( \MurderManager\Discord\Publisher::embed( $pid )['fields'], 'value', 'name' ) );
	}

	public function test_annonce_discord_explicite(): void {
		[ $pid ] = $this->make_partie( array( 'places' => 6 ) );
		$sid     = Partie::scenario_id( $pid );
		wp_update_post( array( 'ID' => $sid, 'post_title' => 'Le Manoir', 'post_excerpt' => 'Un héritage empoisonné.' ) );
		wp_update_post( array( 'ID' => $pid, 'post_title' => 'Soirée de juin', 'post_content' => 'Tenue années 20 bienvenue.' ) );
		update_post_meta( $sid, 'duree', '4h' );
		update_post_meta( $sid, 'joueurs_min', 5 );
		update_post_meta( $sid, 'joueurs_max', 8 );
		update_post_meta( $sid, 'auteur', 'Agatha' );
		wp_set_object_terms( $sid, 'Policier', Scenario::TAXONOMY );
		update_post_meta( $pid, 'date_limite_candidature', gmdate( 'Y-m-d H:i:s', strtotime( '+3 days' ) ) );
		update_post_meta(
			$pid,
			'billet_tarifs',
			array( 'tiers' => array( array( 'label' => 'Non adhérent', 'price' => 800 ), array( 'label' => 'Adhérent', 'price' => 500 ) ) )
		);

		$embed  = \MurderManager\Discord\Publisher::embed( $pid );
		$champs = array_column( $embed['fields'], 'value', 'name' );
		$this->assertSame( 'Soirée de juin — Le Manoir', $embed['title'] );
		$this->assertStringContainsString( 'Un héritage empoisonné.', $embed['description'] );
		$this->assertStringContainsString( 'Tenue années 20 bienvenue.', $embed['description'] );
		$this->assertArrayNotHasKey( 'Genre', $champs );
		$this->assertArrayNotHasKey( 'Écrit par', $champs );
		$this->assertSame( '4h', $champs['Durée'] ?? '' );
		$this->assertSame( '5 à 8', $champs['Joueur·ses'] ?? '' );
		$this->assertSame( '8 € · adhérent·e 5 €', $champs['PAF'] ?? '' );
		$this->assertArrayHasKey( 'Inscriptions jusqu\'au', $champs );
		$this->assertSame( get_permalink( $pid ), $champs['S\'inscrire'] ?? '' );
		$this->assertSame( '6 / 6 disponibles', $champs['Places'] ?? '' );
		$this->assertArrayNotHasKey( 'Lieu', $champs, 'champ vide omis' );

		update_post_meta( $pid, 'billet_gratuite', 1 );
		$champs = array_column( \MurderManager\Discord\Publisher::embed( $pid )['fields'], 'value', 'name' );
		$this->assertSame( 'Gratuite', $champs['PAF'] ?? '' );
	}

	public function test_note_intention_saisie_et_affichee(): void {
		[ $pid ] = $this->make_partie();
		$sid     = Partie::scenario_id( $pid );
		$auteur  = (int) get_post_field( 'post_author', $sid ) ?: 1;
		Scenarios::save( $sid, $auteur, array( 'titre' => 'Scénario test', 'note_intention' => "Raconter la peur.\n\nSans <script>alert(1)</script> gore." ) );
		$this->assertSame( "Raconter la peur.\n\nSans  gore.", Scenario::get( $sid, 'note_intention' ), 'retours à la ligne gardés, balises retirées' );

		$html = Scenario::note_intention_html( $sid );
		$this->assertStringContainsString( "Note d'intention", $html );
		$this->assertStringContainsString( '<p>Raconter la peur.</p>', $html, 'un paragraphe par bloc' );
		$this->assertStringContainsString( "Note d'intention", \MurderManager\Front\PartieView::render( $pid ), 'affichée sur la page de la partie' );

		Scenarios::save( $sid, $auteur, array( 'titre' => 'Scénario test' ) );
		$this->assertNotSame( '', Scenario::get( $sid, 'note_intention' ), 'gardée si le champ n\'est pas envoyé' );

		Scenarios::save( $sid, $auteur, array( 'titre' => 'Scénario test', 'note_intention' => '  ' ) );
		$this->assertSame( '', Scenario::note_intention_html( $sid ), 'pas de section vide' );
		$this->assertStringNotContainsString( "Note d'intention", \MurderManager\Front\PartieView::render( $pid ) );
	}

	/** Sans ce contrôle, créer une partie suffirait à lire l'intrigue de n'importe quel scénario. */
	public function test_cannot_use_someone_elses_scenario_to_read_it(): void {
		[ $sid ] = $this->make_scenario();
		$curieux = $this->make_joueur();
		$this->assertWPError( Parties::save( 0, $curieux, array( 'scenario_id' => $sid ), array() ) );
		$pid = $this->proposer( $curieux );
		$this->assertWPError( Parties::save( $pid, $curieux, array( 'scenario_id' => $sid ), array() ) );
		$this->assertFalse( Roles::can_read_scenario( $curieux, $sid ) );
	}

	public function test_open_scenario_can_be_used_by_any_member(): void {
		$auteur = $this->make_joueur();
		$sid    = Scenarios::save( 0, $auteur, array( 'titre' => 'Ouvert', 'catalogue' => 1 ) );
		$autre  = $this->make_joueur();
		$this->assertNotContains( $sid, wp_list_pluck( Scenario::utilisables_par( $autre ), 'ID' ), 'affiché au catalogue ne suffit pas' );
		$this->assertWPError( Parties::save( 0, $autre, array( 'scenario_id' => $sid ), array() ) );

		Scenarios::save( $sid, $auteur, array( 'titre' => 'Ouvert', 'catalogue' => 1, 'ouvert_mj' => 1 ) );
		$this->assertTrue( Scenario::ouvert( $sid ) );
		$this->assertContains( $sid, wp_list_pluck( Scenario::utilisables_par( $autre ), 'ID' ) );
		$pid = Parties::save( 0, $autre, array( 'scenario_id' => $sid ), array() );
		$this->assertIsInt( $pid );
		$this->assertSame( $sid, Partie::scenario_id( $pid ) );
		$this->assertTrue( Roles::can_read_scenario( $autre, $sid ), 'le MJ de la partie lit les personnages' );
		$this->assertFalse( Roles::can_edit_scenario( $autre, $sid ), 'sans pouvoir les modifier' );

		Scenarios::save( $sid, $auteur, array( 'titre' => 'Ouvert' ) );
		$this->assertFalse( Scenario::ouvert( $sid ), 'case décochée' );
	}

	public function test_scenario_locked_once_characters_assigned(): void {
		$mj      = $this->make_joueur();
		$joueur  = $this->make_joueur();
		$pid     = $this->proposer( $mj );
		$perso   = Scenarios::save_personnage( 0, Partie::scenario_id( $pid ), $mj, array( 'nom' => 'A' ) );
		Service::add_player( $pid, $joueur, true );
		\MurderManager\Casting\Service::assign( $pid, array( (int) Repository::find( $pid, $joueur )->id => $perso ) );
		$this->assertWPError( Parties::save( $pid, $mj, array( 'nouveau_scenario' => 'Autre' ), array() ) );
		$this->assertWPError( Scenarios::delete_personnage( $perso, $mj ) );
	}

	public function test_candidate_added_as_co_mj_needs_confirmation(): void {
		[ $pid, $dates ] = $this->make_partie();
		$joueur          = $this->make_joueur();
		Service::apply( $pid, $joueur, array( $dates[0] => 'oui' ) );
		$login = get_userdata( $joueur )->user_login;

		$this->assertSame( 'mm_candidat', Parties::ajouter_mj( $pid, $login )->get_error_code() );
		$this->assertFalse( Roles::is_mj_of( $joueur, $pid ) );
		$this->assertIsString( Parties::ajouter_mj( $pid, $login, true ) );
		$this->assertTrue( Roles::is_mj_of( $joueur, $pid ) );
		$this->assertSame( Repository::STATUT_DESISTE, Repository::find( $pid, $joueur )->statut );
	}

	public function test_every_partie_page_and_action_is_closed_to_others(): void {
		[ $pid ] = $this->make_partie();
		$mj      = (int) get_post( $pid )->post_author;
		$autre   = $this->make_joueur();
		foreach ( array_keys( Router::ONGLETS ) as $onglet ) {
			$this->assertIsArray( Router::resolve( "$pid/$onglet", $mj ), $onglet );
			$this->assertSame( 403, Router::resolve( "$pid/$onglet", $autre )->get_error_data()['status'], $onglet );
		}
		$actions = ( new \ReflectionClass( Actions::class ) )->getConstant( 'PARTIE' );
		foreach ( $actions as $do ) {
			$this->assertTrue( method_exists( Actions::class, $do ), $do );
			$this->assertSame( 'mm_droit', Actions::run( $do, $pid, $autre )[0]->get_error_code(), $do );
		}
		$this->assertSame( 'mm_action', Actions::run( 'handle', $pid, $mj )[0]->get_error_code() );
		$this->assertSame( 404, Router::resolve( "$pid/nimporte", $mj )->get_error_data()['status'] );
	}

	/** Un MJ ne peut pas agir sur la candidature ou le document d'une autre partie en glissant son numéro. */
	public function test_cross_partie_ids_are_rejected(): void {
		[ $mienne ]        = $this->make_partie();
		[ $autre, $dates ] = $this->make_partie();
		$cid               = Service::apply( $autre, $this->make_joueur(), array( $dates[0] => 'oui' ) );
		$_POST             = array( 'cand' => $cid, 'statut' => 'refuse' );
		$this->assertWPError( Actions::run( 'cand_statut', $mienne, (int) get_post( $mienne )->post_author )[0] );
		$this->assertSame( Repository::STATUT_CANDIDAT, Repository::get( $cid )->statut );
	}

	public function test_questionnaire_copy_only_from_own_parties(): void {
		[ $autre ] = $this->make_partie();
		$mj        = $this->make_joueur();
		$pid       = $this->proposer( $mj );
		$this->assertWPError( FormSchema::save_mode( FormSchema::OBJET_PARTIE, $pid, 'copy', '', $autre, $mj ) );
		$this->assertNull( FormSchema::get( FormSchema::OBJET_PARTIE, $pid ) );
	}

	public function test_discord_announces_only_for_their_author(): void {
		$mj    = $this->make_joueur();
		$autre = $this->make_joueur();
		update_user_meta( $mj, 'mm_discord_id', '42' );
		$import = (object) array( 'auteur_discord_id' => '42' );
		$this->assertTrue( Importer::can_review( $mj, $import ) );
		$this->assertFalse( Importer::can_review( $autre, $import ) );
		$this->assertFalse( Importer::can_review( $autre, (object) array( 'auteur_discord_id' => '' ) ) );
	}

	public function test_member_text_cannot_run_blocks_or_shortcodes(): void {
		add_shortcode( 'mm_piege', static fn() => 'EXECUTE' );
		$pid = $this->proposer( $this->make_joueur(), array( 'annonce' => "Bonjour [mm_piege] <script>alert(1)</script><!-- wp:latest-posts /-->\n<!-<!-- x -->- wp:latest-posts /--> \\o/ <strong>ok</strong>" ) );
		$html = apply_filters( 'the_content', get_post( $pid )->post_content );
		remove_shortcode( 'mm_piege' );
		$this->assertStringNotContainsString( 'EXECUTE', $html );
		$this->assertStringNotContainsString( '<script', $html );
		$this->assertStringNotContainsString( '<!--', $html );
		$this->assertStringContainsString( '\\o/', $html );
		$this->assertStringContainsString( '<strong>ok</strong>', $html );
		$this->assertStringContainsString( '[mm_piege]', Util::texte_input( get_post( $pid )->post_content ) );
	}

	public function test_player_added_without_call_sees_the_partie(): void {
		$pid    = $this->proposer( $this->make_joueur() );
		$joueur = $this->make_joueur();
		Service::add_player( $pid, $joueur, true );
		$this->assertCount( 1, \MurderManager\Front\Espace::parties_of( $joueur )['a_venir'] );
	}

	public function test_old_mj_role_is_removed_on_upgrade(): void {
		add_role( 'mm_mj', 'MJ', array( 'read' => true, 'mm_organize' => true ) );
		$ancien   = self::factory()->user->create( array( 'role' => 'mm_mj' ) );
		[ $pid ]  = $this->make_partie( array( 'mj' => $ancien ) );
		Roles::install();
		$this->assertNull( get_role( 'mm_mj' ) );
		$this->assertSame( array( get_option( 'default_role' ) ), array_values( get_userdata( $ancien )->roles ) );
		$this->assertTrue( Roles::can_manage_partie( $ancien, $pid ) );
	}

	public function test_admin_access(): void {
		$this->assertTrue( AdminAccess::is_simple_member( $this->make_joueur( true ) ) );
		$this->assertTrue( AdminAccess::is_simple_member( $this->make_joueur( false ) ) );
		foreach ( array( 'editor', 'contributor', 'administrator' ) as $role ) {
			$this->assertFalse( AdminAccess::is_simple_member( self::factory()->user->create( array( 'role' => $role ) ) ), $role );
		}
		$this->assertFalse( AdminAccess::page_allowed( 'index.php' ) );
		$this->assertTrue( AdminAccess::page_allowed( 'admin-post.php' ) );
	}

	/** Chaque page s'affiche, avec ses formulaires, pour le MJ. */
	public function test_pages_render(): void {
		[ $pid, $dates, $persos ] = $this->make_partie();
		$mj                       = (int) get_post( $pid )->post_author;
		$sid                      = Partie::scenario_id( $pid );
		wp_update_post( array( 'ID' => $sid, 'post_author' => $mj ) );
		Service::set_status( Service::apply( $pid, $this->make_joueur(), array( $dates[0] => 'oui' ) ), Repository::STATUT_RETENU );
		wp_set_current_user( $mj );
		$pages = array(
			''                                      => 'Proposer une partie',
			'nouvelle'                              => 'partie_save',
			"$pid"                                  => 'mj_ajouter',
			"$pid/candidatures"                     => 'date_fixer',
			"$pid/questionnaire"                    => 'mm-form-builder',
			"$pid/casting"                          => 'Perso 1',
			"$pid/documents"                        => 'doc_ajouter',
			"scenario/$sid"                         => 'scenario_partager',
			'scenario/nouveau'                      => 'scenario_save',
			"scenario/$sid/personnage/{$persos[0]}" => 'perso_save',
			'annonces'                              => 'Mes annonces Discord',
		);
		foreach ( $pages as $path => $attendu ) {
			set_query_var( Router::ENDPOINT, (string) $path );
			$html = Router::render( $mj );
			$this->assertStringContainsString( $attendu, $html, "page « $path »" );
			$this->assertSame( substr_count( $html, '<form' ), substr_count( $html, '</form>' ), "formulaires fermés « $path »" );
		}
	}
}

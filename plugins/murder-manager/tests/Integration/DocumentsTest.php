<?php
namespace MurderManager\Tests\Integration;

use MurderManager\Casting\Service as Casting;
use MurderManager\Cli\SeedCommand;
use MurderManager\Files\Documents;
use MurderManager\Files\ProtectedStorage;
use MurderManager\Front\Espace;
use MurderManager\Lifecycle;
use MurderManager\PostTypes\Partie;
use MurderManager\Recruitment\Repository;
use MurderManager\Recruitment\Service;
use MurderManager\Tests\TestCase;

class DocumentsTest extends TestCase {

	private function file( string $name = 'fiche.pdf' ): array {
		$path = get_temp_dir() . 'mm-test-' . wp_generate_password( 6, false ) . '.pdf';
		file_put_contents( $path, SeedCommand::pdf( 'Test', array( 'ligne' ) ) );
		return array( 'name' => $name, 'tmp_name' => $path, 'error' => 0 );
	}

	/** Partie avec 2 joueurs retenus castés + 1 candidat non retenu. */
	private function setup_table(): array {
		[ $pid, $dates, $persos ] = $this->make_partie();
		$u1                       = $this->make_joueur();
		$u2                       = $this->make_joueur();
		$u3                       = $this->make_joueur();
		$c1                       = Service::apply( $pid, $u1, array( $dates[0] => 'oui' ) );
		$c2                       = Service::apply( $pid, $u2, array( $dates[0] => 'oui' ) );
		Service::apply( $pid, $u3, array( $dates[0] => 'oui' ) );
		Service::set_status( $c1, Repository::STATUT_RETENU );
		Service::set_status( $c2, Repository::STATUT_RETENU );
		Casting::assign( $pid, array( $c1 => $persos[0], $c2 => $persos[1] ) );
		return array( $pid, $dates, $persos, $u1, $u2, $u3 );
	}

	public function test_documents_du_scenario_copies_dans_les_parties(): void {
		[ $sid, $persos ] = $this->make_scenario();
		$auteur           = $this->make_mj();
		wp_update_post( array( 'ID' => $sid, 'post_author' => $auteur ) );
		wp_set_current_user( $auteur );

		$univers = Documents::add_scenario( $sid, Documents::TYPE_UNIVERS, null, 'Univers', $this->file( 'univers.pdf' ), false );
		$fiche   = Documents::add_scenario( $sid, Documents::TYPE_PERSONNAGE, $persos[0], 'Fiche 1', $this->file(), false );
		$this->assertIsInt( $univers );
		$this->assertIsInt( $fiche );
		$this->assertWPError( Documents::add_scenario( $sid, Documents::TYPE_PERSONNAGE, 999999, 'Intrus', $this->file(), false ), 'personnage d\'un autre scénario' );
		$this->assertCount( 2, Documents::for_scenario( $sid ) );

		// Nouvelle partie : les documents du scénario y sont copiés, avec leur propre fichier, pas encore distribués.
		$mj  = $this->make_mj();
		$pid = self::factory()->post->create( array( 'post_type' => Partie::TYPE, 'post_author' => $mj, 'post_status' => 'publish' ) );
		update_post_meta( $pid, 'scenario_id', $sid );
		$copies = Documents::for_partie( $pid );
		$this->assertCount( 2, $copies );
		$this->assertEqualsCanonicalizing( array( $univers, $fiche ), array_map( 'intval', array_column( $copies, 'source_id' ) ) );
		foreach ( $copies as $c ) {
			$this->assertNull( $c->distribue_le );
			$this->assertNotSame( Documents::get( (int) $c->source_id )->fichier, $c->fichier, 'fichier copié, pas partagé' );
		}
		$this->assertCount( 2, Documents::for_scenario( $sid ), 'les copies ne sont pas des documents du scénario' );

		// Accès aux documents du scénario : comme ses personnages.
		$doc     = Documents::get( $univers );
		$curieux = $this->make_joueur();
		$this->assertTrue( Documents::can_download( $auteur, $doc ) );
		$this->assertTrue( Documents::can_download( $mj, $doc ), 'MJ (auteur·ice) d\'une partie du scénario' );
		$this->assertFalse( Documents::can_download( $curieux, $doc ) );
		$this->assertFalse( Documents::can_download( 0, $doc ) );

		// Document ajouté plus tard au scénario : proposé à la partie, copié une seule fois.
		Documents::add_scenario( $sid, Documents::TYPE_JEU, null, 'Règles', $this->file( 'regles.pdf' ), false );
		$this->assertCount( 1, Documents::a_reprendre( $pid ) );
		$this->assertSame( 1, Documents::copier_scenario( $pid ) );
		$this->assertSame( 0, Documents::copier_scenario( $pid ) );
		$this->assertCount( 3, Documents::for_partie( $pid ) );

		// Droits des actions : seul·es l'auteur·ice et le partage gèrent les documents du scénario.
		$_POST = array( 'doc' => (string) $univers );
		$this->assertWPError( \MurderManager\Mj\Actions::run( 'scenario_doc_supprimer', $sid, $mj )[0], 'un·e MJ de partie lit sans modifier' );
		$this->assertWPError( \MurderManager\Mj\Actions::run( 'scenario_doc_supprimer', $sid, $curieux )[0] );
		$this->assertNotNull( Documents::get( $univers ) );
		$this->assertTrue( \MurderManager\Mj\Actions::run( 'scenario_doc_supprimer', $sid, $auteur )[0] );
		$this->assertNull( Documents::get( $univers ) );
		$this->assertCount( 3, Documents::for_partie( $pid ), 'les copies restent dans la partie' );
		$_POST = array( 'doc' => (string) $fiche );
		$this->assertWPError( \MurderManager\Mj\Actions::run( 'doc_supprimer', $pid, $mj )[0], 'un document du scénario ne se supprime pas depuis une partie' );
		$_POST = array();

		// Suppression définitive du scénario : ses documents partent, les copies des parties restent.
		$fichier = Documents::get( $fiche )->fichier;
		wp_delete_post( $sid, true );
		$this->assertSame( array(), Documents::for_scenario( $sid ) );
		$this->assertFileDoesNotExist( ProtectedStorage::path( $fichier ) );
		$this->assertCount( 3, Documents::for_partie( $pid ) );
	}

	public function test_rejects_forbidden_file_types(): void {
		[ $pid ] = $this->make_partie();
		$path    = get_temp_dir() . 'mm-test.php';
		file_put_contents( $path, '<?php echo 1;' );
		$result = Documents::add( $pid, Documents::TYPE_UNIVERS, null, 'x', array( 'name' => 'x.php', 'tmp_name' => $path, 'error' => 0 ), null, false );
		$this->assertWPError( $result );
	}

	public function test_character_sheet_requires_character_of_scenario(): void {
		[ $pid ] = $this->make_partie();
		$this->assertWPError( Documents::add( $pid, Documents::TYPE_PERSONNAGE, null, 'Fiche', $this->file(), null, false ) );
	}

	public function test_stored_outside_public_names_and_protected(): void {
		[ $pid ] = $this->make_partie();
		$id      = Documents::add( $pid, Documents::TYPE_UNIVERS, null, 'Univers', $this->file( 'univers.pdf' ), null, false );
		$doc     = Documents::get( $id );
		$this->assertNotSame( 'univers.pdf', $doc->fichier );
		$this->assertSame( 'application/pdf', $doc->mime );
		$this->assertFileExists( ProtectedStorage::path( $doc->fichier ) );
		$this->assertStringContainsString( 'Require all denied', file_get_contents( ProtectedStorage::dir() . '.htaccess' ) );
		Documents::delete( $id );
		$this->assertFileDoesNotExist( ProtectedStorage::path( $doc->fichier ) );
	}

	public function test_access_rules(): void {
		[ $pid, , $persos, $u1, $u2, $u3 ] = $this->setup_table();
		$univers                           = Documents::get( Documents::add( $pid, Documents::TYPE_UNIVERS, null, 'Univers', $this->file(), null, false ) );
		$fiche1                            = Documents::get( Documents::add( $pid, Documents::TYPE_PERSONNAGE, $persos[0], 'Fiche 1', $this->file(), null, false ) );
		$mj                                = (int) get_post( $pid )->post_author;

		// Avant distribution : seuls les MJ.
		$this->assertTrue( Documents::can_download( $mj, $univers ) );
		$this->assertFalse( Documents::can_download( $u1, $univers ) );

		Documents::distribute( $pid );
		$univers = Documents::get( (int) $univers->id );
		$fiche1  = Documents::get( (int) $fiche1->id );
		$this->assertTrue( Documents::can_download( $u1, $univers ) );
		$this->assertTrue( Documents::can_download( $u2, $univers ) );
		$this->assertFalse( Documents::can_download( $u3, $univers ), 'non retenu' );
		$this->assertFalse( Documents::can_download( 0, $univers ), 'anonyme' );

		// Fiche personnage : uniquement son joueur, et après publication du casting.
		$this->assertFalse( Documents::can_download( $u1, $fiche1 ) );
		Casting::publish( $pid );
		$this->assertTrue( Documents::can_download( $u1, $fiche1 ) );
		$this->assertFalse( Documents::can_download( $u2, $fiche1 ) );
		$this->assertSame( Partie::STATUT_CASTING, Partie::statut( $pid ) );
	}

	public function test_documents_mj_jamais_distribues(): void {
		[ $pid, , , $u1, $u2 ] = $this->setup_table();
		Casting::publish( $pid );
		$mj   = (int) get_post( $pid )->post_author;
		$comj = $this->make_mj();
		\MurderManager\Organisation\Parties::ajouter_mj( $pid, get_userdata( $comj )->user_login );
		$solution = Documents::add( $pid, Documents::TYPE_MJ, 42, 'Solution', $this->file( 'solution.pdf' ), null, false );
		$this->assertIsInt( $solution );
		$this->assertNull( Documents::get( $solution )->personnage_id, 'pas rattaché à un personnage' );
		Documents::add( $pid, Documents::TYPE_UNIVERS, null, 'Univers', $this->file(), null, false );

		// La distribution laisse le document MJ de côté.
		reset_phpmailer_instance();
		$this->assertSame( 1, Documents::distribute( $pid ) );
		$doc = Documents::get( $solution );
		$this->assertNull( $doc->distribue_le );
		$this->assertSame( 'MJ seulement', Documents::destinataire( $doc ) );

		// Même forcé à « distribué », un·e joueureuse retenu·e n'y a pas accès ; les MJ, si.
		global $wpdb;
		$wpdb->update( \MurderManager\Schema::table( 'documents' ), array( 'distribue_le' => \MurderManager\Util::now() ), array( 'id' => $solution ) );
		$doc = Documents::get( $solution );
		$this->assertFalse( Documents::can_download( $u1, $doc ) );
		$this->assertFalse( Documents::can_download( $u2, $doc ) );
		$this->assertTrue( Documents::can_download( $mj, $doc ) );
		$this->assertTrue( Documents::can_download( $comj, $doc ) );
		$this->assertNotContains( $solution, array_map( 'intval', array_column( Documents::visible_for( $u1, $pid ), 'id' ) ) );
		$this->assertContains( 'Univers', array_column( Documents::visible_for( $u1, $pid ), 'titre' ) );
	}

	public function test_document_mj_du_scenario_copie_mais_reserve(): void {
		[ $sid ] = $this->make_scenario();
		$auteur  = $this->make_mj();
		wp_update_post( array( 'ID' => $sid, 'post_author' => $auteur ) );
		wp_set_current_user( $auteur );
		$source = Documents::add_scenario( $sid, Documents::TYPE_MJ, null, 'Déroulé', $this->file( 'deroule.pdf' ), false );
		$this->assertIsInt( $source );
		$this->assertTrue( Documents::can_download( $auteur, Documents::get( $source ) ) );
		$this->assertFalse( Documents::can_download( $this->make_joueur(), Documents::get( $source ) ) );

		[ $pid, $dates ] = $this->make_partie();
		update_post_meta( $pid, 'scenario_id', $sid );
		$copie = array_values( array_filter( Documents::for_partie( $pid ), static fn( $d ) => (int) $d->source_id === $source ) );
		$this->assertCount( 1, $copie );
		$this->assertSame( Documents::TYPE_MJ, $copie[0]->type );

		$u = $this->make_joueur();
		Service::set_status( Service::apply( $pid, $u, array( $dates[0] => 'oui' ) ), Repository::STATUT_RETENU );
		Documents::distribute( $pid );
		$this->assertFalse( Documents::can_download( $u, Documents::get( (int) $copie[0]->id ) ) );
		$this->assertTrue( Documents::can_download( (int) get_post( $pid )->post_author, Documents::get( (int) $copie[0]->id ) ) );
	}

	public function test_visible_from_date(): void {
		[ $pid, , , $u1 ] = $this->setup_table();
		$later            = wp_date( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS );
		$id               = Documents::add( $pid, Documents::TYPE_JEU, null, 'Règles', $this->file(), $later, false );
		Documents::distribute( $pid );
		$this->assertFalse( Documents::can_download( $u1, Documents::get( $id ) ) );
	}

	public function test_distribute_sets_status_and_mails(): void {
		[ $pid ] = $this->setup_table();
		Casting::publish( $pid );
		Documents::add( $pid, Documents::TYPE_UNIVERS, null, 'Univers', $this->file(), null, false );
		reset_phpmailer_instance();
		$this->assertSame( 1, Documents::distribute( $pid ) );
		$this->assertSame( Partie::STATUT_PRETE, Partie::statut( $pid ) );
		$this->assertCount( 2, tests_retrieve_phpmailer_instance()->mock_sent );
		$this->assertSame( 0, Documents::distribute( $pid ), 'déjà distribués' );
	}

	public function test_lifecycle_and_player_space(): void {
		[ $pid, $dates, , $u1, , $u3 ] = $this->setup_table();
		Service::fix_date( $pid, $dates[0] );
		$spaces = Espace::parties_of( $u1 );
		$this->assertCount( 1, $spaces['a_venir'] );
		$this->assertCount( 1, Espace::parties_of( $u3 )['recrutement'] );

		// Date passée : la partie bascule en "jouée" et dans l'historique.
		global $wpdb;
		$wpdb->update( \MurderManager\Schema::table( 'dates' ), array( 'debut' => wp_date( 'Y-m-d H:i:s', time() - 2 * DAY_IN_SECONDS ) ), array( 'id' => $dates[0] ) );
		$this->assertSame( array( $pid ), Lifecycle::mark_played() );
		$this->assertSame( Partie::STATUT_JOUEE, Partie::statut( $pid ) );
		$spaces = Espace::parties_of( $u1 );
		$this->assertCount( 0, $spaces['a_venir'] );
		$this->assertCount( 1, $spaces['historique'] );
		$this->assertCount( 0, Espace::parties_of( $u3 )['recrutement'], 'candidature non retenue : plus affichée' );
	}
}

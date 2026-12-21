<?php
namespace MurderManager\Tests\Integration;

use MurderManager\Admin\Menu;
use MurderManager\Admin\PartieMetabox;
use MurderManager\PostTypes\Partie;
use MurderManager\PostTypes\Personnage;
use MurderManager\PostTypes\Scenario;
use MurderManager\Tests\TestCase;

class AdminFormsTest extends TestCase {

	/** WordPress lit $_POST['mm'] comme le mois de publication : un champ mm[...] bloque l'enregistrement. */
	public function test_fields_do_not_collide_with_wordpress_month(): void {
		[ $pid, , $persos ] = $this->make_partie();
		ob_start();
		PartieMetabox::render_reglages( get_post( $pid ) );
		PartieMetabox::render_statut( get_post( $pid ) );
		Personnage::render( get_post( $persos[0] ) );
		Scenario::render_infos( get_post( Partie::scenario_id( $pid ) ) );
		$html = ob_get_clean();
		$this->assertStringContainsString( 'name="mm_data[', $html );
		$this->assertDoesNotMatchRegularExpression( '/name="mm[\["]/', $html );
	}

	public function test_admin_sets_catalogue_and_open_to_all(): void {
		[ $sid ] = $this->make_scenario();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$enregistrer = static function ( array $cases ) use ( $sid ) {
			$_POST = array(
				'mm_scenario_nonce' => wp_create_nonce( 'mm_save_scenario' ),
				'mm_data'           => array( 'visibilite' => 1 ) + $cases,
			);
			wp_update_post( array( 'ID' => $sid, 'post_status' => 'publish' ) );
			$_POST = array();
		};

		$enregistrer( array() );
		$this->assertSame( 'draft', get_post_status( $sid ), 'case décochée : retiré du catalogue' );
		$this->assertFalse( Scenario::ouvert( $sid ) );

		$enregistrer( array( 'catalogue' => 1, 'ouvert_mj' => 1 ) );
		$this->assertSame( 'publish', get_post_status( $sid ) );
		$this->assertTrue( Scenario::ouvert( $sid ) );

		ob_start();
		Scenario::render_infos( get_post( $sid ) );
		$html = ob_get_clean();
		$this->assertMatchesRegularExpression( '/name="mm_data\[catalogue\]" value="1"\s+checked/', $html );
		$this->assertMatchesRegularExpression( '/name="mm_data\[ouvert_mj\]" value="1"\s+checked/', $html );

		// Sans le formulaire de l'admin (Mon espace, code), le statut n'est pas touché.
		wp_update_post( array( 'ID' => $sid, 'post_status' => 'draft' ) );
		$this->assertSame( 'draft', get_post_status( $sid ) );
	}

	public function test_admin_has_creation_entries(): void {
		global $submenu;
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$submenu = array();
		Menu::creation_entries();
		foreach ( array( Partie::TYPE, Scenario::TYPE, Personnage::TYPE ) as $type ) {
			$this->assertContains( 'post-new.php?post_type=' . $type, array_column( $submenu[ Menu::SLUG ], 2 ) );
		}
	}
}

<?php
namespace MurderManager\Tests\Integration;

use MurderManager\Membership;
use MurderManager\PostTypes\Partie;
use MurderManager\Roles;
use MurderManager\Schema;
use MurderManager\Settings;
use MurderManager\Tests\TestCase;

class RolesTest extends TestCase {

	public function test_tables_created(): void {
		global $wpdb;
		foreach ( Schema::TABLES as $name ) {
			$this->assertSame( Schema::table( $name ), $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', Schema::table( $name ) ) ) );
		}
	}

	public function test_mj_edits_only_own_or_co_mj_parties(): void {
		[ $pid ] = $this->make_partie();
		$author  = (int) get_post( $pid )->post_author;
		$other   = $this->make_mj();

		$this->assertTrue( user_can( $author, 'edit_post', $pid ) );
		$this->assertFalse( user_can( $other, 'edit_post', $pid ) );

		update_post_meta( $pid, 'mj_ids', array( $other ) );
		$this->assertTrue( user_can( $other, 'edit_post', $pid ) );
		$this->assertTrue( Roles::can_manage_partie( $other, $pid ) );
		$this->assertContains( $other, Partie::all_mj_ids( $pid ) );
	}

	public function test_player_cannot_manage(): void {
		[ $pid ] = $this->make_partie();
		$joueur  = $this->make_joueur();
		$this->assertFalse( user_can( $joueur, 'edit_post', $pid ) );
		$this->assertFalse( Roles::can_manage_partie( $joueur, $pid ) );
	}

	public function test_membership_by_role_meta_and_filter(): void {
		$adh = $this->make_joueur( true );
		$non = $this->make_joueur( false );
		$this->assertTrue( Membership::is_adherent( $adh ) );
		$this->assertFalse( Membership::is_adherent( $non ) );

		Settings::set( 'adherent_meta_key', 'cotisation' );
		Settings::set( 'adherent_meta_value', '2026' );
		update_user_meta( $non, 'cotisation', '2026' );
		$this->assertTrue( Membership::is_adherent( $non ) );

		add_filter( 'mm_is_adherent', '__return_false' );
		$this->assertFalse( Membership::is_adherent( $adh ) );
		remove_filter( 'mm_is_adherent', '__return_false' );
	}
}

<?php
namespace MurderManager\Tests\Integration;

use MurderManager\Front\AdminAccess;
use MurderManager\Front\Profil;
use MurderManager\Front\Templates;
use MurderManager\Tests\TestCase;

/** « Mon profil » remplace la page de profil de l'admin pour les simples membres. */
class ProfilTest extends TestCase {

	public function test_admin_fermee_aux_membres(): void {
		$this->assertFalse( AdminAccess::page_allowed( 'profile.php' ) );
		$joueur = $this->make_joueur();
		$this->assertSame( Profil::url(), get_edit_profile_url( $joueur ) );
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->assertStringContainsString( 'wp-admin/profile.php', get_edit_profile_url( $admin ), 'les admins gardent leur profil WordPress' );
	}

	public function test_nom(): void {
		$u = $this->make_joueur();
		wp_set_current_user( $u );
		$this->assertWPError( Profil::enregistrer( $u, 'nom', array( 'nickname' => '' ) ) );

		$this->assertIsString( Profil::enregistrer( $u, 'nom', array( 'first_name' => 'Camille', 'last_name' => 'Durand', 'nickname' => 'Cam', 'display_name' => 'Camille Durand' ) ) );
		$user = get_userdata( $u );
		$this->assertSame( 'Camille Durand', $user->display_name );
		$this->assertSame( 'Cam', $user->nickname );

		Profil::enregistrer( $u, 'nom', array( 'first_name' => 'Camille', 'last_name' => 'Durand', 'nickname' => 'Cam', 'display_name' => 'Admin du site' ) );
		$this->assertSame( 'Cam', get_userdata( $u )->display_name, 'nom affiché pris parmi les noms du compte, comme dans WordPress' );
	}

	public function test_email_confirme_par_lien(): void {
		$u = $this->make_joueur();
		wp_set_current_user( $u );
		$avant = get_userdata( $u )->user_email;
		$autre = get_userdata( $this->make_joueur() )->user_email;

		$this->assertWPError( Profil::enregistrer( $u, 'email', array( 'email' => 'pas-une-adresse' ) ) );
		$this->assertWPError( Profil::enregistrer( $u, 'email', array( 'email' => $autre ) ) );

		reset_phpmailer_instance();
		$this->assertIsString( Profil::enregistrer( $u, 'email', array( 'email' => 'nouvelle@example.org' ) ) );
		$this->assertSame( $avant, get_userdata( $u )->user_email, 'rien ne change avant la confirmation' );
		$attente = get_user_meta( $u, '_new_email', true );
		$this->assertSame( 'nouvelle@example.org', $attente['newemail'] );
		$mail = tests_retrieve_phpmailer_instance()->get_sent( 0 );
		$this->assertSame( 'nouvelle@example.org', $mail->to[0][0] );
		$this->assertStringContainsString( Profil::url( array( 'newuseremail' => $attente['hash'] ) ), $mail->body, 'lien vers Mon profil, pas vers l\'admin' );
		$this->assertStringNotContainsString( 'wp-admin', $mail->body );

		$this->assertWPError( Profil::appliquer_email( $u, 'mauvais' ) );
		$this->assertWPError( Profil::appliquer_email( $this->make_joueur(), $attente['hash'] ), 'lien d\'un autre compte' );
		$this->assertIsString( Profil::appliquer_email( $u, $attente['hash'] ) );
		$this->assertSame( 'nouvelle@example.org', get_userdata( $u )->user_email );
		$this->assertSame( '', get_user_meta( $u, '_new_email', true ) );
		$this->assertWPError( Profil::appliquer_email( $u, $attente['hash'] ), 'lien à usage unique' );
	}

	public function test_email_pris_entre_temps(): void {
		$u = $this->make_joueur();
		wp_set_current_user( $u );
		Profil::enregistrer( $u, 'email', array( 'email' => 'convoitee@example.org' ) );
		$hash = get_user_meta( $u, '_new_email', true )['hash'];
		self::factory()->user->create( array( 'user_email' => 'convoitee@example.org' ) );
		$this->assertWPError( Profil::appliquer_email( $u, $hash ) );
		$this->assertNotSame( 'convoitee@example.org', get_userdata( $u )->user_email );
	}

	public function test_annuler_changement_email(): void {
		$u = $this->make_joueur();
		wp_set_current_user( $u );
		Profil::enregistrer( $u, 'email', array( 'email' => 'autre@example.org' ) );
		Profil::enregistrer( $u, 'email_annuler', array() );
		$this->assertSame( '', get_user_meta( $u, '_new_email', true ) );
	}

	public function test_mot_de_passe(): void {
		$u = $this->make_joueur();
		wp_set_current_user( $u );
		$this->assertWPError( Profil::enregistrer( $u, 'mdp', array( 'pass1' => 'abc', 'pass2' => 'abd' ) ) );
		$this->assertWPError( Profil::enregistrer( $u, 'mdp', array( 'pass1' => 'a\\b', 'pass2' => 'a\\b' ) ) );
		$this->assertWPError( Profil::enregistrer( $u, 'mdp', array( 'pass1' => '', 'pass2' => '' ) ) );
		$this->assertIsString( Profil::enregistrer( $u, 'mdp', array( 'pass1' => 'Nouveau mot 2 passe', 'pass2' => 'Nouveau mot 2 passe' ) ) );
		$this->assertTrue( wp_check_password( 'Nouveau mot 2 passe', get_userdata( $u )->user_pass, $u ) );
	}

	public function test_page_compte_discord(): void {
		$u = self::factory()->user->create( array( 'role' => 'subscriber', 'user_email' => '123@discord.invalid' ) );
		wp_set_current_user( $u );
		$html = Profil::render( $u );
		$this->assertStringContainsString( 'n\'a pas encore d\'adresse e-mail', $html );
		$this->assertStringContainsString( 'name="email" value=""', $html );
		$this->assertStringContainsString( 'name="section" value="mdp"', $html );
	}
}

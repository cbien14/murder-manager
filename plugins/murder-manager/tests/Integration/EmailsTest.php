<?php
namespace MurderManager\Tests\Integration;

use MurderManager\Admin\EmailsPage;
use MurderManager\Emails;
use MurderManager\Recruitment\Repository;
use MurderManager\Recruitment\Service;
use MurderManager\Tests\TestCase;

/** Les admins choisissent les e-mails envoyés et en modifient le texte. */
class EmailsTest extends TestCase {

	public function tear_down(): void {
		delete_option( Emails::OPTION );
		parent::tear_down();
	}

	public function test_email_desactive_non_envoye(): void {
		reset_phpmailer_instance();
		Emails::set_actifs( array_values( array_diff( array_keys( Emails::catalogue() ), array( 'candidature_joueur' ) ) ) );
		$this->assertFalse( Emails::actif( 'candidature_joueur' ) );
		$this->assertSame( '', Emails::si_actif( 'candidature_joueur', 'prévenu' ) );

		[ $pid, $dates ] = $this->make_partie();
		Service::apply( $pid, $this->make_joueur(), array( $dates[0] => 'oui' ) );
		$mailer = tests_retrieve_phpmailer_instance();
		$this->assertCount( 1, $mailer->mock_sent, 'seuls les MJ sont prévenu·es' );
		$this->assertStringContainsString( 'Nouvelle candidature', $mailer->get_sent( 0 )->subject );
	}

	public function test_email_force_reste_actif(): void {
		Emails::set_actifs( array() );
		$this->assertTrue( Emails::actif( 'rappel_questionnaire' ) );
		$this->assertTrue( Emails::actif( 'relance_paf' ) );
		$this->assertFalse( Emails::actif( 'refuse' ) );
	}

	public function test_texte_personnalise_variables_echappees(): void {
		reset_phpmailer_instance();
		Emails::set_texte( 'refuse', 'Pas cette fois : {partie}', "Hélas, pas de place pour <strong>{partie}</strong>.\n\nÀ bientôt {inconnue} !<script>alert(1)</script>" );
		Emails::set_commun( 'Salut {nom} !', 'L\'asso' );
		$this->assertTrue( Emails::personnalise( 'refuse' ) );
		$this->assertStringNotContainsString( '<script>', Emails::corps( 'refuse' ) );

		[ $pid, $dates ] = $this->make_partie();
		wp_update_post( array( 'ID' => $pid, 'post_title' => 'Meurtre & <b>mystère</b>' ) );
		$u   = $this->make_joueur();
		$cid = Service::apply( $pid, $u, array( $dates[0] => 'oui' ) );
		reset_phpmailer_instance();
		Service::set_status( $cid, Repository::STATUT_REFUSE );
		$mail = tests_retrieve_phpmailer_instance()->get_sent( 0 );

		$this->assertStringContainsString( 'Pas cette fois : Meurtre & <b>mystère</b>', $mail->subject, 'objet en texte brut' );
		$this->assertStringContainsString( '<strong>Meurtre &amp; &lt;b&gt;mystère&lt;/b&gt;</strong>', $mail->body, 'valeur échappée' );
		$this->assertStringContainsString( '<p>À bientôt {inconnue} !', $mail->body, 'paragraphes, variable inconnue laissée' );
		$this->assertStringContainsString( 'Salut ' . get_userdata( $u )->display_name . ' !', $mail->body );
		$this->assertStringContainsString( 'L&#039;asso', $mail->body );

		Emails::retablir( 'refuse' );
		$this->assertFalse( Emails::personnalise( 'refuse' ) );
		$this->assertSame( Emails::catalogue()['refuse']['corps'], Emails::corps( 'refuse' ) );
	}

	public function test_texte_identique_non_garde(): void {
		$def = Emails::catalogue()['attente'];
		Emails::set_texte( 'attente', $def['sujet'], str_replace( "\n", "\r\n", $def['corps'] ) );
		Emails::set_texte( 'date_fixee', '', '' );
		$this->assertFalse( Emails::personnalise( 'attente' ) );
		$this->assertFalse( Emails::personnalise( 'date_fixee' ), 'vide : texte d\'origine' );
	}

	public function test_page_reservee_aux_admins(): void {
		wp_set_current_user( $this->make_mj() );
		$this->expectException( \WPDieException::class );
		EmailsPage::render();
	}

	public function test_page_liste_les_emails(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		ob_start();
		EmailsPage::render();
		$html = ob_get_clean();
		foreach ( Emails::catalogue() as $e ) {
			$this->assertStringContainsString( esc_html( $e['titre'] ), $html );
		}
	}
}

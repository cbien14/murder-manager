<?php
namespace MurderManager\Tests\Integration;

use MurderManager\PostTypes\Partie;
use MurderManager\Recruitment\Repository;
use MurderManager\Recruitment\Service;
use MurderManager\Tests\TestCase;

class RecruitmentTest extends TestCase {

	public function test_apply_records_dispos(): void {
		[ $pid, $dates ] = $this->make_partie();
		$u               = $this->make_joueur();

		$id = Service::apply( $pid, $u, array( $dates[0] => 'oui', $dates[1] => 'non' ), 'Hâte !' );
		$this->assertIsInt( $id );
		$this->assertSame( array( $dates[0] => 'oui', $dates[1] => 'non' ), Repository::dispos( $id ) );
		$this->assertSame( Repository::STATUT_CANDIDAT, Repository::get( $id )->statut );
	}

	public function test_apply_twice_updates_same_candidature(): void {
		[ $pid, $dates ] = $this->make_partie();
		$u               = $this->make_joueur();
		$a               = Service::apply( $pid, $u, array( $dates[0] => 'oui' ) );
		$b               = Service::apply( $pid, $u, array( $dates[0] => 'non', $dates[1] => 'oui' ), 'modifié' );
		$this->assertSame( $a, $b );
		$this->assertCount( 1, Repository::for_partie( $pid ) );
		$this->assertSame( 'non', Repository::dispos( $b )[ $dates[0] ] );
	}

	public function test_apply_requires_one_available_date(): void {
		[ $pid, $dates ] = $this->make_partie();
		$result          = Service::apply( $pid, $this->make_joueur(), array( $dates[0] => 'non', $dates[1] => 'non' ) );
		$this->assertWPError( $result );
	}

	public function test_apply_refused_when_closed_or_deadline_passed(): void {
		[ $pid, $dates ] = $this->make_partie( array( 'statut' => Partie::STATUT_CASTING ) );
		$this->assertWPError( Service::apply( $pid, $this->make_joueur(), array( $dates[0] => 'oui' ) ) );

		[ $pid2, $dates2 ] = $this->make_partie();
		update_post_meta( $pid2, 'date_limite_candidature', wp_date( 'Y-m-d H:i:s', time() - 3600 ) );
		$this->assertSame( 'mm_limite', Service::apply( $pid2, $this->make_joueur(), array( $dates2[0] => 'oui' ) )->get_error_code() );
	}

	public function test_members_only(): void {
		[ $pid, $dates ] = $this->make_partie( array( 'adherents' => true ) );
		$this->assertSame( 'mm_adherent', Service::apply( $pid, $this->make_joueur( false ), array( $dates[0] => 'oui' ) )->get_error_code() );
		$this->assertIsInt( Service::apply( $pid, $this->make_joueur( true ), array( $dates[0] => 'oui' ) ) );
	}

	public function test_mj_cannot_apply_to_own_partie(): void {
		$mj              = $this->make_mj();
		[ $pid, $dates ] = $this->make_partie( array( 'mj' => $mj ) );
		$this->assertSame( 'mm_mj', Service::apply( $pid, $mj, array( $dates[0] => 'oui' ) )->get_error_code() );
	}

	public function test_fix_date_moves_unavailable_to_waitlist(): void {
		[ $pid, $dates ] = $this->make_partie();
		$dispo           = Service::apply( $pid, $this->make_joueur(), array( $dates[0] => 'oui', $dates[1] => 'non' ) );
		$indispo         = Service::apply( $pid, $this->make_joueur(), array( $dates[0] => 'non', $dates[1] => 'oui' ) );

		$this->assertSame( $dates[0], Repository::best_date( $pid ) );
		$this->assertTrue( Service::fix_date( $pid, $dates[0] ) );
		$this->assertSame( Partie::STATUT_DATE_FIGEE, Partie::statut( $pid ) );
		$this->assertSame( $dates[0], (int) Partie::date_retenue( $pid )->id );
		$this->assertSame( Repository::STATUT_CANDIDAT, Repository::get( $dispo )->statut );
		$this->assertSame( Repository::STATUT_ATTENTE, Repository::get( $indispo )->statut );
	}

	public function test_after_date_fixed_new_candidate_must_be_available(): void {
		[ $pid, $dates ] = $this->make_partie();
		Service::fix_date( $pid, $dates[1] );
		$this->assertWPError( Service::apply( $pid, $this->make_joueur(), array( $dates[1] => 'non' ) ) );
		$this->assertIsInt( Service::apply( $pid, $this->make_joueur(), array( $dates[1] => 'oui' ) ) );
	}

	public function test_cannot_select_more_than_places(): void {
		[ $pid, $dates ] = $this->make_partie( array( 'places' => 2 ) );
		$ids             = array();
		for ( $i = 0; $i < 3; $i++ ) {
			$ids[] = Service::apply( $pid, $this->make_joueur(), array( $dates[0] => 'oui' ) );
		}
		$this->assertTrue( Service::set_status( $ids[0], Repository::STATUT_RETENU ) );
		$this->assertTrue( Service::set_status( $ids[1], Repository::STATUT_RETENU ) );
		$this->assertSame( 'mm_complet', Service::set_status( $ids[2], Repository::STATUT_RETENU )->get_error_code() );
		$this->assertSame( 0, Service::places_restantes( $pid ) );
	}

	public function test_withdraw_promotes_first_available_waitlisted(): void {
		[ $pid, $dates ] = $this->make_partie( array( 'places' => 1 ) );
		$u1              = $this->make_joueur();
		$c1              = Service::apply( $pid, $u1, array( $dates[0] => 'oui' ) );
		$c_indispo       = Service::apply( $pid, $this->make_joueur(), array( $dates[0] => 'non', $dates[1] => 'oui' ) );
		$c_dispo         = Service::apply( $pid, $this->make_joueur(), array( $dates[0] => 'peut_etre' ) );
		Service::fix_date( $pid, $dates[0] );
		Service::set_status( $c1, Repository::STATUT_RETENU );
		Service::set_status( $c_dispo, Repository::STATUT_ATTENTE );
		$this->assertSame( Repository::STATUT_ATTENTE, Repository::get( $c_indispo )->statut );

		$this->assertTrue( Service::withdraw( $pid, $u1 ) );
		$this->assertSame( Repository::STATUT_DESISTE, Repository::get( $c1 )->statut );
		// Le premier en attente est indisponible à la date retenue : c'est le suivant qui est promu.
		$this->assertSame( Repository::STATUT_ATTENTE, Repository::get( $c_indispo )->statut );
		$this->assertSame( Repository::STATUT_RETENU, Repository::get( $c_dispo )->statut );
	}

	public function test_withdrawn_candidate_can_reapply(): void {
		[ $pid, $dates ] = $this->make_partie();
		$u               = $this->make_joueur();
		$id              = Service::apply( $pid, $u, array( $dates[0] => 'oui' ) );
		Service::withdraw( $pid, $u );
		$this->assertSame( $id, Service::apply( $pid, $u, array( $dates[0] => 'oui' ) ) );
		$this->assertSame( Repository::STATUT_CANDIDAT, Repository::get( $id )->statut );
	}

	public function test_discord_candidature_attached_to_account_on_apply(): void {
		[ $pid, $dates ] = $this->make_partie();
		$u               = $this->make_joueur();
		update_user_meta( $u, 'mm_discord_id', '4242' );
		$discord_cand = Repository::insert( array( 'partie_id' => $pid, 'discord_id' => '4242', 'discord_nom' => 'pseudo', 'source' => 'discord' ) );

		$this->assertSame( $discord_cand, Service::apply( $pid, $u, array( $dates[0] => 'oui' ) ) );
		$this->assertSame( $u, (int) Repository::get( $discord_cand )->user_id );
	}

	public function test_active_player_can_update_dispos_after_call_closes(): void {
		[ $pid, $dates ] = $this->make_partie();
		$retenu          = $this->make_joueur();
		Service::add_player( $pid, $retenu, true );
		$discord = $this->make_joueur();
		update_user_meta( $discord, 'mm_discord_id', '777' );
		$reaction = Repository::insert( array( 'partie_id' => $pid, 'discord_id' => '777', 'statut' => Repository::STATUT_RETENU, 'source' => 'discord' ) );
		Partie::set_statut( $pid, Partie::STATUT_CASTING ); // Casting lancé sans date fixée.

		$this->assertWPError( Service::apply( $pid, $this->make_joueur(), array( $dates[0] => 'oui' ) ), 'pas de nouvelle candidature' );
		$id = Service::apply( $pid, $retenu, array( $dates[0] => 'oui', $dates[1] => 'peut_etre' ) );
		$this->assertIsInt( $id );
		$this->assertSame( Repository::STATUT_RETENU, Repository::get( $id )->statut, 'reste retenu' );
		$this->assertSame( $reaction, Service::apply( $pid, $discord, array( $dates[1] => 'oui' ) ), 'réaction Discord sans compte relié' );
		$this->assertSame( 'oui', Repository::dispos( $reaction )[ $dates[1] ] );

		Partie::set_statut( $pid, Partie::STATUT_JOUEE );
		$this->assertWPError( Service::apply( $pid, $retenu, array( $dates[0] => 'oui' ) ), 'partie finie' );
	}

	public function test_admin_can_play_a_partie_they_do_not_run(): void {
		[ $pid, $dates ] = $this->make_partie();
		$admin           = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->assertIsInt( Service::apply( $pid, $admin, array( $dates[0] => 'oui' ) ) );
		wp_set_current_user( $admin );
		$html = \MurderManager\Front\PartieView::render( $pid );
		$this->assertStringContainsString( 'Mettre à jour ma candidature', $html );
		$this->assertStringContainsString( 'gérer cette partie', $html );
		$this->assertStringNotContainsString( 'Tu gères cette partie', $html );
	}

	public function test_has_played_scenario(): void {
		[ $pid, $dates ] = $this->make_partie();
		$u               = $this->make_joueur();
		$id              = Service::apply( $pid, $u, array( $dates[0] => 'oui' ) );
		Service::set_status( $id, Repository::STATUT_RETENU );
		$sid = Partie::scenario_id( $pid );
		$this->assertFalse( Repository::has_played_scenario( $u, $sid ) );
		Partie::set_statut( $pid, Partie::STATUT_JOUEE );
		$this->assertTrue( Repository::has_played_scenario( $u, $sid ) );
	}

	public function test_dates_update_keeps_ids_and_removes_dispos(): void {
		[ $pid, $dates ] = $this->make_partie();
		$id              = Service::apply( $pid, $this->make_joueur(), array( $dates[0] => 'oui', $dates[1] => 'oui' ) );
		$kept            = Partie::dates( $pid )[0];
		Partie::save_dates( $pid, array( array( 'id' => (int) $kept->id, 'debut' => $kept->debut ) ) );
		$this->assertCount( 1, Partie::dates( $pid ) );
		$this->assertSame( array( $dates[0] => 'oui' ), Repository::dispos( $id ) );
	}

	public function test_mails_sent_on_new_candidature_and_selection(): void {
		reset_phpmailer_instance();
		[ $pid, $dates ] = $this->make_partie();
		$u               = $this->make_joueur();
		$id              = Service::apply( $pid, $u, array( $dates[0] => 'oui' ) );
		$mailer          = tests_retrieve_phpmailer_instance();
		$this->assertCount( 2, $mailer->mock_sent ); // MJ + joueur.
		Service::set_status( $id, Repository::STATUT_RETENU );
		$this->assertCount( 3, $mailer->mock_sent );
		$this->assertStringContainsString( 'retenu', $mailer->get_sent( 2 )->subject );
	}
}

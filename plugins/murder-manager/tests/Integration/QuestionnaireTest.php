<?php
namespace MurderManager\Tests\Integration;

use MurderManager\Casting\Service as Casting;
use MurderManager\Forms\FormSchema;
use MurderManager\Forms\Questionnaire;
use MurderManager\PostTypes\Partie;
use MurderManager\Recruitment\Repository;
use MurderManager\Recruitment\Service;
use MurderManager\Tests\TestCase;

class QuestionnaireTest extends TestCase {

	private function reponses( array $persos ): array {
		return array(
			'voeux'      => array( 'choix' => array( $persos[0] ) ),
			'experience' => 'Première fois',
		);
	}

	public function test_candidate_cannot_fill_questionnaire(): void {
		[ $pid, $dates, $persos ] = $this->make_partie();
		$u                        = $this->make_joueur();
		$cid                      = Service::apply( $pid, $u, array( $dates[0] => 'oui' ) );

		$this->assertWPError( Questionnaire::can_fill( $pid, $u ) );
		$this->assertWPError( Questionnaire::save( $pid, $u, $this->reponses( $persos ) ) );
		$this->assertSame( array(), FormSchema::responses( $cid ) );
		$this->assertWPError( Questionnaire::can_fill( $pid, $this->make_joueur() ), 'sans candidature' );
	}

	public function test_selected_player_fills_until_casting_published(): void {
		[ $pid, $dates, $persos ] = $this->make_partie();
		$u                        = $this->make_joueur();
		$cid                      = Service::apply( $pid, $u, array( $dates[0] => 'oui' ) );
		Service::set_status( $cid, Repository::STATUT_RETENU );

		$this->assertTrue( Questionnaire::can_fill( $pid, $u ) );
		$this->assertFalse( Questionnaire::is_filled( $cid ) );
		$this->assertWPError( Questionnaire::save( $pid, $u, array() ), 'champs obligatoires' );
		$this->assertTrue( Questionnaire::save( $pid, $u, $this->reponses( $persos ) ) );
		$this->assertTrue( Questionnaire::is_filled( $cid ) );
		$this->assertSame( array( $persos[0] ), Casting::voeux( $pid, $cid )['choix'] );

		Casting::assign( $pid, array( $cid => $persos[0] ) );
		Casting::publish( $pid );
		$this->assertWPError( Questionnaire::save( $pid, $u, $this->reponses( $persos ) ), 'casting publié' );
	}

	public function test_player_moved_back_to_waitlist_loses_access(): void {
		[ $pid, $dates ] = $this->make_partie();
		$u               = $this->make_joueur();
		$cid             = Service::apply( $pid, $u, array( $dates[0] => 'oui' ) );
		Service::set_status( $cid, Repository::STATUT_RETENU );
		Service::set_status( $cid, Repository::STATUT_ATTENTE );
		$this->assertWPError( Questionnaire::can_fill( $pid, $u ) );
	}

	public function test_played_partie_is_closed(): void {
		[ $pid, $dates ] = $this->make_partie();
		$u               = $this->make_joueur();
		Service::set_status( Service::apply( $pid, $u, array( $dates[0] => 'oui' ) ), Repository::STATUT_RETENU );
		Partie::set_statut( $pid, Partie::STATUT_JOUEE );
		$this->assertWPError( Questionnaire::can_fill( $pid, $u ) );
	}
}

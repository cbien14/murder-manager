<?php
namespace MurderManager\Tests\Integration;

use MurderManager\Casting\Service as Casting;
use MurderManager\Forms\FormSchema;
use MurderManager\Forms\Validator;
use MurderManager\PostTypes\Partie;
use MurderManager\Recruitment\Repository;
use MurderManager\Recruitment\Service;
use MurderManager\Tests\TestCase;

class CastingTest extends TestCase {

	public function test_sanitize_schema(): void {
		$schema = FormSchema::sanitize(
			array(
				array( 'type' => 'text', 'label' => '<b>Pseudo</b>', 'required' => '1' ),
				array( 'type' => 'inconnu', 'label' => 'x' ),
				array( 'type' => 'choice', 'label' => 'Sans options', 'options' => '' ),
				array( 'type' => 'multi', 'label' => 'Styles', 'options' => "A\n\nB" ),
				array( 'type' => 'voeux', 'label' => 'Vœux', 'nb_choix' => 50 ),
				array( 'id' => 'styles', 'type' => 'text', 'label' => 'Doublon' ),
			)
		);
		$this->assertCount( 4, $schema );
		$this->assertSame( 'Pseudo', $schema[0]['label'] );
		$this->assertTrue( $schema[0]['required'] );
		$this->assertSame( array( 'A', 'B' ), $schema[1]['options'] );
		$this->assertSame( 10, $schema[2]['nb_choix'] );
		$ids = array_column( $schema, 'id' );
		$this->assertSame( $ids, array_unique( $ids ) );
	}

	public function test_form_inheritance(): void {
		[ $pid ] = $this->make_partie();
		$this->assertSame( FormSchema::default_schema(), FormSchema::for_partie( $pid ) );

		FormSchema::save( FormSchema::OBJET_SCENARIO, Partie::scenario_id( $pid ), array( array( 'type' => 'text', 'label' => 'Modèle' ) ) );
		$this->assertSame( 'Modèle', FormSchema::for_partie( $pid )[0]['label'] );

		FormSchema::save( FormSchema::OBJET_PARTIE, $pid, array( array( 'type' => 'text', 'label' => 'Spécifique' ) ) );
		$this->assertSame( 'Spécifique', FormSchema::for_partie( $pid )[0]['label'] );
	}

	public function test_validator(): void {
		[ $pid, , $persos ] = $this->make_partie();
		$schema             = FormSchema::default_schema();

		$missing = Validator::validate( $schema, array(), $pid );
		$this->assertWPError( $missing );

		$dup = Validator::validate( $schema, array( 'voeux' => array( 'choix' => array( $persos[0], $persos[0] ) ), 'experience' => 'Première fois' ), $pid );
		$this->assertWPError( $dup );

		$ok = Validator::validate(
			$schema,
			array(
				'voeux'      => array( 'choix' => array( $persos[1], $persos[0], '' ), 'eviter' => array( $persos[1], $persos[3], 999999 ) ),
				'experience' => 'Quelques parties',
				'style'      => array( 'Enquêter', 'Hacker' ),
				'aisance'    => '9',
			),
			$pid
		);
		$this->assertIsArray( $ok );
		$this->assertSame( array( $persos[1], $persos[0] ), $ok['voeux']['choix'] );
		$this->assertSame( array( $persos[3] ), $ok['voeux']['eviter'], 'un vœu ne peut pas être aussi évité' );
		$this->assertSame( array( 'Enquêter' ), $ok['style'] );
		$this->assertNull( $ok['aisance'] );
	}

	private function retenu( int $pid, array $dates, array $voeux = array() ): int {
		$cid = Service::apply( $pid, $this->make_joueur(), array( $dates[0] => 'oui' ) );
		Service::set_status( $cid, Repository::STATUT_RETENU );
		if ( $voeux ) {
			FormSchema::save_responses( $cid, array( 'voeux' => array( 'choix' => $voeux, 'eviter' => array() ) ) );
		}
		return $cid;
	}

	public function test_assign_rejects_duplicates_and_non_retained(): void {
		[ $pid, $dates, $persos ] = $this->make_partie();
		$a                        = $this->retenu( $pid, $dates );
		$b                        = $this->retenu( $pid, $dates );
		$candidat                 = Service::apply( $pid, $this->make_joueur(), array( $dates[0] => 'oui' ) );

		$this->assertWPError( Casting::assign( $pid, array( $a => $persos[0], $b => $persos[0] ) ) );
		$this->assertWPError( Casting::assign( $pid, array( $candidat => $persos[1] ) ) );
		$other = self::factory()->post->create( array( 'post_type' => 'mm_personnage' ) );
		$this->assertWPError( Casting::assign( $pid, array( $a => $other ) ) );

		$this->assertTrue( Casting::assign( $pid, array( $a => $persos[0], $b => $persos[1] ) ) );
		$this->assertSame( $persos[1], (int) Repository::get( $b )->personnage_id );
	}

	public function test_suggest_respects_wishes_and_seniority(): void {
		[ $pid, $dates, $persos ] = $this->make_partie();
		$a                        = $this->retenu( $pid, $dates, array( $persos[0], $persos[1] ) );
		$b                        = $this->retenu( $pid, $dates, array( $persos[0], $persos[2] ) );
		$c                        = $this->retenu( $pid, $dates );

		$map = Casting::suggest( $pid );
		$this->assertSame( $persos[0], $map[ $a ], 'le plus ancien obtient son 1er vœu' );
		$this->assertSame( $persos[2], $map[ $b ], 'puis le 2e vœu de l\'autre' );
		$this->assertContains( $map[ $c ], array( $persos[1], $persos[3] ) );
		$this->assertCount( 3, array_unique( $map ) );
	}

	public function test_publish_requires_full_casting_and_changes_status(): void {
		[ $pid, $dates, $persos ] = $this->make_partie();
		$a                        = $this->retenu( $pid, $dates );
		$b                        = $this->retenu( $pid, $dates );
		Casting::assign( $pid, array( $a => $persos[0] ) );
		$this->assertWPError( Casting::publish( $pid ) );

		Casting::assign( $pid, array( $a => $persos[0], $b => $persos[1] ) );
		reset_phpmailer_instance();
		$this->assertTrue( Casting::publish( $pid ) );
		$this->assertTrue( Partie::casting_publie( $pid ) );
		$this->assertSame( Partie::STATUT_CASTING, Partie::statut( $pid ) );
		$this->assertCount( 2, tests_retrieve_phpmailer_instance()->mock_sent );
	}

	public function test_withdraw_frees_character(): void {
		[ $pid, $dates, $persos ] = $this->make_partie();
		$u                        = $this->make_joueur();
		$cid                      = Service::apply( $pid, $u, array( $dates[0] => 'oui' ) );
		Service::set_status( $cid, Repository::STATUT_RETENU );
		Casting::assign( $pid, array( $cid => $persos[0] ) );
		Service::withdraw( $pid, $u );
		$this->assertNull( Repository::get( $cid )->personnage_id );
	}
}

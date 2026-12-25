<?php
namespace MurderManager\Tests\Integration;

use MurderManager\Forms\FormSchema;
use MurderManager\Front\Templates;
use MurderManager\Mj\Router;
use MurderManager\Recruitment\Repository;
use MurderManager\Recruitment\Service;
use MurderManager\Tests\TestCase;

/** Onglet « Réponses » : les MJ lisent le questionnaire de chaque candidat·e. */
class ReponsesTest extends TestCase {

	public function test_onglet_reponses(): void {
		$mj                       = $this->make_mj();
		[ $pid, $dates, $persos ] = $this->make_partie( array( 'mj' => $mj ) );
		$joueur                   = $this->make_joueur();
		$cid                      = Service::apply( $pid, $joueur, array( $dates[0] => 'oui' ) );
		FormSchema::save_responses(
			$cid,
			array(
				'voeux'       => array( 'choix' => array( $persos[1] ), 'eviter' => array() ),
				'aisance'     => 2,
				'contraintes' => "Pas d'araignées.\n<b>Ni de huis clos.</b>",
			)
		);
		$refuse = Service::apply( $pid, $this->make_joueur(), array( $dates[0] => 'oui' ) );
		Service::set_status( $refuse, Repository::STATUT_REFUSE );

		$this->assertWPError( Router::resolve( $pid . '/reponses', $joueur ), 'réservé aux MJ de la partie' );

		$vue = Router::resolve( $pid . '/reponses', $mj );
		$this->assertSame( 'partie-reponses', $vue[0] );
		$this->assertSame( array( $cid ), array_map( static fn( $c ) => (int) $c->id, $vue[1]['cands'] ), 'candidatures refusées écartées' );
		$this->assertSame( 'joueur', $vue[1]['vue'] );

		$html = Templates::render( 'mj/' . $vue[0], $vue[1] );
		$this->assertStringContainsString( 'id="mm-rep-' . $cid . '"', $html );
		$this->assertStringContainsString( '2 / 5', $html );
		$this->assertStringContainsString( 'Pas d&#039;araignées.<br />', $html, 'retours à la ligne gardés' );
		$this->assertStringContainsString( '&lt;b&gt;Ni de huis clos.&lt;/b&gt;', $html, 'texte échappé' );
		$this->assertStringContainsString( '1. Perso 2', $html, 'vœux affichés' );

		$_GET['vue'] = 'question';
		$vue         = Router::resolve( $pid . '/reponses', $mj );
		unset( $_GET['vue'] );
		$this->assertSame( 'question', $vue[1]['vue'] );
		$html = Templates::render( 'mj/' . $vue[0], $vue[1] );
		$this->assertStringContainsString( '<h3>Thèmes à éviter, contraintes particulières</h3>', $html );
	}
}

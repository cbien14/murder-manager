<?php
namespace MurderManager\Tests\Integration;

use MurderManager\Discord\MessageParser;
use MurderManager\Discord\Publisher;
use MurderManager\Front\Shortcodes;
use MurderManager\Organisation\Scenarios;
use MurderManager\PostTypes\Partie;
use MurderManager\PostTypes\Scenario;
use MurderManager\Stats;
use MurderManager\Tests\TestCase;

class TypesJeuTest extends TestCase {

	public function test_type_porte_par_le_scenario(): void {
		$types = Scenario::types();
		$this->assertSame( array( 'murder', 'jdr', 'gn', 'autre' ), array_slice( array_keys( $types ), 0, 4 ) );

		// Sans type : murder.
		[ $sid ] = $this->make_scenario();
		$this->assertSame( 'murder', Scenario::type_jeu( $sid ) );
		$this->assertSame( 'Murder', Scenario::type_label( $sid ) );
		$this->assertStringContainsString( '>Murder</span>', Scenario::type_badge_html( $sid ) );

		Scenario::set_type( $sid, 'jdr' );
		$this->assertSame( 'jdr', Scenario::type_jeu( $sid ) );
		$this->assertStringContainsString( '>JDR</span>', Scenario::type_badge_html( $sid ) );
		Scenario::set_type( $sid, 'inconnu' );
		$this->assertSame( 'jdr', Scenario::type_jeu( $sid ), 'type inconnu ignoré' );

		// Depuis le site : le formulaire du scénario enregistre le type.
		$mj  = $this->make_mj();
		$id  = Scenarios::save( 0, $mj, array( 'titre' => 'Les Ombres', 'type_jeu' => 'gn' ) );
		$this->assertSame( 'gn', Scenario::type_jeu( $id ) );
	}

	public function test_annonce_filtre_et_stats(): void {
		[ $murder ] = $this->make_partie();
		[ $jdr ]    = $this->make_partie();
		Scenario::set_type( Partie::scenario_id( $jdr ), 'jdr' );

		$this->assertStringContainsString( 'Nouvel appel à joueureuses : Murder — ', Publisher::contenu( $murder ) );
		$this->assertStringContainsString( 'Nouvel appel à joueureuses : JDR — ', Publisher::contenu( $jdr ) );

		$tout = Shortcodes::filtrer( array( $murder, $jdr ), '' );
		$this->assertSame( array( 'murder' => 'Murder', 'jdr' => 'JDR' ), $tout['types'] );
		$this->assertSame( array( $murder, $jdr ), $tout['parties'] );
		$_GET['type'] = 'jdr';
		$this->assertSame( array( $jdr ), Shortcodes::filtrer( array( $murder, $jdr ), '' )['parties'] );
		$_GET['type'] = 'gn'; // Aucun GN listé : on montre tout.
		$this->assertSame( array( $murder, $jdr ), Shortcodes::filtrer( array( $murder, $jdr ), '' )['parties'] );
		unset( $_GET['type'] );
		$this->assertSame( array(), Shortcodes::filtrer( array( $murder ), '' )['types'], 'un seul type : pas de filtre' );
		$this->assertSame( array( $jdr ), Shortcodes::filtrer( array( $murder, $jdr ), '', 'jdr' )['parties'], 'type imposé par le shortcode' );

		update_post_meta( $jdr, 'statut', Partie::STATUT_JOUEE );
		$this->assertSame( array( 'jdr' => 1 ), Stats::calculer( Stats::periode( Stats::TOUT ) )['parties']['types'] );
	}

	public function test_parseur_devine_le_type(): void {
		$this->assertSame( 'jdr', MessageParser::type_jeu( 'Session JDR Cthulhu samedi' ) );
		$this->assertSame( 'jdr', MessageParser::type_jeu( 'Un jeu de rôle le 12/03' ) );
		$this->assertSame( 'gn', MessageParser::type_jeu( 'GN médiéval en forêt' ) );
		$this->assertSame( 'murder', MessageParser::type_jeu( 'Murder au manoir' ) );
		$this->assertSame( '', MessageParser::type_jeu( 'Partie le 12/03 à 20h' ) );
		$this->assertSame( 'jdr', MessageParser::parse( 'Session JDR le 12/03 à 20h', time() )['type_jeu'] );
	}
}

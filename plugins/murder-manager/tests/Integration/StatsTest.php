<?php
namespace MurderManager\Tests\Integration;

use MurderManager\PostTypes\Partie;
use MurderManager\Recruitment\Repository;
use MurderManager\Settings;
use MurderManager\Stats;
use MurderManager\Tests\TestCase;

class StatsTest extends TestCase {

	public function set_up(): void {
		parent::set_up();
		update_option( 'timezone_string', 'Europe/Paris' );
		Settings::set( 'helloasso_saison_debut', '01/09' );
	}

	/** Partie datée au $debut, au statut donné, avec ses retenu·es. */
	private function partie( string $debut, string $statut, array $retenus, int $mj, string $source = 'site' ): int {
		[ $pid ] = $this->make_partie( array( 'places' => 4, 'nb_dates' => 0, 'statut' => $statut, 'mj' => $mj ) );
		Partie::save_dates( $pid, array( array( 'debut' => $debut ) ) );
		update_post_meta( $pid, 'date_retenue_id', (int) Partie::dates( $pid )[0]->id );
		update_post_meta( $pid, 'source', $source );
		foreach ( $retenus as $uid ) {
			Repository::insert( array( 'partie_id' => $pid, 'user_id' => $uid, 'statut' => Repository::STATUT_RETENU ) );
		}
		return $pid;
	}

	public function test_statistiques_par_saison(): void {
		$mj    = $this->make_mj();
		$ancien = $this->make_joueur( true );
		$nouv   = $this->make_joueur( false );

		// Saison 2024-2025 : une partie jouée par l'ancien·ne.
		$this->partie( '2025-03-01 20:00:00', Partie::STATUT_JOUEE, array( $ancien ), $mj );
		// Saison 2025-2026 : deux jouées, une annulée, une à venir.
		$p1 = $this->partie( '2025-10-04 20:00:00', Partie::STATUT_JOUEE, array( $ancien, $nouv ), $mj );
		$this->partie( '2025-10-18 20:00:00', Partie::STATUT_JOUEE, array( $ancien, $nouv, $this->make_joueur(), $this->make_joueur() ), $mj, 'discord' );
		$this->partie( '2025-11-01 20:00:00', Partie::STATUT_ANNULEE, array(), $mj );
		$this->partie( '2026-08-31 20:00:00', Partie::STATUT_APPEL, array(), $mj );
		Repository::insert( array( 'partie_id' => $p1, 'user_id' => $this->make_joueur(), 'statut' => Repository::STATUT_ATTENTE ) );
		// Brouillon : jamais compté.
		$this->partie( '2025-12-01 20:00:00', Partie::STATUT_BROUILLON, array( $nouv ), $mj );

		$s = Stats::calculer( Stats::periode( '2025' ) );
		$this->assertSame( 'Saison 2025-2026', Stats::periode( '2025' )['label'] );
		$this->assertSame( 2, $s['parties']['jouees'] );
		$this->assertSame( 1, $s['parties']['annulees'] );
		$this->assertSame( 1, $s['parties']['a_venir'] );
		$this->assertSame( array( '2025-10' => 2 ), $s['parties']['par_mois'] );
		$this->assertSame( array( 'site' => 3, 'discord' => 1 ), $s['parties']['origine'] );
		$this->assertEqualsWithDelta( 0.75, $s['remplissage'], 0.001 ); // (2/4 + 4/4) / 2.

		$this->assertSame( 4, $s['joueurs']['total'] );
		$this->assertSame( 3, $s['joueurs']['nouveaux'] ); // L'ancien·ne a déjà joué la saison d'avant.
		$this->assertSame( 3, $s['joueurs']['adherents'] );
		$this->assertSame( 2, $s['joueurs']['top'][0]['parties'] );
		$this->assertSame( 6, $s['candidatures'][ Repository::STATUT_RETENU ] );
		$this->assertSame( 1, $s['candidatures'][ Repository::STATUT_ATTENTE ] );
		$this->assertSame( array( 'jouees' => 2, 'a_venir' => 1 ), $s['mjs'][ $mj ] );
		$this->assertCount( 2, $s['scenarios'] );

		$tout = Stats::calculer( Stats::periode( Stats::TOUT ) );
		$this->assertSame( 3, $tout['parties']['jouees'] );
		$this->assertSame( $tout['joueurs']['total'], $tout['joueurs']['nouveaux'] );

		$saisons = Stats::saisons();
		$this->assertArrayHasKey( '2024', $saisons );
		$this->assertArrayHasKey( Stats::saison_courante(), $saisons );
		$this->assertSame( 'Depuis toujours', end( $saisons ) );
	}

	public function test_scenarios_jamais_joues(): void {
		$mj      = $this->make_mj();
		$pid     = $this->partie( '2025-10-04 20:00:00', Partie::STATUT_JOUEE, array(), $mj );
		[ $sid ] = $this->make_scenario();
		$jamais  = Stats::calculer( Stats::periode( Stats::TOUT ) )['jamais_joues'];
		$this->assertContains( $sid, $jamais );
		$this->assertNotContains( Partie::scenario_id( $pid ), $jamais );
	}
}

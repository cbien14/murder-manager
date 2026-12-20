<?php
namespace MurderManager\Tests;

use MurderManager\PostTypes\Partie;
use MurderManager\PostTypes\Personnage;
use MurderManager\PostTypes\Scenario;
use MurderManager\Roles;

/**
 * Fabriques communes aux tests.
 */
abstract class TestCase extends \WP_UnitTestCase {

	protected function make_scenario( int $max = 4, int $nb_persos = 4 ): array {
		$sid = self::factory()->post->create( array( 'post_type' => Scenario::TYPE, 'post_title' => 'Scénario test' ) );
		update_post_meta( $sid, 'joueurs_min', 2 );
		update_post_meta( $sid, 'joueurs_max', $max );
		$persos = array();
		for ( $i = 1; $i <= $nb_persos; $i++ ) {
			$pid = self::factory()->post->create( array( 'post_type' => Personnage::TYPE, 'post_title' => "Perso $i", 'menu_order' => $i ) );
			update_post_meta( $pid, 'scenario_id', $sid );
			$persos[] = $pid;
		}
		return array( $sid, $persos );
	}

	/** Un MJ est un membre ordinaire : c'est la partie qui fait de lui un MJ. */
	protected function make_mj(): int {
		return self::factory()->user->create( array( 'role' => 'subscriber' ) );
	}

	protected function make_joueur( bool $adherent = true ): int {
		return self::factory()->user->create( array( 'role' => $adherent ? Roles::ROLE_ADHERENT : 'subscriber' ) );
	}

	/**
	 * Partie avec appel ouvert et N dates proposées.
	 *
	 * @return array{0:int,1:int[],2:int[]} partie_id, date_ids, personnage_ids
	 */
	protected function make_partie( array $args = array() ): array {
		$args = array_merge(
			array(
				'places'    => 3,
				'nb_dates'  => 2,
				'adherents' => false,
				'mj'        => null,
				'statut'    => Partie::STATUT_APPEL,
			),
			$args
		);
		[ $sid, $persos ] = $this->make_scenario( 4, 4 );
		$mj               = $args['mj'] ?? $this->make_mj();
		$pid              = self::factory()->post->create(
			array(
				'post_type'   => Partie::TYPE,
				'post_author' => $mj,
				'post_status' => 'publish',
			)
		);
		update_post_meta( $pid, 'scenario_id', $sid );
		update_post_meta( $pid, 'places_max', $args['places'] );
		update_post_meta( $pid, 'reservee_adherents', $args['adherents'] ? 1 : 0 );
		update_post_meta( $pid, 'statut', $args['statut'] );
		$dates = array();
		for ( $i = 1; $i <= $args['nb_dates']; $i++ ) {
			$dates[] = array( 'debut' => gmdate( 'Y-m-d 20:00:00', strtotime( "+{$i} week" ) ) );
		}
		Partie::save_dates( $pid, $dates );
		$date_ids = array_map( static fn( $d ) => (int) $d->id, Partie::dates( $pid ) );
		return array( $pid, $date_ids, $persos );
	}
}

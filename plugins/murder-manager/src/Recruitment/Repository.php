<?php
namespace MurderManager\Recruitment;

use MurderManager\PostTypes\Partie;
use MurderManager\Schema;
use MurderManager\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Accès aux tables candidatures et disponibilités.
 */
final class Repository {

	public const STATUT_CANDIDAT = 'candidat';
	public const STATUT_RETENU   = 'retenu';
	public const STATUT_ATTENTE  = 'attente';
	public const STATUT_REFUSE   = 'refuse';
	public const STATUT_DESISTE  = 'desiste';

	public const STATUTS = array(
		self::STATUT_CANDIDAT => 'Candidature reçue',
		self::STATUT_RETENU   => 'Retenu·e',
		self::STATUT_ATTENTE  => 'Liste d\'attente',
		self::STATUT_REFUSE   => 'Non retenu·e',
		self::STATUT_DESISTE  => 'Désisté·e',
	);

	/** Statuts encore "dans la course". */
	public const ACTIFS = array( self::STATUT_CANDIDAT, self::STATUT_RETENU, self::STATUT_ATTENTE );

	public const DISPO_OUI       = 'oui';
	public const DISPO_PEUT_ETRE = 'peut_etre';
	public const DISPO_NON       = 'non';

	public const DISPOS = array(
		self::DISPO_OUI       => 'Oui',
		self::DISPO_PEUT_ETRE => 'Peut-être',
		self::DISPO_NON       => 'Non',
	);

	private static function t( string $name ): string {
		return Schema::table( $name );
	}

	public static function get( int $id ): ?object {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::t( 'candidatures' ) . ' WHERE id = %d', $id ) ) ?: null; // phpcs:ignore WordPress.DB
	}

	public static function find( int $partie_id, int $user_id ): ?object {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::t( 'candidatures' ) . ' WHERE partie_id = %d AND user_id = %d', $partie_id, $user_id ) ) ?: null; // phpcs:ignore WordPress.DB
	}

	public static function find_by_discord( int $partie_id, string $discord_id ): ?object {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::t( 'candidatures' ) . ' WHERE partie_id = %d AND discord_id = %s', $partie_id, $discord_id ) ) ?: null; // phpcs:ignore WordPress.DB
	}

	/**
	 * @param string[] $statuts vide = tous.
	 * @return object[]
	 */
	public static function for_partie( int $partie_id, array $statuts = array() ): array {
		global $wpdb;
		$sql = $wpdb->prepare( 'SELECT * FROM ' . self::t( 'candidatures' ) . ' WHERE partie_id = %d', $partie_id ); // phpcs:ignore WordPress.DB
		if ( $statuts ) {
			$sql .= ' AND statut IN (' . implode( ',', array_map( static fn( $s ) => "'" . esc_sql( $s ) . "'", $statuts ) ) . ')';
		}
		return $wpdb->get_results( $sql . ' ORDER BY created_at ASC, id ASC' ); // phpcs:ignore WordPress.DB
	}

	/** @return object[] candidatures d'un utilisateur, toutes parties. */
	public static function for_user( int $user_id ): array {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::t( 'candidatures' ) . ' WHERE user_id = %d ORDER BY created_at DESC', $user_id ) ); // phpcs:ignore WordPress.DB
	}

	public static function count( int $partie_id, string $statut ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::t( 'candidatures' ) . ' WHERE partie_id = %d AND statut = %s', $partie_id, $statut ) ); // phpcs:ignore WordPress.DB
	}

	public static function insert( array $data ): int {
		global $wpdb;
		$now  = Util::now();
		$data = array_merge(
			array(
				'statut'     => self::STATUT_CANDIDAT,
				'source'     => 'site',
				'created_at' => $now,
				'updated_at' => $now,
			),
			$data
		);
		$wpdb->insert( self::t( 'candidatures' ), $data );
		return (int) $wpdb->insert_id;
	}

	public static function update( int $id, array $data ): void {
		global $wpdb;
		$data['updated_at'] = Util::now();
		$wpdb->update( self::t( 'candidatures' ), $data, array( 'id' => $id ) );
	}

	public static function delete( int $id ): void {
		global $wpdb;
		$wpdb->delete( self::t( 'disponibilites' ), array( 'candidature_id' => $id ) );
		$wpdb->delete( self::t( 'reponses' ), array( 'candidature_id' => $id ) );
		$wpdb->delete( self::t( 'candidatures' ), array( 'id' => $id ) );
	}

	/** @return array<int,string> date_id => réponse */
	public static function dispos( int $candidature_id ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT date_id, reponse FROM ' . self::t( 'disponibilites' ) . ' WHERE candidature_id = %d', $candidature_id ) ); // phpcs:ignore WordPress.DB
		$out  = array();
		foreach ( $rows as $r ) {
			$out[ (int) $r->date_id ] = $r->reponse;
		}
		return $out;
	}

	/** @param array<int,string> $dispos date_id => réponse (seules les dates de la partie sont gardées). */
	public static function save_dispos( int $candidature_id, int $partie_id, array $dispos ): void {
		global $wpdb;
		$valid = array_map( static fn( $d ) => (int) $d->id, Partie::dates( $partie_id ) );
		foreach ( $dispos as $date_id => $reponse ) {
			$date_id = (int) $date_id;
			if ( ! in_array( $date_id, $valid, true ) || ! isset( self::DISPOS[ $reponse ] ) ) {
				continue;
			}
			$wpdb->replace(
				self::t( 'disponibilites' ),
				array(
					'candidature_id' => $candidature_id,
					'date_id'        => $date_id,
					'reponse'        => $reponse,
				)
			);
		}
	}

	/**
	 * Totaux par date sur les candidatures actives.
	 *
	 * @return array<int,array{oui:int,peut_etre:int,non:int}>
	 */
	public static function dispo_totals( int $partie_id ): array {
		global $wpdb;
		$totals = array();
		foreach ( Partie::dates( $partie_id ) as $d ) {
			$totals[ (int) $d->id ] = array( 'oui' => 0, 'peut_etre' => 0, 'non' => 0 );
		}
		$in   = "'" . implode( "','", array_map( 'esc_sql', self::ACTIFS ) ) . "'";
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB
			$wpdb->prepare(
				'SELECT d.date_id, d.reponse, COUNT(*) AS n FROM ' . self::t( 'disponibilites' ) . ' d
				 JOIN ' . self::t( 'candidatures' ) . " c ON c.id = d.candidature_id
				 WHERE c.partie_id = %d AND c.statut IN ($in)
				 GROUP BY d.date_id, d.reponse",
				$partie_id
			)
		);
		foreach ( $rows as $r ) {
			if ( isset( $totals[ (int) $r->date_id ][ $r->reponse ] ) ) {
				$totals[ (int) $r->date_id ][ $r->reponse ] = (int) $r->n;
			}
		}
		return $totals;
	}

	/** Meilleure date : max de "oui", puis de "peut-être". */
	public static function best_date( int $partie_id ): ?int {
		$best = null;
		$key  = array( -1, -1 );
		foreach ( self::dispo_totals( $partie_id ) as $date_id => $t ) {
			$k = array( $t['oui'], $t['peut_etre'] );
			if ( $k > $key ) {
				$key  = $k;
				$best = $date_id;
			}
		}
		return $best;
	}

	/** Le joueur a-t-il déjà joué (retenu sur une partie jouée) ce scénario ? */
	public static function has_played_scenario( int $user_id, int $scenario_id, int $exclude_partie = 0 ): bool {
		foreach ( self::for_user( $user_id ) as $c ) {
			if ( (int) $c->partie_id === $exclude_partie || self::STATUT_RETENU !== $c->statut ) {
				continue;
			}
			if ( Partie::scenario_id( (int) $c->partie_id ) === $scenario_id && Partie::STATUT_JOUEE === Partie::statut( (int) $c->partie_id ) ) {
				return true;
			}
		}
		return false;
	}

	/** Nom à afficher pour une candidature (compte WP ou Discord seul). */
	public static function display_name( object $c ): string {
		if ( $c->user_id ) {
			return Util::user_name( (int) $c->user_id );
		}
		return $c->discord_nom ? $c->discord_nom . ' (Discord)' : __( 'Inconnu', 'murder-manager' );
	}
}

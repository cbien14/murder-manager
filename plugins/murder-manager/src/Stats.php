<?php
namespace MurderManager;

use MurderManager\HelloAsso\Adhesions;
use MurderManager\PostTypes\Partie;
use MurderManager\PostTypes\Scenario;
use MurderManager\Recruitment\Repository;

defined( 'ABSPATH' ) || exit;

/**
 * Statistiques de l'association : parties, joueur·ses, scénarios et MJ, par saison.
 * Une partie appartient à la saison de sa date de référence (date retenue, sinon première date proposée).
 */
final class Stats {

	public const TOUT = 'tout';

	/**
	 * Période désignée par une clé : année de début de saison (« 2026 » = saison 2026-2027) ou « tout ».
	 *
	 * @return array{cle:string,label:string,debut:?string,fin:?string}
	 */
	public static function periode( string $cle ): array {
		if ( self::TOUT === $cle || ! preg_match( '/^\d{4}$/', $cle ) ) {
			return array( 'cle' => self::TOUT, 'label' => 'Depuis toujours', 'debut' => null, 'fin' => null );
		}
		$debut = Adhesions::debut_saison( time() );
		$debut = $debut->setDate( (int) $cle, (int) $debut->format( 'm' ), (int) $debut->format( 'd' ) );
		return array(
			'cle'   => $cle,
			'label' => sprintf( 'Saison %d-%d', (int) $cle, (int) $cle + 1 ),
			'debut' => $debut->format( 'Y-m-d H:i:s' ),
			'fin'   => $debut->modify( '+1 year -1 second' )->format( 'Y-m-d H:i:s' ),
		);
	}

	/** Clé de la saison en cours. */
	public static function saison_courante(): string {
		return Adhesions::debut_saison( time() )->format( 'Y' );
	}

	/**
	 * Saisons proposées, de la plus récente à la plus ancienne partie datée.
	 *
	 * @return array<string,string> clé => libellé
	 */
	public static function saisons(): array {
		$annees = array( (int) self::saison_courante() );
		foreach ( array_filter( array_column( self::parties(), 'date' ) ) as $date ) {
			$annees[] = (int) Adhesions::debut_saison( strtotime( get_gmt_from_date( $date ) ) )->format( 'Y' );
		}
		$saisons = array();
		for ( $annee = max( $annees ); $annee >= min( $annees ); $annee-- ) {
			$saisons[ (string) $annee ] = self::periode( (string) $annee )['label'];
		}
		$saisons[ self::TOUT ] = 'Depuis toujours';
		return $saisons;
	}

	/**
	 * Toutes les parties hors brouillon, avec leur date de référence.
	 *
	 * @return array<int,array{id:int,statut:string,date:?string}>
	 */
	private static function parties(): array {
		$ids = get_posts(
			array(
				'post_type'      => Partie::TYPE,
				'post_status'    => array( 'publish', 'draft', 'pending', 'private', 'future' ),
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
			)
		);
		$parties = array();
		foreach ( array_map( 'intval', $ids ) as $id ) {
			$statut = Partie::statut( $id );
			if ( Partie::STATUT_BROUILLON === $statut ) {
				continue;
			}
			$parties[ $id ] = array( 'id' => $id, 'statut' => $statut, 'date' => Partie::date_reference( $id ) );
		}
		return $parties;
	}

	private static function dans( ?string $date, array $periode ): bool {
		if ( null === $periode['debut'] ) {
			return true;
		}
		return null !== $date && $date >= $periode['debut'] && $date <= $periode['fin'];
	}

	/**
	 * Candidatures des parties données.
	 *
	 * @param int[] $ids
	 * @return object[] partie_id, user_id, discord_id, discord_nom, statut
	 */
	private static function candidatures( array $ids ): array {
		global $wpdb;
		if ( ! $ids ) {
			return array();
		}
		$table = Schema::table( 'candidatures' );
		$in    = implode( ',', array_map( 'intval', $ids ) );
		return $wpdb->get_results( "SELECT partie_id, user_id, discord_id, discord_nom, statut FROM $table WHERE partie_id IN ($in)" ); // phpcs:ignore WordPress.DB
	}

	/** Identité d'une personne : compte du site, sinon compte Discord non relié. */
	private static function cle_personne( object $c ): ?string {
		if ( (int) $c->user_id ) {
			return 'u' . (int) $c->user_id;
		}
		return $c->discord_id ? 'd' . $c->discord_id : null;
	}

	/**
	 * Toutes les statistiques de la période.
	 *
	 * @return array<string,mixed>
	 */
	public static function calculer( array $periode ): array {
		$toutes  = self::parties();
		$parties = array_filter( $toutes, static fn( $p ) => self::dans( $p['date'], $periode ) );
		$jouees  = array_filter( $parties, static fn( $p ) => Partie::STATUT_JOUEE === $p['statut'] );

		// Parties.
		$par_mois = array();
		$origine  = array( 'site' => 0, 'discord' => 0 );
		foreach ( $parties as $p ) {
			$origine[ 'discord' === get_post_meta( $p['id'], 'source', true ) ? 'discord' : 'site' ]++;
		}
		foreach ( $jouees as $p ) {
			if ( $p['date'] ) {
				$mois              = substr( $p['date'], 0, 7 );
				$par_mois[ $mois ] = ( $par_mois[ $mois ] ?? 0 ) + 1;
			}
		}
		ksort( $par_mois );
		$annulees = count( array_filter( $parties, static fn( $p ) => Partie::STATUT_ANNULEE === $p['statut'] ) );

		// Candidatures et joueur·ses.
		$candidatures = self::candidatures( array_keys( $parties ) );
		$par_statut   = array_fill_keys( array_keys( Repository::STATUTS ), 0 );
		$retenus_par  = array();
		$joueurs      = array();
		foreach ( $candidatures as $c ) {
			$par_statut[ $c->statut ] = ( $par_statut[ $c->statut ] ?? 0 ) + 1;
			if ( Repository::STATUT_RETENU !== $c->statut || ! isset( $jouees[ (int) $c->partie_id ] ) ) {
				continue;
			}
			$retenus_par[ (int) $c->partie_id ] = ( $retenus_par[ (int) $c->partie_id ] ?? 0 ) + 1;
			$cle                                = self::cle_personne( $c );
			if ( null === $cle ) {
				continue;
			}
			$joueurs[ $cle ] ??= array( 'nom' => Repository::display_name( $c ), 'user_id' => (int) $c->user_id, 'parties' => 0 );
			$joueurs[ $cle ]['parties']++;
		}

		$taux = array();
		foreach ( $jouees as $p ) {
			$taux[] = min( 1, ( $retenus_par[ $p['id'] ] ?? 0 ) / max( 1, Partie::places_max( $p['id'] ) ) );
		}

		// Nouveaux : première partie jouée (depuis toujours) dans la période.
		$nouveaux = 0;
		if ( null !== $periode['debut'] && $joueurs ) {
			$anterieures = array_keys( array_filter( $toutes, static fn( $p ) => Partie::STATUT_JOUEE === $p['statut'] && $p['date'] && $p['date'] < $periode['debut'] ) );
			$deja        = array();
			foreach ( self::candidatures( $anterieures ) as $c ) {
				if ( Repository::STATUT_RETENU === $c->statut && null !== self::cle_personne( $c ) ) {
					$deja[ self::cle_personne( $c ) ] = true;
				}
			}
			$nouveaux = count( array_diff_key( $joueurs, $deja ) );
		} else {
			$nouveaux = count( $joueurs );
		}

		$adherents = count( array_filter( $joueurs, static fn( $j ) => $j['user_id'] && Membership::is_adherent( $j['user_id'] ) ) );
		uasort( $joueurs, static fn( $a, $b ) => array( $b['parties'], $a['nom'] ) <=> array( $a['parties'], $b['nom'] ) );

		// Scénarios et MJ.
		$scenarios = array();
		$types     = array();
		$mjs       = array();
		foreach ( $parties as $p ) {
			$jouee = Partie::STATUT_JOUEE === $p['statut'];
			if ( Partie::STATUT_ANNULEE === $p['statut'] ) {
				continue;
			}
			if ( $jouee ) {
				$sid               = Partie::scenario_id( $p['id'] );
				$scenarios[ $sid ] = ( $scenarios[ $sid ] ?? 0 ) + 1;
				$type              = Scenario::type_jeu( $sid );
				$types[ $type ]    = ( $types[ $type ] ?? 0 ) + 1;
			}
			foreach ( Partie::all_mj_ids( $p['id'] ) as $mj ) {
				$mjs[ $mj ] ??= array( 'jouees' => 0, 'a_venir' => 0 );
				$mjs[ $mj ][ $jouee ? 'jouees' : 'a_venir' ]++;
			}
		}
		arsort( $scenarios );
		arsort( $types );
		uasort( $mjs, static fn( $a, $b ) => array( $b['jouees'], $b['a_venir'] ) <=> array( $a['jouees'], $a['a_venir'] ) );

		return array(
			'parties'      => array(
				'jouees'   => count( $jouees ),
				'annulees' => $annulees,
				'a_venir'  => count( $parties ) - count( $jouees ) - $annulees,
				'par_mois' => $par_mois,
				'origine'  => $origine,
				'types'    => $types,
			),
			'remplissage'  => $taux ? array_sum( $taux ) / count( $taux ) : null,
			'joueurs'      => array(
				'total'     => count( $joueurs ),
				'nouveaux'  => $nouveaux,
				'adherents' => $adherents,
				'top'       => array_slice( array_values( $joueurs ), 0, 10 ),
			),
			'candidatures' => $par_statut,
			'scenarios'    => $scenarios,
			'jamais_joues' => self::jamais_joues( $toutes ),
			'mjs'          => $mjs,
		);
	}

	/**
	 * Scénarios publiés qui n'ont jamais été joués, toutes périodes confondues.
	 *
	 * @return int[]
	 */
	private static function jamais_joues( array $toutes ): array {
		$joues = array();
		foreach ( $toutes as $p ) {
			if ( Partie::STATUT_JOUEE === $p['statut'] ) {
				$joues[ Partie::scenario_id( $p['id'] ) ] = true;
			}
		}
		$ids = get_posts(
			array(
				'post_type'      => Scenario::TYPE,
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'orderby'        => 'title',
				'order'          => 'ASC',
				'no_found_rows'  => true,
			)
		);
		return array_values( array_filter( array_map( 'intval', $ids ), static fn( $id ) => ! isset( $joues[ $id ] ) ) );
	}
}

<?php
namespace MurderManager\Casting;

use MurderManager\Forms\FormSchema;
use MurderManager\Forms\Questionnaire;
use MurderManager\Front\Pages;
use MurderManager\Mail;
use MurderManager\PostTypes\Partie;
use MurderManager\PostTypes\Scenario;
use MurderManager\Recruitment\Repository;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Attribution des personnages aux joueurs retenus.
 */
final class Service {

	/** @return int[] ids des personnages du scénario de la partie */
	public static function personnages( int $partie_id ): array {
		return array_map( static fn( $p ) => (int) $p->ID, Scenario::personnages( Partie::scenario_id( $partie_id ) ) );
	}

	/** Vœux d'une candidature : ['choix' => int[], 'eviter' => int[]]. */
	public static function voeux( int $partie_id, int $candidature_id ): array {
		$field = FormSchema::voeux_field( FormSchema::for_partie( $partie_id ) );
		$resp  = FormSchema::responses( $candidature_id );
		$v     = $field ? ( $resp[ $field['id'] ] ?? null ) : null;
		return array(
			'choix'  => array_map( 'intval', (array) ( $v['choix'] ?? array() ) ),
			'eviter' => array_map( 'intval', (array) ( $v['eviter'] ?? array() ) ),
		);
	}

	/**
	 * Rang du personnage dans les vœux du joueur : 1..n, 'evite', ou null.
	 *
	 * @return int|string|null
	 */
	public static function rang( array $voeux, int $personnage_id ) {
		$i = array_search( $personnage_id, $voeux['choix'], true );
		if ( false !== $i ) {
			return $i + 1;
		}
		return in_array( $personnage_id, $voeux['eviter'], true ) ? 'evite' : null;
	}

	/**
	 * Enregistre la distribution. $map : candidature_id => personnage_id (0 = aucun).
	 */
	public static function assign( int $partie_id, array $map ): bool|WP_Error {
		$valid   = self::personnages( $partie_id );
		$retenus = array();
		foreach ( Repository::for_partie( $partie_id, array( Repository::STATUT_RETENU ) ) as $c ) {
			$retenus[ (int) $c->id ] = $c;
		}
		$used = array();
		foreach ( $map as $cid => $pid ) {
			$cid = (int) $cid;
			$pid = (int) $pid;
			if ( ! isset( $retenus[ $cid ] ) ) {
				return new WP_Error( 'mm_cast', 'Seul·es les joueureuses retenu·es peuvent recevoir un personnage.' );
			}
			if ( ! $pid ) {
				continue;
			}
			if ( ! in_array( $pid, $valid, true ) ) {
				return new WP_Error( 'mm_cast', 'Ce personnage n\'appartient pas au scénario.' );
			}
			if ( in_array( $pid, $used, true ) ) {
				return new WP_Error( 'mm_cast', sprintf( '« %s » est attribué à plusieurs joueureuses.', get_the_title( $pid ) ) );
			}
			$used[] = $pid;
		}
		foreach ( $map as $cid => $pid ) {
			Repository::update( (int) $cid, array( 'personnage_id' => (int) $pid ?: null ) );
		}
		do_action( 'mm_casting_saved', $partie_id );
		return true;
	}

	/**
	 * Proposition automatique : attribue d'abord les 1ers choix non disputés, puis 2e, etc.
	 * En cas d'égalité, la candidature la plus ancienne gagne. Ne touche pas aux attributions existantes.
	 *
	 * @return array<int,int> candidature_id => personnage_id
	 */
	public static function suggest( int $partie_id ): array {
		$retenus = Repository::for_partie( $partie_id, array( Repository::STATUT_RETENU ) );
		$map     = array();
		$taken   = array();
		foreach ( $retenus as $c ) {
			$map[ (int) $c->id ] = (int) $c->personnage_id;
			if ( $c->personnage_id ) {
				$taken[] = (int) $c->personnage_id;
			}
		}
		$voeux = array();
		foreach ( $retenus as $c ) {
			$voeux[ (int) $c->id ] = self::voeux( $partie_id, (int) $c->id );
		}
		$max_rank = max( array_merge( array( 0 ), array_map( static fn( $v ) => count( $v['choix'] ), $voeux ) ) );

		for ( $rank = 0; $rank < $max_rank; $rank++ ) {
			foreach ( $retenus as $c ) {
				$cid = (int) $c->id;
				if ( $map[ $cid ] ) {
					continue;
				}
				$wish = $voeux[ $cid ]['choix'][ $rank ] ?? 0;
				if ( $wish && ! in_array( $wish, $taken, true ) ) {
					$map[ $cid ] = $wish;
					$taken[]     = $wish;
				}
			}
		}

		// Les joueurs restants reçoivent un personnage libre qu'ils n'ont pas demandé à éviter.
		$libres = array_values( array_diff( self::personnages( $partie_id ), $taken ) );
		foreach ( $map as $cid => $pid ) {
			if ( $pid ) {
				continue;
			}
			foreach ( $libres as $k => $libre ) {
				if ( ! in_array( $libre, $voeux[ $cid ]['eviter'], true ) ) {
					$map[ $cid ] = $libre;
					unset( $libres[ $k ] );
					break;
				}
			}
		}
		return $map;
	}

	/** @return object[] joueurs retenus qui n'ont pas encore répondu au questionnaire */
	public static function sans_reponse( int $partie_id ): array {
		return array_values( array_filter( Repository::for_partie( $partie_id, array( Repository::STATUT_RETENU ) ), static fn( $c ) => ! Questionnaire::is_filled( (int) $c->id ) ) );
	}

	/** @return int nombre de rappels envoyés */
	public static function rappeler( int $partie_id ): int {
		return Mail::to_users(
			array_map( static fn( $c ) => (int) $c->user_id, self::sans_reponse( $partie_id ) ),
			'Rappel : ton questionnaire de casting pour ' . get_the_title( $partie_id ),
			sprintf( '<p>Les MJ de <em>%s</em> préparent le casting : il leur manque tes réponses au questionnaire.</p>', esc_html( get_the_title( $partie_id ) ) )
				. Mail::link( Pages::espace_url( $partie_id ) . '#mm-questionnaire', 'Remplir le questionnaire' )
		);
	}

	/**
	 * Valide et publie le casting : chaque joueur voit son personnage dans son espace.
	 */
	public static function publish( int $partie_id ): bool|WP_Error {
		$retenus = Repository::for_partie( $partie_id, array( Repository::STATUT_RETENU ) );
		if ( ! $retenus ) {
			return new WP_Error( 'mm_cast', 'Aucun·e joueureuse retenu·e.' );
		}
		foreach ( $retenus as $c ) {
			if ( ! $c->personnage_id ) {
				return new WP_Error( 'mm_cast', sprintf( '%s n\'a pas encore de personnage.', Repository::display_name( $c ) ) );
			}
		}
		update_post_meta( $partie_id, 'casting_publie', 1 );
		if ( in_array( Partie::statut( $partie_id ), array( Partie::STATUT_APPEL, Partie::STATUT_DATE_FIGEE, Partie::STATUT_BROUILLON ), true ) ) {
			Partie::set_statut( $partie_id, Partie::STATUT_CASTING );
		}
		do_action( 'mm_casting_published', $partie_id );
		return true;
	}
}

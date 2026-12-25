<?php
namespace MurderManager\Forms;

use MurderManager\PostTypes\Partie;
use MurderManager\Recruitment\Repository;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Questionnaire de casting, modifiable tant que le casting n'est pas publié. Selon le choix des MJ, il est rempli
 * par les joueureuses retenu·es (après la sélection) ou par tou·tes les candidat·es (dans le formulaire de candidature).
 */
final class Questionnaire {

	/**
	 * Questions posées au joueur. Les vœux, qui listent les personnages, sont retirés si les MJ les gardent masqués.
	 */
	public static function schema( int $partie_id, ?object $candidature = null ): array {
		$schema    = FormSchema::for_partie( $partie_id );
		$visibilite = Partie::persos_visibilite( $partie_id );
		// Personnages réservés aux retenu·es : pas de vœux pour un·e simple candidat·e.
		$sans_voeux = Partie::PERSOS_MASQUES === $visibilite
			|| ( Partie::PERSOS_RETENUS === $visibilite && $candidature && Repository::STATUT_RETENU !== $candidature->statut );
		if ( $sans_voeux ) {
			$schema = array_filter( $schema, static fn( $f ) => 'voeux' !== $f['type'] );
		}
		return array_values( $schema );
	}

	/** Questions posées dans le formulaire de candidature (vide si le questionnaire vient après la sélection). */
	public static function schema_candidature( int $partie_id, ?object $candidature = null ): array {
		if ( ! Partie::questionnaire_a_la_candidature( $partie_id ) ) {
			return array();
		}
		$c = $candidature ?? (object) array( 'statut' => Repository::STATUT_CANDIDAT );
		return self::schema( $partie_id, $c );
	}

	public static function can_fill( int $partie_id, int $user_id ): bool|WP_Error {
		$c = $user_id ? Repository::find( $partie_id, $user_id ) : null;
		$a_la_candidature = Partie::questionnaire_a_la_candidature( $partie_id );
		if ( ! $c || ! in_array( $c->statut, $a_la_candidature ? Repository::ACTIFS : array( Repository::STATUT_RETENU ), true ) ) {
			return new WP_Error( 'mm_questionnaire', $a_la_candidature ? 'Le questionnaire de casting est réservé aux candidat·es de la partie.' : 'Le questionnaire de casting est réservé aux joueureuses retenu·es par les MJ.' );
		}
		if ( Partie::casting_publie( $partie_id ) || in_array( Partie::statut( $partie_id ), array( Partie::STATUT_JOUEE, Partie::STATUT_ANNULEE ), true ) ) {
			return new WP_Error( 'mm_questionnaire', 'Le casting est déjà fait : le questionnaire n\'est plus modifiable.' );
		}
		if ( ! self::schema( $partie_id, $c ) ) {
			return new WP_Error( 'mm_questionnaire', 'Il n\'y a pas de questionnaire pour cette partie.' );
		}
		return true;
	}

	/**
	 * Candidature avec le questionnaire (si les MJ le demandent dès la candidature) : les réponses sont validées
	 * avant d'enregistrer la candidature, puis enregistrées avec elle.
	 *
	 * @param array $input réponses brutes indexées par id de champ
	 */
	public static function candidater( int $partie_id, int $user_id, array $dispos, string $commentaire, array $input ): int|WP_Error {
		$existante = $user_id ? Repository::find( $partie_id, $user_id ) : null;
		$actif     = $existante && in_array( $existante->statut, Repository::ACTIFS, true ) ? $existante : null;
		$schema    = self::schema_candidature( $partie_id, $actif );
		$clean     = array();
		if ( $schema ) {
			$clean = Validator::validate( $schema, $input, $partie_id );
			if ( is_wp_error( $clean ) ) {
				return $clean;
			}
		}
		$id = \MurderManager\Recruitment\Service::apply( $partie_id, $user_id, $dispos, $commentaire );
		if ( is_wp_error( $id ) || ! $schema ) {
			return $id;
		}
		FormSchema::save_responses( $id, $clean + FormSchema::responses( $id ) );
		do_action( 'mm_questionnaire_saved', $id, $partie_id );
		return $id;
	}

	/** Rempli, ou rien à remplir. */
	public static function is_filled( int $candidature_id ): bool {
		$c = Repository::get( $candidature_id );
		if ( ! $c ) {
			return false;
		}
		$schema = self::schema( (int) $c->partie_id, $c );
		$resp   = FormSchema::responses( $candidature_id );
		if ( ! $resp ) {
			return ! $schema;
		}
		// Retenu·e après s'être inscrit·e : les vœux de personnages lui sont maintenant demandés.
		foreach ( $schema as $f ) {
			if ( 'voeux' === $f['type'] && ! isset( $resp[ $f['id'] ] ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Valide et enregistre les réponses d'un joueur retenu.
	 *
	 * @param array $input réponses brutes indexées par id de champ
	 */
	public static function save( int $partie_id, int $user_id, array $input ): bool|WP_Error {
		$check = self::can_fill( $partie_id, $user_id );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		$c     = Repository::find( $partie_id, $user_id );
		$clean = Validator::validate( self::schema( $partie_id, $c ), $input, $partie_id );
		if ( is_wp_error( $clean ) ) {
			return $clean;
		}
		// Conserve les réponses aux questions qui ne sont plus posées (ex. vœux masqués entre-temps).
		FormSchema::save_responses( (int) $c->id, $clean + FormSchema::responses( (int) $c->id ) );
		/**
		 * Questionnaire de casting enregistré.
		 */
		do_action( 'mm_questionnaire_saved', (int) $c->id, $partie_id );
		return true;
	}
}

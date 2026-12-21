<?php
namespace MurderManager\Forms;

use MurderManager\PostTypes\Partie;
use MurderManager\Recruitment\Repository;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Questionnaire de casting : rempli uniquement par les joueurs retenus par les MJ,
 * tant que le casting n'est pas publié.
 */
final class Questionnaire {

	/**
	 * Questions posées au joueur. Les vœux, qui listent les personnages, sont retirés si les MJ les gardent masqués.
	 */
	public static function schema( int $partie_id ): array {
		$schema = FormSchema::for_partie( $partie_id );
		if ( Partie::PERSOS_MASQUES === Partie::persos_visibilite( $partie_id ) ) {
			$schema = array_filter( $schema, static fn( $f ) => 'voeux' !== $f['type'] );
		}
		return array_values( $schema );
	}

	public static function can_fill( int $partie_id, int $user_id ): bool|WP_Error {
		$c = $user_id ? Repository::find( $partie_id, $user_id ) : null;
		if ( ! $c || Repository::STATUT_RETENU !== $c->statut ) {
			return new WP_Error( 'mm_questionnaire', 'Le questionnaire de casting est réservé aux joueureuses retenu·es par les MJ.' );
		}
		if ( Partie::casting_publie( $partie_id ) || in_array( Partie::statut( $partie_id ), array( Partie::STATUT_JOUEE, Partie::STATUT_ANNULEE ), true ) ) {
			return new WP_Error( 'mm_questionnaire', 'Le casting est déjà fait : le questionnaire n\'est plus modifiable.' );
		}
		if ( ! self::schema( $partie_id ) ) {
			return new WP_Error( 'mm_questionnaire', 'Il n\'y a pas de questionnaire pour cette partie.' );
		}
		return true;
	}

	/** Rempli, ou rien à remplir. */
	public static function is_filled( int $candidature_id ): bool {
		if ( FormSchema::responses( $candidature_id ) ) {
			return true;
		}
		$c = Repository::get( $candidature_id );
		return $c && ! self::schema( (int) $c->partie_id );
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
		$clean = Validator::validate( self::schema( $partie_id ), $input, $partie_id );
		if ( is_wp_error( $clean ) ) {
			return $clean;
		}
		$c = Repository::find( $partie_id, $user_id );
		// Conserve les réponses aux questions qui ne sont plus posées (ex. vœux masqués entre-temps).
		FormSchema::save_responses( (int) $c->id, $clean + FormSchema::responses( (int) $c->id ) );
		/**
		 * Questionnaire de casting enregistré.
		 */
		do_action( 'mm_questionnaire_saved', (int) $c->id, $partie_id );
		return true;
	}
}

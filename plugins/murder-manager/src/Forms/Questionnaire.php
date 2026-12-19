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

	public static function can_fill( int $partie_id, int $user_id ): bool|WP_Error {
		$c = $user_id ? Repository::find( $partie_id, $user_id ) : null;
		if ( ! $c || Repository::STATUT_RETENU !== $c->statut ) {
			return new WP_Error( 'mm_questionnaire', 'Le questionnaire de casting est réservé aux joueurs retenus par les MJ.' );
		}
		if ( Partie::casting_publie( $partie_id ) || in_array( Partie::statut( $partie_id ), array( Partie::STATUT_JOUEE, Partie::STATUT_ANNULEE ), true ) ) {
			return new WP_Error( 'mm_questionnaire', 'Le casting est déjà fait : le questionnaire n\'est plus modifiable.' );
		}
		return true;
	}

	public static function is_filled( int $candidature_id ): bool {
		return (bool) FormSchema::responses( $candidature_id );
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
		$clean = Validator::validate( FormSchema::for_partie( $partie_id ), $input, $partie_id );
		if ( is_wp_error( $clean ) ) {
			return $clean;
		}
		$c = Repository::find( $partie_id, $user_id );
		FormSchema::save_responses( (int) $c->id, $clean );
		/**
		 * Questionnaire de casting enregistré.
		 */
		do_action( 'mm_questionnaire_saved', (int) $c->id, $partie_id );
		return true;
	}
}

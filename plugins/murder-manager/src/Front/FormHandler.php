<?php
namespace MurderManager\Front;

use MurderManager\Recruitment\Repository;
use MurderManager\Recruitment\Service;

defined( 'ABSPATH' ) || exit;

/**
 * Traitement des formulaires front (candidature, désistement).
 */
final class FormHandler {

	public static function register(): void {
		add_action( 'admin_post_mm_apply', array( self::class, 'apply' ) );
		add_action( 'admin_post_nopriv_mm_apply', array( self::class, 'login_redirect' ) );
		add_action( 'admin_post_mm_withdraw', array( self::class, 'withdraw' ) );
	}

	public static function login_redirect(): void {
		$partie_id = absint( $_POST['partie'] ?? 0 );
		wp_safe_redirect( wp_login_url( $partie_id ? get_permalink( $partie_id ) : home_url() ) );
		exit;
	}

	private static function back( int $partie_id ): void {
		wp_safe_redirect( get_permalink( $partie_id ) . '#mm-candidature' );
		exit;
	}

	public static function apply(): void {
		$partie_id = absint( $_POST['partie'] ?? 0 );
		check_admin_referer( 'mm_apply_' . $partie_id );
		$user_id = get_current_user_id();

		$dispos = array();
		foreach ( (array) ( $_POST['dispo'] ?? array() ) as $date_id => $reponse ) {
			$dispos[ absint( $date_id ) ] = sanitize_key( $reponse );
		}
		$commentaire = sanitize_textarea_field( wp_unslash( $_POST['commentaire'] ?? '' ) );

		/**
		 * Validation supplémentaire avant enregistrement (ex. formulaire de casting).
		 *
		 * @param true|\WP_Error $valid
		 * @param int            $partie_id
		 * @param array          $post données POST brutes (non échappées)
		 */
		$valid = apply_filters( 'mm_candidature_validate', true, $partie_id, wp_unslash( $_POST ) );
		if ( is_wp_error( $valid ) ) {
			Templates::flash( $valid->get_error_message(), 'error' );
			self::back( $partie_id );
		}

		$existing = Repository::find( $partie_id, $user_id );
		$result   = Service::apply( $partie_id, $user_id, $dispos, $commentaire );
		if ( is_wp_error( $result ) ) {
			Templates::flash( $result->get_error_message(), 'error' );
		} else {
			/**
			 * Après enregistrement d'une candidature depuis le formulaire front.
			 */
			do_action( 'mm_candidature_form_submitted', $result, $partie_id, wp_unslash( $_POST ) );
			Templates::flash( $existing && in_array( $existing->statut, Repository::ACTIFS, true ) ? 'Ta candidature a été mise à jour.' : 'Ta candidature est enregistrée ! Les MJ reviendront vers toi.' );
		}
		self::back( $partie_id );
	}

	public static function withdraw(): void {
		$partie_id = absint( $_POST['partie'] ?? 0 );
		check_admin_referer( 'mm_withdraw_' . $partie_id );
		$result = Service::withdraw( $partie_id, get_current_user_id() );
		Templates::flash( is_wp_error( $result ) ? $result->get_error_message() : 'Ta candidature a été retirée.', is_wp_error( $result ) ? 'error' : 'ok' );
		self::back( $partie_id );
	}
}

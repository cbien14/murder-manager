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
		add_action( 'admin_post_mm_questionnaire', array( self::class, 'questionnaire' ) );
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

		$existing = Repository::find( $partie_id, $user_id );
		$result   = \MurderManager\Forms\Questionnaire::candidater( $partie_id, $user_id, $dispos, $commentaire, (array) wp_unslash( $_POST['mm_form'] ?? array() ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- validé par le schéma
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

	/** Questionnaire de casting d'un joueur retenu. */
	public static function questionnaire(): void {
		$partie_id = absint( $_POST['partie'] ?? 0 );
		check_admin_referer( 'mm_questionnaire_' . $partie_id );
		$result = \MurderManager\Forms\Questionnaire::save( $partie_id, get_current_user_id(), (array) wp_unslash( $_POST['mm_form'] ?? array() ) );
		Templates::flash( is_wp_error( $result ) ? $result->get_error_message() : 'Merci ! Tes réponses ont été transmises aux MJ.', is_wp_error( $result ) ? 'error' : 'ok' );
		$redirect = wp_validate_redirect( esc_url_raw( wp_unslash( $_POST['redirect'] ?? '' ) ), Pages::espace_url( $partie_id ) );
		wp_safe_redirect( $redirect . '#mm-questionnaire' );
		exit;
	}
}

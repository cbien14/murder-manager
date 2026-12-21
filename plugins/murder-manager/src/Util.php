<?php
namespace MurderManager;

defined( 'ABSPATH' ) || exit;

final class Util {

	public const RECHERCHES_PAR_HEURE = 30;


	/** Date/heure courante au format MySQL, fuseau du site. */
	public static function now(): string {
		return current_time( 'mysql' );
	}

	/** Formate une date MySQL (fuseau du site) pour l'affichage. */
	public static function format_datetime( ?string $mysql, string $format = '' ): string {
		if ( ! $mysql ) {
			return '';
		}
		$format = $format ?: 'l j F Y \à H\hi';
		$date   = date_create_immutable( $mysql, wp_timezone() );
		return $date ? wp_date( $format, $date->getTimestamp() ) : '';
	}

	/** Convertit une valeur de champ datetime-local (Y-m-d\TH:i) en datetime MySQL. */
	public static function input_to_mysql( ?string $value ): ?string {
		$value = trim( (string) $value );
		if ( '' === $value ) {
			return null;
		}
		$date = date_create_immutable( str_replace( 'T', ' ', $value ), wp_timezone() );
		return $date ? $date->format( 'Y-m-d H:i:s' ) : null;
	}

	/** Convertit un datetime MySQL en valeur de champ datetime-local. */
	public static function mysql_to_input( ?string $mysql ): string {
		return $mysql ? str_replace( ' ', 'T', substr( $mysql, 0, 16 ) ) : '';
	}

	public static function timestamp( ?string $mysql ): int {
		if ( ! $mysql ) {
			return 0;
		}
		$date = date_create_immutable( $mysql, wp_timezone() );
		return $date ? $date->getTimestamp() : 0;
	}

	public static function user_name( int $user_id ): string {
		$user = get_userdata( $user_id );
		return $user ? $user->display_name : __( '(compte supprimé)', 'murder-manager' );
	}

	/**
	 * Texte écrit par un membre et affiché par WordPress : HTML courant seulement, ni bloc ni shortcode exécutable.
	 */
	public static function texte( string $html ): string {
		do {
			$avant = $html;
			$html  = (string) preg_replace( '/<!--.*?(?:-->|$)/s', '', $html );
		} while ( $avant !== $html );
		return str_replace( '[', '&#91;', trim( wp_kses_post( $html ) ) );
	}

	/** Inverse de texte(), pour réafficher dans un champ de saisie. */
	public static function texte_input( string $html ): string {
		return str_replace( '&#91;', '[', (string) preg_replace( '/<!--.*?-->\s*/s', '', $html ) );
	}

	/**
	 * Retrouve un membre par son nom affiché exact, son identifiant ou son e-mail, sans jamais lister les membres.
	 */
	public static function find_member( string $saisie ): int|\WP_Error {
		$saisie = trim( $saisie );
		// Au plus 30 recherches par heure et par membre : sinon on pourrait tester une liste d'e-mails.
		$uid = get_current_user_id();
		if ( $uid && ! Roles::is_admin( $uid ) ) {
			$cle = 'mm_recherches_' . $uid;
			$n   = (int) get_transient( $cle );
			if ( $n >= self::RECHERCHES_PAR_HEURE ) {
				return new \WP_Error( 'mm_membre', 'Trop de recherches de membres : réessaie dans une heure.' );
			}
			set_transient( $cle, $n + 1, HOUR_IN_SECONDS );
		}
		$user   = '' === $saisie ? false : ( get_user_by( 'email', $saisie ) ?: get_user_by( 'login', $saisie ) );
		if ( $user ) {
			return (int) $user->ID;
		}
		global $wpdb;
		$ids = '' === $saisie ? array() : $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM $wpdb->users WHERE display_name = %s LIMIT 2", $saisie ) ); // phpcs:ignore WordPress.DB
		if ( 1 === count( $ids ) ) {
			return (int) $ids[0];
		}
		return new \WP_Error( 'mm_membre', $ids ? 'Plusieurs membres portent ce nom : utilise son adresse e-mail.' : 'Aucun membre trouvé : vérifie le nom exact ou l\'adresse e-mail.' );
	}

	/** Liste "a, b et c". */
	public static function human_list( array $items ): string {
		$items = array_values( array_filter( $items, 'strlen' ) );
		if ( count( $items ) < 2 ) {
			return implode( '', $items );
		}
		$last = array_pop( $items );
		return implode( ', ', $items ) . ' et ' . $last;
	}
}

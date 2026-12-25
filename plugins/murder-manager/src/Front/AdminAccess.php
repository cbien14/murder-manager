<?php
namespace MurderManager\Front;

use MurderManager\Roles;
use MurderManager\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Les simples membres n'utilisent pas l'admin WordPress : ils sont ramenés vers « Mon espace ».
 * Seuls les points d'entrée des formulaires leur restent ouverts ; leur profil se modifie dans « Mon profil ».
 * Toute personne ayant un autre rôle sur le site garde son accès.
 */
final class AdminAccess {

	public static function register(): void {
		add_action( 'admin_init', array( self::class, 'redirect' ), 1 );
		// WordPress refuse certaines pages avant admin_init : même redirection plutôt qu'une page d'erreur.
		add_action( 'admin_page_access_denied', array( self::class, 'redirect' ) );
		add_filter( 'show_admin_bar', array( self::class, 'admin_bar' ) );
		add_filter( 'login_redirect', array( self::class, 'login_redirect' ), 10, 3 );
	}

	public static function is_simple_member( int $user_id ): bool {
		$user = $user_id ? get_userdata( $user_id ) : false;
		if ( ! $user || $user->has_cap( 'edit_posts' ) || $user->has_cap( 'mm_organize' ) ) {
			return false;
		}
		return ! array_diff( (array) $user->roles, array( 'subscriber', Roles::ROLE_ADHERENT, (string) Settings::get( 'adherent_role' ) ) );
	}

	/** Pages de wp-admin laissées aux simples membres. */
	public static function page_allowed( string $page ): bool {
		return in_array( $page, array( 'admin-post.php', 'admin-ajax.php' ), true );
	}

	public static function redirect(): void {
		global $pagenow;
		if ( self::is_simple_member( get_current_user_id() ) && ! self::page_allowed( (string) $pagenow ) ) {
			wp_safe_redirect( in_array( (string) $pagenow, array( 'profile.php', 'user-edit.php' ), true ) ? Profil::url() : Pages::espace_url() );
			exit;
		}
	}

	public static function admin_bar( $show ) {
		return self::is_simple_member( get_current_user_id() ) ? false : $show;
	}

	/** Après connexion sans destination précise : Mon espace. */
	public static function login_redirect( $redirect, $requested, $user ) {
		if ( $user instanceof \WP_User && self::is_simple_member( $user->ID ) && in_array( untrailingslashit( (string) $requested ), array( '', untrailingslashit( admin_url() ), 'wp-admin' ), true ) ) {
			return Pages::espace_url();
		}
		return $redirect;
	}
}

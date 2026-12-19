<?php
namespace MurderManager\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Menu "Murders" qui regroupe les types de contenu et les écrans du plugin.
 */
final class Menu {

	public const SLUG = 'mm';

	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ), 9 );
		add_action( 'admin_enqueue_scripts', array( self::class, 'assets' ) );
		add_action( 'admin_init', array( self::class, 'guard_partie_pages' ) );
	}

	/**
	 * Écrans liés à une partie (candidatures, casting, documents) : réservés à ses MJ.
	 * Vérifié avant tout affichage pour renvoyer un vrai 403.
	 */
	public static function guard_partie_pages(): void {
		$page = sanitize_key( $_GET['page'] ?? '' ); // phpcs:ignore WordPress.Security.NonceVerification
		if ( ! in_array( $page, array( CandidaturesPage::SLUG, CastingPage::SLUG, DocumentsPage::SLUG ), true ) ) {
			return;
		}
		$partie_id = absint( $_GET['partie'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification
		if ( ! $partie_id || \MurderManager\PostTypes\Partie::TYPE !== get_post_type( $partie_id ) ) {
			wp_die( 'Partie introuvable.', 'Murders', array( 'response' => 404 ) );
		}
		if ( ! \MurderManager\Roles::can_manage_partie( get_current_user_id(), $partie_id ) ) {
			wp_die( 'Vous n\'êtes pas MJ de cette partie.', 'Accès refusé', array( 'response' => 403 ) );
		}
	}

	public static function menu(): void {
		add_menu_page( 'Murders', 'Murders', 'mm_organize', self::SLUG, array( Dashboard::class, 'render' ), 'dashicons-search', 26 );
		add_submenu_page( self::SLUG, 'Tableau de bord', 'Tableau de bord', 'mm_organize', self::SLUG, array( Dashboard::class, 'render' ) );
	}

	public static function assets(): void {
		wp_enqueue_style( 'mm-admin', MM_URL . 'assets/css/admin.css', array(), MM_VERSION );
	}
}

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
	}

	public static function menu(): void {
		add_menu_page( 'Murders', 'Murders', 'mm_organize', self::SLUG, array( Dashboard::class, 'render' ), 'dashicons-search', 26 );
		add_submenu_page( self::SLUG, 'Tableau de bord', 'Tableau de bord', 'mm_organize', self::SLUG, array( Dashboard::class, 'render' ) );
	}

	public static function assets(): void {
		wp_enqueue_style( 'mm-admin', MM_URL . 'assets/css/admin.css', array(), MM_VERSION );
	}
}

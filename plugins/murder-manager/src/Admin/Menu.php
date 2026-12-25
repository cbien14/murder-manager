<?php
namespace MurderManager\Admin;

use MurderManager\PostTypes\Partie;
use MurderManager\PostTypes\Personnage;
use MurderManager\PostTypes\Scenario;

defined( 'ABSPATH' ) || exit;

/**
 * Menu "Murders" qui regroupe les types de contenu et les écrans du plugin.
 */
final class Menu {

	public const SLUG = 'mm';

	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ), 9 );
		add_action( 'admin_menu', array( self::class, 'creation_entries' ), 11 );
		add_action( 'admin_enqueue_scripts', array( self::class, 'assets' ) );
		add_action( 'admin_init', array( self::class, 'guard_partie_pages' ) );
	}

	/**
	 * Entrées « Ajouter » des types de contenu. Sans elles, WordPress peut refuser post-new.php :
	 * un type rangé dans un menu personnalisé retombe sur les droits des articles classiques.
	 */
	public static function creation_entries(): void {
		$hidden = array();
		foreach ( array( Partie::TYPE, Scenario::TYPE, Personnage::TYPE ) as $type ) {
			$object = get_post_type_object( $type );
			$slug   = 'post-new.php?post_type=' . $type;
			add_submenu_page( self::SLUG, $object->labels->add_new_item, $object->labels->add_new_item, $object->cap->create_posts, $slug );
			if ( Partie::TYPE !== $type ) {
				$hidden[] = $slug;
			}
		}
		// Seule « Organiser une partie » reste affichée ; le contrôle d'accès a déjà eu lieu à ce stade.
		add_action(
			'admin_head',
			static function () use ( $hidden ) {
				foreach ( $hidden as $slug ) {
					remove_submenu_page( self::SLUG, $slug );
				}
			}
		);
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
		add_action(
			'admin_menu',
			static function () {
				// Liste des types de jeu (Murder, JDR, GN…), modifiable par les admins.
				add_submenu_page( self::SLUG, 'Types de jeu', 'Types de jeu', 'mm_manage_all', 'edit-tags.php?taxonomy=' . Scenario::TAXONOMY_TYPE . '&post_type=' . Scenario::TYPE );
			},
			30
		);
	}

	public static function assets(): void {
		// Version suivie de la date du fichier : le navigateur recharge le CSS dès qu'il change.
		wp_enqueue_style( 'mm-admin', MM_URL . 'assets/css/admin.css', array(), MM_VERSION . '.' . filemtime( MM_DIR . 'assets/css/admin.css' ) );
	}
}

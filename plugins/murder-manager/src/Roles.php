<?php
namespace MurderManager;

defined( 'ABSPATH' ) || exit;

/**
 * Rôles et capacités.
 * - mm_organize : accès à l'organisation (scénarios, personnages, ses propres parties).
 * - mm_manage_all : gérer toutes les parties et les réglages (administrateurs).
 * Les parties ont leur propre capability_type : un MJ n'édite que ses parties
 * (auteur ou listé dans les MJ de la partie, voir map_meta_cap()).
 */
final class Roles {

	public const ROLE_MJ       = 'mm_mj';
	public const ROLE_ADHERENT = 'adherent';

	/** Capacités "primitives" du CPT mm_partie données au MJ (pas les *_others_*). */
	private const MJ_PARTIE_CAPS = array(
		'edit_mm_parties',
		'edit_published_mm_parties',
		'edit_private_mm_parties',
		'publish_mm_parties',
		'delete_mm_parties',
		'delete_published_mm_parties',
		'delete_private_mm_parties',
		'read_private_mm_parties',
	);

	private const ADMIN_EXTRA_CAPS = array(
		'edit_others_mm_parties',
		'delete_others_mm_parties',
		'mm_manage_all',
	);

	public static function install(): void {
		$mj_caps = array(
			'read'         => true,
			'upload_files' => true,
			'mm_organize'  => true,
		);
		foreach ( self::MJ_PARTIE_CAPS as $cap ) {
			$mj_caps[ $cap ] = true;
		}

		remove_role( self::ROLE_MJ );
		add_role( self::ROLE_MJ, 'MJ (murders)', $mj_caps );

		if ( ! get_role( self::ROLE_ADHERENT ) ) {
			add_role( self::ROLE_ADHERENT, 'Adhérent', array( 'read' => true ) );
		}

		$admin = get_role( 'administrator' );
		if ( $admin ) {
			foreach ( array_merge( array_keys( $mj_caps ), self::ADMIN_EXTRA_CAPS ) as $cap ) {
				$admin->add_cap( $cap );
			}
		}
	}

	public static function uninstall(): void {
		remove_role( self::ROLE_MJ );
		$admin = get_role( 'administrator' );
		if ( $admin ) {
			foreach ( array_merge( self::MJ_PARTIE_CAPS, self::ADMIN_EXTRA_CAPS, array( 'mm_organize' ) ) as $cap ) {
				$admin->remove_cap( $cap );
			}
		}
	}

	public static function register(): void {
		add_filter( 'map_meta_cap', array( self::class, 'map_meta_cap' ), 10, 4 );
	}

	/**
	 * Un co-MJ (listé dans mj_ids) a les mêmes droits que l'auteur de la partie.
	 */
	public static function map_meta_cap( array $caps, string $cap, int $user_id, array $args ): array {
		if ( ! in_array( $cap, array( 'edit_post', 'delete_post', 'read_post' ), true ) || empty( $args[0] ) ) {
			return $caps;
		}
		$post = get_post( (int) $args[0] );
		if ( ! $post || PostTypes\Partie::TYPE !== $post->post_type ) {
			return $caps;
		}
		if ( self::is_mj_of( $user_id, $post->ID ) ) {
			return 'delete_post' === $cap ? array( 'delete_mm_parties' ) : array( 'edit_mm_parties' );
		}
		return $caps;
	}

	/** L'utilisateur est-il MJ (auteur ou co-MJ) de cette partie ? */
	public static function is_mj_of( int $user_id, int $partie_id ): bool {
		if ( ! $user_id ) {
			return false;
		}
		$post = get_post( $partie_id );
		if ( ! $post ) {
			return false;
		}
		if ( (int) $post->post_author === $user_id && user_can( $user_id, 'mm_organize' ) ) {
			return true;
		}
		return in_array( $user_id, PostTypes\Partie::mj_ids( $partie_id ), true );
	}

	/** Peut gérer la partie (MJ de la partie ou admin). */
	public static function can_manage_partie( int $user_id, int $partie_id ): bool {
		return user_can( $user_id, 'mm_manage_all' ) || self::is_mj_of( $user_id, $partie_id );
	}
}

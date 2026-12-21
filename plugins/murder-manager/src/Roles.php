<?php
namespace MurderManager;

use MurderManager\PostTypes\Partie;
use MurderManager\PostTypes\Personnage;
use MurderManager\PostTypes\Scenario;

defined( 'ABSPATH' ) || exit;

/**
 * Droits.
 *
 * « MJ » n'est pas un rôle WordPress : c'est un lien entre un membre et UNE partie (il l'a proposée, ou il y est co-MJ).
 * Les membres n'ont donc aucune capacité WordPress particulière : le site vérifie les méthodes ci-dessous.
 * Seuls les administrateurs ont les capacités mm_*, qui ouvrent les écrans de l'admin.
 */
final class Roles {

	public const ROLE_ADHERENT = 'adherent';

	/** Ancien rôle MJ global, supprimé à la mise à jour. */
	private const ANCIEN_ROLE_MJ = 'mm_mj';
	private const VERSION        = '2';

	private const ADMIN_CAPS = array(
		'mm_organize',
		'mm_manage_all',
		'edit_mm_parties',
		'edit_published_mm_parties',
		'edit_private_mm_parties',
		'publish_mm_parties',
		'delete_mm_parties',
		'delete_published_mm_parties',
		'delete_private_mm_parties',
		'read_private_mm_parties',
		'edit_others_mm_parties',
		'delete_others_mm_parties',
	);

	public static function register(): void {
		add_action( 'init', array( self::class, 'maybe_upgrade' ), 5 );
	}

	public static function maybe_upgrade(): void {
		if ( self::VERSION !== get_option( 'mm_roles_version' ) ) {
			self::install();
		}
	}

	public static function install(): void {
		self::retirer_role_mj();
		if ( ! get_role( self::ROLE_ADHERENT ) ) {
			add_role( self::ROLE_ADHERENT, 'Adhérent·e', array( 'read' => true ) );
		}
		$admin = get_role( 'administrator' );
		if ( $admin ) {
			foreach ( self::ADMIN_CAPS as $cap ) {
				$admin->add_cap( $cap );
			}
		}
		update_option( 'mm_roles_version', self::VERSION );
	}

	/** Les anciens MJ redeviennent de simples membres ; ils restent MJ de leurs parties et auteurs de leurs scénarios. */
	private static function retirer_role_mj(): void {
		if ( ! get_role( self::ANCIEN_ROLE_MJ ) ) {
			return;
		}
		foreach ( get_users( array( 'role' => self::ANCIEN_ROLE_MJ ) ) as $user ) {
			$user->remove_role( self::ANCIEN_ROLE_MJ );
			if ( ! $user->roles ) {
				$user->set_role( get_option( 'default_role', 'subscriber' ) );
			}
		}
		remove_role( self::ANCIEN_ROLE_MJ );
	}

	public static function uninstall(): void {
		self::retirer_role_mj();
		$admin = get_role( 'administrator' );
		if ( $admin ) {
			foreach ( self::ADMIN_CAPS as $cap ) {
				$admin->remove_cap( $cap );
			}
		}
		delete_option( 'mm_roles_version' );
	}

	public static function is_admin( int $user_id ): bool {
		return $user_id && user_can( $user_id, 'mm_manage_all' );
	}

	/** Peut proposer une partie et créer des scénarios : tout membre, ou les adhérent·es selon le réglage. */
	public static function can_propose( int $user_id ): bool {
		if ( ! $user_id || ! get_userdata( $user_id ) ) {
			return false;
		}
		return self::is_admin( $user_id )
			|| 'adherents' !== Settings::get( 'proposer_partie' )
			|| Membership::is_adherent( $user_id );
	}

	/* ---- Parties ---- */

	/** L'utilisateur est-il MJ de cette partie (il l'a proposée, ou il est co-MJ) ? */
	public static function is_mj_of( int $user_id, int $partie_id ): bool {
		$post = $user_id && $partie_id ? get_post( $partie_id ) : null;
		if ( ! $post || Partie::TYPE !== $post->post_type ) {
			return false;
		}
		return (int) $post->post_author === $user_id || in_array( $user_id, Partie::mj_ids( $partie_id ), true );
	}

	/** Peut gérer la partie (MJ de la partie ou admin). */
	public static function can_manage_partie( int $user_id, int $partie_id ): bool {
		return $partie_id
			&& Partie::TYPE === get_post_type( $partie_id )
			&& ( self::is_admin( $user_id ) || self::is_mj_of( $user_id, $partie_id ) );
	}

	/* ---- Scénarios ---- */

	/** Propriétaire : peut partager et supprimer. */
	public static function owns_scenario( int $user_id, int $scenario_id ): bool {
		$post = $user_id && $scenario_id ? get_post( $scenario_id ) : null;
		if ( ! $post || Scenario::TYPE !== $post->post_type ) {
			return false;
		}
		return self::is_admin( $user_id ) || (int) $post->post_author === $user_id;
	}

	/** Peut modifier le scénario et l'utiliser dans une nouvelle partie : auteur, personnes avec qui il est partagé, admin. */
	public static function can_edit_scenario( int $user_id, int $scenario_id ): bool {
		if ( ! $user_id || ! $scenario_id || Scenario::TYPE !== get_post_type( $scenario_id ) ) {
			return false;
		}
		return self::owns_scenario( $user_id, $scenario_id ) || in_array( $user_id, Scenario::partage_ids( $scenario_id ), true );
	}

	/** Peut proposer une partie avec ce scénario : ceux qui le modifient, ou tout membre s'il est ouvert. */
	public static function can_use_scenario( int $user_id, int $scenario_id ): bool {
		if ( self::can_edit_scenario( $user_id, $scenario_id ) ) {
			return true;
		}
		return $scenario_id && Scenario::TYPE === get_post_type( $scenario_id ) && Scenario::ouvert( $scenario_id ) && self::can_propose( $user_id );
	}

	/** Peut lire les personnages et le questionnaire modèle : ceux qui le modifient + les MJ des parties qui l'utilisent. */
	public static function can_read_scenario( int $user_id, int $scenario_id ): bool {
		if ( self::can_edit_scenario( $user_id, $scenario_id ) ) {
			return true;
		}
		if ( ! $user_id || ! $scenario_id || Scenario::TYPE !== get_post_type( $scenario_id ) ) {
			return false;
		}
		foreach ( Scenario::parties( $scenario_id ) as $partie_id ) {
			if ( self::is_mj_of( $user_id, $partie_id ) ) {
				return true;
			}
		}
		return false;
	}

	public static function can_edit_personnage( int $user_id, int $personnage_id ): bool {
		return $personnage_id
			&& Personnage::TYPE === get_post_type( $personnage_id )
			&& self::can_edit_scenario( $user_id, Personnage::scenario_id( $personnage_id ) );
	}
}

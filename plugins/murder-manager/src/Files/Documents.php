<?php
namespace MurderManager\Files;

use MurderManager\PostTypes\Partie;
use MurderManager\Recruitment\Repository;
use MurderManager\Roles;
use MurderManager\Schema;
use MurderManager\Settings;
use MurderManager\Util;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Documents d'une partie : fiches personnage (une par personnage), fiches de jeu et univers (toute la table).
 * Les fichiers sont stockés hors accès direct (voir ProtectedStorage) et servis par DownloadController.
 */
final class Documents {

	public const TYPE_PERSONNAGE = 'personnage';
	public const TYPE_JEU        = 'jeu';
	public const TYPE_UNIVERS    = 'univers';

	public const TYPES = array(
		self::TYPE_PERSONNAGE => 'Fiche personnage',
		self::TYPE_JEU        => 'Fiche de jeu / règles',
		self::TYPE_UNIVERS    => 'Univers / background',
	);

	private static function t(): string {
		return Schema::table( 'documents' );
	}

	public static function get( int $id ): ?object {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::t() . ' WHERE id = %d', $id ) ) ?: null; // phpcs:ignore WordPress.DB
	}

	/** @return object[] */
	public static function for_partie( int $partie_id ): array {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::t() . " WHERE partie_id = %d ORDER BY FIELD(type,'univers','jeu','personnage'), titre ASC", $partie_id ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Ajoute un document à partir d'un fichier téléversé ($_FILES[...]) ou d'un chemin local (seed, import).
	 *
	 * @param array $file ['name' => ..., 'tmp_name' => ..., 'size' => ..., 'error' => ...]
	 */
	public static function add( int $partie_id, string $type, ?int $personnage_id, string $titre, array $file, ?string $visible_a_partir = null, bool $is_upload = true ): int|WP_Error {
		if ( ! isset( self::TYPES[ $type ] ) ) {
			return new WP_Error( 'mm_doc', 'Type de document invalide.' );
		}
		if ( self::TYPE_PERSONNAGE === $type ) {
			$valid = \MurderManager\Casting\Service::personnages( $partie_id );
			if ( ! $personnage_id || ! in_array( $personnage_id, $valid, true ) ) {
				return new WP_Error( 'mm_doc', 'Choisissez le personnage concerné par cette fiche.' );
			}
		} else {
			$personnage_id = null;
		}
		if ( $is_upload && ! Roles::is_admin( get_current_user_id() ) ) {
			$max_mo = max( 1, (int) Settings::get( 'doc_max_mo' ) );
			$max_nb = max( 1, (int) Settings::get( 'doc_max_nombre' ) );
			if ( count( self::for_partie( $partie_id ) ) >= $max_nb ) {
				return new WP_Error( 'mm_doc', sprintf( 'Cette partie a déjà %d documents, le maximum autorisé.', $max_nb ) );
			}
			if ( (int) ( $file['size'] ?? 0 ) > $max_mo * MB_IN_BYTES ) {
				return new WP_Error( 'mm_doc', sprintf( 'Fichier trop lourd (%d Mo maximum).', $max_mo ) );
			}
		}
		$stored = ProtectedStorage::store( $file, $is_upload );
		if ( is_wp_error( $stored ) ) {
			return $stored;
		}
		global $wpdb;
		$wpdb->insert(
			self::t(),
			array(
				'partie_id'        => $partie_id,
				'type'             => $type,
				'personnage_id'    => $personnage_id,
				'titre'            => $titre ?: sanitize_file_name( $file['name'] ),
				'fichier'          => $stored['fichier'],
				'nom_original'     => sanitize_file_name( $file['name'] ),
				'mime'             => $stored['mime'],
				'taille'           => $stored['taille'],
				'visible_a_partir' => $visible_a_partir,
				'created_at'       => Util::now(),
			)
		);
		return (int) $wpdb->insert_id;
	}

	public static function delete( int $id ): void {
		global $wpdb;
		$doc = self::get( $id );
		if ( ! $doc ) {
			return;
		}
		ProtectedStorage::remove( $doc->fichier );
		$wpdb->delete( self::t(), array( 'id' => $id ) );
		$wpdb->delete( Schema::table( 'telechargements' ), array( 'document_id' => $id ) );
	}

	public static function delete_for_partie( int $partie_id ): void {
		foreach ( self::for_partie( $partie_id ) as $doc ) {
			self::delete( (int) $doc->id );
		}
	}

	/**
	 * Marque comme distribués tous les documents non encore distribués.
	 *
	 * @return int nombre de documents distribués
	 */
	public static function distribute( int $partie_id ): int {
		global $wpdb;
		$n = (int) $wpdb->query( $wpdb->prepare( 'UPDATE ' . self::t() . ' SET distribue_le = %s WHERE partie_id = %d AND distribue_le IS NULL', Util::now(), $partie_id ) ); // phpcs:ignore WordPress.DB
		if ( in_array( Partie::statut( $partie_id ), array( Partie::STATUT_CASTING, Partie::STATUT_DATE_FIGEE ), true ) ) {
			Partie::set_statut( $partie_id, Partie::STATUT_PRETE );
		}
		do_action( 'mm_documents_distributed', $partie_id, $n );
		return $n;
	}

	public static function is_available( object $doc ): bool {
		if ( ! $doc->distribue_le ) {
			return false;
		}
		return ! $doc->visible_a_partir || Util::timestamp( $doc->visible_a_partir ) <= time();
	}

	/** Règle d'accès : MJ/admin, ou joueur retenu (doc commun, ou sa propre fiche) une fois le document disponible. */
	public static function can_download( int $user_id, object $doc ): bool {
		if ( ! $user_id ) {
			return false;
		}
		$partie_id = (int) $doc->partie_id;
		if ( Roles::can_manage_partie( $user_id, $partie_id ) ) {
			return true;
		}
		$c = Repository::find( $partie_id, $user_id );
		if ( ! $c || Repository::STATUT_RETENU !== $c->statut || ! self::is_available( $doc ) ) {
			return false;
		}
		if ( self::TYPE_PERSONNAGE === $doc->type ) {
			return (int) $doc->personnage_id === (int) $c->personnage_id && Partie::casting_publie( $partie_id );
		}
		return true;
	}

	/** @return object[] documents qu'un joueur peut voir pour une partie. */
	public static function visible_for( int $user_id, int $partie_id ): array {
		return array_values( array_filter( self::for_partie( $partie_id ), static fn( $d ) => self::can_download( $user_id, $d ) ) );
	}

	public static function log_download( int $doc_id, int $user_id ): void {
		global $wpdb;
		$wpdb->insert(
			Schema::table( 'telechargements' ),
			array(
				'document_id' => $doc_id,
				'user_id'     => $user_id,
				'created_at'  => Util::now(),
			)
		);
	}

	/** @return int[] utilisateurs ayant téléchargé le document. */
	public static function downloaders( int $doc_id ): array {
		global $wpdb;
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT user_id FROM ' . Schema::table( 'telechargements' ) . ' WHERE document_id = %d', $doc_id ) ) ); // phpcs:ignore WordPress.DB
	}

	public static function url( int $doc_id ): string {
		return add_query_arg( array( 'action' => 'mm_download', 'doc' => $doc_id ), admin_url( 'admin-post.php' ) );
	}
}

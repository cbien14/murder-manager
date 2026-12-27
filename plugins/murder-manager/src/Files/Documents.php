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
 * Documents d'une partie : fiches personnage (une par personnage), fiches de jeu et univers (tout le monde).
 * Les fichiers sont stockés hors accès direct (voir ProtectedStorage) et servis par DownloadController.
 *
 * Un scénario a aussi ses documents (partie_id = 0, scenario_id renseigné) : son matériel de jeu, recopié
 * dans chaque partie du scénario (source_id = document d'origine). Les joueureuses ne reçoivent que les copies.
 *
 * Les documents MJ (solution, déroulé, notes d'animation…) ne sont jamais distribués : seul·es les MJ y ont accès.
 */
final class Documents {

	public const TYPE_PERSONNAGE = 'personnage';
	public const TYPE_JEU        = 'jeu';
	public const TYPE_UNIVERS    = 'univers';
	public const TYPE_MJ         = 'mj';

	public const TYPES = array(
		self::TYPE_PERSONNAGE => 'Fiche personnage',
		self::TYPE_JEU        => 'Fiche de jeu / règles',
		self::TYPE_UNIVERS    => 'Univers / background',
		self::TYPE_MJ         => 'Document MJ (jamais distribué)',
	);

	/** Document réservé aux MJ : jamais distribué ni montré aux joueureuses. */
	public static function pour_mj( object $doc ): bool {
		return self::TYPE_MJ === $doc->type;
	}

	/** Colonne « Pour » des listes de documents. */
	public static function destinataire( object $doc ): string {
		if ( self::pour_mj( $doc ) ) {
			return 'MJ seulement';
		}
		return $doc->personnage_id ? ( get_the_title( (int) $doc->personnage_id ) ?: 'Personnage supprimé' ) : 'Tout le monde';
	}

	public static function register(): void {
		// Une partie reçoit les documents de son scénario dès qu'on le lui attribue (création, changement, import).
		add_action( 'added_post_meta', array( self::class, 'scenario_attribue' ), 10, 4 );
		add_action( 'updated_post_meta', array( self::class, 'scenario_attribue' ), 10, 4 );
		add_action( 'before_delete_post', array( self::class, 'scenario_supprime' ) );
	}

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
		if ( ! $partie_id ) {
			return array();
		}
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::t() . " WHERE partie_id = %d ORDER BY FIELD(type,'univers','jeu','personnage','mj'), titre ASC", $partie_id ) ); // phpcs:ignore WordPress.DB
	}

	/** @return object[] documents rangés dans le scénario (pas les copies faites dans ses parties) */
	public static function for_scenario( int $scenario_id ): array {
		global $wpdb;
		if ( ! $scenario_id ) {
			return array();
		}
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::t() . " WHERE partie_id = 0 AND scenario_id = %d ORDER BY FIELD(type,'univers','jeu','personnage','mj'), titre ASC", $scenario_id ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Ajoute un document à partir d'un fichier téléversé ($_FILES[...]) ou d'un chemin local (seed, import).
	 *
	 * @param array $file ['name' => ..., 'tmp_name' => ..., 'size' => ..., 'error' => ...]
	 */
	public static function add( int $partie_id, string $type, ?int $personnage_id, string $titre, array $file, ?string $visible_a_partir = null, bool $is_upload = true ): int|WP_Error {
		$ok = self::verifier( $type, $personnage_id, \MurderManager\Casting\Service::personnages( $partie_id ), count( self::for_partie( $partie_id ) ), 'Cette partie', $file, $is_upload );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		return self::inserer( array( 'partie_id' => $partie_id, 'visible_a_partir' => $visible_a_partir ), $type, $personnage_id, $titre, $file, $is_upload );
	}

	/** Ajoute un document au scénario (fiche personnage d'un de ses personnages, règles, univers). */
	public static function add_scenario( int $scenario_id, string $type, ?int $personnage_id, string $titre, array $file, bool $is_upload = true ): int|WP_Error {
		$persos = array_map( static fn( $p ) => (int) $p->ID, \MurderManager\PostTypes\Scenario::personnages( $scenario_id ) );
		$ok     = self::verifier( $type, $personnage_id, $persos, count( self::for_scenario( $scenario_id ) ), 'Ce scénario', $file, $is_upload );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		return self::inserer( array( 'partie_id' => 0, 'scenario_id' => $scenario_id ), $type, $personnage_id, $titre, $file, $is_upload );
	}

	/** Type, personnage et limites de téléversement (les admins n'ont pas de limite). */
	private static function verifier( string $type, ?int &$personnage_id, array $persos, int $deja, string $objet, array $file, bool $is_upload ): true|WP_Error {
		if ( ! isset( self::TYPES[ $type ] ) ) {
			return new WP_Error( 'mm_doc', 'Type de document invalide.' );
		}
		if ( self::TYPE_PERSONNAGE === $type ) {
			if ( ! $personnage_id || ! in_array( $personnage_id, $persos, true ) ) {
				return new WP_Error( 'mm_doc', 'Choisissez le personnage concerné par cette fiche.' );
			}
		} else {
			$personnage_id = null;
		}
		if ( $is_upload && ! Roles::is_admin( get_current_user_id() ) ) {
			$max_mo = max( 1, (int) Settings::get( 'doc_max_mo' ) );
			$max_nb = max( 1, (int) Settings::get( 'doc_max_nombre' ) );
			if ( $deja >= $max_nb ) {
				return new WP_Error( 'mm_doc', sprintf( '%s a déjà %d documents, le maximum autorisé.', $objet, $max_nb ) );
			}
			if ( (int) ( $file['size'] ?? 0 ) > $max_mo * MB_IN_BYTES ) {
				return new WP_Error( 'mm_doc', sprintf( 'Fichier trop lourd (%d Mo maximum).', $max_mo ) );
			}
		}
		return true;
	}

	private static function inserer( array $ligne, string $type, ?int $personnage_id, string $titre, array $file, bool $is_upload ): int|WP_Error {
		$stored = ProtectedStorage::store( $file, $is_upload );
		if ( is_wp_error( $stored ) ) {
			return $stored;
		}
		global $wpdb;
		$wpdb->insert(
			self::t(),
			$ligne + array(
				'type'          => $type,
				'personnage_id' => $personnage_id,
				'titre'         => mb_substr( $titre ?: sanitize_file_name( $file['name'] ), 0, 200 ),
				'fichier'       => $stored['fichier'],
				'nom_original'  => sanitize_file_name( $file['name'] ),
				'mime'          => $stored['mime'],
				'taille'        => $stored['taille'],
				'created_at'    => Util::now(),
			)
		);
		return (int) $wpdb->insert_id;
	}

	/**
	 * Recopie dans la partie les documents de son scénario qu'elle n'a pas encore. Chaque copie a son propre
	 * fichier : les MJ peuvent la supprimer sans toucher au scénario. Une fiche dont le personnage a disparu est ignorée.
	 *
	 * @return int nombre de documents copiés
	 */
	public static function copier_scenario( int $partie_id ): int {
		$n = 0;
		foreach ( self::a_reprendre( $partie_id ) as $doc ) {
			$id = self::inserer(
				array( 'partie_id' => $partie_id, 'source_id' => (int) $doc->id ),
				$doc->type,
				$doc->personnage_id ? (int) $doc->personnage_id : null,
				$doc->titre,
				array( 'name' => $doc->nom_original, 'tmp_name' => ProtectedStorage::path( $doc->fichier ), 'error' => 0 ),
				false
			);
			if ( ! is_wp_error( $id ) ) {
				++$n;
			}
		}
		return $n;
	}

	/** @return object[] documents du scénario que la partie n'a pas encore (et qu'on peut copier) */
	public static function a_reprendre( int $partie_id ): array {
		$scenario_id = $partie_id ? Partie::scenario_id( $partie_id ) : 0;
		if ( ! $scenario_id ) {
			return array();
		}
		$deja   = array_map( 'intval', array_column( self::for_partie( $partie_id ), 'source_id' ) );
		$persos = \MurderManager\Casting\Service::personnages( $partie_id );
		return array_values(
			array_filter(
				self::for_scenario( $scenario_id ),
				static fn( $d ) => ! in_array( (int) $d->id, $deja, true )
					&& ( ! $d->personnage_id || in_array( (int) $d->personnage_id, $persos, true ) )
					&& is_readable( ProtectedStorage::path( $d->fichier ) )
			)
		);
	}

	/** Hook : scénario attribué à une partie (ou changé). */
	public static function scenario_attribue( $meta_id, $post_id, $meta_key, $value ): void {
		if ( 'scenario_id' === $meta_key && (int) $value && Partie::TYPE === get_post_type( (int) $post_id ) ) {
			self::copier_scenario( (int) $post_id );
		}
	}

	/** Hook : scénario supprimé définitivement (pas mis à la corbeille). */
	public static function scenario_supprime( int $post_id ): void {
		if ( \MurderManager\PostTypes\Scenario::TYPE === get_post_type( $post_id ) ) {
			foreach ( self::for_scenario( $post_id ) as $doc ) {
				self::delete( (int) $doc->id );
			}
		}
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
	 * Marque comme distribués tous les documents non encore distribués (sauf les documents MJ).
	 *
	 * @return int nombre de documents distribués
	 */
	public static function distribute( int $partie_id ): int {
		global $wpdb;
		$n = (int) $wpdb->query( $wpdb->prepare( 'UPDATE ' . self::t() . ' SET distribue_le = %s WHERE partie_id = %d AND distribue_le IS NULL AND type <> %s', Util::now(), $partie_id, self::TYPE_MJ ) ); // phpcs:ignore WordPress.DB
		if ( in_array( Partie::statut( $partie_id ), array( Partie::STATUT_CASTING, Partie::STATUT_DATE_FIGEE ), true ) ) {
			Partie::set_statut( $partie_id, Partie::STATUT_PRETE );
		}
		do_action( 'mm_documents_distributed', $partie_id, $n );
		return $n;
	}

	public static function is_available( object $doc ): bool {
		if ( self::pour_mj( $doc ) || ! $doc->distribue_le ) {
			return false;
		}
		return ! $doc->visible_a_partir || Util::timestamp( $doc->visible_a_partir ) <= time();
	}

	/**
	 * Règle d'accès : MJ/admin, ou joueur retenu (doc commun, ou sa propre fiche) une fois le document disponible.
	 * Un document MJ n'est jamais accessible aux joueureuses.
	 * Document d'un scénario : les mêmes personnes que ses personnages (auteur·ice, partage, MJ de ses parties).
	 */
	public static function can_download( int $user_id, object $doc ): bool {
		if ( ! $user_id ) {
			return false;
		}
		$partie_id = (int) $doc->partie_id;
		if ( ! $partie_id ) {
			return Roles::can_read_scenario( $user_id, (int) ( $doc->scenario_id ?? 0 ) );
		}
		if ( Roles::can_manage_partie( $user_id, $partie_id ) ) {
			return true;
		}
		if ( self::pour_mj( $doc ) ) {
			return false;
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

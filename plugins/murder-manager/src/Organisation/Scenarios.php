<?php
namespace MurderManager\Organisation;

use MurderManager\Mail;
use MurderManager\Mj\Router;
use MurderManager\PostTypes\Personnage;
use MurderManager\PostTypes\Scenario;
use MurderManager\Roles;
use MurderManager\Schema;
use MurderManager\Util;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Scénarios et personnages, au nom d'un membre.
 */
final class Scenarios {

	private const IMAGES = array(
		'jpg|jpeg' => 'image/jpeg',
		'png'      => 'image/png',
		'webp'     => 'image/webp',
	);

	private static function refus(): WP_Error {
		return new WP_Error( 'mm_droit', 'Tu ne peux pas modifier ce scénario.' );
	}

	/** Informations du scénario, communes au site et à l'admin. */
	public static function save_infos( int $scenario_id, array $data ): void {
		foreach ( Scenario::META as $key => $type ) {
			if ( ! array_key_exists( $key, $data ) ) {
				continue;
			}
			if ( 'integer' === $type ) {
				$valeur = absint( $data[ $key ] );
			} elseif ( in_array( $key, Scenario::TEXTES, true ) ) {
				$valeur = mb_substr( sanitize_textarea_field( (string) $data[ $key ] ), 0, Scenario::TEXTE_MAX );
			} else {
				$valeur = sanitize_text_field( (string) $data[ $key ] );
			}
			update_post_meta( $scenario_id, $key, $valeur );
		}
		if ( array_key_exists( 'type_jeu', $data ) ) {
			Scenario::set_type( $scenario_id, (string) $data['type_jeu'] );
		}
	}

	/**
	 * Crée (0) ou modifie un scénario.
	 *
	 * @param array $data  titre, resume, description, type_jeu, genre, trigger_warnings, catalogue + Scenario::META
	 * @param array $image entrée de $_FILES, optionnelle
	 */
	public static function save( int $scenario_id, int $user_id, array $data, array $image = array() ): int|WP_Error {
		if ( $scenario_id ? ! Roles::can_edit_scenario( $user_id, $scenario_id ) : ! Roles::can_propose( $user_id ) ) {
			return self::refus();
		}
		$titre = sanitize_text_field( $data['titre'] ?? '' );
		if ( '' === $titre ) {
			return new WP_Error( 'mm_titre', 'Donne un titre au scénario.' );
		}
		$post = array(
			'post_type'    => Scenario::TYPE,
			'post_title'   => $titre,
			'post_excerpt' => sanitize_textarea_field( $data['resume'] ?? '' ),
			'post_content' => Util::texte( (string) ( $data['description'] ?? '' ) ),
			'post_status'  => empty( $data['catalogue'] ) ? 'draft' : 'publish',
		);
		$id   = self::ecrire( $scenario_id, $user_id, $post );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		if ( ! $scenario_id ) {
			// Nouveau scénario : questionnaire propre et vide. L'auteur·ice y ajoute ses questions,
			// ou choisit « Utiliser le questionnaire du site ».
			\MurderManager\Forms\FormSchema::save( \MurderManager\Forms\FormSchema::OBJET_SCENARIO, $id, array() );
		}
		self::save_infos( $id, $data );
		update_post_meta( $id, 'ouvert_mj', empty( $data['ouvert_mj'] ) ? 0 : 1 );
		if ( array_key_exists( 'genre', $data ) ) {
			wp_set_object_terms( $id, self::genres( (string) $data['genre'] ), Scenario::TAXONOMY );
		}
		if ( array_key_exists( 'trigger_warnings', $data ) ) {
			wp_set_object_terms( $id, self::termes( (string) $data['trigger_warnings'], Scenario::TAXONOMY_TW, 20 ), Scenario::TAXONOMY_TW );
		}
		$ok = self::image( $id, $image );
		return is_wp_error( $ok ) ? $ok : $id;
	}

	/**
	 * Genres saisis librement, séparés par des virgules. Un genre déjà connu est repris
	 * (sans tenir compte des majuscules), un nouveau est créé.
	 *
	 * @return string[] noms des genres
	 */
	public static function genres( string $saisie ): array {
		return self::termes( $saisie, Scenario::TAXONOMY, 5 );
	}

	/**
	 * Termes saisis librement, séparés par des virgules (genres, trigger warnings).
	 *
	 * @return string[] noms des termes, au plus $max
	 */
	public static function termes( string $saisie, string $taxonomie, int $max ): array {
		$genres = array();
		foreach ( explode( ',', $saisie ) as $nom ) {
			$nom = trim( preg_replace( '/\s+/u', ' ', sanitize_text_field( $nom ) ) );
			if ( '' === $nom ) {
				continue;
			}
			$nom = mb_substr( $nom, 0, 60 );
			$existe = get_term_by( 'name', $nom, $taxonomie ) ?: get_term_by( 'slug', sanitize_title( $nom ), $taxonomie );
			$nom    = $existe ? $existe->name : $nom;
			$genres[ mb_strtolower( $nom ) ] ??= $nom;
		}
		return array_slice( array_values( $genres ), 0, $max );
	}

	private static function ecrire( int $id, int $user_id, array $post ): int|WP_Error {
		if ( $id ) {
			$post['ID'] = $id;
			return wp_update_post( wp_slash( $post ), true );
		}
		$post['post_author'] = $user_id;
		return wp_insert_post( wp_slash( $post ), true );
	}

	/** Met le scénario à la corbeille (récupérable par un administrateur). */
	public static function delete( int $scenario_id, int $user_id ): bool|WP_Error {
		if ( ! Roles::owns_scenario( $user_id, $scenario_id ) ) {
			return new WP_Error( 'mm_droit', 'Seul·e l\'auteur·ice du scénario peut le supprimer.' );
		}
		if ( Scenario::parties( $scenario_id ) ) {
			return new WP_Error( 'mm_utilise', 'Ce scénario est utilisé par au moins une partie : il ne peut pas être supprimé.' );
		}
		return wp_trash_post( $scenario_id ) ? true : new WP_Error( 'mm_suppr', 'La suppression a échoué.' );
	}

	/** @return string|WP_Error message à afficher */
	public static function partager( int $scenario_id, int $user_id, string $saisie ): string|WP_Error {
		if ( ! Roles::owns_scenario( $user_id, $scenario_id ) ) {
			return new WP_Error( 'mm_droit', 'Seul·e l\'auteur·ice du scénario peut le partager.' );
		}
		$membre = Util::find_member( $saisie );
		if ( is_wp_error( $membre ) ) {
			return $membre;
		}
		$deja = Scenario::partage_ids( $scenario_id );
		if ( (int) get_post_field( 'post_author', $scenario_id ) === $membre || in_array( $membre, $deja, true ) ) {
			return new WP_Error( 'mm_partage', 'Cette personne a déjà accès au scénario.' );
		}
		update_post_meta( $scenario_id, 'partage_ids', array_merge( $deja, array( $membre ) ) );
		Mail::to_users(
			$membre,
			'Scénario partagé : ' . get_the_title( $scenario_id ),
			sprintf( '<p>%s partage avec toi le scénario <em>%s</em> : tu peux le modifier et l\'utiliser dans tes parties.</p>', esc_html( Util::user_name( $user_id ) ), esc_html( get_the_title( $scenario_id ) ) )
				. Mail::link( Router::scenario_url( $scenario_id ), 'Voir le scénario' )
		);
		return sprintf( 'Scénario partagé avec %s.', Util::user_name( $membre ) );
	}

	public static function departager( int $scenario_id, int $user_id, int $membre ): bool|WP_Error {
		if ( ! Roles::owns_scenario( $user_id, $scenario_id ) ) {
			return new WP_Error( 'mm_droit', 'Seul·e l\'auteur·ice du scénario peut gérer le partage.' );
		}
		update_post_meta( $scenario_id, 'partage_ids', array_values( array_diff( Scenario::partage_ids( $scenario_id ), array( $membre ) ) ) );
		return true;
	}

	/* ---- Personnages ---- */

	/** Crée (0) ou modifie un personnage du scénario. */
	public static function save_personnage( int $personnage_id, int $scenario_id, int $user_id, array $data, array $image = array() ): int|WP_Error {
		if ( $personnage_id ) {
			$scenario_id = Personnage::TYPE === get_post_type( $personnage_id ) ? Personnage::scenario_id( $personnage_id ) : 0;
		}
		if ( ! Roles::can_edit_scenario( $user_id, $scenario_id ) ) {
			return self::refus();
		}
		$nom = sanitize_text_field( $data['nom'] ?? '' );
		if ( '' === $nom ) {
			return new WP_Error( 'mm_nom', 'Donne un nom au personnage.' );
		}
		$id = self::ecrire(
			$personnage_id,
			$user_id,
			array(
				'post_type'    => Personnage::TYPE,
				'post_status'  => 'publish',
				'post_title'   => $nom,
				'post_content' => Util::texte( (string) ( $data['presentation'] ?? '' ) ),
				'menu_order'   => absint( $data['ordre'] ?? 0 ),
			)
		);
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		$genre = (string) ( $data['genre'] ?? '' );
		update_post_meta( $id, 'scenario_id', $scenario_id );
		update_post_meta( $id, 'genre', isset( Personnage::GENRES[ $genre ] ) ? $genre : '' );
		$ok = self::image( $id, $image );
		return is_wp_error( $ok ) ? $ok : $id;
	}

	public static function delete_personnage( int $personnage_id, int $user_id ): bool|WP_Error {
		if ( ! Roles::can_edit_personnage( $user_id, $personnage_id ) ) {
			return self::refus();
		}
		global $wpdb;
		foreach ( array( 'candidatures', 'documents' ) as $table ) {
			if ( $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . Schema::table( $table ) . ' WHERE personnage_id = %d LIMIT 1', $personnage_id ) ) ) { // phpcs:ignore WordPress.DB
				return new WP_Error( 'mm_utilise', 'Ce personnage est attribué ou a une fiche dans une partie : il ne peut pas être supprimé.' );
			}
		}
		return wp_trash_post( $personnage_id ) ? true : new WP_Error( 'mm_suppr', 'La suppression a échoué.' );
	}

	/* ---- Images ---- */

	/** Image envoyée par un membre : type et taille contrôlés, nom aléatoire (le nom d'origine peut trahir l'intrigue). */
	private static function image( int $post_id, array $file ): bool|WP_Error {
		if ( empty( $file['name'] ) || UPLOAD_ERR_NO_FILE === (int) ( $file['error'] ?? 0 ) ) {
			return true;
		}
		if ( (int) ( $file['size'] ?? 0 ) > 5 * MB_IN_BYTES ) {
			return new WP_Error( 'mm_image', 'Image trop lourde (5 Mo maximum). Le reste est enregistré.' );
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
		$file['name']     = strtolower( wp_generate_password( 20, false ) ) . '.' . strtolower( pathinfo( (string) $file['name'], PATHINFO_EXTENSION ) );
		$_FILES['mm_img'] = $file;
		$id               = media_handle_upload( 'mm_img', $post_id, array(), array( 'test_form' => false, 'mimes' => self::IMAGES ) );
		if ( is_wp_error( $id ) ) {
			return new WP_Error( 'mm_image', 'Image refusée (JPG, PNG ou WebP uniquement). Le reste est enregistré.' );
		}
		set_post_thumbnail( $post_id, $id );
		return true;
	}
}

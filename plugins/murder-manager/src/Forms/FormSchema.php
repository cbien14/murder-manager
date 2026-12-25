<?php
namespace MurderManager\Forms;

use MurderManager\PostTypes\Partie;
use MurderManager\Schema;
use MurderManager\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Formulaires de casting : un schéma JSON par partie, avec modèle par scénario
 * et un questionnaire du site (modifiable dans les Réglages) quand le scénario n'a pas le sien.
 *
 * Champ : { id, type, label, help, required, options[], nb_choix }
 * Types : text, textarea, choice, multi, scale, voeux.
 */
final class FormSchema {

	public const TYPES = array(
		'text'     => 'Texte court',
		'textarea' => 'Texte long',
		'choice'   => 'Choix unique',
		'multi'    => 'Choix multiples',
		'scale'    => 'Échelle 1 à 5',
		'voeux'    => 'Vœux de personnages',
	);

	public const OBJET_PARTIE   = 'partie';
	public const OBJET_SCENARIO = 'scenario';
	public const OBJET_SITE     = 'site';

	/** Questionnaire du site : celui des Réglages, sinon celui livré avec le plugin. */
	public static function site_schema(): array {
		return self::get( self::OBJET_SITE, 0 ) ?? self::default_schema();
	}

	/** Questionnaire livré avec le plugin, tant que les admins n'ont pas écrit celui du site. */
	public static function default_schema(): array {
		return self::sanitize(
			array(
			array(
				'id'       => 'voeux',
				'type'     => 'voeux',
				'label'    => 'Tes personnages préférés',
				'help'     => 'Classe jusqu\'à 3 personnages, et indique ceux que tu préfères éviter.',
				'required' => true,
				'nb_choix' => 3,
			),
			array(
				'id'    => 'envies',
				'type'  => 'textarea',
				'label' => 'Le type de rôle que tu aimerais jouer',
				'help'  => 'Caractère, genre, place dans l\'intrigue… et ce que tu préfères éviter.',
			),
			array(
				'id'       => 'experience',
				'type'     => 'choice',
				'label'    => 'Ton expérience de ce type de jeu',
				'required' => true,
				'options'  => array( 'Première fois', 'Quelques parties', 'Joueur·se aguerri·e' ),
			),
			array(
				'id'       => 'style',
				'type'     => 'multi',
				'label'    => 'Ce que tu aimes dans une partie',
				'options'  => array( 'Enquêter', 'Négocier / manipuler', 'Jouer un rôle très incarné', 'Action et rebondissements', 'Rester discret·e' ),
			),
			array(
				'id'    => 'aisance',
				'type'  => 'scale',
				'label' => 'Aisance à prendre la parole devant le groupe',
			),
			array(
				'id'    => 'contraintes',
				'type'  => 'textarea',
				'label' => 'Thèmes à éviter, contraintes particulières',
			),
			)
		);
	}

	public static function get( string $objet_type, int $objet_id ): ?array {
		global $wpdb;
		$json = $wpdb->get_var( $wpdb->prepare( 'SELECT schema_json FROM ' . Schema::table( 'formulaires' ) . ' WHERE objet_type = %s AND objet_id = %d', $objet_type, $objet_id ) ); // phpcs:ignore WordPress.DB
		if ( null === $json ) {
			return null;
		}
		$schema = json_decode( (string) $json, true );
		return is_array( $schema ) ? $schema : array();
	}

	public static function save( string $objet_type, int $objet_id, array $schema ): void {
		global $wpdb;
		$wpdb->replace(
			Schema::table( 'formulaires' ),
			array(
				'objet_type'  => $objet_type,
				'objet_id'    => $objet_id,
				'schema_json' => wp_json_encode( self::sanitize( $schema ) ),
				'updated_at'  => Util::now(),
			)
		);
	}

	/**
	 * Choix fait dans le constructeur : hériter du modèle, formulaire propre, ou copie d'une autre partie.
	 */
	public static function save_mode( string $objet_type, int $objet_id, string $mode, string $json, int $copy_from = 0, int $user_id = 0 ): bool|\WP_Error {
		if ( 'copy' === $mode && self::OBJET_PARTIE === $objet_type ) {
			if ( ! \MurderManager\Roles::can_manage_partie( $user_id, $copy_from ) ) {
				return new \WP_Error( 'mm_form', 'Choisis la partie dont tu veux copier le questionnaire.' );
			}
			self::save( $objet_type, $objet_id, self::for_partie( $copy_from ) );
		} elseif ( 'custom' === $mode ) {
			$schema = json_decode( $json, true );
			if ( ! is_array( $schema ) ) {
				return new \WP_Error( 'mm_form', 'Le questionnaire n\'a pas pu être lu, rien n\'a été modifié.' );
			}
			self::save( $objet_type, $objet_id, $schema );
		} else {
			self::delete( $objet_type, $objet_id );
		}
		return true;
	}

	public static function delete( string $objet_type, int $objet_id ): void {
		global $wpdb;
		$wpdb->delete( Schema::table( 'formulaires' ), array( 'objet_type' => $objet_type, 'objet_id' => $objet_id ) );
	}

	/** Formulaire effectif d'une partie : le sien, sinon celui du scénario, sinon celui du site. */
	public static function for_partie( int $partie_id ): array {
		$schema = self::get( self::OBJET_PARTIE, $partie_id );
		if ( null === $schema ) {
			$schema = self::get( self::OBJET_SCENARIO, Partie::scenario_id( $partie_id ) );
		}
		return $schema ?? self::site_schema();
	}

	/** Nettoie un schéma venant du constructeur. */
	public static function sanitize( array $schema ): array {
		$clean = array();
		$ids   = array();
		foreach ( $schema as $field ) {
			if ( ! is_array( $field ) || ! isset( self::TYPES[ $field['type'] ?? '' ] ) ) {
				continue;
			}
			$label = sanitize_text_field( $field['label'] ?? '' );
			if ( '' === $label ) {
				continue;
			}
			$id = sanitize_key( $field['id'] ?? '' ) ?: 'q' . substr( md5( $label . count( $clean ) ), 0, 6 );
			while ( in_array( $id, $ids, true ) ) {
				$id .= '_';
			}
			$ids[] = $id;
			$f     = array(
				'id'       => $id,
				'type'     => $field['type'],
				'label'    => $label,
				'help'     => sanitize_text_field( $field['help'] ?? '' ),
				'required' => ! empty( $field['required'] ),
			);
			if ( in_array( $f['type'], array( 'choice', 'multi' ), true ) ) {
				$options      = is_array( $field['options'] ?? null ) ? $field['options'] : preg_split( '/\r\n|\r|\n/', (string) ( $field['options'] ?? '' ) );
				$f['options'] = array_values( array_filter( array_map( 'sanitize_text_field', $options ), 'strlen' ) );
				if ( ! $f['options'] ) {
					continue;
				}
			}
			if ( 'voeux' === $f['type'] ) {
				$f['nb_choix'] = max( 1, min( 10, (int) ( $field['nb_choix'] ?? 3 ) ) );
			}
			$clean[] = $f;
		}
		return $clean;
	}

	public static function voeux_field( array $schema ): ?array {
		foreach ( $schema as $f ) {
			if ( 'voeux' === $f['type'] ) {
				return $f;
			}
		}
		return null;
	}

	/* ---- Réponses ---- */

	public static function responses( int $candidature_id ): array {
		global $wpdb;
		$json = $wpdb->get_var( $wpdb->prepare( 'SELECT reponses_json FROM ' . Schema::table( 'reponses' ) . ' WHERE candidature_id = %d', $candidature_id ) ); // phpcs:ignore WordPress.DB
		$data = $json ? json_decode( (string) $json, true ) : array();
		return is_array( $data ) ? $data : array();
	}

	public static function save_responses( int $candidature_id, array $responses ): void {
		global $wpdb;
		$wpdb->replace(
			Schema::table( 'reponses' ),
			array(
				'candidature_id' => $candidature_id,
				'reponses_json'  => wp_json_encode( $responses ),
				'updated_at'     => Util::now(),
			)
		);
	}
}

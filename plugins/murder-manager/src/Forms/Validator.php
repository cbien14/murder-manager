<?php
namespace MurderManager\Forms;

use MurderManager\PostTypes\Partie;
use MurderManager\PostTypes\Scenario;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Valide et nettoie les réponses à un formulaire de casting.
 */
final class Validator {

	/**
	 * @param array $schema
	 * @param array $input  réponses brutes indexées par id de champ
	 * @param int   $partie_id
	 * @return array|WP_Error réponses nettoyées
	 */
	public static function validate( array $schema, array $input, int $partie_id ): array|WP_Error {
		$clean  = array();
		$errors = array();

		foreach ( $schema as $f ) {
			$raw   = $input[ $f['id'] ] ?? null;
			$value = null;

			switch ( $f['type'] ) {
				case 'text':
					$value = mb_substr( sanitize_text_field( (string) $raw ), 0, 500 );
					break;
				case 'textarea':
					$value = mb_substr( sanitize_textarea_field( (string) $raw ), 0, 5000 );
					break;
				case 'choice':
					$value = in_array( (string) $raw, $f['options'], true ) ? (string) $raw : '';
					break;
				case 'multi':
					$value = array_values( array_intersect( $f['options'], array_map( 'strval', (array) $raw ) ) );
					break;
				case 'scale':
					$n     = (int) $raw;
					$value = $n >= 1 && $n <= 5 ? $n : null;
					break;
				case 'voeux':
					$value = self::voeux( $f, (array) $raw, $partie_id, $errors );
					break;
			}

			$empty = null === $value || '' === $value || array() === $value || ( 'voeux' === $f['type'] && ! $value['choix'] );
			if ( ! empty( $f['required'] ) && $empty ) {
				$errors[] = sprintf( 'Le champ « %s » est obligatoire.', $f['label'] );
			}
			$clean[ $f['id'] ] = $value;
		}

		if ( $errors ) {
			return new WP_Error( 'mm_form', implode( ' ', array_unique( $errors ) ) );
		}
		return $clean;
	}

	/** Vœux : choix classés (sans doublon) parmi les personnages du scénario + personnages à éviter. */
	private static function voeux( array $f, array $raw, int $partie_id, array &$errors ): array {
		$valid = array_map( static fn( $p ) => (int) $p->ID, Scenario::personnages( Partie::scenario_id( $partie_id ) ) );
		$choix = array();
		foreach ( array_slice( (array) ( $raw['choix'] ?? array() ), 0, $f['nb_choix'] ) as $id ) {
			$id = (int) $id;
			if ( ! $id ) {
				continue;
			}
			if ( ! in_array( $id, $valid, true ) ) {
				$errors[] = 'Personnage inconnu dans tes vœux.';
				continue;
			}
			if ( in_array( $id, $choix, true ) ) {
				$errors[] = 'Un même personnage apparaît deux fois dans tes vœux.';
				continue;
			}
			$choix[] = $id;
		}
		$eviter = array_values( array_diff( array_intersect( $valid, array_map( 'intval', (array) ( $raw['eviter'] ?? array() ) ) ), $choix ) );
		return array(
			'choix'  => $choix,
			'eviter' => $eviter,
		);
	}

	/** Réponse lisible (pour l'écran de casting et l'espace joueur). */
	/** Réponse prête à afficher : échappée, retours à la ligne conservés. */
	public static function format_html( array $field, $value ): string {
		$texte = self::format( $field, $value );
		return '—' === $texte ? '<span class="mm-muted">—</span>' : nl2br( esc_html( $texte ) );
	}

	public static function format( array $field, $value ): string {
		if ( null === $value || '' === $value || array() === $value ) {
			return '—';
		}
		switch ( $field['type'] ) {
			case 'multi':
				return implode( ', ', (array) $value );
			case 'scale':
				return (int) $value . ' / 5';
			case 'voeux':
				$parts = array();
				foreach ( $value['choix'] ?? array() as $i => $pid ) {
					$parts[] = ( $i + 1 ) . '. ' . get_the_title( $pid );
				}
				if ( ! empty( $value['eviter'] ) ) {
					$parts[] = 'à éviter : ' . implode( ', ', array_map( 'get_the_title', $value['eviter'] ) );
				}
				return implode( ' · ', $parts ) ?: '—';
			default:
				return (string) $value;
		}
	}
}

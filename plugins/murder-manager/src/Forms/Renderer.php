<?php
namespace MurderManager\Forms;

use MurderManager\PostTypes\Partie;
use MurderManager\PostTypes\Scenario;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Intègre le formulaire de casting au formulaire de candidature front.
 */
final class Renderer {

	public static function register(): void {
		add_action( 'mm_candidature_form_fields', array( self::class, 'fields' ), 10, 2 );
		add_filter( 'mm_candidature_validate', array( self::class, 'validate' ), 10, 3 );
		add_action( 'mm_candidature_form_submitted', array( self::class, 'save' ), 10, 3 );
	}

	public static function fields( int $partie_id, ?object $candidature ): void {
		$schema = FormSchema::for_partie( $partie_id );
		if ( ! $schema ) {
			return;
		}
		$values = $candidature ? FormSchema::responses( (int) $candidature->id ) : array();
		echo '<fieldset class="mm-fieldset mm-casting-form"><legend>Questionnaire de casting</legend>';
		foreach ( $schema as $f ) {
			self::field( $f, $values[ $f['id'] ] ?? null, $partie_id );
		}
		echo '</fieldset>';
	}

	private static function field( array $f, $value, int $partie_id ): void {
		$name = 'mm_form[' . $f['id'] . ']';
		$id   = 'mm-f-' . $f['id'];
		$req  = $f['required'] ? ' <span class="mm-required" aria-hidden="true">*</span>' : '';
		echo '<div class="mm-field mm-field-' . esc_attr( $f['type'] ) . '">';

		switch ( $f['type'] ) {
			case 'text':
				printf( '<label for="%s">%s%s</label>', esc_attr( $id ), esc_html( $f['label'] ), $req ); // phpcs:ignore WordPress.Security.EscapeOutput
				self::help( $f );
				printf( '<input type="text" id="%s" name="%s" value="%s" maxlength="500" %s>', esc_attr( $id ), esc_attr( $name ), esc_attr( (string) $value ), $f['required'] ? 'required' : '' );
				break;

			case 'textarea':
				printf( '<label for="%s">%s%s</label>', esc_attr( $id ), esc_html( $f['label'] ), $req ); // phpcs:ignore WordPress.Security.EscapeOutput
				self::help( $f );
				printf( '<textarea id="%s" name="%s" rows="3" %s>%s</textarea>', esc_attr( $id ), esc_attr( $name ), $f['required'] ? 'required' : '', esc_textarea( (string) $value ) );
				break;

			case 'choice':
			case 'multi':
			case 'scale':
				$multi   = 'multi' === $f['type'];
				$options = 'scale' === $f['type'] ? array( '1', '2', '3', '4', '5' ) : $f['options'];
				printf( '<fieldset class="mm-field-inline"><legend><strong>%s</strong>%s</legend>', esc_html( $f['label'] ), $req ); // phpcs:ignore WordPress.Security.EscapeOutput
				self::help( $f );
				if ( 'scale' === $f['type'] ) {
					echo '<span class="mm-muted">peu </span>';
				}
				foreach ( $options as $opt ) {
					$checked = $multi ? in_array( $opt, (array) $value, true ) : (string) $value === (string) $opt;
					printf(
						'<label><input type="%s" name="%s" value="%s" %s %s> %s</label>',
						$multi ? 'checkbox' : 'radio',
						esc_attr( $name . ( $multi ? '[]' : '' ) ),
						esc_attr( $opt ),
						checked( $checked, true, false ),
						! $multi && $f['required'] ? 'required' : '',
						esc_html( $opt )
					);
				}
				if ( 'scale' === $f['type'] ) {
					echo '<span class="mm-muted"> beaucoup</span>';
				}
				echo '</fieldset>';
				break;

			case 'voeux':
				$persos = Scenario::personnages( Partie::scenario_id( $partie_id ) );
				$choix  = array_map( 'intval', (array) ( $value['choix'] ?? array() ) );
				$eviter = array_map( 'intval', (array) ( $value['eviter'] ?? array() ) );
				printf( '<fieldset class="mm-voeux"><legend><strong>%s</strong>%s</legend>', esc_html( $f['label'] ), $req ); // phpcs:ignore WordPress.Security.EscapeOutput
				self::help( $f );
				echo '<ol class="mm-voeux-list">';
				for ( $i = 0; $i < $f['nb_choix']; $i++ ) {
					printf( '<li><label for="%1$s-%2$d">Choix n°%3$d</label><select id="%1$s-%2$d" name="%4$s[choix][]" data-voeu %5$s><option value="">—</option>', esc_attr( $id ), (int) $i, (int) $i + 1, esc_attr( $name ), 0 === $i && $f['required'] ? 'required' : '' );
					foreach ( $persos as $p ) {
						printf( '<option value="%d" %s>%s</option>', (int) $p->ID, selected( $choix[ $i ] ?? 0, $p->ID, false ), esc_html( get_the_title( $p ) ) );
					}
					echo '</select></li>';
				}
				echo '</ol><p class="mm-field-inline"><span class="mm-muted">Je préfère éviter : </span>';
				foreach ( $persos as $p ) {
					printf( '<label><input type="checkbox" name="%s[eviter][]" value="%d" %s> %s</label>', esc_attr( $name ), (int) $p->ID, checked( in_array( (int) $p->ID, $eviter, true ), true, false ), esc_html( get_the_title( $p ) ) );
				}
				echo '</p></fieldset>';
				break;
		}
		echo '</div>';
	}

	private static function help( array $f ): void {
		if ( ! empty( $f['help'] ) ) {
			echo '<p class="mm-help">' . esc_html( $f['help'] ) . '</p>';
		}
	}

	/** @param true|WP_Error $valid */
	public static function validate( $valid, int $partie_id, array $post ) {
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}
		$result = Validator::validate( FormSchema::for_partie( $partie_id ), (array) ( $post['mm_form'] ?? array() ), $partie_id );
		return is_wp_error( $result ) ? $result : true;
	}

	public static function save( int $candidature_id, int $partie_id, array $post ): void {
		$result = Validator::validate( FormSchema::for_partie( $partie_id ), (array) ( $post['mm_form'] ?? array() ), $partie_id );
		if ( ! is_wp_error( $result ) ) {
			FormSchema::save_responses( $candidature_id, $result );
		}
	}
}

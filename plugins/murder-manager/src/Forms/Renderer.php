<?php
namespace MurderManager\Forms;

use MurderManager\PostTypes\Partie;
use MurderManager\PostTypes\Scenario;

defined( 'ABSPATH' ) || exit;

/**
 * Affichage du questionnaire de casting (qui peut le remplir : voir Questionnaire).
 */
final class Renderer {

	/** Formulaire complet, soumis à admin-post.php?action=mm_questionnaire. */
	public static function form( int $partie_id, object $candidature, string $redirect ): void {
		$schema = Questionnaire::schema( $partie_id, $candidature );
		if ( ! $schema ) {
			return;
		}
		$values = FormSchema::responses( (int) $candidature->id );
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="mm-form">';
		wp_nonce_field( 'mm_questionnaire_' . $partie_id );
		echo '<input type="hidden" name="action" value="mm_questionnaire">';
		echo '<input type="hidden" name="partie" value="' . (int) $partie_id . '">';
		echo '<input type="hidden" name="redirect" value="' . esc_attr( $redirect ) . '">';
		self::fieldset( $partie_id, $schema, $values );
		printf( '<p><button type="submit" class="mm-button">%s</button></p></form>', $values ? 'Mettre à jour mes réponses' : 'Envoyer mes réponses' );
	}

	/** Questions du questionnaire, sans le formulaire autour (réutilisées dans le formulaire de candidature). */
	public static function fieldset( int $partie_id, array $schema, array $values ): void {
		echo '<fieldset class="mm-fieldset mm-casting-form"><legend>Questionnaire de casting</legend>';
		printf(
			'<p class="mm-help mm-muted">Tes réponses ne sont lues que par les MJ de la partie. Ne partage que ce que tu veux qu\'iels sachent (par exemple sur ta santé) : elles sont effacées %d mois après la partie.</p>',
			(int) \MurderManager\Privacy::MOIS_REPONSES
		);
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
}

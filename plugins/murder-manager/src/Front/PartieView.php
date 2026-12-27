<?php
namespace MurderManager\Front;

use MurderManager\PostTypes\Partie;
use MurderManager\PostTypes\Scenario;
use MurderManager\Recruitment\Repository;
use MurderManager\Recruitment\Service;
use MurderManager\Roles;

defined( 'ABSPATH' ) || exit;

/**
 * Page publique d'une partie : annonce + infos + bloc de candidature.
 */
final class PartieView {

	public static function register(): void {
		add_filter( 'the_content', array( self::class, 'content' ), 20 );
		add_action( 'wp_enqueue_scripts', array( self::class, 'assets' ) );
		add_filter( 'single_template_hierarchy', array( self::class, 'gabarit_page' ) );
	}

	/**
	 * Parties et scénarios s'affichent avec le gabarit « page » du thème, pas celui des articles
	 * de blog (auteur, commentaires, « Lire la suite » vers les derniers articles).
	 * Un gabarit single-mm_partie / single-mm_scenario du thème reste prioritaire.
	 */
	public static function gabarit_page( array $templates ): array {
		if ( ! is_singular( array( Partie::TYPE, Scenario::TYPE ) ) ) {
			return $templates;
		}
		$i = array_search( 'single.php', $templates, true );
		array_splice( $templates, false === $i ? count( $templates ) : $i, 0, array( 'page.php' ) );
		return $templates;
	}

	public static function assets(): void {
		wp_register_style( 'mm-front', MM_URL . 'assets/css/front.css', array(), MM_VERSION . '.' . (int) filemtime( MM_DIR . 'assets/css/front.css' ) );
		wp_register_script( 'mm-front', MM_URL . 'assets/js/front.js', array(), MM_VERSION, true );
		if ( is_singular( array( Partie::TYPE, Scenario::TYPE ) ) || is_post_type_archive( Scenario::TYPE ) ) {
			wp_enqueue_style( 'mm-front' );
			wp_enqueue_script( 'mm-front' );
		}
	}

	public static function content( string $content ): string {
		if ( ! in_the_loop() || ! is_main_query() ) {
			return $content;
		}
		if ( is_singular( Scenario::TYPE ) ) {
			$tw    = Scenario::trigger_warnings_html( (int) get_the_ID() );
			$note  = Scenario::note_intention_html( (int) get_the_ID() );
			$badge = '<div class="mm"><div class="mm-badges">' . Scenario::type_badge_html( (int) get_the_ID() ) . '</div></div>';
			return $badge . ( $tw ? '<div class="mm">' . $tw . '</div>' : '' ) . $content . ( $note ? '<div class="mm">' . $note . '</div>' : '' );
		}
		if ( ! is_singular( Partie::TYPE ) ) {
			return $content;
		}
		$partie_id = get_the_ID();
		return self::render( $partie_id, $content );
	}

	public static function render( int $partie_id, string $annonce = '' ): string {
		$user_id     = get_current_user_id();
		$scenario_id = Partie::scenario_id( $partie_id );
		$candidature = $user_id ? Repository::find( $partie_id, $user_id ) : null;
		$can_apply   = Service::can_apply( $partie_id, $user_id );

		return Templates::render(
			'partie',
			array(
				'partie_id'    => $partie_id,
				'annonce'      => $annonce,
				'scenario_id'  => $scenario_id,
				'personnages'  => $scenario_id && Partie::PERSOS_PUBLICS === Partie::persos_visibilite( $partie_id ) ? Scenario::personnages( $scenario_id ) : array(),
				'dates'        => Partie::dates( $partie_id ),
				'retenue'      => Partie::date_retenue( $partie_id ),
				'places_max'   => Partie::places_max( $partie_id ),
				'restantes'    => Service::places_restantes( $partie_id ),
				'candidature'  => $candidature,
				'dispos'       => $candidature ? Repository::dispos( (int) $candidature->id ) : array(),
				'can_apply'    => $can_apply,
				// MJ de la partie ; un admin qui n'en est pas MJ peut y jouer, avec un lien pour la gérer.
				'is_mj'        => $user_id && in_array( $user_id, Partie::all_mj_ids( $partie_id ), true ),
				'gere'         => Roles::can_manage_partie( $user_id, $partie_id ),
				'user_id'      => $user_id,
			)
		);
	}
}

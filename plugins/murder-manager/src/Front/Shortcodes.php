<?php
namespace MurderManager\Front;

use MurderManager\PostTypes\Partie;
use MurderManager\Recruitment\Service;

defined( 'ABSPATH' ) || exit;

/**
 * [mm_appels] : parties ouvertes aux candidatures.
 * [mm_parties statut="jouee"] : liste générique par statut.
 */
final class Shortcodes {

	public static function register(): void {
		add_shortcode( 'mm_appels', array( self::class, 'appels' ) );
		add_shortcode( 'mm_parties', array( self::class, 'parties' ) );
	}

	/** @return int[] */
	public static function query( array $statuts, int $limit = -1 ): array {
		$ids = get_posts(
			array(
				'post_type'      => Partie::TYPE,
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'meta_query'     => array(
					array(
						'key'     => 'statut',
						'value'   => $statuts,
						'compare' => 'IN',
					),
				),
			)
		);
		usort( $ids, static fn( $a, $b ) => strcmp( (string) Partie::date_reference( $a ), (string) Partie::date_reference( $b ) ) );
		return $limit > 0 ? array_slice( $ids, 0, $limit ) : $ids;
	}

	public static function appels( $atts ): string {
		wp_enqueue_style( 'mm-front' );
		return Templates::render(
			'appels',
			array(
				'parties' => self::query( Service::STATUTS_CANDIDATURE ),
				'titre'   => '',
			)
		);
	}

	public static function parties( $atts ): string {
		$atts = shortcode_atts( array( 'statut' => Partie::STATUT_APPEL, 'nombre' => -1, 'titre' => '' ), $atts );
		wp_enqueue_style( 'mm-front' );
		return Templates::render(
			'appels',
			array(
				'parties' => self::query( array_map( 'sanitize_key', explode( ',', $atts['statut'] ) ), (int) $atts['nombre'] ),
				'titre'   => $atts['titre'],
			)
		);
	}
}

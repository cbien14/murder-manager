<?php
namespace MurderManager\Front;

use MurderManager\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Pages publiques du plugin (créées à l'activation si absentes) et endpoint /mon-espace/partie/{id}.
 */
final class Pages {

	public const ENDPOINT = 'partie';

	public static function register(): void {
		add_action( 'init', array( self::class, 'endpoint' ) );
	}

	public static function endpoint(): void {
		add_rewrite_endpoint( self::ENDPOINT, EP_PAGES );
	}

	public static function ensure(): void {
		$pages = array(
			'page_appels' => array( 'Appels à joueureuses', 'appels', '[mm_appels]' ),
			'page_espace' => array( 'Mon espace', 'mon-espace', '[mm_mon_espace]' ),
		);
		foreach ( $pages as $key => [ $title, $slug, $content ] ) {
			$id = (int) Settings::get( $key );
			if ( $id && 'page' === get_post_type( $id ) && 'trash' !== get_post_status( $id ) ) {
				continue;
			}
			$id = wp_insert_post(
				array(
					'post_type'    => 'page',
					'post_status'  => 'publish',
					'post_title'   => $title,
					'post_name'    => $slug,
					'post_content' => '<!-- wp:shortcode -->' . $content . '<!-- /wp:shortcode -->',
				)
			);
			if ( $id && ! is_wp_error( $id ) ) {
				Settings::set( $key, $id );
			}
		}
	}

	public static function espace_url( int $partie_id = 0 ): string {
		$id  = (int) Settings::get( 'page_espace' );
		$url = $id ? get_permalink( $id ) : home_url( '/' );
		if ( $partie_id && $id ) {
			$url = trailingslashit( $url ) . self::ENDPOINT . '/' . $partie_id . '/';
		}
		return $url;
	}

	public static function appels_url(): string {
		$id = (int) Settings::get( 'page_appels' );
		return $id ? get_permalink( $id ) : get_post_type_archive_link( \MurderManager\PostTypes\Partie::TYPE );
	}
}

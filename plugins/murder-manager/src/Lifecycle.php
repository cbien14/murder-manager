<?php
namespace MurderManager;

use MurderManager\PostTypes\Partie;

defined( 'ABSPATH' ) || exit;

/**
 * Tâches planifiées : passage automatique des parties en « jouée » le lendemain de leur date.
 */
final class Lifecycle {

	public const HOOK = 'mm_mark_played';

	public static function register(): void {
		add_action( self::HOOK, array( self::class, 'mark_played' ) );
		add_action( 'init', array( self::class, 'schedule' ) );
	}

	public static function schedule(): void {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( strtotime( 'tomorrow 04:00' ) ?: time(), 'daily', self::HOOK );
		}
	}

	/** @return int[] parties passées en « jouée » */
	public static function mark_played(): array {
		$done = array();
		$ids  = get_posts(
			array(
				'post_type'      => Partie::TYPE,
				'post_status'    => array( 'publish', 'draft' ),
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'meta_query'     => array(
					array(
						'key'     => 'statut',
						'value'   => array( Partie::STATUT_DATE_FIGEE, Partie::STATUT_CASTING, Partie::STATUT_PRETE ),
						'compare' => 'IN',
					),
				),
			)
		);
		foreach ( $ids as $id ) {
			$date = Partie::date_retenue( $id );
			if ( ! $date ) {
				continue;
			}
			$fin = Util::timestamp( $date->fin ?: $date->debut );
			if ( $fin && $fin < time() - 6 * HOUR_IN_SECONDS ) {
				Partie::set_statut( $id, Partie::STATUT_JOUEE );
				$done[] = $id;
			}
		}
		return $done;
	}
}

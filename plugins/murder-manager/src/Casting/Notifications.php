<?php
namespace MurderManager\Casting;

use MurderManager\Front\Pages;
use MurderManager\Mail;
use MurderManager\Recruitment\Repository;

defined( 'ABSPATH' ) || exit;

final class Notifications {

	public static function register(): void {
		add_action( 'mm_casting_published', array( self::class, 'published' ) );
	}

	public static function published( int $partie_id ): void {
		foreach ( Repository::for_partie( $partie_id, array( Repository::STATUT_RETENU ) ) as $c ) {
			if ( ! $c->user_id || ! $c->personnage_id ) {
				continue;
			}
			Mail::to_users(
				(int) $c->user_id,
				'Ton personnage pour ' . get_the_title( $partie_id ),
				sprintf(
					'<p>Le casting de <em>%s</em> est prêt : tu joueras <strong>%s</strong>.</p><p>Ta fiche et les documents de jeu seront disponibles dans ton espace dès que les MJ les auront distribués.</p>',
					esc_html( get_the_title( $partie_id ) ),
					esc_html( get_the_title( (int) $c->personnage_id ) )
				) . Mail::link( Pages::espace_url( $partie_id ), 'Voir dans mon espace' )
			);
		}
	}
}

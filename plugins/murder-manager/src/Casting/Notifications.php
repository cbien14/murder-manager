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
			\MurderManager\Emails::envoyer(
				'personnage',
				(int) $c->user_id,
				array( 'partie' => get_the_title( $partie_id ), 'personnage' => get_the_title( (int) $c->personnage_id ) ),
				Mail::link( Pages::espace_url( $partie_id ), 'Voir dans mon espace' )
			);
		}
	}
}

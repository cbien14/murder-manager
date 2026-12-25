<?php
namespace MurderManager\Recruitment;

use MurderManager\Front\Pages;
use MurderManager\Emails;
use MurderManager\Mail;
use MurderManager\PostTypes\Partie;
use MurderManager\Util;

defined( 'ABSPATH' ) || exit;

/**
 * E-mails envoyés lors des étapes du recrutement.
 */
final class Notifications {

	public static function register(): void {
		add_action( 'mm_candidature_saved', array( self::class, 'candidature_saved' ), 20, 3 );
		add_action( 'mm_candidature_withdrawn', array( self::class, 'withdrawn' ), 10, 3 );
		add_action( 'mm_candidature_status', array( self::class, 'status' ), 10, 3 );
		add_action( 'mm_date_fixed', array( self::class, 'date_fixed' ), 10, 2 );
	}

	private static function titre( int $partie_id ): string {
		return get_the_title( $partie_id );
	}

	public static function candidature_saved( int $id, int $partie_id, bool $new ): void {
		if ( ! $new ) {
			return;
		}
		$c = Repository::get( $id );
		if ( ! $c || ! $c->user_id ) {
			return;
		}
		$vars = array( 'partie' => self::titre( $partie_id ), 'joueureuse' => Util::user_name( (int) $c->user_id ) );
		Emails::envoyer( 'candidature_mj', Partie::all_mj_ids( $partie_id ), $vars, Mail::link( \MurderManager\Mj\Router::partie_url( $partie_id, 'candidatures' ), 'Voir les candidatures' ) );
		Emails::envoyer( 'candidature_joueur', (int) $c->user_id, $vars, Mail::link( get_permalink( $partie_id ), 'Voir la partie' ) );
	}

	public static function withdrawn( int $id, int $partie_id, bool $was_retenu ): void {
		$c = Repository::get( $id );
		if ( ! $c ) {
			return;
		}
		Emails::envoyer(
			'desistement',
			Partie::all_mj_ids( $partie_id ),
			array(
				'partie'     => self::titre( $partie_id ),
				'joueureuse' => Repository::display_name( $c ),
				'precision'  => $was_retenu ? ' (était retenu·e)' : '',
			)
		);
	}

	public static function status( int $id, string $statut, string $old ): void {
		$c = Repository::get( $id );
		if ( ! $c || ! $c->user_id ) {
			return;
		}
		$pid  = (int) $c->partie_id;
		$uid  = (int) $c->user_id;
		$vars = array( 'partie' => self::titre( $pid ) );
		switch ( $statut ) {
			case Repository::STATUT_RETENU:
				$date          = Partie::date_retenue( $pid );
				$vars['date']  = $date ? Util::format_datetime( $date->debut ) : 'date encore à fixer';
				$vars['lieu']  = Partie::lieu_pour( $pid, $uid ) ?: 'lieu communiqué plus tard';
				if ( \MurderManager\Forms\Questionnaire::is_filled( (int) $c->id ) ) {
					Emails::envoyer( 'retenu', $uid, $vars, Mail::link( Pages::espace_url( $pid ), 'Ouvrir mon espace' ) );
				} else {
					Emails::envoyer( 'retenu_questionnaire', $uid, $vars, Mail::link( Pages::espace_url( $pid ) . '#mm-questionnaire', 'Remplir le questionnaire' ) );
				}
				break;
			case Repository::STATUT_REFUSE:
				Emails::envoyer( 'refuse', $uid, $vars );
				break;
			case Repository::STATUT_ATTENTE:
				if ( Repository::STATUT_RETENU === $old ) {
					Emails::envoyer( 'attente', $uid, $vars );
				}
				break;
		}
	}

	public static function date_fixed( int $partie_id, int $date_id ): void {
		$date = Partie::date_retenue( $partie_id );
		if ( ! $date ) {
			return;
		}
		$users = array();
		foreach ( Repository::for_partie( $partie_id, Repository::ACTIFS ) as $c ) {
			if ( $c->user_id ) {
				$users[] = (int) $c->user_id;
			}
		}
		Emails::envoyer(
			'date_fixee',
			$users,
			array( 'partie' => self::titre( $partie_id ), 'date' => Util::format_datetime( $date->debut ) ),
			Mail::link( get_permalink( $partie_id ), 'Voir la partie' )
		);
	}
}

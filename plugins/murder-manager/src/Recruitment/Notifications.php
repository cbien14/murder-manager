<?php
namespace MurderManager\Recruitment;

use MurderManager\Front\Pages;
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
		Mail::to_users(
			Partie::all_mj_ids( $partie_id ),
			'Nouvelle candidature : ' . self::titre( $partie_id ),
			sprintf( '<p><strong>%s</strong> a candidaté pour <em>%s</em>.</p>', esc_html( Util::user_name( (int) $c->user_id ) ), esc_html( self::titre( $partie_id ) ) )
				. Mail::link( \MurderManager\Mj\Router::partie_url( $partie_id, 'candidatures' ), 'Voir les candidatures' )
		);
		Mail::to_users(
			(int) $c->user_id,
			'Candidature enregistrée : ' . self::titre( $partie_id ),
			sprintf( '<p>Ta candidature pour <em>%s</em> est bien enregistrée. Les MJ te tiendront au courant.</p>', esc_html( self::titre( $partie_id ) ) )
				. Mail::link( get_permalink( $partie_id ), 'Voir la partie' )
		);
	}

	public static function withdrawn( int $id, int $partie_id, bool $was_retenu ): void {
		$c = Repository::get( $id );
		if ( ! $c ) {
			return;
		}
		Mail::to_users(
			Partie::all_mj_ids( $partie_id ),
			'Désistement : ' . self::titre( $partie_id ),
			sprintf(
				'<p><strong>%s</strong> s\'est désisté·e de <em>%s</em>%s.</p>',
				esc_html( Repository::display_name( $c ) ),
				esc_html( self::titre( $partie_id ) ),
				$was_retenu ? ' (était retenu·e)' : ''
			)
		);
	}

	public static function status( int $id, string $statut, string $old ): void {
		$c = Repository::get( $id );
		if ( ! $c || ! $c->user_id ) {
			return;
		}
		$titre = esc_html( self::titre( (int) $c->partie_id ) );
		$date  = Partie::date_retenue( (int) $c->partie_id );
		switch ( $statut ) {
			case Repository::STATUT_RETENU:
				$body = sprintf( '<p>Bonne nouvelle : tu es retenu·e pour <em>%s</em> !</p>', $titre );
				if ( $date ) {
					$body .= sprintf( '<p>Rendez-vous le <strong>%s</strong>%s.</p>', esc_html( Util::format_datetime( $date->debut ) ), Partie::lieu_pour( (int) $c->partie_id, (int) $c->user_id ) ? ' — ' . esc_html( Partie::lieu_pour( (int) $c->partie_id, (int) $c->user_id ) ) : '' );
				}
				if ( \MurderManager\Forms\Questionnaire::is_filled( (int) $c->id ) ) {
					$body .= '<p>Le casting et les fiches arriveront ensuite dans ton espace.</p>' . Mail::link( Pages::espace_url( (int) $c->partie_id ), 'Ouvrir mon espace' );
				} else {
					$body .= '<p>Prochaine étape : remplis le questionnaire de casting pour aider les MJ à te trouver un rôle. Le casting et les fiches arriveront ensuite dans ton espace.</p>'
						. Mail::link( Pages::espace_url( (int) $c->partie_id ) . '#mm-questionnaire', 'Remplir le questionnaire' );
				}
				Mail::to_users( (int) $c->user_id, 'Tu es retenu·e : ' . self::titre( (int) $c->partie_id ), $body );
				break;
			case Repository::STATUT_REFUSE:
				Mail::to_users( (int) $c->user_id, 'Candidature : ' . self::titre( (int) $c->partie_id ), sprintf( '<p>Désolé·es, tu n\'as pas été retenu·e pour <em>%s</em> cette fois-ci. À bientôt pour une prochaine partie !</p>', $titre ) );
				break;
			case Repository::STATUT_ATTENTE:
				if ( Repository::STATUT_RETENU === $old ) {
					Mail::to_users( (int) $c->user_id, 'Liste d\'attente : ' . self::titre( (int) $c->partie_id ), sprintf( '<p>Tu es repassé·e en liste d\'attente pour <em>%s</em>. On te prévient si une place se libère.</p>', $titre ) );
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
		Mail::to_users(
			$users,
			'Date fixée : ' . self::titre( $partie_id ),
			sprintf( '<p>La date de <em>%s</em> est fixée au <strong>%s</strong>.</p>', esc_html( self::titre( $partie_id ) ), esc_html( Util::format_datetime( $date->debut ) ) )
				. '<p>Si tu n\'étais pas disponible ce jour-là, ta candidature passe en liste d\'attente.</p>'
				. Mail::link( get_permalink( $partie_id ), 'Voir la partie' )
		);
	}
}

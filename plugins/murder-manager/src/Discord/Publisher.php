<?php
namespace MurderManager\Discord;

use MurderManager\PostTypes\Partie;
use MurderManager\PostTypes\Scenario;
use MurderManager\Recruitment\Service;
use MurderManager\Settings;
use MurderManager\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Publie les appels à joueurs dans le salon d'annonces et tient le message à jour.
 * Un fil de discussion est ouvert sous chaque annonce.
 * Les appels à Discord passent par une tâche planifiée pour ne pas ralentir l'admin.
 */
final class Publisher {

	public const HOOK = 'mm_discord_sync_partie';

	public static function register(): void {
		add_action( self::HOOK, array( self::class, 'sync' ) );
		add_action( 'mm_partie_statut_change', array( self::class, 'queue' ) );
		add_action( 'mm_date_fixed', array( self::class, 'queue' ) );
		add_action( 'mm_candidature_status', array( self::class, 'queue_for_candidature' ) );
	}

	public static function enabled(): bool {
		return Client::is_configured() && Settings::get( 'discord_publish_enabled' ) && Settings::get( 'discord_announce_channel' );
	}

	public static function queue( int $partie_id ): void {
		if ( ! self::enabled() || 'publish' !== get_post_status( $partie_id ) ) {
			return;
		}
		// Ne publie que les parties ouvertes, ou met à jour un message déjà publié.
		if ( Partie::STATUT_APPEL !== Partie::statut( $partie_id ) && ! get_post_meta( $partie_id, 'discord_message_id', true ) ) {
			return;
		}
		if ( ! wp_next_scheduled( self::HOOK, array( $partie_id ) ) ) {
			wp_schedule_single_event( time(), self::HOOK, array( $partie_id ) );
		}
	}

	public static function queue_for_candidature( int $candidature_id ): void {
		$c = \MurderManager\Recruitment\Repository::get( $candidature_id );
		if ( $c ) {
			self::queue( (int) $c->partie_id );
		}
	}

	/**
	 * Crée ou met à jour le message Discord de la partie.
	 *
	 * @return true|\WP_Error
	 */
	public static function sync( int $partie_id ) {
		if ( ! self::enabled() ) {
			return new \WP_Error( 'mm_discord', 'Publication Discord désactivée.' );
		}
		$payload    = array(
			'embeds'           => array( self::embed( $partie_id ) ),
			'allowed_mentions' => array( 'parse' => array() ),
		);
		$message_id = (string) get_post_meta( $partie_id, 'discord_message_id', true );
		$channel_id = (string) get_post_meta( $partie_id, 'discord_channel_id', true ) ?: (string) Settings::get( 'discord_announce_channel' );

		if ( $message_id ) {
			$result = Client::edit_message( $channel_id, $message_id, $payload );
			// Message importé (écrit par un humain) : on ne peut pas l'éditer, ce n'est pas une erreur.
			if ( is_wp_error( $result ) && 403 === ( $result->get_error_data()['status'] ?? 0 ) ) {
				return true;
			}
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			// Annonce publiée avant l'arrivée des fils, ou fil raté : on rattrape tant que la partie n'est pas finie.
			if ( ! in_array( Partie::statut( $partie_id ), array( Partie::STATUT_JOUEE, Partie::STATUT_ANNULEE ), true ) ) {
				self::ouvrir_fil( $partie_id, $channel_id, $message_id );
			}
			return true;
		}

		$payload['content'] = '🔍 **Nouvel appel à joueureuses !**';
		$result             = Client::create_message( $channel_id, $payload );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		update_post_meta( $partie_id, 'discord_message_id', (string) $result['id'] );
		update_post_meta( $partie_id, 'discord_channel_id', $channel_id );
		Client::add_reaction( $channel_id, (string) $result['id'], (string) Settings::get( 'discord_signup_emoji' ) );
		self::ouvrir_fil( $partie_id, $channel_id, (string) $result['id'] );
		return true;
	}

	/**
	 * Ouvre, sous l'annonce, un fil où les joueurs discutent de la partie.
	 * Un échec (permission manquante…) n'empêche pas la publication : on réessaiera à la prochaine mise à jour.
	 */
	public static function ouvrir_fil( int $partie_id, string $channel_id, string $message_id ): void {
		if ( get_post_meta( $partie_id, 'discord_thread_id', true ) ) {
			return;
		}
		$result = Client::start_thread( $channel_id, $message_id, get_the_title( $partie_id ) );
		if ( ! is_wp_error( $result ) ) {
			update_post_meta( $partie_id, 'discord_thread_id', (string) ( $result['id'] ?? $message_id ) );
		} elseif ( 160004 === ( $result->get_error_data()['code'] ?? 0 ) ) {
			// Un fil existe déjà sous ce message (ouvert à la main) : c'est le même ID.
			update_post_meta( $partie_id, 'discord_thread_id', $message_id );
		} else {
			error_log( 'Murder Manager : fil Discord non créé pour la partie ' . $partie_id . ' : ' . $result->get_error_message() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
		}
	}

	public static function embed( int $partie_id ): array {
		$sid     = Partie::scenario_id( $partie_id );
		$retenue = Partie::date_retenue( $partie_id );
		$statut  = Partie::statut( $partie_id );
		$ouverte = in_array( $statut, Service::STATUTS_CANDIDATURE, true );
		$dates   = $retenue ? array( $retenue ) : Partie::dates( $partie_id );

		$fields   = array();
		$fields[] = array( 'name' => 'Statut', 'value' => Partie::statut_label( $partie_id ), 'inline' => true );
		$mjs      = array_map( array( self::class, 'mention' ), Partie::all_mj_ids( $partie_id ) );
		if ( $mjs ) {
			$fields[] = array( 'name' => 'MJ', 'value' => implode( ', ', $mjs ), 'inline' => true );
		}
		$fields[] = array(
			'name'   => 'Places',
			'value'  => $ouverte ? sprintf( '%d / %d disponibles', Service::places_restantes( $partie_id ), Partie::places_max( $partie_id ) ) : (string) Partie::places_max( $partie_id ),
			'inline' => true,
		);
		if ( $dates ) {
			$fields[] = array(
				'name'  => $retenue ? 'Date' : 'Dates proposées',
				'value' => implode( "\n", array_map( static fn( $d ) => '<t:' . Util::timestamp( $d->debut ) . ':F>', $dates ) ),
			);
		}
		if ( Partie::ville( $partie_id ) ) {
			$fields[] = array( 'name' => 'Lieu', 'value' => Partie::ville( $partie_id ) );
		}
		if ( Partie::reservee_adherents( $partie_id ) ) {
			$fields[] = array( 'name' => 'Accès', 'value' => 'Réservée aux adhérent·es' );
		}
		$tw = Scenario::trigger_warnings( $sid );
		if ( $tw ) {
			$fields[] = array( 'name' => '⚠️ Trigger warnings', 'value' => mb_substr( implode( ', ', $tw ), 0, 1000 ) );
		}

		$desc = $sid ? wp_strip_all_tags( get_the_excerpt( $sid ) ) : '';
		$embed = array(
			'title'       => mb_substr( get_the_title( $partie_id ), 0, 250 ),
			'url'         => get_permalink( $partie_id ),
			'description' => mb_substr( $desc, 0, 1500 ),
			'color'       => Partie::STATUT_ANNULEE === $statut ? 0xb3261e : ( $ouverte ? 0x1e7b4f : 0x5b2a86 ),
			'fields'      => $fields,
			'footer'      => array( 'text' => $ouverte ? sprintf( 'Réagis avec %s pour te manifester, puis donne tes dispos sur le site.', Settings::get( 'discord_signup_emoji' ) ) : 'Candidatures fermées' ),
		);
		if ( $sid && has_post_thumbnail( $sid ) ) {
			$embed['thumbnail'] = array( 'url' => get_the_post_thumbnail_url( $sid, 'medium' ) );
		}
		return $embed;
	}

	private static function mention( int $user_id ): string {
		$discord = (string) get_user_meta( $user_id, 'mm_discord_id', true );
		return $discord ? '<@' . $discord . '>' : Util::user_name( $user_id );
	}
}

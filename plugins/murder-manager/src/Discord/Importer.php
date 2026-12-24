<?php
namespace MurderManager\Discord;

use MurderManager\Membership;
use MurderManager\PostTypes\Partie;
use MurderManager\Recruitment\Repository;
use MurderManager\Organisation\Parties;
use MurderManager\Roles;
use MurderManager\Schema;
use MurderManager\Settings;
use MurderManager\Util;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Lit les salons Discord : les annonces écrites à la main deviennent des imports « à valider »,
 * et les réactions sur les annonces deviennent des candidatures.
 */
final class Importer {

	public const HOOK     = 'mm_discord_import';
	public const SCHEDULE = 'mm_15min';

	public const STATUT_A_VALIDER = 'a_valider';
	public const STATUT_IMPORTE   = 'importe';
	public const STATUT_IGNORE    = 'ignore';

	/** Paquets de 100 messages lus au plus par salon et par passage. */
	public const PAGES_MAX = 50;

	/** Annonces affichées par page dans les écrans de relecture. */
	public const PAR_PAGE = 20;

	public static function register(): void {
		add_filter( 'cron_schedules', array( self::class, 'schedules' ) );
		add_action( self::HOOK, array( self::class, 'run' ) );
		add_action( 'init', array( self::class, 'schedule' ) );
	}

	public static function schedules( array $schedules ): array {
		$schedules[ self::SCHEDULE ] = array(
			'interval' => 15 * MINUTE_IN_SECONDS,
			'display'  => 'Toutes les 15 minutes',
		);
		return $schedules;
	}

	public static function enabled(): bool {
		return Client::is_configured() && Settings::get( 'discord_import_enabled' ) && self::channels();
	}

	public static function schedule(): void {
		$next = wp_next_scheduled( self::HOOK );
		if ( self::enabled() && ! $next ) {
			wp_schedule_event( time() + 60, self::SCHEDULE, self::HOOK );
		} elseif ( ! self::enabled() && $next ) {
			wp_clear_scheduled_hook( self::HOOK );
		}
	}

	/** @return string[] */
	public static function channels(): array {
		$raw = (string) Settings::get( 'discord_import_channels' ) ?: (string) Settings::get( 'discord_announce_channel' );
		return array_values( array_filter( array_map( 'trim', preg_split( '/[\s,;]+/', $raw ) ), static fn( $c ) => ctype_digit( $c ) ) );
	}

	/**
	 * Import complet : nouveaux messages puis réactions.
	 *
	 * @return array{messages:int,annonces:int,candidatures:int,erreurs:string[]}
	 */
	public static function run( ?int $since = null ): array {
		$report = array( 'messages' => 0, 'annonces' => 0, 'candidatures' => 0, 'erreurs' => array() );
		if ( ! Client::is_configured() ) {
			$report['erreurs'][] = 'Bot Discord non configuré.';
			return $report;
		}
		foreach ( self::channels() as $channel ) {
			$r = self::import_channel( $channel, $since );
			if ( is_wp_error( $r ) ) {
				$report['erreurs'][] = $channel . ' : ' . $r->get_error_message();
				continue;
			}
			$report['messages'] += $r['messages'];
			$report['annonces'] += $r['annonces'];
		}
		$report['candidatures'] = self::sync_reactions( $report['erreurs'] );
		update_option( 'mm_discord_last_import', array( 'date' => Util::now(), 'report' => $report ), false );
		return $report;
	}

	/**
	 * Lit les messages d'un salon. Sans $since : uniquement ceux postés depuis le dernier passage.
	 * Avec $since (timestamp) : reprend l'historique depuis cette date.
	 *
	 * @return array{messages:int,annonces:int}|WP_Error
	 */
	public static function import_channel( string $channel, ?int $since = null ) {
		$option = 'mm_discord_last_' . $channel;
		$after  = $since ? Client::time_snowflake( $since ) : (string) get_option( $option, '' );
		if ( '' === $after ) {
			// Premier passage sans date : on part des 30 derniers jours.
			$after = Client::time_snowflake( time() - 30 * DAY_IN_SECONDS );
		}
		$count   = array( 'messages' => 0, 'annonces' => 0 );
		$last_id = $after;
		$pages   = 0;

		do {
			$batch = Client::messages( $channel, array( 'after' => $last_id ) );
			if ( is_wp_error( $batch ) ) {
				return $batch;
			}
			// L'API renvoie du plus récent au plus ancien : on traite dans l'ordre chronologique.
			usort( $batch, static fn( $a, $b ) => strcmp( str_pad( $a['id'], 20, '0', STR_PAD_LEFT ), str_pad( $b['id'], 20, '0', STR_PAD_LEFT ) ) );
			foreach ( $batch as $msg ) {
				++$count['messages'];
				$last_id = (string) $msg['id'];
				if ( self::store_message( $channel, $msg ) ) {
					++$count['annonces'];
				}
			}
			// Progression gardée à chaque paquet : un import coupé (erreur, délai dépassé) reprend où il s'était arrêté.
			if ( self::compare_ids( $last_id, (string) get_option( $option, '0' ) ) > 0 ) {
				update_option( $option, $last_id, false );
			}
			++$pages;
		} while ( count( $batch ) === 100 && $pages < self::PAGES_MAX );

		return $count;
	}

	private static function compare_ids( string $a, string $b ): int {
		return strcmp( str_pad( $a, 20, '0', STR_PAD_LEFT ), str_pad( $b, 20, '0', STR_PAD_LEFT ) );
	}

	/** Enregistre un message s'il ressemble à une annonce de partie. */
	public static function store_message( string $channel, array $msg ): bool {
		global $wpdb;
		$t = Schema::table( 'discord_imports' );
		if ( ! empty( $msg['author']['bot'] ) || self::partie_for_message( (string) $msg['id'] ) ) {
			return false;
		}
		if ( $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $t WHERE message_id = %s", $msg['id'] ) ) ) { // phpcs:ignore WordPress.DB
			return false;
		}
		$content = (string) ( $msg['content'] ?? '' );
		foreach ( (array) ( $msg['embeds'] ?? array() ) as $e ) {
			$content .= "\n" . ( $e['title'] ?? '' ) . "\n" . ( $e['description'] ?? '' );
		}
		$posted = isset( $msg['timestamp'] ) ? (int) strtotime( $msg['timestamp'] ) : Client::snowflake_time( (string) $msg['id'] );
		$parsed = MessageParser::parse( $content, $posted );
		if ( ! $parsed['est_annonce'] ) {
			return false;
		}
		$wpdb->insert(
			$t,
			array(
				'message_id'        => (string) $msg['id'],
				'channel_id'        => $channel,
				'auteur_discord_id' => (string) ( $msg['author']['id'] ?? '' ),
				'auteur_nom'        => (string) ( $msg['author']['global_name'] ?? $msg['author']['username'] ?? '' ),
				'contenu'           => $content,
				'poste_le'          => wp_date( 'Y-m-d H:i:s', $posted ),
				'donnees_json'      => wp_json_encode( $parsed ),
				'statut'            => self::STATUT_A_VALIDER,
				'created_at'        => Util::now(),
			)
		);
		do_action( 'mm_discord_message_imported', (int) $wpdb->insert_id );
		return true;
	}

	public static function partie_for_message( string $message_id ): int {
		$ids = get_posts(
			array(
				'post_type'      => Partie::TYPE,
				'post_status'    => 'any',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'meta_key'       => 'discord_message_id',
				'meta_value'     => $message_id,
			)
		);
		return $ids ? (int) $ids[0] : 0;
	}

	/**
	 * Annonces à valider, des plus récentes aux plus anciennes.
	 * $auteur : ID Discord pour ne garder que ses annonces, null pour toutes.
	 *
	 * @return object[]
	 */
	public static function pending( ?string $auteur = null, int $limit = 0, int $offset = 0 ): array {
		global $wpdb;
		$t   = Schema::table( 'discord_imports' );
		$sql = $wpdb->prepare( "SELECT * FROM $t WHERE statut = %s", self::STATUT_A_VALIDER ); // phpcs:ignore WordPress.DB
		if ( null !== $auteur ) {
			$sql .= $wpdb->prepare( ' AND auteur_discord_id = %s', $auteur );
		}
		$sql .= ' ORDER BY poste_le DESC, id DESC';
		if ( $limit > 0 ) {
			$sql .= $wpdb->prepare( ' LIMIT %d OFFSET %d', $limit, max( 0, $offset ) );
		}
		return $wpdb->get_results( $sql ); // phpcs:ignore WordPress.DB
	}

	public static function count_pending( ?string $auteur = null ): int {
		global $wpdb;
		$t   = Schema::table( 'discord_imports' );
		$sql = $wpdb->prepare( "SELECT COUNT(*) FROM $t WHERE statut = %s", self::STATUT_A_VALIDER ); // phpcs:ignore WordPress.DB
		if ( null !== $auteur ) {
			$sql .= $wpdb->prepare( ' AND auteur_discord_id = %s', $auteur );
		}
		return (int) $wpdb->get_var( $sql ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Auteur dont ce membre peut relire les annonces : null = toutes (admin), '' = aucune (compte Discord non relié).
	 */
	public static function auteur_pour( int $user_id ): ?string {
		if ( Roles::is_admin( $user_id ) ) {
			return null;
		}
		return $user_id ? (string) get_user_meta( $user_id, 'mm_discord_id', true ) : '';
	}

	/** @return object[] annonces que ce membre peut relire : les siennes (compte Discord relié), toutes pour un admin */
	public static function pending_for( int $user_id, int $limit = 0, int $offset = 0 ): array {
		$auteur = self::auteur_pour( $user_id );
		return '' === $auteur ? array() : self::pending( $auteur, $limit, $offset );
	}

	public static function count_pending_for( int $user_id ): int {
		$auteur = self::auteur_pour( $user_id );
		return '' === $auteur ? 0 : self::count_pending( $auteur );
	}

	/** « 2025-09-01 » (champ date) → « 2025-09-01 00:00:00 », sinon null (= pas de limite). */
	public static function date_avant( string $jour ): ?string {
		return preg_match( '/^\d{4}-\d{2}-\d{2}$/', $jour ) ? $jour . ' 00:00:00' : null;
	}

	/**
	 * Ignore d'un coup les annonces à valider que ce membre peut relire, éventuellement seulement celles postées avant une date.
	 *
	 * @param string|null $avant date mysql (exclue) ou null pour toutes
	 * @return int nombre d'annonces ignorées
	 */
	public static function ignore_all( int $user_id, ?string $avant = null ): int {
		global $wpdb;
		$auteur = self::auteur_pour( $user_id );
		if ( '' === $auteur ) {
			return 0;
		}
		$t   = Schema::table( 'discord_imports' );
		$sql = $wpdb->prepare( "UPDATE $t SET statut = %s WHERE statut = %s", self::STATUT_IGNORE, self::STATUT_A_VALIDER ); // phpcs:ignore WordPress.DB
		if ( null !== $auteur ) {
			$sql .= $wpdb->prepare( ' AND auteur_discord_id = %s', $auteur );
		}
		if ( $avant ) {
			$sql .= $wpdb->prepare( ' AND poste_le < %s', $avant );
		}
		return (int) $wpdb->query( $sql ); // phpcs:ignore WordPress.DB
	}

	public static function can_review( int $user_id, object $import ): bool {
		if ( Roles::is_admin( $user_id ) ) {
			return true;
		}
		$discord = $user_id ? (string) get_user_meta( $user_id, 'mm_discord_id', true ) : '';
		return '' !== $discord && $discord === (string) $import->auteur_discord_id;
	}

	public static function get( int $id ): ?object {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Schema::table( 'discord_imports' ) . ' WHERE id = %d', $id ) ) ?: null; // phpcs:ignore WordPress.DB
	}

	public static function set_status( int $id, string $statut, ?int $partie_id = null ): void {
		global $wpdb;
		$wpdb->update( Schema::table( 'discord_imports' ), array( 'statut' => $statut, 'partie_id' => $partie_id ), array( 'id' => $id ) );
	}

	/** Utilisateur WP relié à un compte Discord. */
	public static function user_for_discord( string $discord_id ): int {
		if ( '' === $discord_id ) {
			return 0;
		}
		$ids = get_users( array( 'meta_key' => 'mm_discord_id', 'meta_value' => $discord_id, 'number' => 1, 'fields' => 'ID' ) );
		return $ids ? (int) $ids[0] : 0;
	}

	/**
	 * Transforme un import en partie (après relecture du MJ).
	 *
	 * @param array $data scenario_id, titre, dates (mysql[]), lieu, places, mj_id
	 */
	public static function convert( int $import_id, array $data ): int|WP_Error {
		$import = self::get( $import_id );
		if ( ! $import || self::STATUT_A_VALIDER !== $import->statut ) {
			return new WP_Error( 'mm_import', 'Import introuvable ou déjà traité.' );
		}
		if ( empty( $data['scenario_id'] ) ) {
			return new WP_Error( 'mm_import', 'Choisissez le scénario.' );
		}
		$dates = array_values( array_filter( (array) ( $data['dates'] ?? array() ) ) );
		sort( $dates );
		$past = $dates && Util::timestamp( end( $dates ) ) < time();
		$mj   = (int) ( $data['mj_id'] ?? 0 ) ?: self::user_for_discord( $import->auteur_discord_id ) ?: get_current_user_id();
		// Même règle que sur le site : seul·es celleux qui peuvent proposer une partie en sont MJ.
		// Une partie déjà jouée n'est importée que pour l'historique : elle passe.
		if ( ! $past && ! Roles::can_propose( $mj ) ) {
			$nom = get_userdata( $mj ) ? get_userdata( $mj )->display_name : 'Ce compte';
			return new WP_Error( 'mm_import', sprintf( 'Seul·es les adhérent·es peuvent proposer une partie : %s ne l\'est pas. Choisissez un·e autre MJ.', $nom ) );
		}

		$partie_id = wp_insert_post(
			wp_slash(
				array(
					'post_type'    => Partie::TYPE,
					'post_status'  => 'publish',
					'post_author'  => $mj,
					'post_title'   => sanitize_text_field( $data['titre'] ?? '' ) ?: get_the_title( (int) $data['scenario_id'] ),
					'post_content' => Util::texte( $import->contenu ),
				)
			),
			true
		);
		if ( is_wp_error( $partie_id ) ) {
			return $partie_id;
		}
		update_post_meta( $partie_id, 'scenario_id', (int) $data['scenario_id'] );
		update_post_meta( $partie_id, 'lieu', sanitize_text_field( $data['lieu'] ?? '' ) );
		update_post_meta( $partie_id, 'places_max', absint( $data['places'] ?? 0 ) ?: '' );
		update_post_meta( $partie_id, 'source', 'discord' );
		update_post_meta( $partie_id, 'discord_message_id', $import->message_id );
		update_post_meta( $partie_id, 'discord_channel_id', $import->channel_id );
		Partie::save_dates( $partie_id, array_map( static fn( $d ) => array( 'debut' => $d ), $dates ) );
		if ( 1 === count( $dates ) ) {
			update_post_meta( $partie_id, 'date_retenue_id', (int) Partie::dates( $partie_id )[0]->id );
		}
		// Statut posé directement : une partie importée ne doit pas être republiée sur Discord.
		update_post_meta( $partie_id, 'statut', $past ? Partie::STATUT_JOUEE : Partie::STATUT_APPEL );
		self::set_status( $import_id, self::STATUT_IMPORTE, $partie_id );

		// Les réactions déjà présentes deviennent des candidatures (retenues si la partie est passée).
		$errors = array();
		self::sync_partie_reactions( $partie_id, $errors, $past ? Repository::STATUT_RETENU : Repository::STATUT_CANDIDAT );
		// Réglage « accord d'un administrateur » : la partie attend, même si l'annonce est déjà sur Discord.
		if ( ! $past && Parties::attend_validation( $partie_id, get_current_user_id() ) ) {
			update_post_meta( $partie_id, 'statut', Partie::STATUT_BROUILLON );
			wp_update_post( array( 'ID' => $partie_id, 'post_status' => 'draft' ) );
			Parties::demander_validation( $partie_id );
		}
		return $partie_id;
	}

	/**
	 * Réactions sur les messages liés à des parties ouvertes → candidatures (source discord).
	 *
	 * @return int candidatures créées
	 */
	public static function sync_reactions( array &$errors ): int {
		$ids     = get_posts(
			array(
				'post_type'      => Partie::TYPE,
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'meta_query'     => array(
					'relation' => 'AND',
					array( 'key' => 'discord_message_id', 'compare' => 'EXISTS' ),
					array( 'key' => 'discord_message_id', 'value' => '', 'compare' => '!=' ),
					array( 'key' => 'statut', 'value' => array( Partie::STATUT_APPEL, Partie::STATUT_DATE_FIGEE ), 'compare' => 'IN' ),
				),
			)
		);
		$created = 0;
		foreach ( $ids as $partie_id ) {
			$created += self::sync_partie_reactions( (int) $partie_id, $errors );
		}
		return $created;
	}

	public static function sync_partie_reactions( int $partie_id, array &$errors, string $statut = Repository::STATUT_CANDIDAT ): int {
		$message = (string) get_post_meta( $partie_id, 'discord_message_id', true );
		$channel = (string) get_post_meta( $partie_id, 'discord_channel_id', true );
		if ( ! $message || ! $channel ) {
			return 0;
		}
		$users = Client::reactions( $channel, $message, (string) Settings::get( 'discord_signup_emoji' ) );
		if ( is_wp_error( $users ) ) {
			$errors[] = get_the_title( $partie_id ) . ' : ' . $users->get_error_message();
			return 0;
		}
		$created = 0;
		$present = array();
		foreach ( $users as $u ) {
			if ( ! empty( $u['bot'] ) ) {
				continue;
			}
			$discord_id = (string) $u['id'];
			$present[]  = $discord_id;
			$user_id    = self::user_for_discord( $discord_id );
			if ( $user_id && in_array( $user_id, Partie::all_mj_ids( $partie_id ), true ) ) {
				continue;
			}
			if ( $user_id && Partie::reservee_adherents( $partie_id ) && ! Membership::is_adherent( $user_id ) ) {
				continue;
			}
			$existing = $user_id ? Repository::find( $partie_id, $user_id ) : null;
			$existing = $existing ?: Repository::find_by_discord( $partie_id, $discord_id );
			if ( $existing ) {
				if ( Repository::STATUT_DESISTE === $existing->statut && 'discord' === $existing->source ) {
					Repository::update( (int) $existing->id, array( 'statut' => $statut ) );
				}
				continue;
			}
			Repository::insert(
				array(
					'partie_id'   => $partie_id,
					'user_id'     => $user_id ?: null,
					'discord_id'  => $discord_id,
					'discord_nom' => (string) ( $u['global_name'] ?? $u['username'] ?? '' ),
					'statut'      => $statut,
					'source'      => 'discord',
				)
			);
			++$created;
		}
		// Réaction retirée : la candidature venue de Discord (pas encore traitée par le MJ) est retirée.
		foreach ( Repository::for_partie( $partie_id, array( Repository::STATUT_CANDIDAT ) ) as $c ) {
			if ( 'discord' === $c->source && $c->discord_id && ! in_array( $c->discord_id, $present, true ) ) {
				Repository::update( (int) $c->id, array( 'statut' => Repository::STATUT_DESISTE ) );
			}
		}
		return $created;
	}
}

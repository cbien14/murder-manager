<?php
namespace MurderManager\Discord;

use MurderManager\Settings;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Client minimal de l'API REST Discord (v10). Pas de connexion gateway : compatible hébergement mutualisé.
 */
final class Client {

	public const API = 'https://discord.com/api/v10';

	public static function is_configured(): bool {
		return '' !== (string) Settings::get( 'discord_bot_token' );
	}

	/**
	 * Requête authentifiée par le bot (ou par un jeton OAuth utilisateur si $bearer est fourni).
	 *
	 * @return array|WP_Error corps JSON décodé
	 */
	public static function request( string $method, string $path, ?array $body = null, ?string $bearer = null, int $retry = 1 ) {
		$token = $bearer ? 'Bearer ' . $bearer : 'Bot ' . Settings::get( 'discord_bot_token' );
		$args  = array(
			'method'  => $method,
			'timeout' => 15,
			'headers' => array(
				'Authorization' => $token,
				'User-Agent'    => 'DiscordBot (murder-manager, ' . MM_VERSION . ')',
			),
		);
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
		}
		$response = wp_remote_request( self::API . $path, $args );
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		if ( 429 === $code && $retry > 0 ) {
			$wait = (float) ( $data['retry_after'] ?? 1 );
			if ( $wait <= 5 ) {
				usleep( (int) ( $wait * 1e6 ) );
				return self::request( $method, $path, $body, $bearer, $retry - 1 );
			}
		}
		if ( $code < 200 || $code >= 300 ) {
			return new WP_Error( 'mm_discord_' . $code, sprintf( 'Discord a répondu %d : %s', $code, $data['message'] ?? 'erreur inconnue' ), array( 'status' => $code, 'code' => (int) ( $data['code'] ?? 0 ) ) );
		}
		return is_array( $data ) ? $data : array();
	}

	/** @return array|WP_Error messages (du plus récent au plus ancien) */
	public static function messages( string $channel_id, array $query = array() ) {
		$query = array_merge( array( 'limit' => 100 ), $query );
		return self::request( 'GET', '/channels/' . rawurlencode( $channel_id ) . '/messages?' . http_build_query( $query ) );
	}

	/** @return array|WP_Error utilisateurs ayant réagi avec l'emoji */
	public static function reactions( string $channel_id, string $message_id, string $emoji ) {
		$users = array();
		$after = null;
		do {
			$query = array( 'limit' => 100 ) + ( $after ? array( 'after' => $after ) : array() );
			$page  = self::request( 'GET', '/channels/' . rawurlencode( $channel_id ) . '/messages/' . rawurlencode( $message_id ) . '/reactions/' . rawurlencode( $emoji ) . '?' . http_build_query( $query ) );
			if ( is_wp_error( $page ) ) {
				return $page;
			}
			$users = array_merge( $users, $page );
			$after = $page ? end( $page )['id'] : null;
		} while ( count( $page ) === 100 );
		return $users;
	}

	public static function create_message( string $channel_id, array $payload ) {
		return self::request( 'POST', '/channels/' . rawurlencode( $channel_id ) . '/messages', $payload );
	}

	public static function edit_message( string $channel_id, string $message_id, array $payload ) {
		return self::request( 'PATCH', '/channels/' . rawurlencode( $channel_id ) . '/messages/' . rawurlencode( $message_id ), $payload );
	}

	/** Ouvre un fil de discussion public sous un message (l'ID du fil est celui du message). */
	public static function start_thread( string $channel_id, string $message_id, string $name ) {
		return self::request(
			'POST',
			'/channels/' . rawurlencode( $channel_id ) . '/messages/' . rawurlencode( $message_id ) . '/threads',
			array(
				'name'                  => mb_substr( $name, 0, 100 ),
				'auto_archive_duration' => 10080,
			)
		);
	}

	public static function add_reaction( string $channel_id, string $message_id, string $emoji ) {
		return self::request( 'PUT', '/channels/' . rawurlencode( $channel_id ) . '/messages/' . rawurlencode( $message_id ) . '/reactions/' . rawurlencode( $emoji ) . '/@me' );
	}

	/** Identité du bot (test de connexion). */
	public static function me() {
		return self::request( 'GET', '/users/@me' );
	}

	/** Date de création encodée dans un identifiant Discord (snowflake). */
	public static function snowflake_time( string $id ): int {
		return (int) floor( ( ( (int) $id >> 22 ) + 1420070400000 ) / 1000 );
	}

	/** Snowflake minimal correspondant à un instant (pour paginer "après telle date"). */
	public static function time_snowflake( int $timestamp ): string {
		return (string) ( ( $timestamp * 1000 - 1420070400000 ) << 22 );
	}
}

<?php
namespace MurderManager\HelloAsso;

use MurderManager\Settings;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Appels à l'API HelloAsso v5 (jeton OAuth2 « client credentials », mis en cache).
 * Mode test = environnement sandbox de HelloAsso : aucun vrai paiement.
 */
final class Client {

	private const TOKEN = 'mm_helloasso_token';

	public static function is_configured(): bool {
		return '' !== (string) Settings::get( 'helloasso_client_id' )
			&& '' !== (string) Settings::get( 'helloasso_client_secret' )
			&& '' !== self::org();
	}

	public static function sandbox(): bool {
		return (bool) Settings::get( 'helloasso_sandbox' );
	}

	public static function base(): string {
		return self::sandbox() ? 'https://api.helloasso-sandbox.com' : 'https://api.helloasso.com';
	}

	/** Nom court de l'organisation, tel qu'il apparaît dans les adresses HelloAsso. */
	public static function org(): string {
		return sanitize_title( (string) Settings::get( 'helloasso_org' ) );
	}

	/** Les adresses de paiement renvoyées par l'API doivent pointer chez HelloAsso. */
	public static function is_helloasso_url( string $url ): bool {
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		return 'https' === wp_parse_url( $url, PHP_URL_SCHEME ) && (bool) preg_match( '/(^|\.)helloasso(-sandbox)?\.com$/', $host );
	}

	/**
	 * Adresse du site telle que HelloAsso doit la voir pour y renvoyer le joueur.
	 * Le réglage « adresse publique » remplace l'adresse du site (ex. un tunnel https en local).
	 */
	public static function url_publique( string $url ): string {
		$publique = untrailingslashit( (string) Settings::get( 'helloasso_url_publique' ) );
		$site     = untrailingslashit( home_url() );
		if ( '' !== $publique && str_starts_with( $url, $site ) ) {
			return $publique . substr( $url, strlen( $site ) );
		}
		return $url;
	}

	/** HelloAsso refuse les adresses de retour qui ne sont pas en https sur un domaine public. */
	public static function adresse_acceptee( string $url ): bool {
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		if ( 'https' !== wp_parse_url( $url, PHP_URL_SCHEME ) || '' === $host || ! str_contains( $host, '.' ) ) {
			return false;
		}
		if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return false;
		}
		return ! preg_match( '/\.(localhost|local|test|internal|lan)$/', $host );
	}

	/** Raison pour laquelle le paiement en ligne ne peut pas marcher sur ce site, ou '' si tout va bien. */
	public static function probleme_retour(): string {
		$url = self::url_publique( home_url( '/' ) );
		if ( self::adresse_acceptee( $url ) ) {
			return '';
		}
		return sprintf( 'HelloAsso n\'accepte pas de renvoyer les joueurs vers %s : il faut une adresse publique en https. Renseigne « Adresse publique du site » dans les réglages HelloAsso.', untrailingslashit( $url ) );
	}

	public static function forget_token(): void {
		delete_transient( self::TOKEN );
	}

	private static function token(): string|WP_Error {
		$cached = get_transient( self::TOKEN );
		if ( is_array( $cached ) && ( $cached['base'] ?? '' ) === self::base() ) {
			return (string) $cached['token'];
		}
		$response = wp_remote_post(
			self::base() . '/oauth2/token',
			array(
				'timeout' => 15,
				'body'    => array(
					'grant_type'    => 'client_credentials',
					'client_id'     => (string) Settings::get( 'helloasso_client_id' ),
					'client_secret' => (string) Settings::get( 'helloasso_client_secret' ),
				),
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( empty( $body['access_token'] ) ) {
			return new WP_Error( 'mm_helloasso', 'HelloAsso refuse l\'identifiant ou le secret de l\'API (vérifie aussi le mode test).' );
		}
		set_transient( self::TOKEN, array( 'token' => (string) $body['access_token'], 'base' => self::base() ), max( 60, (int) ( $body['expires_in'] ?? 1800 ) - 120 ) );
		return (string) $body['access_token'];
	}

	/**
	 * @param string     $path  chemin après /v5, ex. /organizations/mon-asso
	 * @return array|WP_Error corps JSON décodé
	 */
	public static function request( string $method, string $path, array $query = array(), ?array $body = null, bool $retry = true ): array|WP_Error {
		if ( ! self::is_configured() ) {
			return new WP_Error( 'mm_helloasso', 'HelloAsso n\'est pas configuré.' );
		}
		$token = self::token();
		if ( is_wp_error( $token ) ) {
			return $token;
		}
		$args = array(
			'method'  => $method,
			'timeout' => 20,
			'headers' => array(
				'Authorization' => 'Bearer ' . $token,
				'Accept'        => 'application/json',
			),
		);
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
		}
		$url      = self::base() . '/v5' . $path . ( $query ? '?' . http_build_query( $query ) : '' );
		$response = wp_remote_request( $url, $args );
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( 401 === $code && $retry ) {
			self::forget_token();
			return self::request( $method, $path, $query, $body, false );
		}
		if ( $code < 200 || $code >= 300 ) {
			$detail = is_array( $data ) ? (string) ( $data['message'] ?? $data['errors'][0]['message'] ?? '' ) : '';
			return new WP_Error( 'mm_helloasso', trim( sprintf( 'HelloAsso a répondu %d. %s', $code, $detail ) ), array( 'status' => $code ) );
		}
		return is_array( $data ) ? $data : array();
	}

	/** Vérifie les identifiants et l'organisation. Renvoie le nom de l'organisation. */
	public static function test(): string|WP_Error {
		self::forget_token();
		$org = self::request( 'GET', '/organizations/' . rawurlencode( self::org() ) );
		return is_wp_error( $org ) ? $org : (string) ( $org['name'] ?? self::org() );
	}

	/**
	 * Parcourt toutes les pages d'une liste HelloAsso.
	 *
	 * @return array[]|WP_Error
	 */
	public static function all_pages( string $path, array $query = array(), int $max_pages = 100 ): array|WP_Error {
		$items = array();
		$query = array_merge( array( 'pageSize' => 100 ), $query );
		for ( $page = 0; $page < $max_pages; $page++ ) {
			$result = self::request( 'GET', $path, $query );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			$data  = (array) ( $result['data'] ?? array() );
			$items = array_merge( $items, $data );
			$next  = (string) ( $result['pagination']['continuationToken'] ?? '' );
			if ( count( $data ) < (int) $query['pageSize'] || '' === $next ) {
				break;
			}
			$query['continuationToken'] = $next;
		}
		return $items;
	}
}

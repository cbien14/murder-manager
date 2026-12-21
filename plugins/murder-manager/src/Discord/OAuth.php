<?php
namespace MurderManager\Discord;

use MurderManager\Front\Pages;
use MurderManager\Front\Templates;
use MurderManager\Roles;
use MurderManager\Schema;
use MurderManager\Settings;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * « Se connecter avec Discord » (OAuth2) : crée ou relie le compte WordPress au compte Discord.
 * URL de redirection à déclarer dans le portail Discord : self::redirect_uri().
 */
final class OAuth {

	public const AUTHORIZE = 'https://discord.com/oauth2/authorize';

	public static function register(): void {
		add_action( 'init', array( self::class, 'route' ) );
		add_action( 'mm_login_buttons', array( self::class, 'button' ) );
		add_action( 'login_form', array( self::class, 'login_form_button' ) );
		add_action( 'mm_espace_top', array( self::class, 'link_prompt' ) );
		add_action( 'show_user_profile', array( self::class, 'profile' ) );
		add_action( 'edit_user_profile', array( self::class, 'profile' ) );
	}

	public static function is_configured(): bool {
		return '' !== (string) Settings::get( 'discord_client_id' ) && '' !== (string) Settings::get( 'discord_client_secret' );
	}

	public static function redirect_uri(): string {
		return home_url( '/?mm_discord=callback' );
	}

	public static function start_url( string $redirect = '', bool $link = false ): string {
		return add_query_arg(
			array_filter(
				array(
					'mm_discord' => 'login',
					'redirect'   => $redirect ?: null,
					'link'       => $link ? 1 : null,
				)
			),
			home_url( '/' )
		);
	}

	public static function button( string $redirect = '' ): void {
		if ( self::is_configured() ) {
			printf( '<a class="mm-button mm-button-discord" href="%s">Se connecter avec Discord</a>', esc_url( self::start_url( $redirect ) ) );
		}
	}

	public static function login_form_button(): void {
		if ( self::is_configured() ) {
			$redirect = isset( $_REQUEST['redirect_to'] ) ? esc_url_raw( wp_unslash( $_REQUEST['redirect_to'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
			printf(
				'<p style="margin:0 0 16px"><a class="button button-large" style="width:100%%;text-align:center;background:#5865f2;border-color:#5865f2;color:#fff" href="%s">Se connecter avec Discord</a></p>',
				esc_url( self::start_url( $redirect ) )
			);
		}
	}

	public static function link_prompt( int $user_id ): void {
		if ( ! self::is_configured() ) {
			return;
		}
		$name = (string) get_user_meta( $user_id, 'mm_discord_username', true );
		if ( $name ) {
			printf( '<p class="mm-muted">Compte Discord relié : <strong>%s</strong></p>', esc_html( $name ) );
		} else {
			printf( '<p class="mm-notice">Relie ton compte Discord pour que tes inscriptions faites sur le serveur apparaissent ici. <a class="mm-button mm-button-discord" href="%s">Relier Discord</a></p>', esc_url( self::start_url( Pages::espace_url(), true ) ) );
		}
	}

	public static function profile( \WP_User $user ): void {
		$name = (string) get_user_meta( $user->ID, 'mm_discord_username', true );
		echo '<h2>Discord</h2><table class="form-table"><tr><th>Compte relié</th><td>';
		echo $name ? esc_html( $name . ' (' . get_user_meta( $user->ID, 'mm_discord_id', true ) . ')' ) : '—';
		if ( get_current_user_id() === $user->ID && self::is_configured() ) {
			printf( ' <a class="button" href="%s">%s</a>', esc_url( self::start_url( admin_url( 'profile.php' ), true ) ), $name ? 'Changer' : 'Relier mon compte Discord' );
		}
		echo '</td></tr></table>';
	}

	public static function route(): void {
		$step = sanitize_key( $_GET['mm_discord'] ?? '' ); // phpcs:ignore WordPress.Security.NonceVerification
		if ( 'login' === $step ) {
			self::redirect_to_discord();
		} elseif ( 'callback' === $step ) {
			self::callback();
		}
	}

	private static function scopes(): string {
		$scopes = array( 'identify', 'email' );
		if ( Settings::get( 'discord_guild_id' ) && Settings::get( 'discord_adherent_role_id' ) ) {
			$scopes[] = 'guilds.members.read';
		}
		return implode( ' ', $scopes );
	}

	private static function redirect_to_discord(): void {
		if ( ! self::is_configured() ) {
			wp_die( 'La connexion Discord n\'est pas configurée.' );
		}
		$state = wp_generate_password( 32, false );
		set_transient(
			'mm_oauth_' . $state,
			array(
				'redirect' => wp_validate_redirect( esc_url_raw( wp_unslash( $_GET['redirect'] ?? '' ) ), Pages::espace_url() ), // phpcs:ignore WordPress.Security.NonceVerification
				'link'     => ! empty( $_GET['link'] ) ? get_current_user_id() : 0, // phpcs:ignore WordPress.Security.NonceVerification
			),
			15 * MINUTE_IN_SECONDS
		);
		wp_redirect( // phpcs:ignore WordPress.Security.SafeRedirect -- domaine Discord
			add_query_arg(
				array(
					'client_id'     => rawurlencode( (string) Settings::get( 'discord_client_id' ) ),
					'redirect_uri'  => rawurlencode( self::redirect_uri() ),
					'response_type' => 'code',
					'scope'         => rawurlencode( self::scopes() ),
					'state'         => $state,
					'prompt'        => 'none',
				),
				self::AUTHORIZE
			)
		);
		exit;
	}

	private static function callback(): void {
		$state = sanitize_text_field( wp_unslash( $_GET['state'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification
		$data  = $state ? get_transient( 'mm_oauth_' . $state ) : false;
		if ( ! $data ) {
			wp_die( 'Session de connexion expirée, recommence.', 'Discord', array( 'response' => 400 ) );
		}
		delete_transient( 'mm_oauth_' . $state );

		if ( ! empty( $_GET['error'] ) || empty( $_GET['code'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			wp_safe_redirect( $data['redirect'] );
			exit;
		}
		$result = self::handle_code( sanitize_text_field( wp_unslash( $_GET['code'] ) ), (int) $data['link'] ); // phpcs:ignore WordPress.Security.NonceVerification
		if ( is_wp_error( $result ) ) {
			wp_die( esc_html( $result->get_error_message() ), 'Discord', array( 'response' => 400, 'back_link' => true ) );
		}
		wp_set_current_user( $result );
		wp_set_auth_cookie( $result, true );
		Templates::flash( $data['link'] ? 'Ton compte Discord est relié.' : 'Connecté avec Discord.' );
		wp_safe_redirect( $data['redirect'] );
		exit;
	}

	/**
	 * Échange le code, récupère l'identité Discord et retourne l'utilisateur WP (créé ou relié).
	 */
	public static function handle_code( string $code, int $link_user_id = 0 ): int|WP_Error {
		$response = wp_remote_post(
			Client::API . '/oauth2/token',
			array(
				'timeout' => 15,
				'body'    => array(
					'client_id'     => Settings::get( 'discord_client_id' ),
					'client_secret' => Settings::get( 'discord_client_secret' ),
					'grant_type'    => 'authorization_code',
					'code'          => $code,
					'redirect_uri'  => self::redirect_uri(),
				),
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$token = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( empty( $token['access_token'] ) ) {
			return new WP_Error( 'mm_oauth', 'Discord a refusé la connexion.' );
		}
		$me = Client::request( 'GET', '/users/@me', null, $token['access_token'] );
		if ( is_wp_error( $me ) ) {
			return $me;
		}
		$user_id = self::resolve_user( $me, $link_user_id );
		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}
		self::sync_member_role( $user_id, $token['access_token'] );
		return $user_id;
	}

	/**
	 * Trouve, relie ou crée le compte WordPress correspondant à l'identité Discord.
	 *
	 * @param array $me réponse de /users/@me
	 */
	public static function resolve_user( array $me, int $link_user_id = 0 ): int|WP_Error {
		$discord_id = (string) ( $me['id'] ?? '' );
		if ( '' === $discord_id ) {
			return new WP_Error( 'mm_oauth', 'Identité Discord invalide.' );
		}
		$name     = (string) ( $me['global_name'] ?? '' ) ?: (string) ( $me['username'] ?? 'joueureuse' );
		$existing = get_users( array( 'meta_key' => 'mm_discord_id', 'meta_value' => $discord_id, 'number' => 1, 'fields' => 'ID' ) );
		$existing = $existing ? (int) $existing[0] : 0;

		if ( $link_user_id ) {
			if ( $existing && $existing !== $link_user_id ) {
				return new WP_Error( 'mm_oauth', 'Ce compte Discord est déjà relié à un autre compte du site.' );
			}
			$user_id = $link_user_id;
		} elseif ( $existing ) {
			$user_id = $existing;
		} else {
			$email   = ! empty( $me['verified'] ) ? sanitize_email( (string) ( $me['email'] ?? '' ) ) : '';
			$by_mail = $email ? get_user_by( 'email', $email ) : false;
			if ( $by_mail ) {
				$user_id = (int) $by_mail->ID;
			} else {
				if ( ! get_option( 'users_can_register' ) && ! apply_filters( 'mm_discord_allow_signup', true ) ) {
					return new WP_Error( 'mm_oauth', 'Les inscriptions sont fermées.' );
				}
				$login = sanitize_user( (string) ( $me['username'] ?? 'discord' ), true ) ?: 'discord';
				$base  = $login;
				$n     = 1;
				while ( username_exists( $login ) ) {
					$login = $base . ( ++$n );
				}
				$user_id = wp_insert_user(
					array(
						'user_login'   => $login,
						'user_pass'    => wp_generate_password( 24 ),
						'user_email'   => $email ?: $login . '@discord.invalid',
						'display_name' => $name,
						'nickname'     => $name,
						'role'         => get_option( 'default_role', 'subscriber' ),
					)
				);
				if ( is_wp_error( $user_id ) ) {
					return $user_id;
				}
			}
		}

		update_user_meta( $user_id, 'mm_discord_id', $discord_id );
		update_user_meta( $user_id, 'mm_discord_username', (string) ( $me['username'] ?? $name ) );
		self::attach_candidatures( $user_id, $discord_id );
		return $user_id;
	}

	/** Rattache au compte les candidatures arrivées par Discord avant que le joueur ne relie son compte. */
	public static function attach_candidatures( int $user_id, string $discord_id ): void {
		global $wpdb;
		$t    = Schema::table( 'candidatures' );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, partie_id FROM $t WHERE discord_id = %s AND user_id IS NULL", $discord_id ) ); // phpcs:ignore WordPress.DB
		foreach ( $rows as $r ) {
			$dup = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $t WHERE partie_id = %d AND user_id = %d", $r->partie_id, $user_id ) ); // phpcs:ignore WordPress.DB
			if ( $dup ) {
				continue; // Le joueur a déjà candidaté sur le site : on garde celle-là.
			}
			$wpdb->update( $t, array( 'user_id' => $user_id ), array( 'id' => $r->id ) );
		}
	}

	/** Rôle Discord « adhérent » → rôle WordPress adhérent (si configuré). */
	public static function sync_member_role( int $user_id, string $access_token ): void {
		$guild = (string) Settings::get( 'discord_guild_id' );
		$role  = (string) Settings::get( 'discord_adherent_role_id' );
		if ( ! $guild || ! $role ) {
			return;
		}
		$member = Client::request( 'GET', '/users/@me/guilds/' . rawurlencode( $guild ) . '/member', null, $access_token );
		if ( is_wp_error( $member ) ) {
			return;
		}
		$user = get_userdata( $user_id );
		$has  = in_array( $role, (array) ( $member['roles'] ?? array() ), true );
		if ( $has && ! in_array( Roles::ROLE_ADHERENT, (array) $user->roles, true ) ) {
			$user->add_role( Roles::ROLE_ADHERENT );
			update_user_meta( $user_id, 'mm_adherent_via_discord', 1 );
		} elseif ( ! $has && get_user_meta( $user_id, 'mm_adherent_via_discord', true ) ) {
			$user->remove_role( Roles::ROLE_ADHERENT );
			delete_user_meta( $user_id, 'mm_adherent_via_discord' );
		}
	}
}

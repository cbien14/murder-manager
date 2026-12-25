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

	/** Cookie qui lie la connexion en cours au navigateur qui l'a démarrée (contre le CSRF de connexion). */
	public const COOKIE = 'mm_oauth';

	/** Création de compte par Discord : réglage discord_inscription. */
	public const INSCRIPTIONS = array(
		'serveur' => 'Membres du serveur Discord de l\'association',
		'tous'    => 'Tout compte Discord',
		'jamais'  => 'Jamais (seulement relier un compte existant)',
	);

	public static function register(): void {
		add_action( 'init', array( self::class, 'route' ) );
		add_action( 'mm_login_buttons', array( self::class, 'button' ) );
		add_action( 'login_form', array( self::class, 'login_form_button' ) );
		add_action( 'mm_espace_top', array( self::class, 'link_prompt' ) );
		add_action( 'show_user_profile', array( self::class, 'profile' ) );
		add_action( 'edit_user_profile', array( self::class, 'profile' ) );
		add_action( 'admin_post_mm_discord_delier', array( self::class, 'handle_delier' ) ); // Formulaire (Mon espace) ou lien (profil).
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
			printf( '<p class="mm-muted">Compte Discord relié : <strong>%s</strong> ', esc_html( $name ) );
			self::form_delier( $user_id, 'mm-button mm-button-small', 'Délier Discord' );
			echo '</p>';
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
		if ( $name && self::peut_delier( get_current_user_id(), $user->ID ) ) {
			// La page de profil est déjà un formulaire : un lien, pas un formulaire imbriqué (ignoré par le navigateur).
			printf(
				' <a class="button" href="%s" onclick="%s">Délier</a>',
				esc_url( wp_nonce_url( add_query_arg( array( 'action' => 'mm_discord_delier', 'user' => $user->ID ), admin_url( 'admin-post.php' ) ), 'mm_discord_delier_' . $user->ID ) ),
				esc_attr( 'return confirm(' . wp_json_encode( self::confirmation( $user->ID ) ) . ');' )
			);
		}
		if ( ! empty( $_GET['mm_delie'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			echo '<p class="description">Compte Discord délié.</p>';
		}
		echo '</td></tr></table>';
	}

	/* ---- Délier ---- */

	/** L'utilisateur·rice $acteur peut-il délier le Discord du compte $cible ? (soi-même, ou un admin) */
	public static function peut_delier( int $acteur, int $cible ): bool {
		return $acteur && ( $acteur === $cible || ( user_can( $acteur, 'mm_manage_all' ) && user_can( $acteur, 'edit_user', $cible ) ) );
	}

	/**
	 * Sans vraie adresse e-mail, un compte créé par Discord n'aurait plus aucun moyen de connexion.
	 * Seul un admin passe outre (il peut corriger l'adresse ou le mot de passe ensuite).
	 */
	public static function blocage_delier( int $user_id ): ?WP_Error {
		$user  = get_userdata( $user_id );
		$email = $user ? (string) $user->user_email : '';
		if ( '' === $email || str_ends_with( strtolower( $email ), '@discord.invalid' ) ) {
			return new WP_Error( 'mm_delier', 'Ton compte n\'a pas d\'adresse e-mail : sans Discord, tu ne pourrais plus te connecter. Ajoute d\'abord ton adresse e-mail dans ton profil, puis délie Discord.' );
		}
		return null;
	}

	/** Retire le lien Discord ; candidatures et historique restent sur le compte. */
	public static function delier( int $user_id ): void {
		if ( get_user_meta( $user_id, 'mm_adherent_via_discord', true ) ) {
			$user = get_userdata( $user_id );
			if ( $user ) {
				$user->remove_role( Roles::ROLE_ADHERENT );
			}
			delete_user_meta( $user_id, 'mm_adherent_via_discord' );
		}
		delete_user_meta( $user_id, 'mm_discord_id' );
		delete_user_meta( $user_id, 'mm_discord_username' );
		do_action( 'mm_discord_delie', $user_id );
	}

	private static function confirmation( int $user_id ): string {
		return get_current_user_id() === $user_id
			? 'Délier ton compte Discord ? Tu te connecteras ensuite avec ton adresse e-mail et ton mot de passe.'
			: 'Délier le compte Discord de ce membre ?';
	}

	public static function form_delier( int $user_id, string $class, string $label ): void {
		$confirm = self::confirmation( $user_id );
		printf(
			'<form method="post" action="%s" style="display:inline" onsubmit="%s"><input type="hidden" name="action" value="mm_discord_delier"><input type="hidden" name="user" value="%d">%s<button type="submit" class="%s">%s</button></form>',
			esc_url( admin_url( 'admin-post.php' ) ),
			esc_attr( 'return confirm(' . wp_json_encode( $confirm ) . ');' ),
			(int) $user_id,
			wp_nonce_field( 'mm_discord_delier_' . $user_id, '_wpnonce', true, false ),
			esc_attr( $class ),
			esc_html( $label )
		);
	}

	public static function handle_delier(): void {
		$cible  = absint( $_REQUEST['user'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification -- vérifié juste après
		$acteur = get_current_user_id();
		check_admin_referer( 'mm_discord_delier_' . $cible );
		if ( ! $cible || ! self::peut_delier( $acteur, $cible ) ) {
			wp_die( 'Accès refusé.', 'Discord', array( 'response' => 403 ) );
		}
		$retour = wp_get_referer() ?: Pages::espace_url();
		if ( $acteur === $cible && ! user_can( $acteur, 'mm_manage_all' ) ) {
			$blocage = self::blocage_delier( $cible );
			if ( $blocage ) {
				Templates::flash( $blocage->get_error_message(), 'error' );
				wp_safe_redirect( $retour );
				exit;
			}
		}
		self::delier( $cible );
		// Dans l'admin, le profil affiche lui-même la confirmation ; le message flash est pour « Mon espace ».
		if ( ! str_starts_with( $retour, admin_url() ) ) {
			Templates::flash( $acteur === $cible ? 'Ton compte Discord est délié. Pour te connecter, utilise désormais ton adresse e-mail et ton mot de passe (« Mot de passe oublié » si tu n\'en as pas).' : 'Compte Discord délié.' );
		}
		wp_safe_redirect( add_query_arg( 'mm_delie', 1, $retour ) );
		exit;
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
		if ( Settings::get( 'discord_guild_id' ) ) {
			$scopes[] = 'guilds.members.read';
		}
		return implode( ' ', $scopes );
	}

	private static function redirect_to_discord(): void {
		if ( ! self::is_configured() ) {
			wp_die( 'La connexion Discord n\'est pas configurée.' );
		}
		$state   = wp_generate_password( 32, false );
		$cookie  = wp_generate_password( 32, false );
		setcookie(
			self::COOKIE,
			$cookie,
			array(
				'expires'  => time() + 15 * MINUTE_IN_SECONDS,
				'path'     => COOKIEPATH ?: '/',
				'domain'   => COOKIE_DOMAIN ?: '',
				'secure'   => is_ssl(),
				'httponly' => true,
				'samesite' => 'Lax', // Le retour de Discord est une navigation : le cookie doit suivre.
			)
		);
		set_transient(
			'mm_oauth_' . $state,
			array(
				'navigateur' => wp_hash( $cookie ),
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
		$state  = sanitize_text_field( wp_unslash( $_GET['state'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification
		$data   = $state ? get_transient( 'mm_oauth_' . $state ) : false;
		$cookie = sanitize_text_field( wp_unslash( $_COOKIE[ self::COOKIE ] ?? '' ) );
		if ( ! $data || ! self::meme_navigateur( (array) $data, $cookie ) ) {
			wp_die( 'Session de connexion expirée, recommence.', 'Discord', array( 'response' => 400 ) );
		}
		delete_transient( 'mm_oauth_' . $state );
		setcookie( self::COOKIE, '', array( 'expires' => time() - HOUR_IN_SECONDS, 'path' => COOKIEPATH ?: '/', 'domain' => COOKIE_DOMAIN ?: '' ) );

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

	/** Le retour de Discord arrive-t-il dans le navigateur qui a démarré la connexion ? */
	public static function meme_navigateur( array $data, string $cookie ): bool {
		return '' !== $cookie && ! empty( $data['navigateur'] ) && hash_equals( (string) $data['navigateur'], wp_hash( $cookie ) );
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
		$guild  = (string) Settings::get( 'discord_guild_id' );
		$member = $guild ? Client::request( 'GET', '/users/@me/guilds/' . rawurlencode( $guild ) . '/member', null, $token['access_token'] ) : null;
		$user_id = self::resolve_user( $me, $link_user_id, is_array( $member ) );
		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}
		self::sync_member_role( $user_id, $member );
		return $user_id;
	}

	/**
	 * Trouve, relie ou crée le compte WordPress correspondant à l'identité Discord.
	 *
	 * @param array $me             réponse de /users/@me
	 * @param bool  $membre_serveur la personne est membre du serveur Discord de l'association
	 */
	public static function resolve_user( array $me, int $link_user_id = 0, bool $membre_serveur = false ): int|WP_Error {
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
			if ( $by_mail && user_can( $by_mail, 'edit_posts' ) ) {
				// Compte avec des droits d'édition ou d'administration : Discord ne doit pas devenir une porte d'entrée.
				return new WP_Error( 'mm_oauth', 'Un compte existe déjà avec cette adresse e-mail. Connecte-toi avec ton mot de passe, puis relie Discord depuis ton profil.' );
			} elseif ( $by_mail ) {
				$user_id = (int) $by_mail->ID;
			} else {
				$refus = self::refus_inscription( $me, $membre_serveur );
				if ( $refus ) {
					return $refus;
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
				continue; // Le joueur s'est déjà inscrit sur le site : on garde celle-là.
			}
			$wpdb->update( $t, array( 'user_id' => $user_id ), array( 'id' => $r->id ) );
		}
	}

	/** Création d'un compte par Discord refusée ? Réglage discord_inscription, puis filtre mm_discord_allow_signup. */
	public static function refus_inscription( array $me, bool $membre_serveur ): ?WP_Error {
		$mode = (string) Settings::get( 'discord_inscription' );
		$mode = isset( self::INSCRIPTIONS[ $mode ] ) ? $mode : 'serveur';
		$ok   = 'tous' === $mode || ( 'serveur' === $mode && $membre_serveur );
		if ( apply_filters( 'mm_discord_allow_signup', $ok, $me ) ) {
			return null;
		}
		return new WP_Error(
			'mm_oauth',
			'serveur' === $mode
				? 'Ce compte Discord n\'est pas membre du serveur de l\'association : rejoins-le d\'abord, ou demande un compte aux admins.'
				: 'La création de compte par Discord est fermée : demande un compte aux admins, puis relie Discord depuis ton espace.'
		);
	}

	/**
	 * Rôle Discord « adhérent » → rôle WordPress adhérent (si configuré).
	 *
	 * @param array|WP_Error|null $member réponse de /users/@me/guilds/{serveur}/member
	 */
	public static function sync_member_role( int $user_id, $member ): void {
		$role = (string) Settings::get( 'discord_adherent_role_id' );
		if ( ! $role || ! is_array( $member ) ) {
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

<?php
namespace MurderManager\Front;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * « Mon profil » dans Mon espace (/mon-espace/profil/) : les simples membres n'ont plus à passer
 * par la page de profil de l'admin WordPress. Mêmes règles que celle-ci : nom affiché choisi parmi
 * les noms du compte, changement d'e-mail confirmé par un lien (méta _new_email de WordPress),
 * notifications habituelles de WordPress lors d'un changement d'e-mail ou de mot de passe.
 */
final class Profil {

	public const ENDPOINT = 'profil';
	public const ACTION   = 'mm_profil';

	public static function register(): void {
		add_action( 'init', array( self::class, 'endpoint' ) );
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'handle' ) );
		add_action( 'template_redirect', array( self::class, 'confirmer_email' ) );
		add_filter( 'edit_profile_url', array( self::class, 'edit_profile_url' ), 10, 2 );
		add_filter( 'new_user_email_content', array( self::class, 'lien_confirmation' ), 10, 2 );
	}

	public static function endpoint(): void {
		add_rewrite_endpoint( self::ENDPOINT, EP_PAGES );
	}

	public static function url( array $args = array() ): string {
		return add_query_arg( $args, trailingslashit( Pages::espace_url() ) . self::ENDPOINT . '/' );
	}

	/** Sommes-nous sur /mon-espace/profil/ ? */
	public static function actif(): bool {
		return null !== get_query_var( self::ENDPOINT, null ) && is_page( (int) \MurderManager\Settings::get( 'page_espace' ) );
	}

	public static function edit_profile_url( $url, $user_id ) {
		return AdminAccess::is_simple_member( (int) $user_id ) ? self::url() : $url;
	}

	/** Le lien de confirmation d'un nouvel e-mail mène ici plutôt qu'à l'admin. */
	public static function lien_confirmation( $texte, $new_email ) {
		if ( ! AdminAccess::is_simple_member( get_current_user_id() ) || empty( $new_email['hash'] ) ) {
			return $texte;
		}
		return str_replace( '###ADMIN_URL###', esc_url( self::url( array( 'newuseremail' => $new_email['hash'] ) ) ), $texte );
	}

	/** Noms que l'on peut afficher, comme sur la page de profil de WordPress. */
	public static function choix_noms( \WP_User $user ): array {
		$prenom = trim( (string) $user->first_name );
		$nom    = trim( (string) $user->last_name );
		$choix  = array( $user->nickname, $user->user_login, $prenom, $nom );
		if ( $prenom && $nom ) {
			$choix[] = $prenom . ' ' . $nom;
			$choix[] = $nom . ' ' . $prenom;
		}
		if ( $user->display_name ) {
			array_unshift( $choix, $user->display_name );
		}
		return array_values( array_unique( array_filter( array_map( 'trim', array_map( 'strval', $choix ) ) ) ) );
	}

	/** Compte créé par la connexion Discord, sans adresse e-mail réelle. */
	public static function email_provisoire( \WP_User $user ): bool {
		return '' === $user->user_email || str_ends_with( strtolower( $user->user_email ), '@discord.invalid' );
	}

	public static function render( int $user_id ): string {
		$user = get_userdata( $user_id );
		return Templates::render(
			'profil',
			array(
				'user'      => $user,
				'noms'      => self::choix_noms( $user ),
				'en_attente' => get_user_meta( $user_id, '_new_email', true ),
				'provisoire' => self::email_provisoire( $user ),
				'sessions'  => count( \WP_Session_Tokens::get_instance( $user_id )->get_all() ),
			)
		);
	}

	/* ---- Enregistrement ---- */

	public static function handle(): void {
		$uid = get_current_user_id();
		if ( ! $uid ) {
			wp_safe_redirect( Pages::espace_url() );
			exit;
		}
		check_admin_referer( self::ACTION . '_' . $uid );
		$section = sanitize_key( $_POST['section'] ?? '' );
		$r       = self::enregistrer( $uid, $section, wp_unslash( $_POST ) );
		is_wp_error( $r ) ? Templates::flash( $r->get_error_message(), 'error' ) : Templates::flash( $r );
		wp_safe_redirect( self::url() );
		exit;
	}

	/** @return string|WP_Error message à afficher */
	public static function enregistrer( int $uid, string $section, array $data ): string|WP_Error {
		$user = get_userdata( $uid );
		switch ( $section ) {
			case 'nom':
				return self::save_nom( $user, $data );
			case 'email':
				return self::save_email( $user, trim( (string) ( $data['email'] ?? '' ) ) );
			case 'email_annuler':
				delete_user_meta( $uid, '_new_email' );
				return 'Changement d\'adresse annulé.';
			case 'mdp':
				return self::save_mdp( $user, (string) ( $data['pass1'] ?? '' ), (string) ( $data['pass2'] ?? '' ) );
			case 'sessions':
				\WP_Session_Tokens::get_instance( $uid )->destroy_others( wp_get_session_token() );
				return 'Tu es déconnecté·e partout ailleurs.';
		}
		return new WP_Error( 'mm_profil', 'Action inconnue.' );
	}

	private static function save_nom( \WP_User $user, array $data ): string|WP_Error {
		$pseudo = sanitize_text_field( (string) ( $data['nickname'] ?? '' ) );
		if ( '' === $pseudo ) {
			return new WP_Error( 'mm_profil', 'Le pseudo est obligatoire.' );
		}
		$maj = clone $user;
		$maj->first_name = sanitize_text_field( (string) ( $data['first_name'] ?? '' ) );
		$maj->last_name  = sanitize_text_field( (string) ( $data['last_name'] ?? '' ) );
		$maj->nickname   = $pseudo;
		$affiche         = sanitize_text_field( (string) ( $data['display_name'] ?? '' ) );
		if ( ! in_array( $affiche, self::choix_noms( $maj ), true ) ) {
			$affiche = $pseudo;
		}
		$r = wp_update_user(
			array(
				'ID'           => $user->ID,
				'first_name'   => $maj->first_name,
				'last_name'    => $maj->last_name,
				'nickname'     => $pseudo,
				'display_name' => $affiche,
			)
		);
		return is_wp_error( $r ) ? $r : 'Ton nom est enregistré.';
	}

	/** Comme WordPress : l'adresse ne change qu'après un clic sur le lien envoyé à la nouvelle. */
	private static function save_email( \WP_User $user, string $email ): string|WP_Error {
		global $errors;
		if ( strtolower( $email ) === strtolower( $user->user_email ) ) {
			return 'Ton adresse e-mail n\'a pas changé.';
		}
		if ( ! is_email( $email ) ) {
			return new WP_Error( 'mm_profil', 'Cette adresse e-mail n\'est pas valide.' );
		}
		if ( email_exists( $email ) ) {
			return new WP_Error( 'mm_profil', 'Cette adresse e-mail est déjà utilisée par un autre compte.' );
		}
		$avant          = $_POST; // phpcs:ignore WordPress.Security.NonceVerification
		$errors         = new WP_Error(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride
		$_POST['email'] = $email;
		send_confirmation_on_profile_email( $user->ID );
		$_POST = $avant;
		if ( $errors->has_errors() ) {
			return new WP_Error( 'mm_profil', wp_strip_all_tags( $errors->get_error_message() ) );
		}
		return sprintf( 'Un lien de confirmation a été envoyé à %s : ton adresse changera quand tu l\'auras ouvert.', $email );
	}

	private static function save_mdp( \WP_User $user, string $pass1, string $pass2 ): string|WP_Error {
		if ( '' === $pass1 ) {
			return new WP_Error( 'mm_profil', 'Saisis un nouveau mot de passe.' );
		}
		if ( $pass1 !== $pass2 ) {
			return new WP_Error( 'mm_profil', 'Les deux mots de passe ne sont pas identiques.' );
		}
		if ( str_contains( $pass1, '\\' ) ) {
			return new WP_Error( 'mm_profil', 'Le mot de passe ne peut pas contenir de barre oblique inverse (« \\ »).' );
		}
		$r = wp_update_user( array( 'ID' => $user->ID, 'user_pass' => $pass1 ) );
		return is_wp_error( $r ) ? $r : 'Ton mot de passe est changé.';
	}

	/** Lien reçu par e-mail : même vérification que la page de profil de WordPress. */
	public static function confirmer_email(): void {
		if ( ! isset( $_GET['newuseremail'] ) || ! self::actif() ) { // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}
		$uid = get_current_user_id();
		if ( ! $uid ) {
			return; // La page demandera de se connecter ; le lien resservira ensuite.
		}
		$r = self::appliquer_email( $uid, (string) wp_unslash( $_GET['newuseremail'] ) ); // phpcs:ignore WordPress.Security.NonceVerification
		is_wp_error( $r ) ? Templates::flash( $r->get_error_message(), 'error' ) : Templates::flash( $r );
		wp_safe_redirect( self::url() );
		exit;
	}

	public static function appliquer_email( int $uid, string $hash ): string|WP_Error {
		$attente = get_user_meta( $uid, '_new_email', true );
		if ( ! is_array( $attente ) || empty( $attente['hash'] ) || ! hash_equals( (string) $attente['hash'], $hash ) ) {
			return new WP_Error( 'mm_profil', 'Ce lien de confirmation n\'est plus valable.' );
		}
		$email = trim( (string) $attente['newemail'] );
		$autre = email_exists( $email );
		if ( ! is_email( $email ) || ( $autre && (int) $autre !== $uid ) ) {
			delete_user_meta( $uid, '_new_email' );
			return new WP_Error( 'mm_profil', 'Cette adresse e-mail est déjà utilisée par un autre compte.' );
		}
		$r = wp_update_user( array( 'ID' => $uid, 'user_email' => $email ) );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		delete_user_meta( $uid, '_new_email' );
		return 'Ton adresse e-mail est maintenant ' . $email . '.';
	}
}

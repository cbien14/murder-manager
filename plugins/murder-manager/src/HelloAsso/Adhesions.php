<?php
namespace MurderManager\HelloAsso;

use MurderManager\Roles;
use MurderManager\Schema;
use MurderManager\Settings;
use MurderManager\Util;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Adhésions HelloAsso → statut adhérent sur le site.
 * Rapprochement par e-mail. Le site ne retire que le rôle qu'il a lui-même donné :
 * un adhérent déclaré à la main par un admin le reste.
 */
final class Adhesions {

	public const HOOK     = 'mm_helloasso_sync';
	public const HOOK_NOW = 'mm_helloasso_sync_now';

	/** Méta : rôle adhérent donné par la synchro HelloAsso. */
	public const META_DONNE = 'mm_adherent_helloasso';
	/** Méta : fin de l'adhésion la plus récente (Y-m-d H:i:s). */
	public const META_FIN = 'mm_adhesion_fin';

	public static function register(): void {
		add_action( self::HOOK, array( self::class, 'sync' ) );
		add_action( self::HOOK_NOW, array( self::class, 'sync' ) );
		add_action( 'init', array( self::class, 'schedule' ) );
		add_action( 'user_register', array( self::class, 'apply_user' ) );
		add_action( 'profile_update', array( self::class, 'profile_update' ), 10, 2 );
		add_action( 'mm_espace_top', array( self::class, 'statut_html' ), 5 );
	}

	public static function enabled(): bool {
		return Client::is_configured() && (bool) self::forms();
	}

	public static function schedule(): void {
		$next = wp_next_scheduled( self::HOOK );
		if ( self::enabled() && ! $next ) {
			wp_schedule_event( time() + 120, 'hourly', self::HOOK );
		} elseif ( ! self::enabled() && $next ) {
			wp_clear_scheduled_hook( self::HOOK );
		}
	}

	/** @return string[] noms courts des formulaires d'adhésion HelloAsso */
	public static function forms(): array {
		$raw = (string) Settings::get( 'helloasso_forms_adhesion' );
		return array_values( array_unique( array_filter( array_map( 'sanitize_title', preg_split( '/[\s,;]+/', $raw ) ) ) ) );
	}

	public static function role(): string {
		$role = (string) Settings::get( 'adherent_role' );
		return $role && get_role( $role ) ? $role : Roles::ROLE_ADHERENT;
	}

	/* ---- Saisons ---- */

	/** Début de la saison qui contient $ts (réglage « JJ/MM », 1er septembre par défaut). */
	public static function debut_saison( int $ts ): \DateTimeImmutable {
		[ $jour, $mois ] = array_map( 'intval', explode( '/', (string) Settings::get( 'helloasso_saison_debut' ) ) + array( 1, 9 ) );
		if ( ! checkdate( $mois ?: 9, $jour ?: 1, 2001 ) ) {
			[ $jour, $mois ] = array( 1, 9 );
		}
		$date  = ( new \DateTimeImmutable( '@' . $ts ) )->setTimezone( wp_timezone() );
		$debut = $date->setDate( (int) $date->format( 'Y' ), $mois, $jour )->setTime( 0, 0 );
		return $debut > $date ? $debut->modify( '-1 year' ) : $debut;
	}

	/** Fin (incluse) de la saison qui contient $ts. */
	public static function fin_saison( int $ts ): string {
		return self::debut_saison( $ts )->modify( '+1 year -1 second' )->format( 'Y-m-d H:i:s' );
	}

	private static function limite_validite(): string {
		$grace = max( 0, (int) Settings::get( 'helloasso_grace_jours' ) );
		return wp_date( 'Y-m-d H:i:s', time() - $grace * DAY_IN_SECONDS );
	}

	/* ---- Lecture de HelloAsso ---- */

	/**
	 * Lit les adhésions de la saison en cours (et de la précédente, pour le délai de grâce), puis met à jour les comptes.
	 *
	 * @return array{lues:int,reliees:int,erreurs:string[]}
	 */
	public static function sync(): array {
		$report = array( 'lues' => 0, 'reliees' => 0, 'erreurs' => array() );
		if ( ! self::enabled() ) {
			$report['erreurs'][] = 'HelloAsso n\'est pas configuré, ou aucun formulaire d\'adhésion n\'est indiqué.';
			return $report;
		}
		$depuis = self::debut_saison( time() )->modify( '-1 year' );
		foreach ( self::forms() as $form ) {
			$items = Client::all_pages(
				'/organizations/' . rawurlencode( Client::org() ) . '/forms/Membership/' . rawurlencode( $form ) . '/items',
				array(
					'from'        => $depuis->format( 'Y-m-d\TH:i:sP' ),
					'withDetails' => 'true',
				)
			);
			if ( is_wp_error( $items ) ) {
				$report['erreurs'][] = $form . ' : ' . $items->get_error_message();
				continue;
			}
			foreach ( $items as $item ) {
				if ( self::store( $form, (array) $item ) ) {
					++$report['lues'];
				}
			}
		}
		$report['reliees'] = self::apply_all();
		update_option( 'mm_helloasso_last_sync', array( 'date' => Util::now(), 'report' => $report ), false );
		return $report;
	}

	/** E-mail de l'adhérent : champ personnalisé « e-mail » s'il y en a un, sinon celui du payeur. */
	public static function email( array $item ): string {
		foreach ( (array) ( $item['customFields'] ?? array() ) as $f ) {
			if ( false !== stripos( remove_accents( (string) ( $f['name'] ?? '' ) ), 'mail' ) && is_email( trim( (string) ( $f['answer'] ?? '' ) ) ) ) {
				return strtolower( trim( (string) $f['answer'] ) );
			}
		}
		$mail = trim( (string) ( $item['payer']['email'] ?? '' ) );
		return is_email( $mail ) ? strtolower( $mail ) : '';
	}

	/** Enregistre une adhésion lue chez HelloAsso. Les adhésions annulées ou remboursées sont retirées. */
	public static function store( string $form, array $item ): bool {
		global $wpdb;
		$t     = Schema::table( 'adhesions' );
		$id    = (string) ( $item['id'] ?? '' );
		$state = (string) ( $item['state'] ?? 'Processed' );
		if ( '' === $id ) {
			return false;
		}
		if ( ! in_array( $state, array( 'Processed', 'Registered' ), true ) ) {
			$wpdb->delete( $t, array( 'item_id' => $id ) );
			return false;
		}
		$email = self::email( $item );
		$date  = (string) ( $item['order']['date'] ?? $item['date'] ?? '' );
		$ts    = $date ? (int) strtotime( $date ) : 0;
		if ( '' === $email || ! $ts ) {
			return false;
		}
		$nom  = trim( ( $item['user']['firstName'] ?? $item['payer']['firstName'] ?? '' ) . ' ' . ( $item['user']['lastName'] ?? $item['payer']['lastName'] ?? '' ) );
		$data = array(
			'form_slug'     => $form,
			'email'         => $email,
			'nom'           => mb_substr( sanitize_text_field( $nom ), 0, 150 ),
			'tarif'         => mb_substr( sanitize_text_field( (string) ( $item['name'] ?? '' ) ), 0, 150 ),
			'date_adhesion' => wp_date( 'Y-m-d H:i:s', $ts ),
			'fin'           => self::fin_saison( $ts ),
			'updated_at'    => Util::now(),
		);
		$existe = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $t WHERE item_id = %s", $id ) ); // phpcs:ignore WordPress.DB
		if ( $existe ) {
			$wpdb->update( $t, $data, array( 'id' => $existe ) );
		} else {
			$wpdb->insert( $t, $data + array( 'item_id' => $id ) );
		}
		return true;
	}

	/* ---- Comptes du site ---- */

	/** Fin de la dernière adhésion encore valable (délai de grâce compris) pour cet e-mail. */
	public static function fin_valide( string $email ): ?string {
		global $wpdb;
		$t = Schema::table( 'adhesions' );
		return $wpdb->get_var( $wpdb->prepare( "SELECT MAX(fin) FROM $t WHERE email = %s AND fin >= %s", strtolower( $email ), self::limite_validite() ) ) ?: null; // phpcs:ignore WordPress.DB
	}

	/** Met à jour tous les comptes. Renvoie le nombre de comptes adhérents grâce à HelloAsso. */
	public static function apply_all(): int {
		global $wpdb;
		$t      = Schema::table( 'adhesions' );
		$emails = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT email FROM $t WHERE fin >= %s", self::limite_validite() ) ); // phpcs:ignore WordPress.DB
		$ids    = array();
		foreach ( $emails as $email ) {
			$user = get_user_by( 'email', $email );
			if ( $user ) {
				$ids[] = (int) $user->ID;
			}
		}
		// Ceux qui ont reçu le rôle par HelloAsso et ne sont plus à jour.
		$ids = array_unique( array_merge( $ids, array_map( 'intval', get_users( array( 'meta_key' => self::META_DONNE, 'fields' => 'ID' ) ) ) ) );
		$n   = 0;
		foreach ( $ids as $user_id ) {
			$n += self::apply_user( $user_id ) ? 1 : 0;
		}
		return $n;
	}

	/** Donne ou retire le statut adhérent d'après HelloAsso. Renvoie true si le compte est adhérent par HelloAsso. */
	public static function apply_user( int $user_id ): bool {
		global $wpdb;
		$user = get_userdata( $user_id );
		if ( ! $user || ! is_email( $user->user_email ) ) {
			return false;
		}
		$fin  = self::fin_valide( $user->user_email );
		$role = self::role();
		if ( $fin ) {
			$wpdb->update( Schema::table( 'adhesions' ), array( 'user_id' => $user_id ), array( 'email' => strtolower( $user->user_email ) ) );
			update_user_meta( $user_id, self::META_FIN, $fin );
			if ( ! in_array( $role, (array) $user->roles, true ) ) {
				$user->add_role( $role );
				update_user_meta( $user_id, self::META_DONNE, 1 );
			}
			return true;
		}
		delete_user_meta( $user_id, self::META_FIN );
		if ( get_user_meta( $user_id, self::META_DONNE, true ) ) {
			$user->remove_role( $role );
			if ( ! $user->roles ) {
				$user->set_role( (string) get_option( 'default_role', 'subscriber' ) ?: 'subscriber' );
			}
			delete_user_meta( $user_id, self::META_DONNE );
		}
		return false;
	}

	public static function profile_update( int $user_id, $old ): void {
		if ( $old instanceof \WP_User && strtolower( $old->user_email ) !== strtolower( (string) get_userdata( $user_id )->user_email ) ) {
			self::apply_user( $user_id );
		}
	}

	/** @return object[] adhésions valables sans compte sur le site */
	public static function non_reliees(): array {
		global $wpdb;
		$t    = Schema::table( 'adhesions' );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT email, MAX(nom) AS nom, MAX(date_adhesion) AS date_adhesion, MAX(fin) AS fin FROM $t WHERE fin >= %s GROUP BY email ORDER BY date_adhesion DESC", self::limite_validite() ) ); // phpcs:ignore WordPress.DB
		return array_values( array_filter( $rows, static fn( $r ) => ! get_user_by( 'email', $r->email ) ) );
	}

	/** Bandeau dans Mon espace. */
	public static function statut_html( int $user_id ): void {
		$fin = (string) get_user_meta( $user_id, self::META_FIN, true );
		$url = (string) Settings::get( 'helloasso_page_adhesion' );
		if ( $fin ) {
			printf( '<p class="mm-muted">Adhérent·e jusqu\'au %s.</p>', esc_html( Util::format_datetime( $fin, 'j F Y' ) ) );
		} elseif ( $url && ! \MurderManager\Membership::is_adherent( $user_id ) ) {
			printf( '<p class="mm-notice">Tu n\'es pas encore adhérent·e de l\'association. <a href="%s" target="_blank" rel="noopener">Adhérer sur HelloAsso</a> (avec la même adresse e-mail que ton compte : ton statut sera mis à jour dans l\'heure).</p>', esc_url( $url ) );
		}
	}
}

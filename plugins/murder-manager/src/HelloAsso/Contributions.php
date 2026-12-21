<?php
namespace MurderManager\HelloAsso;

use MurderManager\Front\Pages;
use MurderManager\Mail;
use MurderManager\Mj\Router;
use MurderManager\PostTypes\Partie;
use MurderManager\Recruitment\Repository;
use MurderManager\Roles;
use MurderManager\Schema;
use MurderManager\Util;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Paiement de leur place par les joueurs retenus d'une partie : billets de la billetterie HelloAsso
 * (voir Billetterie), ou paiement noté à la main par un admin. Suivi des remboursements.
 */
final class Contributions {

	public const PAYE              = 'paye';
	public const A_REMBOURSER      = 'a_rembourser';
	public const REMBOURSE         = 'rembourse';
	public const IGNORE            = 'ignore';
	public const MOYEN_BILLETTERIE = 'billetterie';
	public const MOYEN_LIQUIDE     = 'liquide';

	public static function register(): void {
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
		add_action( 'mm_candidature_status', array( self::class, 'on_status' ), 10, 2 );
		add_action( 'mm_candidature_withdrawn', array( self::class, 'on_withdrawn' ) );
		add_action( 'mm_partie_statut_change', array( self::class, 'on_partie' ), 10, 2 );
		// Ancienne tâche du paiement direct, remplacée par la relecture des billetteries.
		add_action( 'init', static fn() => wp_next_scheduled( 'mm_helloasso_paiements' ) && wp_clear_scheduled_hook( 'mm_helloasso_paiements' ) );
	}

	/* ---- Montants ---- */

	/** « 8 », « 8,50 », « 8.5 € » → centimes ; vide → 0 ; illisible → null. */
	public static function parse_euros( string $saisie ): ?int {
		$s = str_replace( array( '€', ' ', "\u{a0}" ), '', trim( $saisie ) );
		if ( '' === $s ) {
			return 0;
		}
		if ( ! preg_match( '/^\d{1,4}([.,]\d{1,2})?$/', $s ) ) {
			return null;
		}
		return (int) round( (float) str_replace( ',', '.', $s ) * 100 );
	}

	public static function euros( int $centimes ): string {
		return 0 === $centimes % 100 ? ( $centimes / 100 ) . ' €' : number_format( $centimes / 100, 2, ',', ' ' ) . ' €';
	}

	/** Pour un champ de saisie : 850 → « 8,50 », 800 → « 8 ». */
	public static function saisie( int $centimes ): string {
		return str_replace( ' €', '', self::euros( $centimes ) );
	}

	/** Prix que doit le joueur de cette candidature (centimes), ou null s'il n'est pas connu. */
	public static function a_payer( object $c ): ?int {
		return $c->user_id ? Billetterie::prix_joueur( (int) $c->partie_id, (int) $c->user_id ) : null;
	}

	/* ---- Lecture ---- */

	public static function get( int $id ): ?object {
		global $wpdb;
		$t = Schema::table( 'paiements' );
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $t WHERE id = %d", $id ) ) ?: null; // phpcs:ignore WordPress.DB
	}

	public static function par_item( string $item_id ): ?object {
		global $wpdb;
		$t = Schema::table( 'paiements' );
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $t WHERE item_id = %s", $item_id ) ) ?: null; // phpcs:ignore WordPress.DB
	}

	/** Paiement qui compte pour cette candidature : payé, sinon à rembourser, sinon remboursé. */
	public static function pour( int $candidature_id ): ?object {
		global $wpdb;
		$t = Schema::table( 'paiements' );
		return $wpdb->get_row( // phpcs:ignore WordPress.DB
			$wpdb->prepare(
				"SELECT * FROM $t WHERE candidature_id = %d AND statut IN (%s, %s, %s) ORDER BY FIELD(statut, %s, %s, %s), id DESC LIMIT 1", // phpcs:ignore WordPress.DB
				$candidature_id,
				self::PAYE,
				self::A_REMBOURSER,
				self::REMBOURSE,
				self::PAYE,
				self::A_REMBOURSER,
				self::REMBOURSE
			)
		) ?: null;
	}

	public static function est_paye( int $candidature_id ): bool {
		$p = self::pour( $candidature_id );
		return $p && self::PAYE === $p->statut;
	}

	/** Le joueur doit-il payer maintenant ? */
	public static function doit_payer( object $c ): bool {
		$pid = (int) $c->partie_id;
		$prix = self::a_payer( $c );
		return Repository::STATUT_RETENU === $c->statut
			&& $c->user_id
			&& 'ouverte' === Billetterie::etat( $pid )
			&& ( null === $prix || $prix > 0 )
			&& Partie::STATUT_ANNULEE !== Partie::statut( $pid )
			&& ( 'retenu' === Billetterie::moment( $pid ) || Partie::casting_publie( $pid ) )
			&& ! self::est_paye( (int) $c->id );
	}

	/** @return object[] */
	public static function a_rembourser(): array {
		global $wpdb;
		$t = Schema::table( 'paiements' );
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $t WHERE statut = %s ORDER BY paye_le", self::A_REMBOURSER ) ); // phpcs:ignore WordPress.DB
	}

	public static function ajouter( array $data ): int {
		global $wpdb;
		$wpdb->insert( Schema::table( 'paiements' ), $data + array( 'created_at' => Util::now() ) );
		return (int) $wpdb->insert_id;
	}

	public static function modifier( int $id, array $data ): void {
		global $wpdb;
		$wpdb->update( Schema::table( 'paiements' ), $data, array( 'id' => $id ) );
	}

	/* ---- Notifications HelloAsso ---- */

	public static function routes(): void {
		register_rest_route(
			'mm/v1',
			'/helloasso',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'notification' ),
				'permission_callback' => '__return_true', // HelloAsso ne signe pas ses notifications : rien n'est cru, tout est relu chez HelloAsso.
			)
		);
	}

	public static function webhook_url(): string {
		return rest_url( 'mm/v1/helloasso' );
	}

	public static function notification( \WP_REST_Request $request ): \WP_REST_Response {
		$body = (array) $request->get_json_params();
		$data = (array) ( $body['data'] ?? array() );
		$form = (string) ( $data['formType'] ?? $data['order']['formType'] ?? '' );
		$slug = (string) ( $data['formSlug'] ?? $data['order']['formSlug'] ?? '' );
		if ( 'Event' === $form ) {
			Billetterie::notifiee( $slug );
		}
		// Nouvelle adhésion : relire HelloAsso bientôt (au plus une fois toutes les 5 minutes).
		if ( 'Membership' === $form && ! get_transient( 'mm_helloasso_sync_demandee' ) ) {
			set_transient( 'mm_helloasso_sync_demandee', 1, 5 * MINUTE_IN_SECONDS );
			wp_schedule_single_event( time(), Adhesions::HOOK_NOW );
		}
		return new \WP_REST_Response( array( 'ok' => true ), 200 );
	}

	/* ---- Exceptions notées par les admins ---- */

	public static function marquer_liquide( int $candidature_id, int $user_id ): bool|WP_Error {
		if ( ! Roles::is_admin( $user_id ) ) {
			return new WP_Error( 'mm_droit', 'Seuls les admins notent un paiement hors billetterie.' );
		}
		$c = Repository::get( $candidature_id );
		if ( ! $c || Repository::STATUT_RETENU !== $c->statut ) {
			return new WP_Error( 'mm_paiement', 'Seul le paiement d\'un·e joueureuse retenu·e peut être noté.' );
		}
		if ( self::est_paye( $candidature_id ) ) {
			return new WP_Error( 'mm_paiement', 'Cette personne a déjà payé.' );
		}
		self::ajouter(
			array(
				'partie_id'      => (int) $c->partie_id,
				'candidature_id' => $candidature_id,
				'user_id'        => (int) $c->user_id,
				'montant'        => (int) self::a_payer( $c ),
				'statut'         => self::PAYE,
				'moyen'          => self::MOYEN_LIQUIDE,
				'paye_le'        => Util::now(),
				'note'           => 'Noté par ' . Util::user_name( $user_id ),
			)
		);
		return true;
	}

	public static function relancer( int $candidature_id ): bool|WP_Error {
		$c = Repository::get( $candidature_id );
		if ( ! $c || ! self::doit_payer( $c ) || ! $c->user_id ) {
			return new WP_Error( 'mm_paiement', 'Cette personne n\'a rien à payer.' );
		}
		$pid   = (int) $c->partie_id;
		$prix  = self::a_payer( $c );
		$tarif = mb_strtolower( Billetterie::TARIFS[ Billetterie::tarif_joueur( (int) $c->user_id ) ] ) . ( null === $prix ? '' : ' : ' . self::euros( $prix ) );
		Mail::to_users(
			(int) $c->user_id,
			'Place à régler : ' . wp_specialchars_decode( get_the_title( $pid ), ENT_QUOTES ),
			sprintf( '<p>Pour confirmer ta place à <strong>%s</strong>, il reste ton billet à prendre (tarif %s).</p>', esc_html( get_the_title( $pid ) ), esc_html( $tarif ) ) . Mail::link( Pages::espace_url( $pid ), 'Prendre mon billet' )
		);
		return true;
	}

	/* ---- Remboursements ---- */

	private static function rembourser_candidature( int $candidature_id, string $raison ): void {
		$p = self::pour( $candidature_id );
		if ( $p && self::PAYE === $p->statut ) {
			self::modifier( (int) $p->id, array( 'statut' => self::A_REMBOURSER, 'note' => $raison ) );
		}
	}

	public static function on_status( int $candidature_id, string $statut ): void {
		if ( Repository::STATUT_RETENU === $statut ) {
			// Retenu à nouveau avant d'avoir été remboursé : rien à rendre.
			$p = self::pour( $candidature_id );
			if ( $p && self::A_REMBOURSER === $p->statut ) {
				self::modifier( (int) $p->id, array( 'statut' => self::PAYE, 'note' => null ) );
			}
			return;
		}
		self::rembourser_candidature( $candidature_id, 'Plus retenu·e (' . ( Repository::STATUTS[ $statut ] ?? $statut ) . ')' );
	}

	public static function on_withdrawn( int $candidature_id ): void {
		self::rembourser_candidature( $candidature_id, 'Désistement' );
	}

	public static function on_partie( int $partie_id, string $statut ): void {
		if ( Partie::STATUT_ANNULEE !== $statut ) {
			return;
		}
		foreach ( Repository::for_partie( $partie_id ) as $c ) {
			self::rembourser_candidature( (int) $c->id, 'Partie annulée' );
		}
	}

	public static function marquer_rembourse( int $paiement_id, int $user_id ): bool|WP_Error {
		$p = self::get( $paiement_id );
		if ( ! Roles::is_admin( $user_id ) ) {
			return new WP_Error( 'mm_droit', 'Accès refusé.' );
		}
		if ( ! $p || self::A_REMBOURSER !== $p->statut ) {
			return new WP_Error( 'mm_paiement', 'Rien à rembourser.' );
		}
		self::modifier( $paiement_id, array( 'statut' => self::REMBOURSE, 'note' => trim( $p->note . ' — remboursé, noté par ' . Util::user_name( $user_id ) ) ) );
		return true;
	}

	/** Libellé court pour les MJ. */
	public static function libelle( ?object $p ): string {
		if ( ! $p ) {
			return 'À payer';
		}
		return match ( $p->statut ) {
			self::PAYE         => ( self::MOYEN_LIQUIDE === $p->moyen ? 'Payé hors billetterie' : 'Billet pris (' . self::euros( (int) $p->montant ) . ')' ) . ' le ' . Util::format_datetime( $p->paye_le, 'j M' ),
			self::A_REMBOURSER => 'À rembourser (' . self::euros( (int) $p->montant ) . ')',
			self::REMBOURSE    => 'Remboursé',
			default            => 'À payer',
		};
	}

	/** Lien de retour MJ, utile dans les e-mails et le tableau de bord. */
	public static function url_partie( int $partie_id ): string {
		return Router::partie_url( $partie_id, 'candidatures' );
	}
}

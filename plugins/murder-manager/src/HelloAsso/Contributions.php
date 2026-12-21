<?php
namespace MurderManager\HelloAsso;

use MurderManager\Front\Pages;
use MurderManager\Front\Templates;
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
 * Contribution demandée aux joueurs retenus d'une partie, payée sur HelloAsso.
 *
 * Le retour du navigateur ne prouve rien : un paiement n'est « payé » qu'après lecture du paiement
 * chez HelloAsso (au retour, à la notification HelloAsso, puis toutes les heures).
 */
final class Contributions {

	public const HOOK = 'mm_helloasso_paiements';

	public const EN_COURS      = 'en_cours';
	public const PAYE          = 'paye';
	public const A_REMBOURSER  = 'a_rembourser';
	public const REMBOURSE     = 'rembourse';
	public const ABANDONNE     = 'abandonne';
	public const MOYEN_HA      = 'helloasso';
	public const MOYEN_LIQUIDE = 'liquide';

	public const MOMENTS = array(
		'retenu'  => 'Dès que le joueur est retenu',
		'casting' => 'Après la publication du casting',
	);

	/** États HelloAsso d'un paiement réussi. */
	private const ETATS_OK = array( 'Authorized', 'Processed' );

	public static function register(): void {
		add_action( 'admin_post_mm_payer', array( self::class, 'handle_payer' ) );
		add_action( 'admin_post_mm_paiement_retour', array( self::class, 'handle_retour' ) );
		add_action( 'admin_post_nopriv_mm_paiement_retour', array( self::class, 'handle_retour' ) );
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
		add_action( self::HOOK, array( self::class, 'verifier_en_attente' ) );
		add_action( 'init', array( self::class, 'schedule' ) );
		add_action( 'mm_candidature_status', array( self::class, 'on_status' ), 10, 2 );
		add_action( 'mm_candidature_withdrawn', array( self::class, 'on_withdrawn' ) );
		add_action( 'mm_partie_statut_change', array( self::class, 'on_partie' ), 10, 2 );
	}

	public static function schedule(): void {
		$next = wp_next_scheduled( self::HOOK );
		if ( Client::is_configured() && ! $next ) {
			wp_schedule_event( time() + 300, 'hourly', self::HOOK );
		} elseif ( ! Client::is_configured() && $next ) {
			wp_clear_scheduled_hook( self::HOOK );
		}
	}

	/* ---- Montants ---- */

	/** Contribution de la partie, en centimes (0 = gratuite). */
	public static function montant( int $partie_id ): int {
		return max( 0, (int) get_post_meta( $partie_id, 'contribution', true ) );
	}

	public static function moment( int $partie_id ): string {
		$m = (string) get_post_meta( $partie_id, 'contribution_moment', true );
		return isset( self::MOMENTS[ $m ] ) ? $m : 'retenu';
	}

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

	public static function save_reglages( int $partie_id, array $data ): bool|WP_Error {
		$cents = self::parse_euros( (string) ( $data['contribution'] ?? '' ) );
		if ( null === $cents ) {
			return new WP_Error( 'mm_contribution', 'Montant de la contribution illisible : écris par exemple 8 ou 8,50.' );
		}
		update_post_meta( $partie_id, 'contribution', $cents );
		$moment = sanitize_key( $data['contribution_moment'] ?? '' );
		update_post_meta( $partie_id, 'contribution_moment', isset( self::MOMENTS[ $moment ] ) ? $moment : 'retenu' );
		return true;
	}

	/* ---- Lecture ---- */

	public static function get( int $id ): ?object {
		global $wpdb;
		$t = Schema::table( 'paiements' );
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $t WHERE id = %d", $id ) ) ?: null; // phpcs:ignore WordPress.DB
	}

	/** Paiement qui compte pour cette candidature : payé (ou à rembourser), sinon le dernier en cours. */
	public static function pour( int $candidature_id ): ?object {
		global $wpdb;
		$t = Schema::table( 'paiements' );
		return $wpdb->get_row( // phpcs:ignore WordPress.DB
			$wpdb->prepare(
				"SELECT * FROM $t WHERE candidature_id = %d AND statut IN (%s, %s, %s, %s) ORDER BY FIELD(statut, %s, %s, %s, %s), id DESC LIMIT 1", // phpcs:ignore WordPress.DB
				$candidature_id,
				self::PAYE,
				self::A_REMBOURSER,
				self::EN_COURS,
				self::REMBOURSE,
				self::PAYE,
				self::A_REMBOURSER,
				self::EN_COURS,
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
		return self::montant( $pid ) > 0
			&& Repository::STATUT_RETENU === $c->statut
			&& Partie::STATUT_ANNULEE !== Partie::statut( $pid )
			&& ( 'retenu' === self::moment( $pid ) || Partie::casting_publie( $pid ) )
			&& ! self::est_paye( (int) $c->id );
	}

	/** @return object[] */
	public static function a_rembourser(): array {
		global $wpdb;
		$t = Schema::table( 'paiements' );
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $t WHERE statut = %s ORDER BY paye_le", self::A_REMBOURSER ) ); // phpcs:ignore WordPress.DB
	}

	public static function nb_en_cours(): int {
		global $wpdb;
		$t = Schema::table( 'paiements' );
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $t WHERE statut = %s", self::EN_COURS ) ); // phpcs:ignore WordPress.DB
	}

	private static function insert( array $data ): int {
		global $wpdb;
		$wpdb->insert( Schema::table( 'paiements' ), $data + array( 'created_at' => Util::now() ) );
		return (int) $wpdb->insert_id;
	}

	private static function update( int $id, array $data ): void {
		global $wpdb;
		$wpdb->update( Schema::table( 'paiements' ), $data, array( 'id' => $id ) );
	}

	/* ---- Paiement par le joueur ---- */

	/**
	 * Crée le paiement chez HelloAsso et renvoie l'adresse où envoyer le joueur.
	 */
	public static function demarrer( int $candidature_id, int $user_id ): string|WP_Error {
		$c = Repository::get( $candidature_id );
		if ( ! $c || (int) $c->user_id !== $user_id || ! $user_id ) {
			return new WP_Error( 'mm_paiement', 'Cette place n\'est pas la tienne.' );
		}
		if ( ! self::doit_payer( $c ) ) {
			return new WP_Error( 'mm_paiement', self::est_paye( $candidature_id ) ? 'Ta contribution est déjà payée.' : 'Aucune contribution n\'est à payer pour l\'instant.' );
		}
		if ( ! Client::is_configured() ) {
			return new WP_Error( 'mm_paiement', 'Le paiement en ligne n\'est pas disponible : vois avec les MJ.' );
		}
		if ( '' !== Client::probleme_retour() ) {
			return new WP_Error( 'mm_paiement', 'Le paiement en ligne n\'est pas encore disponible sur ce site : préviens les MJ.' );
		}
		$pid     = (int) $c->partie_id;
		$montant = self::montant( $pid );
		$user    = get_userdata( $user_id );
		$id      = self::insert(
			array(
				'partie_id'      => $pid,
				'candidature_id' => $candidature_id,
				'user_id'        => $user_id,
				'montant'        => $montant,
				'statut'         => self::EN_COURS,
				'moyen'          => self::MOYEN_HA,
			)
		);
		$retour = Client::url_publique( admin_url( 'admin-post.php?action=mm_paiement_retour&paiement=' . $id ) );
		$payer  = array( 'email' => $user->user_email );
		if ( $user->first_name && $user->last_name ) {
			$payer += array( 'firstName' => $user->first_name, 'lastName' => $user->last_name );
		}
		$r = Client::request(
			'POST',
			'/organizations/' . rawurlencode( Client::org() ) . '/checkout-intents',
			array(),
			array(
				'totalAmount'      => $montant,
				'initialAmount'    => $montant,
				'itemName'         => mb_substr( 'Contribution — ' . wp_specialchars_decode( get_the_title( $pid ), ENT_QUOTES ), 0, 250 ),
				'backUrl'          => Client::url_publique( Pages::espace_url( $pid ) ),
				'errorUrl'         => $retour,
				'returnUrl'        => $retour,
				'containsDonation' => false,
				'payer'            => $payer,
				'metadata'         => array(
					'mm_paiement' => $id,
					'partie'      => $pid,
				),
			)
		);
		$url = is_wp_error( $r ) ? '' : (string) ( $r['redirectUrl'] ?? '' );
		if ( is_wp_error( $r ) || empty( $r['id'] ) || ! Client::is_helloasso_url( $url ) ) {
			self::update( $id, array( 'statut' => self::ABANDONNE, 'note' => mb_substr( is_wp_error( $r ) ? $r->get_error_message() : 'Réponse HelloAsso inattendue', 0, 250 ) ) );
			return new WP_Error( 'mm_paiement', 'HelloAsso n\'a pas pu préparer le paiement. Réessaie plus tard ou préviens les MJ.' );
		}
		self::update( $id, array( 'checkout_id' => (string) $r['id'] ) );
		return $url;
	}

	public static function handle_payer(): void {
		$cid = absint( $_POST['candidature'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification
		check_admin_referer( 'mm_payer_' . $cid );
		$c   = Repository::get( $cid );
		$url = self::demarrer( $cid, get_current_user_id() );
		if ( is_wp_error( $url ) ) {
			Templates::flash( $url->get_error_message(), 'error' );
			wp_safe_redirect( $c ? Pages::espace_url( (int) $c->partie_id ) : Pages::espace_url() );
			exit;
		}
		wp_redirect( $url ); // phpcs:ignore WordPress.Security.SafeRedirect -- adresse HelloAsso vérifiée
		exit;
	}

	/** Retour depuis HelloAsso : on vérifie chez HelloAsso, sans croire les paramètres de l'adresse. */
	public static function handle_retour(): void {
		$p = self::get( absint( $_GET['paiement'] ?? 0 ) ); // phpcs:ignore WordPress.Security.NonceVerification
		if ( ! $p ) {
			wp_safe_redirect( Pages::espace_url() );
			exit;
		}
		$statut = self::verifier( (int) $p->id );
		if ( self::PAYE === $statut ) {
			Templates::flash( 'Merci ! Ta contribution est bien reçue.' );
		} elseif ( self::EN_COURS === $statut ) {
			Templates::flash( 'Ton paiement n\'est pas encore confirmé par HelloAsso. S\'il a abouti, il apparaîtra ici d\'ici une heure ; sinon tu peux réessayer.', 'error' );
		}
		wp_safe_redirect( Pages::espace_url( (int) $p->partie_id ) );
		exit;
	}

	/**
	 * Lit le paiement chez HelloAsso et met à jour son statut.
	 *
	 * @return string statut après vérification
	 */
	public static function verifier( int $paiement_id ): string {
		$p = self::get( $paiement_id );
		if ( ! $p ) {
			return '';
		}
		if ( self::EN_COURS !== $p->statut || ! $p->checkout_id ) {
			return (string) $p->statut;
		}
		$r = Client::request( 'GET', '/organizations/' . rawurlencode( Client::org() ) . '/checkout-intents/' . rawurlencode( (string) $p->checkout_id ) );
		if ( is_wp_error( $r ) ) {
			// Un paiement préparé mais jamais fait expire chez HelloAsso.
			if ( 404 === ( $r->get_error_data()['status'] ?? 0 ) || Util::timestamp( $p->created_at ) < time() - 2 * DAY_IN_SECONDS ) {
				self::update( $paiement_id, array( 'statut' => self::ABANDONNE ) );
				return self::ABANDONNE;
			}
			return self::EN_COURS;
		}
		$meta = (array) ( $r['metadata'] ?? array() );
		if ( isset( $meta['mm_paiement'] ) && (int) $meta['mm_paiement'] !== $paiement_id ) {
			return self::EN_COURS;
		}
		$recu = 0;
		foreach ( (array) ( $r['order']['payments'] ?? array() ) as $pay ) {
			if ( in_array( (string) ( $pay['state'] ?? '' ), self::ETATS_OK, true ) ) {
				$recu += (int) ( $pay['amount'] ?? 0 );
			}
		}
		if ( empty( $r['order'] ) || $recu < (int) $p->montant ) {
			if ( Util::timestamp( $p->created_at ) < time() - 2 * DAY_IN_SECONDS ) {
				self::update( $paiement_id, array( 'statut' => self::ABANDONNE, 'note' => $recu ? 'Montant reçu insuffisant : ' . self::euros( $recu ) : null ) );
				return self::ABANDONNE;
			}
			return self::EN_COURS;
		}
		self::update(
			$paiement_id,
			array(
				'statut'   => self::PAYE,
				'order_id' => (string) ( $r['order']['id'] ?? '' ),
				'paye_le'  => Util::now(),
			)
		);
		$c = Repository::get( (int) $p->candidature_id );
		// Désisté ou partie annulée entre-temps : l'argent est à rendre.
		if ( ! $c || Repository::STATUT_RETENU !== $c->statut || Partie::STATUT_ANNULEE === Partie::statut( (int) $p->partie_id ) ) {
			self::update( $paiement_id, array( 'statut' => self::A_REMBOURSER, 'note' => 'Payé après la fin de la participation' ) );
		}
		Mail::to_users(
			(int) $p->user_id,
			'Contribution reçue : ' . wp_specialchars_decode( get_the_title( (int) $p->partie_id ), ENT_QUOTES ),
			sprintf( '<p>Nous avons bien reçu ta contribution de %s pour <strong>%s</strong>. Merci !</p>', esc_html( self::euros( (int) $p->montant ) ), esc_html( get_the_title( (int) $p->partie_id ) ) )
		);
		do_action( 'mm_contribution_payee', $paiement_id );
		return (string) self::get( $paiement_id )->statut;
	}

	public static function verifier_en_attente(): int {
		global $wpdb;
		$t   = Schema::table( 'paiements' );
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM $t WHERE statut = %s ORDER BY id LIMIT 100", self::EN_COURS ) ); // phpcs:ignore WordPress.DB
		$n   = 0;
		foreach ( $ids as $id ) {
			$n += self::PAYE === self::verifier( (int) $id ) ? 1 : 0;
		}
		return $n;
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
		$meta = (array) ( $body['metadata'] ?? array() );
		$id   = absint( $meta['mm_paiement'] ?? 0 );
		if ( $id ) {
			self::verifier( $id );
		}
		$form = (string) ( $body['data']['formType'] ?? $body['data']['order']['formType'] ?? '' );
		// Nouvelle adhésion : relire HelloAsso bientôt (au plus une fois toutes les 5 minutes).
		if ( 'Membership' === $form && ! get_transient( 'mm_helloasso_sync_demandee' ) ) {
			set_transient( 'mm_helloasso_sync_demandee', 1, 5 * MINUTE_IN_SECONDS );
			wp_schedule_single_event( time(), Adhesions::HOOK_NOW );
		}
		return new \WP_REST_Response( array( 'ok' => true ), 200 );
	}

	/* ---- MJ ---- */

	public static function marquer_liquide( int $candidature_id ): bool|WP_Error {
		$c = Repository::get( $candidature_id );
		if ( ! $c || Repository::STATUT_RETENU !== $c->statut ) {
			return new WP_Error( 'mm_paiement', 'Seule la contribution d\'un joueur retenu peut être notée.' );
		}
		if ( self::est_paye( $candidature_id ) ) {
			return new WP_Error( 'mm_paiement', 'Cette contribution est déjà payée.' );
		}
		self::insert(
			array(
				'partie_id'      => (int) $c->partie_id,
				'candidature_id' => $candidature_id,
				'user_id'        => (int) $c->user_id,
				'montant'        => self::montant( (int) $c->partie_id ),
				'statut'         => self::PAYE,
				'moyen'          => self::MOYEN_LIQUIDE,
				'paye_le'        => Util::now(),
				'note'           => 'Noté par ' . Util::user_name( get_current_user_id() ),
			)
		);
		return true;
	}

	public static function relancer( int $candidature_id ): bool|WP_Error {
		$c = Repository::get( $candidature_id );
		if ( ! $c || ! self::doit_payer( $c ) || ! $c->user_id ) {
			return new WP_Error( 'mm_paiement', 'Ce joueur n\'a rien à payer.' );
		}
		$pid = (int) $c->partie_id;
		Mail::to_users(
			(int) $c->user_id,
			'Contribution à régler : ' . wp_specialchars_decode( get_the_title( $pid ), ENT_QUOTES ),
			sprintf( '<p>Pour confirmer ta place à <strong>%s</strong>, il reste ta contribution de %s à régler.</p>', esc_html( get_the_title( $pid ) ), esc_html( self::euros( self::montant( $pid ) ) ) ) . Mail::link( Pages::espace_url( $pid ), 'Payer ma contribution' )
		);
		return true;
	}

	/* ---- Remboursements ---- */

	private static function rembourser_candidature( int $candidature_id, string $raison ): void {
		$p = self::pour( $candidature_id );
		if ( $p && self::PAYE === $p->statut ) {
			self::update( (int) $p->id, array( 'statut' => self::A_REMBOURSER, 'note' => $raison ) );
		}
	}

	public static function on_status( int $candidature_id, string $statut ): void {
		if ( Repository::STATUT_RETENU === $statut ) {
			// Retenu à nouveau avant d'avoir été remboursé : rien à rendre.
			$p = self::pour( $candidature_id );
			if ( $p && self::A_REMBOURSER === $p->statut ) {
				self::update( (int) $p->id, array( 'statut' => self::PAYE, 'note' => null ) );
			}
			return;
		}
		self::rembourser_candidature( $candidature_id, 'Plus retenu (' . ( Repository::STATUTS[ $statut ] ?? $statut ) . ')' );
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
		if ( ! Roles::is_admin( $user_id ) && ! ( $p && self::MOYEN_LIQUIDE === $p->moyen && Roles::can_manage_partie( $user_id, (int) $p->partie_id ) ) ) {
			return new WP_Error( 'mm_droit', 'Accès refusé.' );
		}
		if ( ! $p || self::A_REMBOURSER !== $p->statut ) {
			return new WP_Error( 'mm_paiement', 'Rien à rembourser.' );
		}
		self::update( $paiement_id, array( 'statut' => self::REMBOURSE, 'note' => trim( $p->note . ' — remboursé, noté par ' . Util::user_name( $user_id ) ) ) );
		return true;
	}

	/** Libellé court pour les MJ. */
	public static function libelle( ?object $p ): string {
		if ( ! $p ) {
			return 'À payer';
		}
		return match ( $p->statut ) {
			self::PAYE         => ( self::MOYEN_LIQUIDE === $p->moyen ? 'Payé en main propre' : 'Payé sur HelloAsso' ) . ' le ' . Util::format_datetime( $p->paye_le, 'j M' ),
			self::A_REMBOURSER => 'À rembourser (' . self::euros( (int) $p->montant ) . ')',
			self::REMBOURSE    => 'Remboursé',
			self::EN_COURS     => 'Paiement en cours',
			default            => 'À payer',
		};
	}

	/** Lien de retour MJ, utile dans les e-mails et le tableau de bord. */
	public static function url_partie( int $partie_id ): string {
		return Router::partie_url( $partie_id, 'candidatures' );
	}
}

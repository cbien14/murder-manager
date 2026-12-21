<?php
namespace MurderManager\HelloAsso;

use MurderManager\Mail;
use MurderManager\Membership;
use MurderManager\PostTypes\Partie;
use MurderManager\Recruitment\Repository;
use MurderManager\Roles;
use MurderManager\Schema;
use MurderManager\Settings;
use MurderManager\Util;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Billetterie HelloAsso d'une partie.
 *
 * Les admins créent la billetterie dans HelloAsso et collent son adresse. Le site relit ses tarifs
 * (« Non adhérent », « Adhérent », « MJ adhérent ») pour montrer à chaque joueur le sien, puis relit
 * les billets vendus et les relie aux joueurs par e-mail.
 * HelloAsso montre tous les tarifs à tout le monde : un billet moins cher que le tarif du joueur est signalé aux admins.
 */
final class Billetterie {

	public const HOOK        = 'mm_helloasso_billets';
	public const HOOK_PARTIE = 'mm_helloasso_billets_partie';

	public const TARIFS = array(
		'non_adherent' => 'Non adhérent·e',
		'adherent'     => 'Adhérent·e',
		'mj_adherent'  => 'MJ adhérent·e',
	);

	public const ETATS = array(
		'a_lier'   => 'Billetterie à lier',
		'ouverte'  => 'Billetterie liée',
		'gratuite' => 'Partie gratuite',
	);

	public const MOMENTS = array(
		'retenu'  => 'Dès que la personne est retenue',
		'casting' => 'Après la publication du casting',
	);

	/** États HelloAsso d'un billet valable (Registered : billet gratuit). */
	private const ETATS_OK = array( 'Processed', 'Registered' );

	public static function register(): void {
		add_action( 'admin_post_mm_billetterie', array( self::class, 'handle' ) );
		add_action( self::HOOK, array( self::class, 'relire_toutes' ) );
		add_action( self::HOOK_PARTIE, array( self::class, 'relire' ) );
		add_action( 'init', array( self::class, 'schedule' ) );
	}

	public static function schedule(): void {
		$next = wp_next_scheduled( self::HOOK );
		if ( Client::is_configured() && ! $next ) {
			wp_schedule_event( time() + 300, 'hourly', self::HOOK );
		} elseif ( ! Client::is_configured() && $next ) {
			wp_clear_scheduled_hook( self::HOOK );
		}
	}

	/* ---- Tarifs et réglages ---- */

	/**
	 * Tarifs de la billetterie tels que relus chez HelloAsso.
	 *
	 * @return array<int,array{label:string,price:int}>|null null s'ils n'ont jamais pu être relus
	 */
	public static function tiers( int $partie_id ): ?array {
		$lu = get_post_meta( $partie_id, 'billet_tarifs', true );
		return is_array( $lu ) && isset( $lu['tiers'] ) ? (array) $lu['tiers'] : null;
	}

	/** Reconnaît un tarif HelloAsso d'après son nom : « Non-adhérent », « MJ adhérent·e »… ou null. */
	public static function tarif_du_label( string $label ): ?string {
		$l = trim( (string) preg_replace( '/[^a-z0-9]+/', ' ', strtolower( remove_accents( $label ) ) ) );
		if ( preg_match( '/\bmj\b|maitre du jeu|meneu/', $l ) ) {
			return 'mj_adherent';
		}
		if ( preg_match( '/\bnon adherent|\bexterieur|\bnon membre/', $l ) ) {
			return 'non_adherent';
		}
		return preg_match( '/\badherent|\bmembre/', $l ) ? 'adherent' : null;
	}

	/**
	 * Prix de chaque tarif (centimes), déduits des tarifs HelloAsso, ou null tant qu'ils n'ont pas été relus.
	 * Un tarif absent reprend le plus proche : MJ adhérent → adhérent → non adhérent.
	 * Une billetterie sans tarif reconnu (tarif unique…) fait payer à tous son prix le plus bas.
	 */
	public static function prix( int $partie_id ): ?array {
		$tiers = self::tiers( $partie_id );
		if ( null === $tiers || ! $tiers ) {
			return null;
		}
		$trouves = array();
		foreach ( $tiers as $t ) {
			$tarif = self::tarif_du_label( (string) $t['label'] );
			if ( $tarif ) {
				$trouves[ $tarif ] = min( $trouves[ $tarif ] ?? PHP_INT_MAX, (int) $t['price'] );
			}
		}
		if ( ! $trouves ) {
			$min = min( array_map( static fn( $t ) => (int) $t['price'], $tiers ) );
			return array_fill_keys( array_keys( self::TARIFS ), $min );
		}
		$non  = $trouves['non_adherent'] ?? max( $trouves );
		$adh  = $trouves['adherent'] ?? $non;
		$mj   = $trouves['mj_adherent'] ?? $adh;
		return array( 'non_adherent' => $non, 'adherent' => $adh, 'mj_adherent' => $mj );
	}

	/** Tarifs attendus absents de la billetterie (noms à ajouter dans HelloAsso). @return string[] */
	public static function tarifs_manquants( int $partie_id ): array {
		$tiers = (array) self::tiers( $partie_id );
		$vus   = array_filter( array_map( static fn( $t ) => self::tarif_du_label( (string) $t['label'] ), $tiers ) );
		return $tiers ? array_values( array_diff_key( self::TARIFS, array_flip( $vus ) ) ) : array();
	}

	public static function moment( int $partie_id ): string {
		$m = (string) get_post_meta( $partie_id, 'billet_moment', true );
		if ( isset( self::MOMENTS[ $m ] ) ) {
			return $m;
		}
		return Settings::get( 'billet_apres_casting' ) ? 'casting' : 'retenu';
	}

	public static function slug( int $partie_id ): string {
		return (string) get_post_meta( $partie_id, 'billet_slug', true );
	}

	public static function url( int $partie_id ): string {
		return (string) get_post_meta( $partie_id, 'billet_url', true );
	}

	public static function gratuite( int $partie_id ): bool {
		return (bool) get_post_meta( $partie_id, 'billet_gratuite', true );
	}

	public static function etat( int $partie_id ): string {
		if ( self::gratuite( $partie_id ) ) {
			return 'gratuite';
		}
		return '' !== self::slug( $partie_id ) ? 'ouverte' : 'a_lier';
	}

	/**
	 * Enregistre la billetterie d'une partie. Réservé aux admins (vérifié par l'appelant).
	 *
	 * @param array $data billet_url, billet_moment, gratuite
	 * @return string|WP_Error message à afficher
	 */
	public static function save_reglages( int $partie_id, array $data ): string|WP_Error {
		$moment = sanitize_key( $data['billet_moment'] ?? '' );
		update_post_meta( $partie_id, 'billet_moment', isset( self::MOMENTS[ $moment ] ) ? $moment : 'retenu' );
		if ( ! empty( $data['gratuite'] ) ) {
			update_post_meta( $partie_id, 'billet_gratuite', 1 );
			self::delier( $partie_id );
			return 'Partie gratuite : pas de billetterie.';
		}
		delete_post_meta( $partie_id, 'billet_gratuite' );
		$url = trim( (string) ( $data['billet_url'] ?? '' ) );
		if ( '' === $url ) {
			self::delier( $partie_id );
			return 'Billetterie enregistrée.';
		}
		if ( $url === self::url( $partie_id ) ) {
			return 'Billetterie enregistrée.';
		}
		$r = self::lier( $partie_id, $url );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		$lu = self::lire_tarifs( $partie_id );
		return is_wp_error( $lu ) ? 'Billetterie liée. ' . $lu->get_error_message() : 'Billetterie liée. ' . self::resume_tarifs( $partie_id );
	}

	private static function delier( int $partie_id ): void {
		foreach ( array( 'billet_slug', 'billet_url', 'billet_tarifs' ) as $cle ) {
			delete_post_meta( $partie_id, $cle );
		}
	}

	/** Phrase qui résume les tarifs relus, pour les admins. */
	public static function resume_tarifs( int $partie_id ): string {
		$prix = self::prix( $partie_id );
		if ( null === $prix ) {
			return 'Aucun tarif relu chez HelloAsso.';
		}
		$txt = 'Tarifs : ' . implode( ', ', array_map( static fn( $t, $l ) => $l . ' ' . Contributions::euros( $prix[ $t ] ), array_keys( self::TARIFS ), self::TARIFS ) ) . '.';
		$manque = self::tarifs_manquants( $partie_id );
		if ( $manque ) {
			$txt .= ' Pas de tarif nommé « ' . implode( ' », « ', $manque ) . ' » dans HelloAsso : le tarif le plus proche est appliqué.';
		}
		return $txt;
	}

	/* ---- Tarif d'un joueur ---- */

	/** Adhérent ayant mené au moins une partie jouée depuis le début de la saison. */
	public static function est_mj_saison( int $user_id, ?int $ts = null ): bool {
		if ( ! $user_id ) {
			return false;
		}
		$debut = Adhesions::debut_saison( $ts ?? time() )->format( 'Y-m-d H:i:s' );
		$ids   = get_posts(
			array(
				'post_type'      => Partie::TYPE,
				'post_status'    => 'any',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'meta_key'       => 'statut', // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value'     => Partie::STATUT_JOUEE, // phpcs:ignore WordPress.DB.SlowDBQuery
			)
		);
		foreach ( $ids as $id ) {
			$date = Partie::date_reference( (int) $id );
			if ( $date && $date >= $debut && in_array( $user_id, Partie::all_mj_ids( (int) $id ), true ) ) {
				return true;
			}
		}
		return false;
	}

	public static function tarif_joueur( int $user_id ): string {
		if ( ! Membership::is_adherent( $user_id ) ) {
			return 'non_adherent';
		}
		return self::est_mj_saison( $user_id ) ? 'mj_adherent' : 'adherent';
	}

	/** Prix que doit payer ce joueur (centimes), ou null s'il n'est pas connu (pas de billetterie ou tarifs pas encore relus). */
	public static function prix_joueur( int $partie_id, int $user_id ): ?int {
		$prix = 'ouverte' === self::etat( $partie_id ) ? self::prix( $partie_id ) : null;
		return null === $prix ? null : $prix[ self::tarif_joueur( $user_id ) ];
	}

	/* ---- HelloAsso ---- */

	private static function chemin( string $suite = '' ): string {
		return '/organizations/' . rawurlencode( Client::org() ) . '/forms/Event' . $suite;
	}

	/** Relie une billetterie créée à la main, d'après son adresse publique. */
	public static function lier( int $partie_id, string $url ): true|WP_Error {
		$path = trim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' );
		if ( ! Client::is_helloasso_url( $url ) || ! preg_match( '#(?:^|/)associations/([^/]+)/evenements/([^/]+)#', $path, $m ) ) {
			return new WP_Error( 'mm_billet', 'Adresse de billetterie non reconnue : copie l\'adresse publique de l\'événement, du type https://www.helloasso.com/associations/mon-asso/evenements/ma-partie.' );
		}
		if ( Client::org() && sanitize_title( $m[1] ) !== Client::org() ) {
			return new WP_Error( 'mm_billet', 'Cette billetterie appartient à une autre association que celle des réglages HelloAsso.' );
		}
		update_post_meta( $partie_id, 'billet_slug', sanitize_title( $m[2] ) );
		update_post_meta( $partie_id, 'billet_url', esc_url_raw( strtok( $url, '?#' ) ) );
		return true;
	}

	/** Relit les tarifs publiés de la billetterie et les garde sur la partie. */
	public static function lire_tarifs( int $partie_id ): true|WP_Error {
		$slug = self::slug( $partie_id );
		if ( '' === $slug || ! Client::is_configured() ) {
			return new WP_Error( 'mm_billet', 'Les tarifs n\'ont pas pu être relus : HelloAsso n\'est pas configuré.' );
		}
		$r = Client::request( 'GET', self::chemin( '/' . rawurlencode( $slug ) . '/public' ) );
		if ( is_wp_error( $r ) ) {
			return new WP_Error(
				'mm_billet',
				404 === ( $r->get_error_data()['status'] ?? 0 )
					? 'HelloAsso ne trouve pas cette billetterie : vérifie l\'adresse et que la billetterie est publiée.'
					: 'Les tarifs n\'ont pas pu être relus : ' . $r->get_error_message()
			);
		}
		$tiers = array();
		foreach ( (array) ( $r['tiers'] ?? array() ) as $t ) {
			if ( isset( $t['tierType'] ) && 'Registration' !== $t['tierType'] ) {
				continue; // Dons, options.
			}
			$tiers[] = array(
				'label' => mb_substr( sanitize_text_field( (string) ( $t['label'] ?? '' ) ), 0, 100 ),
				'price' => max( 0, (int) ( $t['price'] ?? 0 ) ),
			);
		}
		update_post_meta( $partie_id, 'billet_tarifs', array( 'tiers' => $tiers, 'lu' => Util::now() ) );
		return true;
	}

	/**
	 * Relit les billets vendus et met à jour les paiements des joueurs.
	 *
	 * @return array{lus:int,relies:int,orphelins:int}|WP_Error
	 */
	public static function relire( int $partie_id ): array|WP_Error {
		$slug = self::slug( $partie_id );
		if ( '' === $slug || ! Client::is_configured() ) {
			return new WP_Error( 'mm_billet', 'Pas de billetterie HelloAsso pour cette partie.' );
		}
		self::lire_tarifs( $partie_id ); // Les admins ont pu changer un prix dans HelloAsso.
		$items = Client::all_pages( self::chemin( '/' . rawurlencode( $slug ) . '/items' ), array( 'withDetails' => 'true' ) );
		if ( is_wp_error( $items ) ) {
			return $items;
		}
		$report = array( 'lus' => 0, 'relies' => 0, 'orphelins' => 0 );
		foreach ( $items as $item ) {
			$r = self::traiter( $partie_id, (array) $item );
			if ( $r ) {
				++$report['lus'];
				++$report[ 'orphelin' === $r ? 'orphelins' : 'relies' ];
			}
		}
		update_post_meta( $partie_id, 'billet_lu', Util::now() );
		return $report;
	}

	/** @return string '' (ignoré), 'relie' ou 'orphelin' */
	public static function traiter( int $partie_id, array $item ): string {
		$item_id = (string) ( $item['id'] ?? '' );
		$type    = (string) ( $item['type'] ?? 'Registration' );
		if ( '' === $item_id || 'Registration' !== $type ) {
			return ''; // Dons, options : pas des billets.
		}
		$existant = Contributions::par_item( $item_id );
		if ( ! in_array( (string) ( $item['state'] ?? '' ), self::ETATS_OK, true ) ) {
			// Billet remboursé ou annulé dans HelloAsso.
			if ( $existant && in_array( $existant->statut, array( Contributions::PAYE, Contributions::A_REMBOURSER ), true ) ) {
				Contributions::modifier( (int) $existant->id, array( 'statut' => Contributions::REMBOURSE, 'note' => trim( $existant->note . ' — remboursé ou annulé dans HelloAsso' ) ) );
			}
			return '';
		}
		if ( $existant && ( (int) $existant->candidature_id || Contributions::IGNORE === $existant->statut ) ) {
			return 'relie';
		}
		$email = Adhesions::email( $item );
		$user  = $email ? get_user_by( 'email', $email ) : false;
		$c     = $user ? Repository::find( $partie_id, (int) $user->ID ) : null;
		$ligne = array(
			'partie_id' => $partie_id,
			'montant'   => max( 0, (int) ( $item['amount'] ?? 0 ) ),
			'moyen'     => Contributions::MOYEN_BILLETTERIE,
			'item_id'   => $item_id,
			'order_id'  => (string) ( $item['order']['id'] ?? '' ),
			'tarif'     => mb_substr( (string) ( $item['name'] ?? '' ), 0, 100 ),
			'paye_le'   => self::date_item( $item ),
		);
		if ( ! $c ) {
			if ( ! $existant ) {
				Contributions::ajouter(
					$ligne + array(
						'candidature_id' => 0,
						'user_id'        => $user ? (int) $user->ID : null,
						'statut'         => Contributions::PAYE,
						'note'           => mb_substr( 'Billet de ' . ( $email ?: 'e-mail inconnu' ) . self::nom_item( $item ), 0, 250 ),
					)
				);
			}
			return 'orphelin';
		}
		$ligne += array(
			'candidature_id' => (int) $c->id,
			'user_id'        => (int) $c->user_id,
			'tarif_attendu'  => self::tarif_joueur( (int) $c->user_id ),
			'statut'         => Contributions::PAYE,
			'note'           => null,
		);
		if ( Contributions::est_paye( (int) $c->id ) ) {
			$ligne['statut'] = Contributions::A_REMBOURSER;
			$ligne['note']   = 'Billet en double';
		} elseif ( ! in_array( $c->statut, Repository::ACTIFS, true ) || Partie::STATUT_ANNULEE === Partie::statut( $partie_id ) ) {
			$ligne['statut'] = Contributions::A_REMBOURSER;
			$ligne['note']   = 'Billet pris sans place dans la partie';
		}
		if ( $existant ) {
			Contributions::modifier( (int) $existant->id, $ligne );
		} else {
			Contributions::ajouter( $ligne );
		}
		if ( Contributions::PAYE === $ligne['statut'] ) {
			Mail::to_users(
				(int) $c->user_id,
				'Billet reçu : ' . wp_specialchars_decode( get_the_title( $partie_id ), ENT_QUOTES ),
				sprintf( '<p>Nous avons bien reçu ton billet de %s pour <strong>%s</strong>. Merci !</p>', esc_html( Contributions::euros( $ligne['montant'] ) ), esc_html( get_the_title( $partie_id ) ) )
			);
			do_action( 'mm_contribution_payee', $c->id );
		}
		return 'relie';
	}

	private static function date_item( array $item ): string {
		$brut = (string) ( $item['order']['date'] ?? $item['payments'][0]['date'] ?? '' );
		$ts   = $brut ? strtotime( $brut ) : false;
		return $ts ? wp_date( 'Y-m-d H:i:s', $ts ) : Util::now();
	}

	private static function nom_item( array $item ): string {
		$nom = trim( ( $item['user']['firstName'] ?? '' ) . ' ' . ( $item['user']['lastName'] ?? '' ) );
		return $nom ? ' (' . $nom . ')' : '';
	}

	/** Relit toutes les billetteries des parties encore utiles (à venir ou jouées depuis moins de deux mois). */
	public static function relire_toutes(): int {
		$ids = get_posts(
			array(
				'post_type'      => Partie::TYPE,
				'post_status'    => 'any',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'meta_key'       => 'billet_slug', // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_compare'   => '!=',
				'meta_value'     => '', // phpcs:ignore WordPress.DB.SlowDBQuery
			)
		);
		$limite = wp_date( 'Y-m-d H:i:s', time() - 60 * DAY_IN_SECONDS );
		$n      = 0;
		foreach ( $ids as $id ) {
			$date = Partie::date_reference( (int) $id );
			if ( $date && $date < $limite ) {
				continue;
			}
			$n += is_wp_error( self::relire( (int) $id ) ) ? 0 : 1;
		}
		return $n;
	}

	/** Partie à laquelle appartient une billetterie HelloAsso. */
	public static function partie_par_slug( string $slug ): int {
		$ids = get_posts(
			array(
				'post_type'      => Partie::TYPE,
				'post_status'    => 'any',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'meta_key'       => 'billet_slug', // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value'     => sanitize_title( $slug ), // phpcs:ignore WordPress.DB.SlowDBQuery
			)
		);
		return $ids ? (int) $ids[0] : 0;
	}

	/** Notification HelloAsso d'une commande sur une billetterie : relecture bientôt, au plus une fois par minute et par partie. */
	public static function notifiee( string $slug ): void {
		$pid = $slug ? self::partie_par_slug( $slug ) : 0;
		if ( $pid && ! get_transient( 'mm_billet_relu_' . $pid ) ) {
			set_transient( 'mm_billet_relu_' . $pid, 1, MINUTE_IN_SECONDS );
			wp_schedule_single_event( time(), self::HOOK_PARTIE, array( $pid ) );
		}
	}

	/* ---- Suivi admin ---- */

	/** Billets payés moins cher que le tarif du joueur. @return object[] */
	public static function tarifs_a_verifier(): array {
		global $wpdb;
		$t    = Schema::table( 'paiements' );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $t WHERE moyen = %s AND statut = %s AND tarif_attendu <> '' AND candidature_id > 0", Contributions::MOYEN_BILLETTERIE, Contributions::PAYE ) ); // phpcs:ignore WordPress.DB
		return array_values(
			array_filter(
				$rows,
				static function ( $p ) {
					$prix = self::prix( (int) $p->partie_id );
					return $prix && isset( $prix[ $p->tarif_attendu ] ) && (int) $p->montant < $prix[ $p->tarif_attendu ];
				}
			)
		);
	}

	/** Billets qui n'ont pu être reliés à aucun joueur de la partie. @return object[] */
	public static function orphelins(): array {
		global $wpdb;
		$t = Schema::table( 'paiements' );
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $t WHERE moyen = %s AND statut = %s AND candidature_id = 0 ORDER BY paye_le", Contributions::MOYEN_BILLETTERIE, Contributions::PAYE ) ); // phpcs:ignore WordPress.DB
	}

	/** Parties qui attendent une action des admins sur leur billetterie. @return int[] */
	public static function a_preparer(): array {
		$ids = get_posts(
			array(
				'post_type'      => Partie::TYPE,
				'post_status'    => 'any',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery
					array(
						'key'     => 'statut',
						'value'   => array( Partie::STATUT_JOUEE, Partie::STATUT_ANNULEE ),
						'compare' => 'NOT IN',
					),
				),
			)
		);
		return array_values( array_filter( array_map( 'intval', $ids ), static fn( $id ) => 'a_lier' === self::etat( $id ) ) );
	}

	/* ---- Actions admin ---- */

	public static function lien( string $do, int $id, array $args = array() ): string {
		return wp_nonce_url( add_query_arg( array_merge( array( 'action' => 'mm_billetterie', 'do' => $do, 'id' => $id ), $args ), admin_url( 'admin-post.php' ) ), 'mm_billetterie_' . $do . '_' . $id );
	}

	public static function handle(): void {
		$do = sanitize_key( $_GET['do'] ?? '' ); // phpcs:ignore WordPress.Security.NonceVerification
		$id = absint( $_GET['id'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification
		check_admin_referer( 'mm_billetterie_' . $do . '_' . $id );
		if ( ! Roles::is_admin( get_current_user_id() ) ) {
			wp_die( 'Accès refusé.', 'Accès refusé', array( 'response' => 403 ) );
		}
		$retour = wp_get_referer() ?: admin_url( 'admin.php?page=mm-billetteries' );
		switch ( $do ) {
			case 'relire':
				$r   = self::relire( $id );
				$msg = is_wp_error( $r ) ? array( 'mm_err' => $r->get_error_message() ) : array( 'mm_ok' => sprintf( '%d billet(s) lu(s), %d relié(s) à un·e joueureuse, %d sans joueureuse. %s', $r['lus'], $r['relies'], $r['orphelins'], self::resume_tarifs( $id ) ) );
				break;
			case 'accepter':
				Contributions::modifier( $id, array( 'tarif_attendu' => '', 'note' => 'Tarif accepté par ' . Util::user_name( get_current_user_id() ) ) );
				$msg = array( 'mm_ok' => 'Tarif accepté.' );
				break;
			case 'liquide':
				$r   = Contributions::marquer_liquide( $id, get_current_user_id() );
				$msg = is_wp_error( $r ) ? array( 'mm_err' => $r->get_error_message() ) : array( 'mm_ok' => 'Paiement noté.' );
				break;
			case 'ignorer':
				Contributions::modifier( $id, array( 'statut' => Contributions::IGNORE ) );
				$msg = array( 'mm_ok' => 'Billet retiré de la liste.' );
				break;
			default:
				$msg = array();
		}
		wp_safe_redirect( add_query_arg( array_map( 'rawurlencode', $msg ), remove_query_arg( array( 'mm_ok', 'mm_err' ), $retour ) ) );
		exit;
	}
}

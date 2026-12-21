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
 * Les admins fixent trois tarifs (non adhérent, adhérent, MJ adhérent) ; le site crée la billetterie
 * chez HelloAsso, puis relit les billets vendus et les relie aux joueurs par e-mail.
 * HelloAsso montre tous les tarifs à tout le monde : un billet moins cher que le tarif du joueur est signalé aux admins.
 */
final class Billetterie {

	public const HOOK        = 'mm_helloasso_billets';
	public const HOOK_PARTIE = 'mm_helloasso_billets_partie';

	public const TARIFS = array(
		'non_adherent' => 'Non adhérent',
		'adherent'     => 'Adhérent',
		'mj_adherent'  => 'MJ adhérent',
	);

	public const ETATS = array(
		'a_definir' => 'Prix à définir',
		'prete'     => 'Billetterie à créer',
		'ouverte'   => 'Billetterie créée',
		'gratuite'  => 'Partie gratuite',
	);

	public const MOMENTS = array(
		'retenu'  => 'Dès que le joueur est retenu',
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

	/* ---- Prix et réglages ---- */

	/** Prix par défaut des réglages, en centimes. */
	public static function prix_defaut(): array {
		$out = array();
		foreach ( array_keys( self::TARIFS ) as $tarif ) {
			$out[ $tarif ] = (int) Contributions::parse_euros( (string) Settings::get( 'billet_prix_' . $tarif ) );
		}
		return $out;
	}

	/** Prix fixés par les admins pour cette partie (centimes), ou null s'ils ne sont pas encore définis. */
	public static function prix( int $partie_id ): ?array {
		$prix = get_post_meta( $partie_id, 'billet_prix', true );
		if ( ! is_array( $prix ) ) {
			return null;
		}
		$out = array();
		foreach ( array_keys( self::TARIFS ) as $tarif ) {
			$out[ $tarif ] = max( 0, (int) ( $prix[ $tarif ] ?? 0 ) );
		}
		return $out;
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

	public static function etat( int $partie_id ): string {
		$prix = self::prix( $partie_id );
		if ( null === $prix ) {
			return 'a_definir';
		}
		if ( 0 === max( $prix ) ) {
			return 'gratuite';
		}
		return '' !== self::slug( $partie_id ) ? 'ouverte' : 'prete';
	}

	/**
	 * Enregistre prix, moment et éventuelle billetterie créée à la main. Réservé aux admins (vérifié par l'appelant).
	 *
	 * @param array $data billet_prix[tarif] (euros saisis), billet_moment, billet_url
	 */
	public static function save_reglages( int $partie_id, array $data ): true|WP_Error {
		$saisie = (array) ( $data['billet_prix'] ?? array() );
		$prix   = array();
		foreach ( self::TARIFS as $tarif => $label ) {
			$cents = Contributions::parse_euros( (string) ( $saisie[ $tarif ] ?? '' ) );
			if ( null === $cents ) {
				return new WP_Error( 'mm_billet', sprintf( 'Prix « %s » illisible : écris par exemple 8 ou 8,50.', $label ) );
			}
			$prix[ $tarif ] = $cents;
		}
		$vides = '' === implode( '', array_map( static fn( $v ) => trim( (string) $v ), $saisie ) );
		if ( $vides && empty( $data['gratuite'] ) ) {
			delete_post_meta( $partie_id, 'billet_prix' );
		} else {
			update_post_meta( $partie_id, 'billet_prix', $prix );
		}
		$moment = sanitize_key( $data['billet_moment'] ?? '' );
		update_post_meta( $partie_id, 'billet_moment', isset( self::MOMENTS[ $moment ] ) ? $moment : 'retenu' );
		$url = trim( (string) ( $data['billet_url'] ?? '' ) );
		if ( '' !== $url && $url !== self::url( $partie_id ) ) {
			$r = self::lier( $partie_id, $url );
			if ( is_wp_error( $r ) ) {
				return $r;
			}
		}
		return true;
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

	/** Prix que doit payer ce joueur pour cette partie (centimes), ou null si les prix ne sont pas fixés. */
	public static function prix_joueur( int $partie_id, int $user_id ): ?int {
		$prix = self::prix( $partie_id );
		return null === $prix ? null : $prix[ self::tarif_joueur( $user_id ) ];
	}

	/* ---- HelloAsso ---- */

	private static function chemin( string $suite = '' ): string {
		return '/organizations/' . rawurlencode( Client::org() ) . '/forms/Event' . $suite;
	}

	/** Titre de la billetterie : partie et date si elle est connue. */
	public static function titre( int $partie_id ): string {
		$titre = wp_specialchars_decode( get_the_title( $partie_id ), ENT_QUOTES );
		$date  = Partie::date_retenue( $partie_id );
		if ( $date && ! str_contains( $titre, Util::format_datetime( $date->debut, 'j F Y' ) ) ) {
			$titre .= ' — ' . Util::format_datetime( $date->debut, 'j F Y' );
		}
		return mb_substr( $titre, 0, 250 );
	}

	/** Crée la billetterie chez HelloAsso. Renvoie un avertissement éventuel ('' si tout va bien). */
	/** La clé d'API peut-elle créer des billetteries (privilège FormAdministration) ? */
	public static function creation_api(): bool {
		return (bool) Settings::get( 'helloasso_creation_api' );
	}

	public static function creer( int $partie_id ): string|WP_Error {
		if ( ! Client::is_configured() ) {
			return new WP_Error( 'mm_billet', 'HelloAsso n\'est pas configuré (Murders › Réglages).' );
		}
		if ( ! self::creation_api() ) {
			return new WP_Error( 'mm_billet', 'La création par l\'API n\'est pas activée : crée la billetterie dans HelloAsso et colle son adresse.' );
		}
		if ( '' !== self::slug( $partie_id ) ) {
			return new WP_Error( 'mm_billet', 'La billetterie de cette partie existe déjà.' );
		}
		$prix = self::prix( $partie_id );
		if ( null === $prix ) {
			return new WP_Error( 'mm_billet', 'Définis d\'abord les prix.' );
		}
		if ( 0 === max( $prix ) ) {
			return new WP_Error( 'mm_billet', 'Partie gratuite : pas de billetterie.' );
		}
		$tiers = array();
		foreach ( self::TARIFS as $tarif => $label ) {
			$tiers[] = array( 'label' => $label, 'price' => $prix[ $tarif ] );
		}
		$body = array(
			'title'       => self::titre( $partie_id ),
			'description' => mb_substr( 'Places pour la partie de murder « ' . wp_specialchars_decode( get_the_title( $partie_id ), ENT_QUOTES ) . ' ». Choisis le tarif qui correspond à ton statut et utilise l\'adresse e-mail de ton compte sur le site.', 0, 250 ),
			'tierList'    => $tiers,
		);
		$date = Partie::date_retenue( $partie_id );
		if ( $date ) {
			$debut             = new \DateTimeImmutable( $date->debut, wp_timezone() );
			$fin               = $date->fin ? new \DateTimeImmutable( $date->fin, wp_timezone() ) : $debut->modify( '+4 hours' );
			$body['startDate'] = $debut->format( 'c' );
			$body['endDate']   = $fin->format( 'c' );
		}
		if ( Partie::places_max( $partie_id ) > 0 ) {
			$body['maxEntries'] = Partie::places_max( $partie_id );
		}
		$r = Client::request( 'POST', self::chemin( '/action/quick-create' ), array(), $body );
		if ( is_wp_error( $r ) ) {
			if ( 403 === ( $r->get_error_data()['status'] ?? 0 ) ) {
				return new WP_Error( 'mm_billet', 'HelloAsso refuse : la clé d\'API n\'a pas le droit de créer des billetteries (privilège « FormAdministration », à demander à HelloAsso). En attendant, crée la billetterie dans HelloAsso et colle son adresse ici.' );
			}
			return new WP_Error( 'mm_billet', 'HelloAsso n\'a pas créé la billetterie : ' . $r->get_error_message() );
		}
		$slug = sanitize_title( (string) ( $r['formSlug'] ?? '' ) );
		$url  = (string) ( $r['publicUrl'] ?? '' );
		if ( '' === $slug ) {
			return new WP_Error( 'mm_billet', 'Réponse HelloAsso inattendue : pas d\'identifiant de billetterie.' );
		}
		update_post_meta( $partie_id, 'billet_slug', $slug );
		update_post_meta( $partie_id, 'billet_url', Client::is_helloasso_url( $url ) ? $url : '' );
		return self::verifier_tarifs( $partie_id );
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

	/** Compare les tarifs publiés chez HelloAsso aux prix du site. Renvoie '' s'ils concordent. */
	public static function verifier_tarifs( int $partie_id ): string {
		$r = Client::request( 'GET', self::chemin( '/' . rawurlencode( self::slug( $partie_id ) ) . '/public' ) );
		if ( is_wp_error( $r ) ) {
			return 'Billetterie créée, mais ses tarifs n\'ont pas pu être relus : vérifie-les dans HelloAsso.';
		}
		if ( ! empty( $r['url'] ) && Client::is_helloasso_url( (string) $r['url'] ) && '' === self::url( $partie_id ) ) {
			update_post_meta( $partie_id, 'billet_url', (string) $r['url'] );
		}
		$publies = array_map( static fn( $t ) => (int) ( $t['price'] ?? -1 ), (array) ( $r['tiers'] ?? array() ) );
		$voulus  = array_values( (array) self::prix( $partie_id ) );
		sort( $publies );
		sort( $voulus );
		if ( $publies !== $voulus ) {
			return sprintf(
				'Les tarifs publiés chez HelloAsso (%s) ne correspondent pas à ceux du site (%s) : corrige-les dans HelloAsso.',
				implode( ', ', array_map( array( Contributions::class, 'euros' ), $publies ) ) ?: 'aucun',
				implode( ', ', array_map( array( Contributions::class, 'euros' ), $voulus ) )
			);
		}
		return '';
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
		return array_values( array_filter( array_map( 'intval', $ids ), static fn( $id ) => in_array( self::etat( $id ), array( 'a_definir', 'prete' ), true ) ) );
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
			case 'creer':
				$r   = self::creer( $id );
				$msg = is_wp_error( $r ) ? array( 'mm_err' => $r->get_error_message() ) : ( $r ? array( 'mm_err' => $r ) : array( 'mm_ok' => 'Billetterie créée chez HelloAsso. Vérifie-la et publie-la dans HelloAsso si elle n\'est pas encore en ligne.' ) );
				break;
			case 'relire':
				$r   = self::relire( $id );
				$msg = is_wp_error( $r ) ? array( 'mm_err' => $r->get_error_message() ) : array( 'mm_ok' => sprintf( '%d billet(s) lu(s), %d relié(s) à un joueur, %d sans joueur.', $r['lus'], $r['relies'], $r['orphelins'] ) );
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

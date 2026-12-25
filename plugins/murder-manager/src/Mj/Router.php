<?php
namespace MurderManager\Mj;

use MurderManager\Casting\Service as Casting;
use MurderManager\Discord\Importer;
use MurderManager\Files\Documents;
use MurderManager\Forms\FormSchema;
use MurderManager\Front\Pages;
use MurderManager\Front\Templates;
use MurderManager\Organisation\Parties;
use MurderManager\PostTypes\Partie;
use MurderManager\PostTypes\Personnage;
use MurderManager\PostTypes\Scenario;
use MurderManager\Recruitment\Repository;
use MurderManager\Recruitment\Service;
use MurderManager\Roles;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Volet « J'organise » de Mon espace : /mon-espace/organiser/…
 *
 *   (vide)                              mes parties et mes scénarios
 *   nouvelle                            proposer une partie
 *   {id}[/{onglet}]                     gérer une partie
 *   scenario/{id|nouveau}               un scénario
 *   scenario/{id}/personnage/{id|nouveau}
 *   annonces                            annonces Discord à relire
 */
final class Router {

	public const ENDPOINT = 'organiser';

	public const ONGLETS = array(
		'organisation'  => 'Organisation',
		'candidatures'  => 'Candidatures',
		'questionnaire' => 'Questionnaire',
		'reponses'      => 'Réponses',
		'casting'       => 'Casting',
		'documents'     => 'Documents',
	);

	private static ?array $old = null;

	public static function register(): void {
		add_action( 'init', array( self::class, 'endpoint' ) );
		add_action( 'init', array( self::class, 'maybe_flush' ), 99 );
		add_action( 'template_redirect', array( self::class, 'status' ) );
	}

	public static function endpoint(): void {
		add_rewrite_endpoint( self::ENDPOINT, EP_PAGES );
	}

	/** Les nouvelles adresses doivent être connues de WordPress après une mise à jour du plugin. */
	public static function maybe_flush(): void {
		if ( '3' !== get_option( 'mm_rewrite_version' ) ) {
			flush_rewrite_rules( false );
			update_option( 'mm_rewrite_version', '3' );
		}
	}

	/** Chemin demandé, ou null si on n'est pas dans ce volet. */
	public static function path(): ?string {
		$path = get_query_var( self::ENDPOINT, null );
		return null === $path ? null : trim( (string) $path, '/' );
	}

	/* ---- Adresses ---- */

	public static function url( string $path = '' ): string {
		return trailingslashit( Pages::espace_url() ) . self::ENDPOINT . '/' . ( '' === $path ? '' : $path . '/' );
	}

	public static function partie_url( int $partie_id, string $onglet = '' ): string {
		return self::url( $partie_id . ( '' === $onglet ? '' : '/' . $onglet ) );
	}

	public static function scenario_url( int $scenario_id = 0 ): string {
		return self::url( 'scenario/' . ( $scenario_id ?: 'nouveau' ) );
	}

	public static function personnage_url( int $scenario_id, int $personnage_id = 0 ): string {
		return self::url( 'scenario/' . $scenario_id . '/personnage/' . ( $personnage_id ?: 'nouveau' ) );
	}

	/* ---- Aiguillage ---- */

	private static function refus( string $message = 'Cette page est réservée aux MJ concernés.', int $status = 403 ): WP_Error {
		return new WP_Error( 'mm_acces', $message, array( 'status' => $status ) );
	}

	/** Renvoie un vrai code 403/404, l'affichage se faisant plus tard dans la page. */
	public static function status(): void {
		$path = self::path();
		if ( null === $path || ! is_user_logged_in() ) {
			return;
		}
		nocache_headers();
		$vue = self::resolve( $path, get_current_user_id() );
		if ( is_wp_error( $vue ) ) {
			status_header( (int) ( $vue->get_error_data()['status'] ?? 403 ) );
		}
	}

	/**
	 * Vue et données pour un chemin, droits vérifiés.
	 *
	 * @return array{0:string,1:array}|WP_Error
	 */
	public static function resolve( string $path, int $user_id ): array|WP_Error {
		if ( ! $user_id ) {
			return self::refus( 'Connecte-toi pour organiser une partie.' );
		}
		$p = '' === $path ? array() : explode( '/', $path );

		if ( ! $p ) {
			return self::accueil( $user_id );
		}
		if ( 'nouvelle' === $p[0] && 1 === count( $p ) ) {
			if ( ! Roles::can_propose( $user_id ) ) {
				return self::refus( 'Seul·es les adhérent·es peuvent proposer une partie.' );
			}
			return array( 'partie-organisation', array( 'partie_id' => 0, 'user_id' => $user_id, 'onglet' => 'organisation' ) );
		}
		if ( 'annonces' === $p[0] && 1 === count( $p ) ) {
			$total = Importer::count_pending_for( $user_id );
			$pages = max( 1, (int) ceil( $total / Importer::PAR_PAGE ) );
			$page  = min( $pages, max( 1, absint( $_GET['mm_page'] ?? 1 ) ) ); // phpcs:ignore WordPress.Security.NonceVerification
			return array(
				'annonces',
				array(
					'user_id' => $user_id,
					'imports' => Importer::pending_for( $user_id, Importer::PAR_PAGE, ( $page - 1 ) * Importer::PAR_PAGE ),
					'total'   => $total,
					'page'    => $page,
					'pages'   => $pages,
				),
			);
		}
		if ( 'scenario' === $p[0] && isset( $p[1] ) ) {
			return self::scenario( $p, $user_id );
		}
		if ( ctype_digit( $p[0] ) && count( $p ) <= 2 ) {
			return self::partie( (int) $p[0], $p[1] ?? 'organisation', $user_id );
		}
		return self::refus( 'Page introuvable.', 404 );
	}

	private static function accueil( int $user_id ): array {
		$ids       = Parties::of_mj( $user_id );
		$finies    = array_values( array_filter( $ids, static fn( $id ) => in_array( Partie::statut( $id ), array( Partie::STATUT_JOUEE, Partie::STATUT_ANNULEE ), true ) ) );
		$scenarios = array();
		foreach ( Scenario::all() as $s ) {
			if ( (int) $s->post_author === $user_id ) {
				$scenarios[ $s->ID ] = 'auteur';
			} elseif ( in_array( $user_id, Scenario::partage_ids( $s->ID ), true ) ) {
				$scenarios[ $s->ID ] = 'partage';
			}
		}
		foreach ( $ids as $id ) {
			$sid = Partie::scenario_id( $id );
			if ( $sid && Scenario::TYPE === get_post_type( $sid ) ) {
				$scenarios += array( $sid => 'lecture' );
			}
		}
		return array(
			'accueil',
			array(
				'user_id'      => $user_id,
				'en_cours'     => array_values( array_diff( $ids, $finies ) ),
				'finies'       => array_reverse( $finies ),
				'scenarios'    => $scenarios,
				'nb_annonces'  => Roles::is_admin( $user_id ) ? 0 : Importer::count_pending_for( $user_id ),
				'peut_creer'   => Roles::can_propose( $user_id ),
			)
		);
	}

	private static function partie( int $partie_id, string $onglet, int $user_id ): array|WP_Error {
		if ( Partie::TYPE !== get_post_type( $partie_id ) || 'trash' === get_post_status( $partie_id ) ) {
			return self::refus( 'Cette partie n\'existe pas.', 404 );
		}
		if ( ! Roles::can_manage_partie( $user_id, $partie_id ) ) {
			return self::refus( 'Tu n\'es pas MJ de cette partie.' );
		}
		$vars = array( 'partie_id' => $partie_id, 'user_id' => $user_id, 'onglet' => $onglet );
		switch ( $onglet ) {
			case 'organisation':
				break;
			case 'candidatures':
				$vars['cands']  = Service::pour_mj( $partie_id );
				$vars['dates']  = Partie::dates( $partie_id );
				$vars['totals'] = Repository::dispo_totals( $partie_id );
				$vars['best']   = Repository::best_date( $partie_id );
				$vars['schema'] = Partie::questionnaire_a_la_candidature( $partie_id ) ? FormSchema::for_partie( $partie_id ) : array();
				break;
			case 'questionnaire':
				$vars['propre']  = FormSchema::get( FormSchema::OBJET_PARTIE, $partie_id );
				$vars['schema']  = FormSchema::for_partie( $partie_id );
				$vars['sources'] = array_values( array_diff( Parties::of_mj( $user_id ), array( $partie_id ) ) );
				break;
			case 'reponses':
				$vars['cands']  = array_values( array_filter( Service::pour_mj( $partie_id ), static fn( $c ) => in_array( $c->statut, Repository::ACTIFS, true ) ) );
				$vars['schema'] = FormSchema::for_partie( $partie_id );
				$vars['vue']    = 'question' === ( $_GET['vue'] ?? '' ) ? 'question' : 'joueur'; // phpcs:ignore WordPress.Security.NonceVerification
				break;
			case 'casting':
				$vars['retenus'] = Repository::for_partie( $partie_id, array( Repository::STATUT_RETENU ) );
				$vars['persos']  = Casting::personnages( $partie_id );
				$vars['schema']  = FormSchema::for_partie( $partie_id );
				$vars['suggest'] = ! empty( $_GET['proposition'] ) ? Casting::suggest( $partie_id ) : null; // phpcs:ignore WordPress.Security.NonceVerification
				break;
			case 'documents':
				$vars['docs']       = Documents::for_partie( $partie_id );
				$vars['a_reprendre'] = Documents::a_reprendre( $partie_id );
				$vars['persos']  = Casting::personnages( $partie_id );
				$vars['retenus'] = Repository::for_partie( $partie_id, array( Repository::STATUT_RETENU ) );
				break;
			default:
				return self::refus( 'Page introuvable.', 404 );
		}
		return array( 'partie-' . $onglet, $vars );
	}

	private static function scenario( array $p, int $user_id ): array|WP_Error {
		if ( 'nouveau' === $p[1] && 2 === count( $p ) ) {
			return Roles::can_propose( $user_id )
				? array( 'scenario', array( 'scenario_id' => 0, 'user_id' => $user_id, 'modifiable' => true ) )
				: self::refus( 'Seul·es les adhérent·es peuvent créer un scénario.' );
		}
		$sid = ctype_digit( $p[1] ) ? (int) $p[1] : 0;
		if ( ! $sid || Scenario::TYPE !== get_post_type( $sid ) || 'trash' === get_post_status( $sid ) ) {
			return self::refus( 'Ce scénario n\'existe pas.', 404 );
		}
		if ( ! Roles::can_read_scenario( $user_id, $sid ) ) {
			return self::refus( 'Ce scénario est réservé à ses MJ.' );
		}
		$modifiable = Roles::can_edit_scenario( $user_id, $sid );
		if ( 2 === count( $p ) ) {
			return array( 'scenario', array( 'scenario_id' => $sid, 'user_id' => $user_id, 'modifiable' => $modifiable ) );
		}
		if ( 4 === count( $p ) && 'personnage' === $p[2] ) {
			$pid = 'nouveau' === $p[3] ? 0 : ( ctype_digit( $p[3] ) ? (int) $p[3] : -1 );
			if ( $pid && ( $pid < 0 || Personnage::TYPE !== get_post_type( $pid ) || Personnage::scenario_id( $pid ) !== $sid || 'trash' === get_post_status( $pid ) ) ) {
				return self::refus( 'Ce personnage n\'existe pas.', 404 );
			}
			if ( ! $modifiable ) {
				return self::refus( 'Tu ne peux que lire ce scénario.' );
			}
			return array( 'personnage', array( 'scenario_id' => $sid, 'personnage_id' => $pid, 'user_id' => $user_id ) );
		}
		return self::refus( 'Page introuvable.', 404 );
	}

	public static function render( int $user_id ): string {
		wp_enqueue_style( 'mm-front' );
		$vue = self::resolve( (string) self::path(), $user_id );
		if ( is_wp_error( $vue ) ) {
			return sprintf( '<div class="mm mm-organiser">%s<p class="mm-notice mm-notice-error">%s</p><p><a href="%s">← J\'organise</a></p></div>', self::volets( 'organise' ), esc_html( $vue->get_error_message() ), esc_url( self::url() ) );
		}
		if ( 'partie-organisation' === $vue[0] ) {
			wp_enqueue_script( 'mm-admin-partie', MM_URL . 'assets/js/admin-partie.js', array(), MM_VERSION, true );
		} elseif ( in_array( $vue[0], array( 'partie-questionnaire', 'scenario' ), true ) ) {
			wp_enqueue_script( 'mm-form-builder', MM_URL . 'assets/js/form-builder.js', array(), MM_VERSION, true );
			wp_localize_script( 'mm-form-builder', 'mmFormBuilder', array( 'types' => FormSchema::TYPES ) );
		} elseif ( 'partie-casting' === $vue[0] ) {
			wp_enqueue_script( 'mm-casting', MM_URL . 'assets/js/casting.js', array(), MM_VERSION, true );
		}
		return '<div class="mm mm-organiser">' . self::volets( 'organise' ) . Templates::flash_html() . Templates::render( 'mj/' . $vue[0], $vue[1] ) . '</div>';
	}

	/* ---- Aides pour les gabarits ---- */

	/** Les deux volets de Mon espace. */
	public static function volets( string $actif ): string {
		$html = '<nav class="mm-volets" aria-label="Mon espace">';
		foreach ( array( 'joue' => array( 'Je joue', Pages::espace_url() ), 'organise' => array( 'J\'organise', self::url() ) ) as $cle => [ $label, $url ] ) {
			$html .= sprintf( '<a href="%s" class="%s"%s>%s</a>', esc_url( $url ), $cle === $actif ? 'is-active' : '', $cle === $actif ? ' aria-current="true"' : '', esc_html( $label ) );
		}
		return $html . '</nav>';
	}

	/** Ouvre un formulaire vers Actions. Le gabarit le ferme avec </form>. */
	public static function form( string $do, int $id, string $class = 'mm-form', string $confirm = '' ): void {
		printf(
			'<form method="post" enctype="multipart/form-data" action="%s" class="%s"%s>',
			esc_url( admin_url( 'admin-post.php?action=' . Actions::ACTION ) ),
			esc_attr( $class ),
			$confirm ? ' onsubmit="' . esc_attr( 'return confirm(' . wp_json_encode( $confirm ) . ');' ) . '"' : ''
		);
		printf( '<input type="hidden" name="do" value="%s"><input type="hidden" name="id" value="%d">', esc_attr( $do ), (int) $id );
		wp_nonce_field( Actions::nonce( $do, $id ), '_wpnonce', false );
	}

	/** Bouton d'action seul dans son formulaire. */
	public static function bouton( string $do, int $id, string $label, array $champs = array(), string $class = 'mm-button-small', string $confirm = '' ): void {
		self::form( $do, $id, 'mm-form-bouton', $confirm );
		foreach ( $champs as $nom => $valeur ) {
			printf( '<input type="hidden" name="%s" value="%s">', esc_attr( $nom ), esc_attr( (string) $valeur ) );
		}
		printf( '<button type="submit" class="mm-button %s">%s</button></form>', esc_attr( $class ), esc_html( $label ) );
	}

	/** Garde la saisie refusée pour la réafficher après redirection. */
	public static function garder_saisie( array $data ): void {
		set_transient( 'mm_saisie_' . get_current_user_id(), $data, 5 * MINUTE_IN_SECONDS );
	}

	/** Valeur refusée lors du dernier envoi, sinon la valeur enregistrée. */
	public static function old( string $champ, $defaut = '' ) {
		if ( null === self::$old ) {
			$cle       = 'mm_saisie_' . get_current_user_id();
			$saisie    = get_transient( $cle );
			self::$old = is_array( $saisie ) ? $saisie : array();
			if ( self::$old ) {
				delete_transient( $cle );
			}
		}
		// Une saisie refusée sans ce champ = case décochée.
		return self::$old ? ( self::$old[ $champ ] ?? '' ) : $defaut;
	}
}

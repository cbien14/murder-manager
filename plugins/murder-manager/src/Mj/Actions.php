<?php
namespace MurderManager\Mj;

use MurderManager\Casting\Service as Casting;
use MurderManager\Discord\Importer;
use MurderManager\Files\Documents;
use MurderManager\Forms\FormSchema;
use MurderManager\HelloAsso\Billetterie;
use MurderManager\HelloAsso\Contributions;
use MurderManager\Front\Templates;
use MurderManager\Organisation\Parties;
use MurderManager\Organisation\Scenarios;
use MurderManager\PostTypes\Personnage;
use MurderManager\PostTypes\Scenario;
use MurderManager\Recruitment\Repository;
use MurderManager\Recruitment\Service;
use MurderManager\Roles;
use MurderManager\Util;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Formulaires de l'espace « J'organise ». Un seul point d'entrée : le jeton et les droits y sont vérifiés
 * avant d'appeler la méthode de l'action. Chaque action renvoie [résultat ou WP_Error, message, adresse de retour].
 */
final class Actions {

	public const ACTION = 'mm_mj';

	/** Actions sur une partie : réservées à ses MJ (id = partie). */
	private const PARTIE = array(
		'partie_ouvrir',
		'partie_etape',
		'partie_supprimer',
		'mj_ajouter',
		'mj_retirer',
		'cand_statut',
		'date_fixer',
		'joueur_ajouter',
		'form_partie',
		'casting',
		'casting_rappel',
		'doc_ajouter',
		'doc_supprimer',
		'doc_distribuer',
		'doc_reprendre',
		'paiement_liquide',
		'paiement_relance',
		'paiement_rembourse',
		'paiements_verifier',
	);

	/** Autres actions : chacune vérifie ses droits (souvent dans le service). */
	private const AUTRES = array(
		'partie_save',
		'scenario_save',
		'scenario_supprimer',
		'scenario_partager',
		'scenario_departager',
		'form_scenario',
		'scenario_doc_ajouter',
		'scenario_doc_supprimer',
		'perso_save',
		'perso_supprimer',
		'import_convertir',
		'import_ignorer',
		'import_ignorer_tout',
	);

	public static function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'handle' ) );
		add_action( 'admin_post_nopriv_' . self::ACTION, array( self::class, 'login' ) );
	}

	public static function nonce( string $do, int $id ): string {
		return 'mm_mj_' . $do . '_' . $id;
	}

	public static function login(): void {
		wp_safe_redirect( wp_login_url( Router::url() ) );
		exit;
	}

	public static function handle(): void {
		$do     = sanitize_key( $_POST['do'] ?? '' );
		$id     = absint( $_POST['id'] ?? 0 );
		$retour = wp_get_referer() ?: Router::url();
		if ( ! $_POST ) {
			Templates::flash( 'Envoi trop volumineux pour le serveur : essaie avec un fichier plus léger.', 'error' );
		} elseif ( ! wp_verify_nonce( sanitize_key( $_POST['_wpnonce'] ?? '' ), self::nonce( $do, $id ) ) ) {
			Templates::flash( 'La page était ouverte depuis trop longtemps : recommence.', 'error' );
		} else {
			[ $resultat, $message, $url ] = self::run( $do, $id, get_current_user_id() );
			$retour                       = $url ?: $retour;
			Templates::flash( is_wp_error( $resultat ) ? $resultat->get_error_message() : $message, is_wp_error( $resultat ) ? 'error' : 'ok' );
		}
		wp_safe_redirect( $retour );
		exit;
	}

	/**
	 * Exécute une action après contrôle des droits.
	 *
	 * @return array{0:mixed,1:string,2:string}
	 */
	public static function run( string $do, int $id, int $user_id ): array {
		$partie = in_array( $do, self::PARTIE, true );
		if ( ! $partie && ! in_array( $do, self::AUTRES, true ) ) {
			return array( new WP_Error( 'mm_action', 'Action inconnue.' ), '', '' );
		}
		if ( $partie && ! Roles::can_manage_partie( $user_id, $id ) ) {
			return array( new WP_Error( 'mm_droit', 'Tu n\'es pas MJ de cette partie.' ), '', Router::url() );
		}
		return self::$do( $id, $user_id );
	}

	/** Données « mm_data[…] » du formulaire. */
	private static function data(): array {
		return (array) wp_unslash( $_POST['mm_data'] ?? array() ); // phpcs:ignore WordPress.Security -- jeton vérifié dans handle(), nettoyage dans les services
	}

	private static function champ( string $nom ): string {
		return sanitize_text_field( wp_unslash( (string) ( $_POST[ $nom ] ?? '' ) ) ); // phpcs:ignore WordPress.Security
	}

	private static function fichier( string $nom ): array {
		return (array) ( $_FILES[ $nom ] ?? array() ); // phpcs:ignore WordPress.Security -- contrôlé par les services
	}

	/** Résultat dont la valeur en cas de succès est elle-même le message. */
	private static function dit( string|WP_Error $r, string $url ): array {
		return array( $r, is_wp_error( $r ) ? '' : $r, $url );
	}

	/* ---- Partie ---- */

	private static function partie_save( int $id, int $user_id ): array {
		$data = self::data();
		$r    = Parties::save( $id, $user_id, $data, (array) wp_unslash( $_POST['mm_dates'] ?? array() ) ); // phpcs:ignore WordPress.Security
		if ( is_wp_error( $r ) ) {
			Router::garder_saisie( $data );
			return array( $r, '', $id ? Router::partie_url( $id ) : Router::url( 'nouvelle' ) );
		}
		$auteur = (int) get_post_field( 'post_author', $r );
		if ( $id ) {
			$message = 'Partie enregistrée.';
		} elseif ( $auteur !== $user_id ) {
			$message = sprintf( 'La partie est créée, en préparation : %s en est MJ.', \MurderManager\Util::user_name( $auteur ) );
		} else {
			$message = 'Ta partie est créée, en préparation : tu en es MJ. Ouvre l\'appel quand tout est prêt.';
		}
		return array( $r, $message, Router::partie_url( $r ) );
	}

	private static function partie_ouvrir( int $id, int $user_id ): array {
		return self::dit( Parties::ouvrir( $id, $user_id ), Router::partie_url( $id ) );
	}

	private static function partie_etape( int $id ): array {
		return self::dit( Parties::transition( $id, sanitize_key( self::champ( 'etape' ) ) ), Router::partie_url( $id ) );
	}

	private static function partie_supprimer( int $id ): array {
		$r = Parties::supprimer( $id );
		return array( $r, 'Partie supprimée.', is_wp_error( $r ) ? Router::partie_url( $id ) : Router::url() );
	}

	private static function mj_ajouter( int $id ): array {
		return self::dit( Parties::ajouter_mj( $id, self::champ( 'membre' ), ! empty( $_POST['confirme'] ) ), Router::partie_url( $id ) . '#mm-comj' ); // phpcs:ignore WordPress.Security
	}

	private static function mj_retirer( int $id, int $user_id ): array {
		$membre = absint( self::champ( 'membre' ) );
		Parties::retirer_mj( $id, $membre );
		return array( true, 'Co-MJ retiré.', Roles::can_manage_partie( $user_id, $id ) ? Router::partie_url( $id ) . '#mm-comj' : Router::url() );
	}

	/* ---- Candidatures ---- */

	private static function cand_statut( int $id ): array {
		$url = Router::partie_url( $id, 'candidatures' );
		$c   = Repository::get( absint( self::champ( 'cand' ) ) );
		if ( ! $c || (int) $c->partie_id !== $id ) {
			return array( new WP_Error( 'mm_cand', 'Candidature introuvable.' ), '', $url );
		}
		return array( Service::set_status( (int) $c->id, sanitize_key( self::champ( 'statut' ) ) ), sprintf( '%s : statut mis à jour.', Repository::display_name( $c ) ), $url );
	}

	private static function date_fixer( int $id ): array {
		return array( Service::fix_date( $id, absint( self::champ( 'date' ) ) ), 'Date fixée' . \MurderManager\Emails::si_actif( 'date_fixee', ', les candidat·es ont été prévenu·es' ) . '.', Router::partie_url( $id, 'candidatures' ) );
	}

	private static function joueur_ajouter( int $id ): array {
		$membre = Util::find_member( self::champ( 'membre' ) );
		$r      = is_wp_error( $membre ) ? $membre : Service::add_player( $id, $membre, ! empty( $_POST['retenir'] ) ); // phpcs:ignore WordPress.Security
		return array( $r, 'Joueureuse ajouté·e.', Router::partie_url( $id, 'candidatures' ) );
	}

	/* ---- Contributions ---- */

	/** Candidature de cette partie désignée par le champ « cand ». */
	private static function cand_de( int $partie_id ): ?object {
		$c = Repository::get( absint( self::champ( 'cand' ) ) );
		return $c && (int) $c->partie_id === $partie_id ? $c : null;
	}

	private static function paiement_liquide( int $id, int $user_id ): array {
		$c = self::cand_de( $id );
		$r = $c ? Contributions::marquer_liquide( (int) $c->id, $user_id ) : new WP_Error( 'mm_cand', 'Candidature introuvable.' );
		return array( $r, 'Paiement noté.', Router::partie_url( $id, 'candidatures' ) );
	}

	private static function paiement_relance( int $id ): array {
		$c = self::cand_de( $id );
		$r = $c ? Contributions::relancer( (int) $c->id ) : new WP_Error( 'mm_cand', 'Candidature introuvable.' );
		return array( $r, 'Rappel envoyé.', Router::partie_url( $id, 'candidatures' ) );
	}

	/** Relit tout de suite la billetterie HelloAsso de la partie (au plus une fois par minute). */
	private static function paiements_verifier( int $id ): array {
		$url = Router::partie_url( $id, 'candidatures' );
		if ( 'ouverte' !== Billetterie::etat( $id ) ) {
			return array( new WP_Error( 'mm_billet', 'Pas de billetterie HelloAsso pour cette partie.' ), '', $url );
		}
		$cle = 'mm_billet_verif_' . $id;
		if ( get_transient( $cle ) ) {
			return array( new WP_Error( 'mm_billet', 'Les paiements viennent d\'être vérifiés : réessaie dans une minute.' ), '', $url );
		}
		set_transient( $cle, 1, MINUTE_IN_SECONDS );
		$r = Billetterie::relire( $id );
		if ( is_wp_error( $r ) ) {
			return array( new WP_Error( 'mm_billet', 'HelloAsso n\'a pas répondu : ' . $r->get_error_message() ), '', $url );
		}
		return array( true, sprintf( 'Paiements vérifiés : %d billet(s) lu(s) chez HelloAsso, %d relié(s) à un·e joueureuse.', $r['lus'], $r['relies'] ), $url );
	}

	private static function paiement_rembourse( int $id, int $user_id ): array {
		$p = Contributions::get( absint( self::champ( 'paiement' ) ) );
		$r = $p && (int) $p->partie_id === $id ? Contributions::marquer_rembourse( (int) $p->id, $user_id ) : new WP_Error( 'mm_paiement', 'Paiement introuvable.' );
		return array( $r, 'Remboursement noté.', Router::partie_url( $id, 'candidatures' ) );
	}

	/* ---- Questionnaire ---- */

	private static function form_partie( int $id, int $user_id ): array {
		return array( self::formulaire( FormSchema::OBJET_PARTIE, $id, $user_id ), 'Questionnaire enregistré.', Router::partie_url( $id, 'questionnaire' ) );
	}

	private static function form_scenario( int $id, int $user_id ): array {
		if ( ! Roles::can_edit_scenario( $user_id, $id ) ) {
			return array( new WP_Error( 'mm_droit', 'Tu ne peux pas modifier ce scénario.' ), '', Router::url() );
		}
		return array( self::formulaire( FormSchema::OBJET_SCENARIO, $id, $user_id ), 'Questionnaire modèle enregistré.', Router::scenario_url( $id ) . '#mm-modele' );
	}

	private static function formulaire( string $objet, int $id, int $user_id ): bool|WP_Error {
		// phpcs:disable WordPress.Security -- jeton vérifié, schéma nettoyé par FormSchema::sanitize
		return FormSchema::save_mode( $objet, $id, sanitize_key( $_POST['mm_form_mode'] ?? 'inherit' ), (string) wp_unslash( $_POST['mm_form_schema'] ?? '' ), absint( $_POST['mm_form_copy_from'] ?? 0 ), $user_id );
		// phpcs:enable
	}

	/* ---- Casting ---- */

	private static function casting( int $id ): array {
		$map = array();
		foreach ( (array) ( $_POST['cast'] ?? array() ) as $cid => $pid ) { // phpcs:ignore WordPress.Security
			$map[ absint( $cid ) ] = absint( $pid );
		}
		$r   = Casting::assign( $id, $map );
		$msg = 'Casting enregistré.';
		if ( ! is_wp_error( $r ) && '' !== self::champ( 'publier' ) ) {
			$r   = Casting::publish( $id );
			$msg = 'Casting publié' . \MurderManager\Emails::si_actif( 'personnage', ' : les joueureuses ont été prévenu·es' ) . '.';
		}
		return array( $r, $msg, Router::partie_url( $id, 'casting' ) );
	}

	private static function casting_rappel( int $id ): array {
		return array( true, sprintf( 'Rappel envoyé à %d joueureuse(s).', Casting::rappeler( $id ) ), Router::partie_url( $id, 'casting' ) );
	}

	/* ---- Documents ---- */

	private static function doc_ajouter( int $id ): array {
		$r = Documents::add(
			$id,
			sanitize_key( self::champ( 'type' ) ),
			absint( self::champ( 'personnage' ) ) ?: null,
			self::champ( 'titre' ),
			self::fichier( 'fichier' ),
			Util::input_to_mysql( self::champ( 'visible' ) )
		);
		return array( $r, 'Document ajouté (pas encore distribué).', Router::partie_url( $id, 'documents' ) );
	}

	private static function doc_reprendre( int $id ): array {
		$n = Documents::copier_scenario( $id );
		return array( true, $n ? sprintf( '%d document(s) du scénario ajouté(s) à la partie (pas encore distribué(s)).', $n ) : 'Aucun nouveau document dans le scénario.', Router::partie_url( $id, 'documents' ) );
	}

	/* ---- Documents d'un scénario (id = scénario) ---- */

	private static function scenario_doc_ajouter( int $id, int $user_id ): array {
		$url = Router::scenario_url( $id ) . '#mm-docs-scenario';
		if ( ! Roles::can_edit_scenario( $user_id, $id ) ) {
			return array( new WP_Error( 'mm_droit', 'Seul·es l\'auteur·ice et les personnes du partage peuvent ajouter des documents à ce scénario.' ), '', $url );
		}
		$r = Documents::add_scenario( $id, sanitize_key( self::champ( 'type' ) ), absint( self::champ( 'personnage' ) ) ?: null, self::champ( 'titre' ), self::fichier( 'fichier' ) );
		return array( $r, 'Document ajouté au scénario. Il sera copié dans ses prochaines parties.', $url );
	}

	private static function scenario_doc_supprimer( int $id, int $user_id ): array {
		$url = Router::scenario_url( $id ) . '#mm-docs-scenario';
		$doc = Documents::get( absint( self::champ( 'doc' ) ) );
		if ( ! Roles::can_edit_scenario( $user_id, $id ) || ! $doc || (int) $doc->partie_id || (int) $doc->scenario_id !== $id ) {
			return array( new WP_Error( 'mm_doc', 'Document introuvable.' ), '', $url );
		}
		Documents::delete( (int) $doc->id );
		return array( true, 'Document retiré du scénario. Les copies déjà faites dans les parties restent.', $url );
	}

	private static function doc_supprimer( int $id ): array {
		$url = Router::partie_url( $id, 'documents' );
		$doc = Documents::get( absint( self::champ( 'doc' ) ) );
		if ( ! $doc || (int) $doc->partie_id !== $id ) {
			return array( new WP_Error( 'mm_doc', 'Document introuvable.' ), '', $url );
		}
		Documents::delete( (int) $doc->id );
		return array( true, 'Document supprimé.', $url );
	}

	private static function doc_distribuer( int $id ): array {
		return array( true, sprintf( '%d document(s) distribué(s)' . \MurderManager\Emails::si_actif( 'documents', ', les joueureuses ont été prévenu·es' ) . '.', Documents::distribute( $id ) ), Router::partie_url( $id, 'documents' ) );
	}

	/* ---- Scénarios ---- */

	private static function scenario_save( int $id, int $user_id ): array {
		$data = self::data();
		$r    = Scenarios::save( $id, $user_id, $data, self::fichier( 'image' ) );
		if ( is_wp_error( $r ) ) {
			// Image refusée : le scénario est enregistré, il ne faut pas le recréer en renvoyant le formulaire.
			if ( 'mm_image' === $r->get_error_code() ) {
				return array( $r, '', $id ? Router::scenario_url( $id ) : Router::url() );
			}
			Router::garder_saisie( $data );
			return array( $r, '', Router::scenario_url( $id ) );
		}
		return array( $r, $id ? 'Scénario enregistré.' : 'Scénario créé : ajoute maintenant ses personnages.', Router::scenario_url( $r ) );
	}

	private static function scenario_supprimer( int $id, int $user_id ): array {
		$r = Scenarios::delete( $id, $user_id );
		return array( $r, 'Scénario supprimé.', is_wp_error( $r ) ? '' : Router::url() );
	}

	private static function scenario_partager( int $id, int $user_id ): array {
		return self::dit( Scenarios::partager( $id, $user_id, self::champ( 'membre' ) ), Router::scenario_url( $id ) . '#mm-partage' );
	}

	private static function scenario_departager( int $id, int $user_id ): array {
		return array( Scenarios::departager( $id, $user_id, absint( self::champ( 'membre' ) ) ), 'Partage retiré.', Router::scenario_url( $id ) . '#mm-partage' );
	}

	/** id = personnage (0 pour un nouveau, avec le champ « scenario »). */
	private static function perso_save( int $id, int $user_id ): array {
		$sid  = $id ? Personnage::scenario_id( $id ) : absint( self::champ( 'scenario' ) );
		$data = self::data();
		$r    = Scenarios::save_personnage( $id, $sid, $user_id, $data, self::fichier( 'image' ) );
		if ( is_wp_error( $r ) && 'mm_image' !== $r->get_error_code() ) {
			Router::garder_saisie( $data );
			return array( $r, '', Router::personnage_url( $sid, $id ) );
		}
		return array( $r, 'Personnage enregistré.', Router::scenario_url( $sid ) . '#mm-personnages' );
	}

	private static function perso_supprimer( int $id, int $user_id ): array {
		$sid = Personnage::scenario_id( $id );
		return array( Scenarios::delete_personnage( $id, $user_id ), 'Personnage supprimé.', Router::scenario_url( $sid ) . '#mm-personnages' );
	}

	/* ---- Annonces Discord ---- */

	private static function import_convertir( int $id, int $user_id ): array {
		$import = Importer::get( $id );
		if ( ! $import || ! Importer::can_review( $user_id, $import ) ) {
			return array( new WP_Error( 'mm_droit', 'Cette annonce n\'est pas la tienne.' ), '', Router::url( 'annonces' ) );
		}
		if ( ! Roles::can_propose( $user_id ) ) {
			return array( new WP_Error( 'mm_droit', 'Seul·es les adhérent·es peuvent proposer une partie.' ), '', Router::url( 'annonces' ) );
		}
		$data    = self::data();
		$sid     = absint( $data['scenario_id'] ?? 0 );
		$nouveau = sanitize_text_field( $data['nouveau_scenario'] ?? '' );
		if ( Importer::STATUT_A_VALIDER === $import->statut && '' !== $nouveau ) {
			$sid = Scenarios::save( 0, $user_id, array( 'titre' => $nouveau, 'type_jeu' => sanitize_key( $data['type_jeu'] ?? '' ) ) );
		} elseif ( ! Roles::can_use_scenario( $user_id, $sid ) ) {
			$sid = new WP_Error( 'mm_scenario', 'Choisis un scénario de la liste ou donne le titre d\'un nouveau.' );
		}
		if ( is_wp_error( $sid ) ) {
			return array( $sid, '', Router::url( 'annonces' ) );
		}
		$r = Importer::convert(
			$id,
			array(
				'scenario_id' => $sid,
				'titre'       => sanitize_text_field( $data['titre'] ?? '' ),
				'dates'       => array_map( static fn( $v ) => Util::input_to_mysql( sanitize_text_field( $v ) ), (array) ( $data['dates'] ?? array() ) ),
				'lieu'        => sanitize_text_field( $data['lieu'] ?? '' ),
				'places'      => absint( $data['places'] ?? 0 ),
				'mj_id'       => $user_id,
			)
		);
		return array( $r, 'La partie est créée : tu en es MJ.', is_wp_error( $r ) ? Router::url( 'annonces' ) : Router::partie_url( $r ) );
	}

	/** Ignore d'un coup ses annonces à relire (toutes, ou celles postées avant une date). */
	private static function import_ignorer_tout( int $id, int $user_id ): array {
		$n = Importer::ignore_all( $user_id, Importer::date_avant( self::champ( 'avant' ) ) );
		return array( true, sprintf( '%d annonce(s) ignorée(s).', $n ), Router::url( 'annonces' ) );
	}

	private static function import_ignorer( int $id, int $user_id ): array {
		$import = Importer::get( $id );
		if ( ! $import || ! Importer::can_review( $user_id, $import ) ) {
			return array( new WP_Error( 'mm_droit', 'Cette annonce n\'est pas la tienne.' ), '', Router::url( 'annonces' ) );
		}
		if ( Importer::STATUT_A_VALIDER === $import->statut ) {
			Importer::set_status( $id, Importer::STATUT_IGNORE );
		}
		return array( true, 'Annonce ignorée.', Router::url( 'annonces' ) );
	}
}

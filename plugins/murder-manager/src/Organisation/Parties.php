<?php
namespace MurderManager\Organisation;

use MurderManager\Files\Documents;
use MurderManager\Mail;
use MurderManager\Mj\Router;
use MurderManager\PostTypes\Partie;
use MurderManager\Recruitment\Repository;
use MurderManager\Recruitment\Service;
use MurderManager\Roles;
use MurderManager\Settings;
use MurderManager\Util;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Création et conduite d'une partie. Utilisé par l'espace « J'organise » et par l'admin.
 */
final class Parties {

	/* ---- Enregistrement ---- */

	/**
	 * Crée (0) ou modifie une partie au nom d'un membre, qui en devient le MJ.
	 *
	 * @param array $data  champs du formulaire (titre, annonce, scenario_id ou nouveau_scenario, lieu…), déjà « unslashés »
	 * @param array $dates lignes id/debut/fin du formulaire
	 * @return int|WP_Error id de la partie
	 */
	public static function save( int $partie_id, int $user_id, array $data, array $dates ): int|WP_Error {
		if ( $partie_id ? ! Roles::can_manage_partie( $user_id, $partie_id ) : ! Roles::can_propose( $user_id ) ) {
			return new WP_Error( 'mm_droit', $partie_id ? 'Tu n\'es pas MJ de cette partie.' : 'Tu ne peux pas proposer de partie.' );
		}

		// Un·e admin peut confier la partie à n'importe quel compte du site, adhérent·e ou non.
		$auteur = Roles::is_admin( $user_id ) ? absint( $data['auteur'] ?? 0 ) : 0;
		if ( $auteur ) {
			if ( ! get_userdata( $auteur ) ) {
				return new WP_Error( 'mm_auteur', 'Ce compte n\'existe pas.' );
			}
			$inscription = $partie_id ? Repository::find( $partie_id, $auteur ) : null;
			if ( $inscription && in_array( $inscription->statut, Repository::ACTIFS, true ) ) {
				return new WP_Error( 'mm_auteur', sprintf( '%s est inscrit·e à cette partie : retire son inscription avant d\'en faire l\'auteur·ice.', Util::user_name( $auteur ) ) );
			}
		}

		$scenario_id = absint( $data['scenario_id'] ?? 0 );
		$nouveau     = sanitize_text_field( $data['nouveau_scenario'] ?? '' );
		$actuel      = $partie_id ? Partie::scenario_id( $partie_id ) : 0;
		if ( '' === $nouveau && ! $scenario_id ) {
			return new WP_Error( 'mm_scenario', 'Choisis un de tes scénarios ou donne le titre d\'un nouveau.' );
		}
		if ( '' === $nouveau && $scenario_id !== $actuel && ! Roles::can_use_scenario( $user_id, $scenario_id ) ) {
			return new WP_Error( 'mm_scenario', 'Tu ne peux utiliser que tes scénarios, ceux qu\'on a partagés avec toi ou ceux ouverts à tout le monde.' );
		}
		if ( $actuel && ( '' !== $nouveau || $scenario_id !== $actuel ) && self::casting_commence( $partie_id ) ) {
			return new WP_Error( 'mm_scenario', 'Le scénario ne peut plus changer : des personnages sont déjà attribués ou ont une fiche.' );
		}
		if ( '' !== $nouveau ) {
			$scenario_id = Scenarios::save( 0, $user_id, array( 'titre' => $nouveau ) );
			if ( is_wp_error( $scenario_id ) ) {
				return $scenario_id;
			}
		}
		$data['scenario_id'] = $scenario_id;

		$lignes = self::parse_dates( $dates );
		$titre  = sanitize_text_field( $data['titre'] ?? '' );
		$post   = array(
			'post_type'    => Partie::TYPE,
			'post_title'   => '' !== $titre ? $titre : self::titre_auto( $scenario_id, $lignes ),
			'post_content' => Util::texte( (string) ( $data['annonce'] ?? '' ) ),
		);
		if ( $auteur ) {
			$post['post_author'] = $auteur;
		}
		if ( $partie_id ) {
			$post['ID'] = $partie_id;
			$id         = wp_update_post( wp_slash( $post ), true );
		} else {
			$post['post_status'] = 'draft';
			$post['post_author'] = $auteur ?: $user_id;
			$id                  = wp_insert_post( wp_slash( $post ), true );
		}
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		if ( ! $partie_id ) {
			update_post_meta( $id, 'statut', Partie::STATUT_BROUILLON );
		}
		if ( $auteur ) {
			// L'auteur·ice n'est pas aussi co-MJ.
			update_post_meta( $id, 'mj_ids', array_values( array_diff( Partie::mj_ids( $id ), array( $auteur ) ) ) );
		}
		self::save_reglages( $id, $data );
		Partie::save_dates( $id, $lignes );
		/** Réglages ou dates d'une partie modifiés (l'annonce Discord est remise à jour). */
		do_action( 'mm_partie_modifiee', $id );
		return $id;
	}

	/** Réglages communs au site et à l'admin. */
	public static function save_reglages( int $partie_id, array $data ): void {
		$visibilite = sanitize_key( $data['persos_visibilite'] ?? '' );
		update_post_meta( $partie_id, 'scenario_id', absint( $data['scenario_id'] ?? 0 ) );
		update_post_meta( $partie_id, 'lieu', sanitize_text_field( $data['lieu'] ?? '' ) );
		update_post_meta( $partie_id, 'ville', sanitize_text_field( $data['ville'] ?? '' ) );
		update_post_meta( $partie_id, 'places_max', absint( $data['places_max'] ?? 0 ) ?: '' );
		update_post_meta( $partie_id, 'persos_visibilite', isset( Partie::PERSOS_VISIBILITES[ $visibilite ] ) ? $visibilite : Partie::PERSOS_MASQUES );
		update_post_meta( $partie_id, 'distribution_visible', empty( $data['distribution_visible'] ) ? 0 : 1 );
		if ( array_key_exists( 'questionnaire_moment', $data ) ) {
			$moment = sanitize_key( $data['questionnaire_moment'] );
			update_post_meta( $partie_id, 'questionnaire_moment', isset( Partie::QUESTIONNAIRE_MOMENTS[ $moment ] ) ? $moment : Partie::QUESTIONNAIRE_RETENU );
		}
		update_post_meta( $partie_id, 'reservee_adherents', empty( $data['reservee_adherents'] ) ? 0 : 1 );
		update_post_meta( $partie_id, 'date_limite_candidature', Util::input_to_mysql( sanitize_text_field( $data['date_limite_candidature'] ?? '' ) ) ?? '' );
		if ( ! get_post_meta( $partie_id, 'source', true ) ) {
			update_post_meta( $partie_id, 'source', 'site' );
		}
	}

	/** @return array<int,array{id:int,debut:?string,fin:?string}> */
	public static function parse_dates( array $rows ): array {
		$dates = array();
		foreach ( $rows as $row ) {
			$row     = (array) $row;
			$dates[] = array(
				'id'    => absint( $row['id'] ?? 0 ),
				'debut' => Util::input_to_mysql( sanitize_text_field( $row['debut'] ?? '' ) ),
				'fin'   => Util::input_to_mysql( sanitize_text_field( $row['fin'] ?? '' ) ),
			);
		}
		return $dates;
	}

	/** « Scénario — date » quand le titre est laissé vide. */
	public static function titre_auto( int $scenario_id, array $dates ): string {
		$titre  = (string) get_post_field( 'post_title', $scenario_id, 'raw' );
		$debuts = array_filter( array_column( $dates, 'debut' ) );
		return $debuts ? $titre . ' — ' . Util::format_datetime( min( $debuts ), 'j F Y' ) : $titre;
	}

	/** Des personnages sont-ils déjà attribués ou dotés d'une fiche ? */
	public static function casting_commence( int $partie_id ): bool {
		foreach ( array_merge( Repository::for_partie( $partie_id ), Documents::for_partie( $partie_id ) ) as $ligne ) {
			if ( $ligne->personnage_id ) {
				return true;
			}
		}
		return false;
	}

	/* ---- Ouverture de l'appel ---- */

	/** L'appel doit-il encore être validé par un administrateur ? */
	public static function attend_validation( int $partie_id, int $user_id ): bool {
		return Settings::get( 'validation_requise' ) && ! get_post_meta( $partie_id, 'validee', true ) && ! Roles::is_admin( $user_id );
	}

	/**
	 * Ouvre l'appel à joueurs, ou demande l'accord des administrateurs si le réglage l'exige.
	 *
	 * @return string|WP_Error message à afficher
	 */
	public static function ouvrir( int $partie_id, int $user_id ): string|WP_Error {
		if ( Partie::STATUT_BROUILLON !== Partie::statut( $partie_id ) ) {
			return new WP_Error( 'mm_statut', 'L\'appel est déjà ouvert.' );
		}
		if ( ! Partie::dates( $partie_id ) ) {
			return new WP_Error( 'mm_dates', 'Propose au moins une date avant d\'ouvrir l\'appel.' );
		}
		if ( Partie::places_max( $partie_id ) < 1 ) {
			return new WP_Error( 'mm_places', 'Indique le nombre de places avant d\'ouvrir l\'appel.' );
		}
		if ( self::attend_validation( $partie_id, $user_id ) ) {
			if ( ! get_post_meta( $partie_id, 'validation_demandee', true ) ) {
				self::demander_validation( $partie_id );
			}
			return 'Ta demande est envoyée : l\'appel s\'ouvrira dès qu\'un·e admin l\'aura validé.';
		}
		delete_post_meta( $partie_id, 'validation_demandee' );
		self::publier( $partie_id );
		return 'L\'appel à joueureuses est ouvert !';
	}

	private static function publier( int $partie_id ): void {
		if ( 'publish' !== get_post_status( $partie_id ) ) {
			wp_update_post( array( 'ID' => $partie_id, 'post_status' => 'publish' ) );
		}
		Partie::set_statut( $partie_id, Partie::STATUT_APPEL );
	}

	public static function demander_validation( int $partie_id ): void {
		update_post_meta( $partie_id, 'validation_demandee', 1 );
		\MurderManager\Emails::envoyer(
			'validation_demandee',
			get_users( array( 'capability' => 'mm_manage_all', 'fields' => 'ID' ) ),
			array( 'partie' => get_the_title( $partie_id ), 'auteur' => Util::user_name( (int) get_post_field( 'post_author', $partie_id ) ) ),
			Mail::link( admin_url( 'admin.php?page=mm' ), 'Voir la demande' )
		);
	}

	/** @return int[] parties en attente de l'accord d'un administrateur */
	public static function a_valider(): array {
		return get_posts(
			array(
				'post_type'      => Partie::TYPE,
				'post_status'    => array( 'draft', 'publish', 'pending' ),
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'meta_key'       => 'validation_demandee',
				'meta_value'     => '1',
			)
		);
	}

	/** Réponse d'un administrateur à une demande d'ouverture. */
	public static function repondre_validation( int $partie_id, bool $ok ): bool|WP_Error {
		if ( ! get_post_meta( $partie_id, 'validation_demandee', true ) ) {
			return new WP_Error( 'mm_validation', 'Cette demande a déjà été traitée.' );
		}
		delete_post_meta( $partie_id, 'validation_demandee' );
		$titre = get_the_title( $partie_id );
		if ( $ok ) {
			update_post_meta( $partie_id, 'validee', 1 );
			self::publier( $partie_id );
		}
		\MurderManager\Emails::envoyer(
			$ok ? 'partie_validee' : 'partie_refusee',
			Partie::all_mj_ids( $partie_id ),
			array( 'partie' => $titre ),
			Mail::link( Router::partie_url( $partie_id ), 'Gérer ma partie' )
		);
		return true;
	}

	/* ---- Vie de la partie ---- */

	/** @return array<string,string> action => libellé, selon le stade de la partie */
	public static function transitions( int $partie_id ): array {
		$statut  = Partie::statut( $partie_id );
		$actions = array();
		if ( in_array( $statut, Service::STATUTS_CANDIDATURE, true ) ) {
			$limite = Partie::date_limite( $partie_id );
			if ( $limite && Util::timestamp( $limite ) <= time() ) {
				$actions['rouvrir'] = 'Rouvrir les candidatures';
			} else {
				$actions['fermer'] = 'Fermer les candidatures';
			}
		}
		$date = Partie::date_retenue( $partie_id );
		if ( $date && Util::timestamp( $date->debut ) <= time() && ! in_array( $statut, array( Partie::STATUT_JOUEE, Partie::STATUT_ANNULEE, Partie::STATUT_BROUILLON ), true ) ) {
			$actions['jouee'] = 'Marquer comme jouée';
		}
		if ( Partie::STATUT_ANNULEE === $statut ) {
			$actions['reactiver'] = 'Remettre en préparation';
		} elseif ( Partie::STATUT_JOUEE !== $statut ) {
			$actions['annuler'] = 'Annuler la partie';
		}
		return $actions;
	}

	/** @return string|WP_Error message à afficher */
	public static function transition( int $partie_id, string $action ): string|WP_Error {
		if ( ! isset( self::transitions( $partie_id )[ $action ] ) ) {
			return new WP_Error( 'mm_statut', 'Action impossible à ce stade de la partie.' );
		}
		switch ( $action ) {
			case 'fermer':
				update_post_meta( $partie_id, 'date_limite_candidature', Util::now() );
				return 'Les candidatures sont fermées.';
			case 'rouvrir':
				update_post_meta( $partie_id, 'date_limite_candidature', '' );
				return 'Les candidatures sont à nouveau ouvertes, sans date limite.';
			case 'jouee':
				Partie::set_statut( $partie_id, Partie::STATUT_JOUEE );
				return 'La partie est marquée comme jouée.';
			case 'annuler':
				delete_post_meta( $partie_id, 'validation_demandee' );
				Partie::set_statut( $partie_id, Partie::STATUT_ANNULEE );
				return 'La partie est annulée.';
			default:
				Partie::set_statut( $partie_id, Partie::STATUT_BROUILLON );
				return 'La partie est de nouveau en préparation.';
		}
	}

	/** Une partie en préparation, sans joueur, peut être supprimée (corbeille) ; sinon on l'annule. */
	public static function supprimable( int $partie_id ): bool {
		return Partie::STATUT_BROUILLON === Partie::statut( $partie_id ) && ! Repository::for_partie( $partie_id );
	}

	public static function supprimer( int $partie_id ): bool|WP_Error {
		if ( ! self::supprimable( $partie_id ) ) {
			return new WP_Error( 'mm_suppr', 'Cette partie a déjà des joueureuses ou a été ouverte : annule-la plutôt.' );
		}
		delete_post_meta( $partie_id, 'validation_demandee' );
		return wp_trash_post( $partie_id ) ? true : new WP_Error( 'mm_suppr', 'La suppression a échoué.' );
	}

	/* ---- Co-MJ ---- */

	/**
	 * Ajoute un co-MJ. S'il s'est inscrit, il faut confirmer : il verra l'intrigue et ne pourra plus jouer.
	 *
	 * @return string|WP_Error message à afficher
	 */
	public static function ajouter_mj( int $partie_id, string $saisie, bool $confirme = false ): string|WP_Error {
		$user_id = Util::find_member( $saisie );
		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}
		if ( Roles::is_mj_of( $user_id, $partie_id ) ) {
			return new WP_Error( 'mm_mj', 'Cette personne est déjà MJ de la partie.' );
		}
		$c = Repository::find( $partie_id, $user_id );
		if ( $c && in_array( $c->statut, Repository::ACTIFS, true ) ) {
			if ( ! $confirme ) {
				return new WP_Error( 'mm_candidat', sprintf( '%s s\'est inscrit·e à cette partie : en devenant co-MJ, cette personne verra l\'intrigue et ne pourra plus y jouer. Coche la case de confirmation pour l\'ajouter quand même.', Util::user_name( $user_id ) ) );
			}
			$retrait = Service::withdraw( $partie_id, $user_id );
			if ( is_wp_error( $retrait ) ) {
				return $retrait;
			}
		}
		update_post_meta( $partie_id, 'mj_ids', array_merge( Partie::mj_ids( $partie_id ), array( $user_id ) ) );
		do_action( 'mm_partie_modifiee', $partie_id );
		\MurderManager\Emails::envoyer(
			'co_mj',
			$user_id,
			array( 'partie' => get_the_title( $partie_id ) ),
			Mail::link( Router::partie_url( $partie_id ), 'Gérer la partie' )
		);
		return sprintf( '%s est maintenant co-MJ.', Util::user_name( $user_id ) );
	}

	public static function retirer_mj( int $partie_id, int $user_id ): void {
		update_post_meta( $partie_id, 'mj_ids', array_values( array_diff( Partie::mj_ids( $partie_id ), array( $user_id ) ) ) );
		do_action( 'mm_partie_modifiee', $partie_id );
	}

	/** @return int[] parties dont le membre est MJ, par date */
	public static function of_mj( int $user_id ): array {
		$ids = get_posts(
			array(
				'post_type'      => Partie::TYPE,
				'post_status'    => array( 'publish', 'draft', 'pending', 'private' ),
				'posts_per_page' => -1,
				'fields'         => 'ids',
			)
		);
		$ids = array_values( array_filter( $ids, static fn( $id ) => Roles::is_mj_of( $user_id, $id ) ) );
		usort( $ids, static fn( $a, $b ) => strcmp( (string) Partie::date_reference( $a ), (string) Partie::date_reference( $b ) ) );
		return $ids;
	}
}

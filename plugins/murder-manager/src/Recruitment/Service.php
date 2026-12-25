<?php
namespace MurderManager\Recruitment;

use MurderManager\Membership;
use MurderManager\PostTypes\Partie;
use MurderManager\Roles;
use MurderManager\Util;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Règles métier du recrutement : candidatures, disponibilités, date figée, sélection, désistements.
 *
 * Les opérations qui touchent au nombre de places sont sérialisées par un verrou MySQL nommé
 * (GET_LOCK) plutôt qu'une transaction, pour ne pas interférer avec d'éventuelles transactions englobantes.
 */
final class Service {

	/** Statuts de partie où l'on peut encore s'inscrire. */
	public const STATUTS_CANDIDATURE = array( Partie::STATUT_APPEL, Partie::STATUT_DATE_FIGEE );

	private static function lock( int $partie_id ): bool {
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', 'mm_partie_' . $partie_id ) );
	}

	private static function unlock( int $partie_id ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', 'mm_partie_' . $partie_id ) );
	}

	/**
	 * Vérifie si un utilisateur peut s'inscrire (sans tenir compte d'une candidature existante).
	 */
	public static function can_apply( int $partie_id, int $user_id ): bool|WP_Error {
		if ( ! $user_id ) {
			return new WP_Error( 'mm_login', 'Connectez-vous pour vous inscrire.' );
		}
		if ( Partie::TYPE !== get_post_type( $partie_id ) || 'publish' !== get_post_status( $partie_id ) ) {
			return new WP_Error( 'mm_partie', 'Partie introuvable.' );
		}
		if ( in_array( $user_id, Partie::all_mj_ids( $partie_id ), true ) ) {
			return new WP_Error( 'mm_mj', 'Vous êtes MJ de cette partie.' );
		}
		// Un joueur déjà candidat ou retenu peut mettre à jour ses disponibilités jusqu'à la partie,
		// même si les MJ ont avancé (casting…) sans fixer la date.
		$discord   = (string) get_user_meta( $user_id, 'mm_discord_id', true );
		$existante = Repository::find( $partie_id, $user_id ) ?: ( $discord ? Repository::find_by_discord( $partie_id, $discord ) : null );
		if ( $existante && in_array( $existante->statut, Repository::ACTIFS, true )
			&& ! in_array( Partie::statut( $partie_id ), array( Partie::STATUT_JOUEE, Partie::STATUT_ANNULEE ), true ) ) {
			return true;
		}
		if ( ! in_array( Partie::statut( $partie_id ), self::STATUTS_CANDIDATURE, true ) ) {
			return new WP_Error( 'mm_ferme', 'Les candidatures sont fermées pour cette partie.' );
		}
		$limite = Partie::date_limite( $partie_id );
		if ( $limite && Util::timestamp( $limite ) < time() ) {
			return new WP_Error( 'mm_limite', 'La date limite de candidature est passée.' );
		}
		if ( Partie::reservee_adherents( $partie_id ) && ! Membership::is_adherent( $user_id ) ) {
			return new WP_Error( 'mm_adherent', 'Cette partie est réservée aux adhérent·es de l\'association.' );
		}
		return true;
	}

	/**
	 * Crée ou met à jour la candidature d'un utilisateur, avec ses disponibilités.
	 *
	 * @param array<int,string> $dispos date_id => oui|peut_etre|non
	 * @return int|WP_Error id de candidature
	 */
	public static function apply( int $partie_id, int $user_id, array $dispos, string $commentaire = '', string $source = 'site' ): int|WP_Error {
		$check = self::can_apply( $partie_id, $user_id );
		if ( is_wp_error( $check ) ) {
			return $check;
		}

		$retenue = Partie::date_retenue( $partie_id );
		if ( $retenue && Repository::DISPO_NON === ( $dispos[ (int) $retenue->id ] ?? Repository::DISPO_NON ) ) {
			return new WP_Error( 'mm_date', 'La date est déjà fixée : il faut être disponible ce jour-là.' );
		}
		if ( ! $retenue && Partie::dates( $partie_id ) && ! array_intersect( $dispos, array( Repository::DISPO_OUI, Repository::DISPO_PEUT_ETRE ) ) ) {
			return new WP_Error( 'mm_dispo', 'Indiquez au moins une date où vous êtes disponible.' );
		}

		self::lock( $partie_id );
		try {
			$existing   = Repository::find( $partie_id, $user_id );
			$discord_id = (string) get_user_meta( $user_id, 'mm_discord_id', true );
			if ( ! $existing && $discord_id ) {
				// Candidature déjà arrivée par Discord (réaction) : on la rattache au compte.
				$existing = Repository::find_by_discord( $partie_id, $discord_id );
				if ( $existing ) {
					Repository::update( (int) $existing->id, array( 'user_id' => $user_id ) );
				}
			}
			$new = false;
			if ( $existing ) {
				$id   = (int) $existing->id;
				$data = array( 'commentaire' => $commentaire );
				// Une candidature retirée ou refusée peut être relancée.
				if ( in_array( $existing->statut, array( Repository::STATUT_DESISTE, Repository::STATUT_REFUSE ), true ) ) {
					$data['statut'] = Repository::STATUT_CANDIDAT;
					$new            = true;
				}
				Repository::update( $id, $data );
			} else {
				$id  = Repository::insert(
					array(
						'partie_id'   => $partie_id,
						'user_id'     => $user_id,
						'commentaire' => $commentaire,
						'source'      => $source,
						'discord_id'  => $discord_id ?: null,
					)
				);
				$new = true;
			}
			Repository::save_dispos( $id, $partie_id, $dispos );
		} finally {
			self::unlock( $partie_id );
		}

		/**
		 * Candidature créée ou modifiée.
		 *
		 * @param int  $id
		 * @param int  $partie_id
		 * @param bool $new true si nouvelle (ou relancée)
		 */
		do_action( 'mm_candidature_saved', $id, $partie_id, $new );
		return $id;
	}

	/**
	 * Le joueur retire sa candidature. Si il était retenu, le suivant en attente est promu.
	 */
	public static function withdraw( int $partie_id, int $user_id ): bool|WP_Error {
		$c = Repository::find( $partie_id, $user_id );
		if ( ! $c || ! in_array( $c->statut, Repository::ACTIFS, true ) ) {
			return new WP_Error( 'mm_none', 'Aucune candidature active.' );
		}
		if ( in_array( Partie::statut( $partie_id ), array( Partie::STATUT_JOUEE, Partie::STATUT_ANNULEE ), true ) ) {
			return new WP_Error( 'mm_ferme', 'La partie est terminée.' );
		}
		$was_retenu = Repository::STATUT_RETENU === $c->statut;
		Repository::update(
			(int) $c->id,
			array(
				'statut'        => Repository::STATUT_DESISTE,
				'personnage_id' => null,
			)
		);
		do_action( 'mm_candidature_withdrawn', (int) $c->id, $partie_id, $was_retenu );
		if ( $was_retenu ) {
			self::promote_next( $partie_id );
		}
		return true;
	}

	/**
	 * Le MJ change le statut d'une candidature (retenir, refuser, mettre en attente...).
	 */
	public static function set_status( int $candidature_id, string $statut ): bool|WP_Error {
		$c = Repository::get( $candidature_id );
		if ( ! $c || ! isset( Repository::STATUTS[ $statut ] ) ) {
			return new WP_Error( 'mm_invalid', 'Candidature ou statut invalide.' );
		}
		if ( $c->statut === $statut ) {
			return true;
		}
		$partie_id = (int) $c->partie_id;

		self::lock( $partie_id );
		try {
			if ( Repository::STATUT_RETENU === $statut && Repository::count( $partie_id, Repository::STATUT_RETENU ) >= Partie::places_max( $partie_id ) ) {
				return new WP_Error( 'mm_complet', 'Toutes les places sont déjà attribuées.' );
			}
			$data = array( 'statut' => $statut );
			if ( Repository::STATUT_RETENU !== $statut ) {
				$data['personnage_id'] = null;
			}
			Repository::update( $candidature_id, $data );
		} finally {
			self::unlock( $partie_id );
		}

		/**
		 * Changement de statut d'une candidature par le MJ.
		 */
		do_action( 'mm_candidature_status', $candidature_id, $statut, $c->statut );
		return true;
	}

	/** Le MJ ajoute lui-même un joueur, en le retenant directement ou non. */
	public static function add_player( int $partie_id, int $user_id, bool $retenir ): bool|WP_Error {
		if ( ! $user_id || ! get_userdata( $user_id ) ) {
			return new WP_Error( 'mm_membre', 'Choisissez un membre.' );
		}
		if ( in_array( $user_id, Partie::all_mj_ids( $partie_id ), true ) ) {
			return new WP_Error( 'mm_mj', 'Cette personne est MJ de la partie.' );
		}
		$c  = Repository::find( $partie_id, $user_id );
		$id = $c ? (int) $c->id : Repository::insert( array( 'partie_id' => $partie_id, 'user_id' => $user_id, 'source' => 'mj' ) );
		if ( $c && ! in_array( $c->statut, Repository::ACTIFS, true ) ) {
			Repository::update( $id, array( 'statut' => Repository::STATUT_CANDIDAT ) );
		}
		return $retenir ? self::set_status( $id, Repository::STATUT_RETENU ) : true;
	}

	/**
	 * Candidatures dans l'ordre utile au MJ : retenus, candidats, attente, puis le reste.
	 *
	 * @return object[]
	 */
	public static function pour_mj( int $partie_id ): array {
		$cands = Repository::for_partie( $partie_id );
		$order = array_flip( array( Repository::STATUT_RETENU, Repository::STATUT_CANDIDAT, Repository::STATUT_ATTENTE, Repository::STATUT_REFUSE, Repository::STATUT_DESISTE ) );
		usort( $cands, static fn( $a, $b ) => ( $order[ $a->statut ] ?? 9 ) <=> ( $order[ $b->statut ] ?? 9 ) ?: strcmp( $a->created_at, $b->created_at ) );
		return $cands;
	}

	/** @return array<string,string> statut => libellé du bouton */
	public static function actions_possibles( object $c ): array {
		if ( ! in_array( $c->statut, Repository::ACTIFS, true ) ) {
			return array( Repository::STATUT_CANDIDAT => 'Réintégrer' );
		}
		$actions = array(
			Repository::STATUT_RETENU  => 'Retenir',
			Repository::STATUT_ATTENTE => 'Attente',
			Repository::STATUT_REFUSE  => 'Refuser',
		);
		unset( $actions[ $c->statut ] );
		return $actions;
	}

	/** @return string[] informations utiles au MJ sur un candidat (HTML) */
	public static function infos( object $c ): array {
		$partie_id = (int) $c->partie_id;
		$scenario  = Partie::scenario_id( $partie_id );
		$user_id   = (int) $c->user_id;
		$infos     = array();
		if ( $user_id && $scenario && Repository::has_played_scenario( $user_id, $scenario, $partie_id ) ) {
			$infos[] = '<span class="mm-warn">⚠ a déjà joué ce scénario</span>';
		}
		if ( $user_id && $scenario && ! Roles::is_admin( $user_id ) && Roles::can_read_scenario( $user_id, $scenario ) ) {
			$infos[] = '<span class="mm-warn">⚠ connaît ce scénario en tant que MJ</span>';
		}
		if ( $user_id && Partie::reservee_adherents( $partie_id ) && ! Membership::is_adherent( $user_id ) ) {
			$infos[] = '<span class="mm-warn">non adhérent·e</span>';
		}
		if ( $c->commentaire ) {
			$infos[] = '<em>« ' . esc_html( $c->commentaire ) . ' »</em>';
		}
		/**
		 * Infos supplémentaires affichées au MJ pour une candidature (HTML).
		 */
		return (array) apply_filters( 'mm_candidature_admin_infos', $infos, $c );
	}

	/**
	 * Le MJ fige la date : les candidats non disponibles ce jour-là passent en liste d'attente.
	 */
	public static function fix_date( int $partie_id, int $date_id ): bool|WP_Error {
		$dates = array_map( static fn( $d ) => (int) $d->id, Partie::dates( $partie_id ) );
		if ( ! in_array( $date_id, $dates, true ) ) {
			return new WP_Error( 'mm_date', 'Date invalide.' );
		}
		update_post_meta( $partie_id, 'date_retenue_id', $date_id );
		// En préparation, fixer la date n'ouvre pas les candidatures : c'est l'ouverture de l'appel qui le fait.
		if ( Partie::STATUT_APPEL === Partie::statut( $partie_id ) ) {
			Partie::set_statut( $partie_id, Partie::STATUT_DATE_FIGEE );
		}

		foreach ( Repository::for_partie( $partie_id, Repository::ACTIFS ) as $c ) {
			$dispo = Repository::dispos( (int) $c->id )[ $date_id ] ?? null;
			// Les candidatures venues de Discord sans dispos détaillées restent telles quelles.
			if ( Repository::DISPO_NON === $dispo && Repository::STATUT_ATTENTE !== $c->statut ) {
				Repository::update(
					(int) $c->id,
					array(
						'statut'        => Repository::STATUT_ATTENTE,
						'personnage_id' => null,
					)
				);
			}
		}

		/**
		 * La date d'une partie a été fixée.
		 */
		do_action( 'mm_date_fixed', $partie_id, $date_id );
		return true;
	}

	/**
	 * Promeut le premier joueur en liste d'attente disponible (ou "peut-être") à la date retenue.
	 *
	 * @return int|null id de candidature promue
	 */
	public static function promote_next( int $partie_id ): ?int {
		if ( Repository::count( $partie_id, Repository::STATUT_RETENU ) >= Partie::places_max( $partie_id ) ) {
			return null;
		}
		$retenue = Partie::date_retenue( $partie_id );
		foreach ( Repository::for_partie( $partie_id, array( Repository::STATUT_ATTENTE ) ) as $c ) {
			if ( $retenue ) {
				$dispo = Repository::dispos( (int) $c->id )[ (int) $retenue->id ] ?? Repository::DISPO_PEUT_ETRE;
				if ( Repository::DISPO_NON === $dispo ) {
					continue;
				}
			}
			if ( true === self::set_status( (int) $c->id, Repository::STATUT_RETENU ) ) {
				do_action( 'mm_candidature_promoted', (int) $c->id, $partie_id );
				return (int) $c->id;
			}
		}
		return null;
	}

	public static function places_restantes( int $partie_id ): int {
		return max( 0, Partie::places_max( $partie_id ) - Repository::count( $partie_id, Repository::STATUT_RETENU ) );
	}
}

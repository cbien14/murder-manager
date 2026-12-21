<?php
namespace MurderManager\PostTypes;

use MurderManager\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Une partie (session) d'un scénario : appel à joueurs, dates proposées, casting, fiches.
 */
final class Partie {

	public const TYPE = 'mm_partie';

	public const STATUT_BROUILLON  = 'brouillon';
	public const STATUT_APPEL      = 'appel';
	public const STATUT_DATE_FIGEE = 'date_figee';
	public const STATUT_CASTING    = 'casting';
	public const STATUT_PRETE      = 'prete';
	public const STATUT_JOUEE      = 'jouee';
	public const STATUT_ANNULEE    = 'annulee';

	public const STATUTS = array(
		self::STATUT_BROUILLON  => 'En préparation',
		self::STATUT_APPEL      => 'Appel à joueureuses ouvert',
		self::STATUT_DATE_FIGEE => 'Date fixée',
		self::STATUT_CASTING    => 'Casting validé',
		self::STATUT_PRETE      => 'Fiches distribuées',
		self::STATUT_JOUEE      => 'Jouée',
		self::STATUT_ANNULEE    => 'Annulée',
	);

	/** Qui peut voir la liste des personnages avant le casting. Choix des MJ, masquée par défaut. */
	public const PERSOS_MASQUES  = 'masques';
	public const PERSOS_RETENUS  = 'retenus';
	public const PERSOS_PUBLICS  = 'publics';
	public const PERSOS_VISIBILITES = array(
		self::PERSOS_MASQUES => 'Masqués : seul·es les MJ les voient',
		self::PERSOS_RETENUS => 'Visibles par les joueureuses retenu·es, dans leur questionnaire',
		self::PERSOS_PUBLICS => 'Publics : affichés sur la page de l\'appel',
	);

	/** Quand le questionnaire de casting est rempli. Choix des MJ, après la sélection par défaut. */
	public const QUESTIONNAIRE_RETENU      = 'retenu';
	public const QUESTIONNAIRE_CANDIDATURE = 'candidature';
	public const QUESTIONNAIRE_MOMENTS     = array(
		self::QUESTIONNAIRE_RETENU      => 'Après la sélection : seul·es les joueureuses retenu·es le remplissent',
		self::QUESTIONNAIRE_CANDIDATURE => 'Dès la candidature : il fait partie du formulaire, les MJ sélectionnent avec les réponses',
	);

	public const META = array(
		'scenario_id'             => 'integer',
		'mj_ids'                  => 'array',
		'lieu'                    => 'string', // Adresse précise : MJ, admins et joueureuses retenu·es seulement.
		'ville'                   => 'string', // Ville ou quartier : public (site, Discord).
		'places_max'              => 'integer',
		'reservee_adherents'      => 'boolean',
		'date_limite_candidature' => 'string',
		'statut'                  => 'string',
		'date_retenue_id'         => 'integer',
		'casting_publie'          => 'boolean',
		'persos_visibilite'       => 'string',
		'questionnaire_moment'    => 'string',
		'distribution_visible'    => 'boolean',
		'discord_message_id'      => 'string',
		'discord_channel_id'      => 'string',
		'discord_thread_id'       => 'string',
		'source'                  => 'string',
		// Accord d'un administrateur avant l'ouverture de l'appel (si le réglage l'exige).
		'validee'                 => 'boolean',
		'validation_demandee'     => 'boolean',
	);

	public static function register(): void {
		add_action( 'init', array( self::class, 'register_type' ) );
		add_action( 'before_delete_post', array( self::class, 'cleanup' ) );
	}

	public static function register_type(): void {
		register_post_type(
			self::TYPE,
			array(
				'labels'          => array(
					'name'          => 'Parties',
					'singular_name' => 'Partie',
					'add_new'       => 'Organiser une partie',
					'add_new_item'  => 'Organiser une partie',
					'edit_item'     => 'Modifier la partie',
					'all_items'     => 'Parties',
				),
				'public'          => true,
				'has_archive'     => 'parties',
				'rewrite'         => array( 'slug' => 'partie' ),
				'show_in_menu'    => 'mm',
				'show_in_rest'    => false,
				'supports'        => array( 'title', 'editor', 'author' ),
				'capability_type' => array( 'mm_partie', 'mm_parties' ),
				'map_meta_cap'    => true,
			)
		);
		foreach ( self::META as $key => $type ) {
			register_post_meta( self::TYPE, $key, array( 'type' => $type, 'single' => true ) );
		}
	}

	public static function statut( int $id ): string {
		$statut = (string) get_post_meta( $id, 'statut', true );
		return isset( self::STATUTS[ $statut ] ) ? $statut : self::STATUT_BROUILLON;
	}

	public static function statut_label( int $id ): string {
		return self::STATUTS[ self::statut( $id ) ];
	}

	public static function set_statut( int $id, string $statut ): void {
		if ( isset( self::STATUTS[ $statut ] ) ) {
			$old = self::statut( $id );
			update_post_meta( $id, 'statut', $statut );
			if ( $old !== $statut ) {
				/**
				 * Changement de statut d'une partie.
				 */
				do_action( 'mm_partie_statut_change', $id, $statut, $old );
			}
		}
	}

	public static function scenario_id( int $id ): int {
		return (int) get_post_meta( $id, 'scenario_id', true );
	}

	/** @return int[] */
	public static function mj_ids( int $id ): array {
		$ids = get_post_meta( $id, 'mj_ids', true );
		return array_values( array_unique( array_map( 'intval', is_array( $ids ) ? $ids : array() ) ) );
	}

	/** MJ effectifs : co-MJ + auteur. */
	public static function all_mj_ids( int $id ): array {
		$ids  = self::mj_ids( $id );
		$post = get_post( $id );
		if ( $post && $post->post_author ) {
			array_unshift( $ids, (int) $post->post_author );
		}
		return array_values( array_unique( $ids ) );
	}

	public static function places_max( int $id ): int {
		$places = (int) get_post_meta( $id, 'places_max', true );
		if ( ! $places ) {
			$places = Scenario::get( self::scenario_id( $id ), 'joueurs_max' );
		}
		return $places;
	}

	public static function persos_visibilite( int $id ): string {
		$v = (string) get_post_meta( $id, 'persos_visibilite', true );
		return isset( self::PERSOS_VISIBILITES[ $v ] ) ? $v : self::PERSOS_MASQUES;
	}

	/** Après publication du casting, les joueurs voient-ils qui joue quel personnage ? */
	public static function questionnaire_moment( int $id ): string {
		$m = (string) get_post_meta( $id, 'questionnaire_moment', true );
		return isset( self::QUESTIONNAIRE_MOMENTS[ $m ] ) ? $m : self::QUESTIONNAIRE_RETENU;
	}

	/** Le questionnaire fait-il partie de la candidature ? */
	public static function questionnaire_a_la_candidature( int $id ): bool {
		return self::QUESTIONNAIRE_CANDIDATURE === self::questionnaire_moment( $id );
	}

	public static function distribution_visible( int $id ): bool {
		return (bool) get_post_meta( $id, 'distribution_visible', true );
	}

	public static function reservee_adherents( int $id ): bool {
		return (bool) get_post_meta( $id, 'reservee_adherents', true );
	}

	public static function date_limite( int $id ): ?string {
		$v = (string) get_post_meta( $id, 'date_limite_candidature', true );
		return $v ?: null;
	}

	/** Adresse précise (privée) : à n'afficher que si adresse_visible(). */
	public static function lieu( int $id ): string {
		return (string) get_post_meta( $id, 'lieu', true );
	}

	/** Ville ou quartier : public. */
	public static function ville( int $id ): string {
		return (string) get_post_meta( $id, 'ville', true );
	}

	/** L'adresse précise est réservée aux MJ, aux admins et aux joueureuses retenu·es. */
	public static function adresse_visible( int $id, int $user_id ): bool {
		if ( ! $user_id ) {
			return false;
		}
		if ( \MurderManager\Roles::can_manage_partie( $user_id, $id ) ) {
			return true;
		}
		$c = \MurderManager\Recruitment\Repository::find( $id, $user_id );
		return $c && \MurderManager\Recruitment\Repository::STATUT_RETENU === $c->statut;
	}

	/** Lieu à afficher à cette personne : « ville — adresse » si elle y a droit, sinon la ville. */
	public static function lieu_pour( int $id, int $user_id ): string {
		$ville   = self::ville( $id );
		$adresse = self::adresse_visible( $id, $user_id ) ? self::lieu( $id ) : '';
		return implode( ' — ', array_filter( array( $ville, $adresse ) ) );
	}

	public static function casting_publie( int $id ): bool {
		return (bool) get_post_meta( $id, 'casting_publie', true );
	}

	/** @return object[] dates proposées, triées. */
	public static function dates( int $id ): array {
		global $wpdb;
		$table = Schema::table( 'dates' );
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $table WHERE partie_id = %d ORDER BY debut ASC", $id ) ); // phpcs:ignore WordPress.DB
	}

	public static function date_retenue( int $id ): ?object {
		global $wpdb;
		$date_id = (int) get_post_meta( $id, 'date_retenue_id', true );
		if ( ! $date_id ) {
			return null;
		}
		$table = Schema::table( 'dates' );
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE id = %d AND partie_id = %d", $date_id, $id ) ) ?: null; // phpcs:ignore WordPress.DB
	}

	/**
	 * Remplace les dates proposées. $dates : liste de ['id' => ?, 'debut' => mysql, 'fin' => ?mysql].
	 * Les dates existantes gardent leur id (et donc les disponibilités déjà saisies).
	 */
	public static function save_dates( int $id, array $dates ): void {
		global $wpdb;
		$table = Schema::table( 'dates' );
		$keep  = array();
		foreach ( $dates as $d ) {
			if ( empty( $d['debut'] ) ) {
				continue;
			}
			$row = array(
				'partie_id' => $id,
				'debut'     => $d['debut'],
				'fin'       => $d['fin'] ?? null,
			);
			if ( ! empty( $d['id'] ) ) {
				$wpdb->update( $table, $row, array( 'id' => (int) $d['id'], 'partie_id' => $id ) );
				$keep[] = (int) $d['id'];
			} else {
				$wpdb->insert( $table, $row );
				$keep[] = (int) $wpdb->insert_id;
			}
		}
		$existing = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT id FROM $table WHERE partie_id = %d", $id ) ) ); // phpcs:ignore WordPress.DB
		$removed  = array_diff( $existing, $keep );
		if ( $removed ) {
			$in    = implode( ',', array_map( 'intval', $removed ) );
			$dispo = Schema::table( 'disponibilites' );
			$wpdb->query( "DELETE FROM $table WHERE id IN ($in)" ); // phpcs:ignore WordPress.DB
			$wpdb->query( "DELETE FROM $dispo WHERE date_id IN ($in)" ); // phpcs:ignore WordPress.DB
		}
	}

	/** Date de référence de la partie : la date retenue, sinon la première proposée. */
	public static function date_reference( int $id ): ?string {
		$retenue = self::date_retenue( $id );
		if ( $retenue ) {
			return $retenue->debut;
		}
		$dates = self::dates( $id );
		return $dates ? $dates[0]->debut : null;
	}

	public static function cleanup( int $post_id ): void {
		if ( self::TYPE !== get_post_type( $post_id ) ) {
			return;
		}
		global $wpdb;
		$cands = Schema::table( 'candidatures' );
		$ids   = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT id FROM $cands WHERE partie_id = %d", $post_id ) ) ); // phpcs:ignore WordPress.DB
		if ( $ids ) {
			$in = implode( ',', $ids );
			$wpdb->query( 'DELETE FROM ' . Schema::table( 'disponibilites' ) . " WHERE candidature_id IN ($in)" ); // phpcs:ignore WordPress.DB
			$wpdb->query( 'DELETE FROM ' . Schema::table( 'reponses' ) . " WHERE candidature_id IN ($in)" ); // phpcs:ignore WordPress.DB
		}
		$wpdb->delete( $cands, array( 'partie_id' => $post_id ) );
		$wpdb->delete( Schema::table( 'dates' ), array( 'partie_id' => $post_id ) );
		// Les paiements reçus ou à rendre restent, comme trace comptable ; seuls les paiements jamais aboutis partent.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . Schema::table( 'paiements' ) . " WHERE partie_id = %d AND statut IN ('en_cours', 'abandonne')", $post_id ) ); // phpcs:ignore WordPress.DB
		$wpdb->delete( Schema::table( 'formulaires' ), array( 'objet_type' => 'partie', 'objet_id' => $post_id ) );
		if ( class_exists( \MurderManager\Files\Documents::class ) ) {
			\MurderManager\Files\Documents::delete_for_partie( $post_id );
		}
	}
}

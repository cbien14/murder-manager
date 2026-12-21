<?php
namespace MurderManager;

use MurderManager\Forms\FormSchema;
use MurderManager\HelloAsso\Adhesions;
use MurderManager\PostTypes\Partie;

defined( 'ABSPATH' ) || exit;

/**
 * Données personnelles (RGPD) :
 * - export et effacement via Outils › Exporter / Effacer les données personnelles ;
 * - nettoyage quand un compte est supprimé ;
 * - purge quotidienne selon les durées de conservation ci-dessous.
 */
final class Privacy {

	public const HOOK = 'mm_purge_donnees';

	/** Durées de conservation, en mois. */
	public const MOIS_REPONSES      = 6;  // Réponses au questionnaire, disponibilités, commentaires : après la partie.
	public const MOIS_IMPORTS       = 6;  // Texte des messages Discord importés.
	public const MOIS_TELECHARGEMENTS = 12;
	public const MOIS_ADHESIONS     = 12; // Après la fin de l'adhésion.

	private const META_PURGEE = 'mm_donnees_purgees';

	public static function register(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( self::class, 'exporters' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( self::class, 'erasers' ) );
		add_action( 'delete_user', array( self::class, 'compte_supprime' ) );
		add_action( 'wpmu_delete_user', array( self::class, 'compte_supprime' ) );
		add_action( self::HOOK, array( self::class, 'purger' ) );
		add_action( 'init', array( self::class, 'schedule' ) );
		add_action( 'admin_init', array( self::class, 'texte_politique' ) );
		// Identifiants de connexion non publics (force brute) : API des utilisateurs, archives d'auteur, sitemap.
		add_filter( 'rest_endpoints', array( self::class, 'api_utilisateurs' ) );
		add_action( 'template_redirect', array( self::class, 'archives_auteur' ), 1 );
		add_filter( 'wp_sitemaps_add_provider', static fn( $provider, $name ) => 'users' === $name ? false : $provider, 10, 2 );
	}

	/** /wp/v2/users réservé à qui peut lister les comptes (l'éditeur de blocs des admins en a besoin). */
	public static function api_utilisateurs( array $endpoints ): array {
		if ( current_user_can( 'list_users' ) ) {
			return $endpoints;
		}
		foreach ( array_keys( $endpoints ) as $route ) {
			if ( str_starts_with( $route, '/wp/v2/users' ) && '/wp/v2/users/me' !== $route ) {
				unset( $endpoints[ $route ] );
			}
		}
		return $endpoints;
	}

	/** Les archives d'auteur (/author/identifiant/, ?author=1) donnent l'identifiant de connexion : retour à l'accueil. */
	public static function archives_auteur(): void {
		if ( is_author() || isset( $_GET['author'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			wp_safe_redirect( home_url( '/' ), 301 );
			exit;
		}
	}

	public static function schedule(): void {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( strtotime( 'tomorrow 04:30' ) ?: time(), 'daily', self::HOOK );
		}
	}

	private static function t( string $table ): string {
		return Schema::table( $table );
	}

	/* ---- Export ---- */

	public static function exporters( array $exporters ): array {
		$exporters['murder-manager'] = array(
			'exporter_friendly_name' => 'Murders (parties, paiements, adhésions)',
			'callback'               => array( self::class, 'exporter' ),
		);
		return $exporters;
	}

	public static function exporter( string $email, int $page = 1 ): array {
		global $wpdb;
		$user = get_user_by( 'email', $email );
		$data = array();

		if ( $user ) {
			$discord = array_filter(
				array(
					'Identifiant Discord' => (string) get_user_meta( $user->ID, 'mm_discord_id', true ),
					'Pseudo Discord'      => (string) get_user_meta( $user->ID, 'mm_discord_username', true ),
					'Fin d\'adhésion connue' => (string) get_user_meta( $user->ID, Adhesions::META_FIN, true ),
				)
			);
			if ( $discord ) {
				$data[] = self::item( 'mm-compte', 'Murders : compte', 'compte-' . $user->ID, $discord );
			}

			foreach ( $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::t( 'candidatures' ) . ' WHERE user_id = %d', $user->ID ) ) as $c ) { // phpcs:ignore WordPress.DB
				$data[] = self::item( 'mm-candidatures', 'Murders : candidatures', 'cand-' . $c->id, self::candidature( $c ) );
			}

			foreach ( $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::t( 'paiements' ) . ' WHERE user_id = %d', $user->ID ) ) as $p ) { // phpcs:ignore WordPress.DB
				$data[] = self::item(
					'mm-paiements',
					'Murders : PAF',
					'paiement-' . $p->id,
					array(
						'Partie'   => get_the_title( (int) $p->partie_id ),
						'Montant'  => number_format( (int) $p->montant / 100, 2, ',', ' ' ) . ' €',
						'Statut'   => $p->statut,
						'Moyen'    => $p->moyen,
						'Tarif'    => (string) $p->tarif,
						'Commande' => (string) $p->order_id,
						'Payé le'  => (string) $p->paye_le,
					)
				);
			}

			foreach ( $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::t( 'telechargements' ) . ' WHERE user_id = %d', $user->ID ) ) as $d ) { // phpcs:ignore WordPress.DB
				$doc    = $wpdb->get_row( $wpdb->prepare( 'SELECT titre, partie_id FROM ' . self::t( 'documents' ) . ' WHERE id = %d', $d->document_id ) ); // phpcs:ignore WordPress.DB
				$data[] = self::item(
					'mm-telechargements',
					'Murders : documents téléchargés',
					'dl-' . $d->id,
					array(
						'Document' => $doc ? $doc->titre . ' (' . get_the_title( (int) $doc->partie_id ) . ')' : '#' . $d->document_id,
						'Le'       => $d->created_at,
					)
				);
			}

			$discord_id = (string) get_user_meta( $user->ID, 'mm_discord_id', true );
			if ( $discord_id ) {
				foreach ( $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::t( 'discord_imports' ) . ' WHERE auteur_discord_id = %s', $discord_id ) ) as $i ) { // phpcs:ignore WordPress.DB
					$data[] = self::item( 'mm-discord', 'Murders : messages Discord importés', 'import-' . $i->id, array( 'Posté le' => $i->poste_le, 'Message' => $i->contenu ) );
				}
			}
		}

		foreach ( self::adhesions_de( $email, $user ? $user->ID : 0 ) as $a ) {
			$data[] = self::item(
				'mm-adhesions',
				'Murders : adhésions HelloAsso',
				'adhesion-' . $a->id,
				array(
					'Nom'      => $a->nom,
					'E-mail'   => $a->email,
					'Adhésion' => $a->date_adhesion,
					'Fin'      => $a->fin,
				)
			);
		}

		return array( 'data' => $data, 'done' => true );
	}

	private static function item( string $group, string $label, string $id, array $values ): array {
		$out = array();
		foreach ( $values as $name => $value ) {
			$out[] = array( 'name' => $name, 'value' => (string) $value );
		}
		return array( 'group_id' => $group, 'group_label' => $label, 'item_id' => $id, 'data' => $out );
	}

	private static function candidature( object $c ): array {
		$partie = (int) $c->partie_id;
		$dates  = array();
		foreach ( Partie::dates( $partie ) as $d ) {
			$dates[ (int) $d->id ] = Util::format_datetime( $d->debut );
		}
		$dispos = array();
		foreach ( Recruitment\Repository::dispos( (int) $c->id ) as $date_id => $rep ) {
			$dispos[] = ( $dates[ $date_id ] ?? '#' . $date_id ) . ' : ' . $rep;
		}
		$values = array(
			'Partie'          => get_the_title( $partie ),
			'Statut'          => $c->statut,
			'Personnage'      => $c->personnage_id ? get_the_title( (int) $c->personnage_id ) : '',
			'Venue de'        => $c->source,
			'Candidature le'  => $c->created_at,
			'Disponibilités'  => implode( ' ; ', $dispos ),
			'Commentaire'     => (string) $c->commentaire,
		);
		$reponses = FormSchema::responses( (int) $c->id );
		foreach ( FormSchema::for_partie( $partie ) as $f ) {
			if ( ! array_key_exists( $f['id'], $reponses ) ) {
				continue;
			}
			$values[ 'Questionnaire : ' . $f['label'] ] = self::valeur( $reponses[ $f['id'] ], 'voeux' === ( $f['type'] ?? '' ) );
		}
		return array_filter( $values, static fn( $v ) => '' !== (string) $v );
	}

	private static function valeur( $v, bool $voeux ): string {
		if ( $voeux && is_array( $v ) ) {
			$noms = static fn( $ids ) => implode( ', ', array_map( static fn( $id ) => get_the_title( (int) $id ), (array) $ids ) );
			return 'choix : ' . $noms( $v['choix'] ?? array() ) . ( empty( $v['eviter'] ) ? '' : ' ; à éviter : ' . $noms( $v['eviter'] ) );
		}
		return is_array( $v ) ? implode( ', ', array_map( 'strval', $v ) ) : (string) $v;
	}

	/** @return object[] */
	private static function adhesions_de( string $email, int $user_id ): array {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::t( 'adhesions' ) . ' WHERE email = %s OR ( user_id IS NOT NULL AND user_id = %d )', $email, $user_id ?: -1 ) ); // phpcs:ignore WordPress.DB
	}

	/* ---- Effacement ---- */

	public static function erasers( array $erasers ): array {
		$erasers['murder-manager'] = array(
			'eraser_friendly_name' => 'Murders (parties, paiements, adhésions)',
			'callback'             => array( self::class, 'effacer' ),
		);
		return $erasers;
	}

	public static function effacer( string $email, int $page = 1 ): array {
		$user  = get_user_by( 'email', $email );
		$bilan = self::effacer_donnees( $user ? (int) $user->ID : 0, $email );
		return array(
			'items_removed'  => $bilan['supprimes'] > 0,
			'items_retained' => $bilan['gardes'] > 0,
			'messages'       => $bilan['gardes'] ? array( 'Les paiements du PAF sont gardés pour la comptabilité de l\'association, sans lien avec la personne.' ) : array(),
			'done'           => true,
		);
	}

	public static function compte_supprime( int $user_id ): void {
		$user = get_userdata( $user_id );
		self::effacer_donnees( $user_id, $user ? $user->user_email : '' );
	}

	/**
	 * Supprime les données de la personne ; les paiements sont anonymisés (comptabilité).
	 *
	 * @return array{supprimes:int,gardes:int}
	 */
	public static function effacer_donnees( int $user_id, string $email ): array {
		global $wpdb;
		$supprimes = 0;
		$gardes    = 0;

		if ( $user_id ) {
			$discord_id = (string) get_user_meta( $user_id, 'mm_discord_id', true );
			$ids        = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . self::t( 'candidatures' ) . ' WHERE user_id = %d', $user_id ) ) ); // phpcs:ignore WordPress.DB
			if ( $discord_id ) {
				$ids = array_merge( $ids, array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . self::t( 'candidatures' ) . ' WHERE discord_id = %s', $discord_id ) ) ) ); // phpcs:ignore WordPress.DB
			}
			$ids = array_unique( $ids );
			if ( $ids ) {
				$in = implode( ',', $ids );
				$wpdb->query( 'DELETE FROM ' . self::t( 'disponibilites' ) . " WHERE candidature_id IN ($in)" ); // phpcs:ignore WordPress.DB
				$wpdb->query( 'DELETE FROM ' . self::t( 'reponses' ) . " WHERE candidature_id IN ($in)" ); // phpcs:ignore WordPress.DB
				$supprimes += (int) $wpdb->query( 'DELETE FROM ' . self::t( 'candidatures' ) . " WHERE id IN ($in)" ); // phpcs:ignore WordPress.DB
			}
			$supprimes += (int) $wpdb->delete( self::t( 'telechargements' ), array( 'user_id' => $user_id ) );
			if ( $discord_id ) {
				$supprimes += (int) $wpdb->query( $wpdb->prepare( 'UPDATE ' . self::t( 'discord_imports' ) . " SET contenu = '', auteur_nom = '', donnees_json = NULL WHERE auteur_discord_id = %s", $discord_id ) ); // phpcs:ignore WordPress.DB
			}
			$gardes += (int) $wpdb->query( $wpdb->prepare( 'UPDATE ' . self::t( 'paiements' ) . " SET user_id = NULL, note = 'Données personnelles effacées' WHERE user_id = %d", $user_id ) ); // phpcs:ignore WordPress.DB
			foreach ( array( 'mm_discord_id', 'mm_discord_username', 'mm_adherent_via_discord', Adhesions::META_FIN, Adhesions::META_DONNE ) as $meta ) {
				delete_user_meta( $user_id, $meta );
			}
		}

		if ( '' !== $email ) {
			// Paiements non reliés dont la note porte l'e-mail (« PAF payé par … »).
			$gardes    += (int) $wpdb->query( $wpdb->prepare( 'UPDATE ' . self::t( 'paiements' ) . " SET note = 'Données personnelles effacées' WHERE note LIKE %s", '%' . $wpdb->esc_like( $email ) . '%' ) ); // phpcs:ignore WordPress.DB
			$supprimes += (int) $wpdb->delete( self::t( 'adhesions' ), array( 'email' => $email ) );
		}
		if ( $user_id ) {
			$supprimes += (int) $wpdb->delete( self::t( 'adhesions' ), array( 'user_id' => $user_id ) );
		}
		return array( 'supprimes' => $supprimes, 'gardes' => $gardes );
	}

	/* ---- Purge quotidienne ---- */

	/** @return array<string,int> nombre d'éléments purgés par catégorie */
	public static function purger(): array {
		global $wpdb;
		$il_y_a = static fn( int $mois ) => gmdate( 'Y-m-d H:i:s', strtotime( "-$mois months", (int) current_time( 'timestamp' ) ) ); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp
		$bilan  = array( 'parties' => 0, 'imports' => 0, 'telechargements' => 0, 'adhesions' => 0 );

		// Réponses, disponibilités et commentaires des parties jouées ou annulées depuis plus de 6 mois.
		$limite = $il_y_a( self::MOIS_REPONSES );
		$ids    = get_posts(
			array(
				'post_type'      => Partie::TYPE,
				'post_status'    => 'any',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'meta_query'     => array(
					array( 'key' => 'statut', 'value' => array( Partie::STATUT_JOUEE, Partie::STATUT_ANNULEE ), 'compare' => 'IN' ),
					array( 'key' => self::META_PURGEE, 'compare' => 'NOT EXISTS' ),
				),
			)
		);
		foreach ( $ids as $pid ) {
			$date = Partie::date_reference( (int) $pid ) ?? get_post_field( 'post_modified', $pid );
			if ( ! $date || $date > $limite ) {
				continue;
			}
			$cands = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . self::t( 'candidatures' ) . ' WHERE partie_id = %d', $pid ) ) ); // phpcs:ignore WordPress.DB
			if ( $cands ) {
				$in = implode( ',', $cands );
				$wpdb->query( 'DELETE FROM ' . self::t( 'disponibilites' ) . " WHERE candidature_id IN ($in)" ); // phpcs:ignore WordPress.DB
				$wpdb->query( 'DELETE FROM ' . self::t( 'reponses' ) . " WHERE candidature_id IN ($in)" ); // phpcs:ignore WordPress.DB
				$wpdb->query( 'UPDATE ' . self::t( 'candidatures' ) . " SET commentaire = NULL WHERE id IN ($in)" ); // phpcs:ignore WordPress.DB
			}
			update_post_meta( (int) $pid, self::META_PURGEE, Util::now() );
			++$bilan['parties'];
		}

		// Messages Discord : le texte est effacé, la ligne reste pour ne pas réimporter le message.
		$bilan['imports'] = (int) $wpdb->query( $wpdb->prepare( 'UPDATE ' . self::t( 'discord_imports' ) . " SET contenu = '', auteur_nom = '', donnees_json = NULL, statut = IF(statut = 'a_valider', 'ignore', statut) WHERE poste_le < %s AND ( contenu <> '' OR auteur_nom <> '' )", $il_y_a( self::MOIS_IMPORTS ) ) ); // phpcs:ignore WordPress.DB

		$bilan['telechargements'] = (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::t( 'telechargements' ) . ' WHERE created_at < %s', $il_y_a( self::MOIS_TELECHARGEMENTS ) ) ); // phpcs:ignore WordPress.DB
		$bilan['adhesions']       = (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::t( 'adhesions' ) . ' WHERE fin < %s', $il_y_a( self::MOIS_ADHESIONS ) ) ); // phpcs:ignore WordPress.DB
		return $bilan;
	}

	/* ---- Politique de confidentialité ---- */

	public static function texte_politique(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		wp_add_privacy_policy_content(
			'Murder Manager',
			'<p>Pour organiser les parties, le site enregistre : ton compte (nom affiché, e-mail), ton identifiant Discord si tu le relies, tes candidatures, disponibilités et réponses au questionnaire de casting, le paiement de ton PAF et, si tu es adhérent·e, ton adhésion lue chez HelloAsso.</p>'
			. '<p>Qui les voit : les MJ de la partie (candidature, disponibilités, réponses, PAF payé ou non) et les admins de l\'association. Les annonces publiées sur Discord indiquent le titre, les dates, la ville et les MJ ; l\'adresse précise n\'est donnée qu\'aux joueureuses retenu·es.</p>'
			. '<p>Combien de temps : les réponses au questionnaire, les disponibilités et les commentaires sont effacés ' . self::MOIS_REPONSES . ' mois après la partie ; le texte des messages Discord importés après ' . self::MOIS_IMPORTS . ' mois ; le journal des documents téléchargés après ' . self::MOIS_TELECHARGEMENTS . ' mois ; les adhésions ' . self::MOIS_ADHESIONS . ' mois après leur fin. Les paiements sont gardés pour la comptabilité.</p>'
			. '<p>Tu peux demander une copie de tes données ou leur effacement aux admins de l\'association.</p>'
		);
	}
}

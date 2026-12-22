<?php
namespace MurderManager\Cli;

use MurderManager\PostTypes\Personnage;
use MurderManager\PostTypes\Scenario;
use MurderManager\Files\Documents;
use MurderManager\PostTypes\Partie;
use MurderManager\Recruitment\Repository;
use MurderManager\Roles;
use WP_CLI;

defined( 'ABSPATH' ) || exit;

/**
 * Génère des données de test pour l'environnement de dev.
 */
final class SeedCommand {

	private const MARKER = '_mm_seed';

	/**
	 * Crée scénarios, personnages, utilisateurs et parties de test.
	 *
	 * ## OPTIONS
	 *
	 * [--reset]
	 * : Supprime d'abord les données générées précédemment.
	 *
	 * @param array $args
	 * @param array $assoc
	 */
	public function __invoke( $args, $assoc ): void {
		if ( 'production' === wp_get_environment_type() ) {
			WP_CLI::error( 'Refusé : environnement de production.' );
		}
		if ( ! empty( $assoc['reset'] ) ) {
			$this->reset();
		}
		if ( get_posts( array( 'post_type' => Scenario::TYPE, 'meta_key' => self::MARKER, 'posts_per_page' => 1, 'post_status' => 'any' ) ) ) {
			WP_CLI::warning( 'Des données de test existent déjà (utilisez --reset).' );
			return;
		}

		$users     = $this->users();
		$scenarios = $this->scenarios( $users );
		$parties   = $this->parties( $users, $scenarios );
		\MurderManager\Front\Pages::ensure();
		WP_CLI::log( sprintf( '%d utilisateurs, %d scénarios, %d parties.', count( $users ), count( $scenarios ), count( $parties ) ) );

		/**
		 * Permet aux modules d'ajouter leurs données de test.
		 *
		 * @param array $users     login => user_id
		 * @param array $scenarios clé => ['id' => int, 'personnages' => int[]]
		 * @param array $parties   clé => partie_id
		 */
		do_action( 'mm_seed', $users, $scenarios, $parties );

		WP_CLI::success( 'Données de test créées. Comptes : admin/admin, joueur1..joueur15, et mj / mj2 (membres ordinaires qui organisent des parties) ; mot de passe = login.' );
	}

	private function reset(): void {
		foreach ( array( Scenario::TYPE, Personnage::TYPE, \MurderManager\PostTypes\Partie::TYPE ) as $type ) {
			$posts = get_posts( array( 'post_type' => $type, 'meta_key' => self::MARKER, 'posts_per_page' => -1, 'post_status' => 'any', 'fields' => 'ids' ) );
			foreach ( $posts as $id ) {
				wp_delete_post( $id, true );
			}
		}
		global $wpdb;
		$seed_users = array_map( 'intval', get_users( array( 'meta_key' => self::MARKER, 'fields' => 'ID' ) ) );
		if ( $seed_users ) {
			$wpdb->query( 'DELETE FROM ' . \MurderManager\Schema::table( 'paiements' ) . ' WHERE user_id IN (' . implode( ',', $seed_users ) . ')' ); // phpcs:ignore WordPress.DB
		}
		require_once ABSPATH . 'wp-admin/includes/user.php';
		foreach ( get_users( array( 'meta_key' => self::MARKER, 'fields' => 'ID' ) ) as $uid ) {
			wp_delete_user( (int) $uid );
		}
		$wpdb->query( 'DELETE FROM ' . \MurderManager\Schema::table( 'discord_imports' ) . " WHERE channel_id = '999000000000000001'" ); // phpcs:ignore WordPress.DB
		do_action( 'mm_seed_reset' );
		WP_CLI::log( 'Anciennes données de test supprimées.' );
	}

	public static function mark_post( int $id ): void {
		update_post_meta( $id, self::MARKER, 1 );
	}

	/** @return array<string,int> login => id */
	private function users(): array {
		$users = array();

		$mj = wp_insert_user(
			array(
				'user_login'   => 'mj',
				'user_pass'    => 'mj',
				'user_email'   => 'mj@localhost.test',
				'display_name' => 'Morgane',
				'role'         => Roles::ROLE_ADHERENT,
			)
		);
		if ( ! is_wp_error( $mj ) ) {
			update_user_meta( $mj, self::MARKER, 1 );
			update_user_meta( $mj, 'mm_discord_id', '100000000000000099' );
			update_user_meta( $mj, 'mm_discord_username', 'morgane_discord' );
			$users['mj'] = $mj;
		}

		$mj2 = wp_insert_user(
			array(
				'user_login'   => 'mj2',
				'user_pass'    => 'mj2',
				'user_email'   => 'mj2@localhost.test',
				'display_name' => 'Théo',
				'role'         => 'subscriber',
			)
		);
		if ( ! is_wp_error( $mj2 ) ) {
			update_user_meta( $mj2, self::MARKER, 1 );
			$users['mj2'] = $mj2;
		}

		$prenoms = array( 'Alice', 'Bastien', 'Camille', 'Dorian', 'Elsa', 'Farid', 'Gaëlle', 'Hugo', 'Inès', 'Julien', 'Karima', 'Léo', 'Manon', 'Nathan', 'Océane' );
		foreach ( $prenoms as $i => $prenom ) {
			$n     = $i + 1;
			$login = 'joueur' . $n;
			$id    = wp_insert_user(
				array(
					'user_login'   => $login,
					'user_pass'    => $login,
					'user_email'   => $login . '@localhost.test',
					'display_name' => $prenom,
					'first_name'   => $prenom,
					// Les joueurs 1 à 10 sont adhérents, 11 à 15 non.
					'role'         => $n <= 10 ? Roles::ROLE_ADHERENT : 'subscriber',
				)
			);
			if ( is_wp_error( $id ) ) {
				continue;
			}
			update_user_meta( $id, self::MARKER, 1 );
			// Faux comptes Discord reliés pour une partie des joueurs.
			if ( $n <= 8 ) {
				update_user_meta( $id, 'mm_discord_id', (string) ( 100000000000000000 + $n ) );
				update_user_meta( $id, 'mm_discord_username', strtolower( $prenom ) . '_discord' );
			}
			$users[ $login ] = $id;
		}
		return $users;
	}

	/** @return array<string,array{id:int,personnages:int[]}> */
	private function scenarios( array $users ): array {
		$data = array(
			'theatre' => array(
				'titre'   => 'Dernier acte au Théâtre des Lilas',
				'par'     => 'mj',
				'partage' => 'mj2',
				'genre'   => 'Années folles',
				'tw'      => 'Meurtre, poison',
				'resume'  => "Paris, 1926. Le soir de la générale, la vedette du Théâtre des Lilas s'effondre en coulisses. Toute la troupe est retenue jusqu'à l'arrivée de la police : chacun a une bonne raison de se taire… et une meilleure encore d'accuser les autres.",
				'min'     => 6,
				'max'     => 8,
				'duree'   => '4 h',
				'auteur'  => 'Collectif de l\'asso',
				'persos'  => array(
					array( 'Rose Dalmaine', 'f', 'Doublure ambitieuse, elle connaît le rôle par cœur depuis des mois.' ),
					array( 'Victor Saule', 'm', 'Directeur du théâtre, criblé de dettes, sourire de façade.' ),
					array( 'Lucien Ferrand', 'm', 'Jeune premier séduisant et un peu trop bavard.' ),
					array( 'Madame Irène', 'f', 'Habilleuse depuis trente ans, elle voit tout et ne dit rien.' ),
					array( 'Sacha Novak', 'n', 'Décorateur·ice venu·e de Prague, au passé flou.' ),
					array( 'Inspecteur Bréval', 'm', 'Spectateur en civil… vraiment là par hasard ?' ),
					array( 'Odette Lanvin', 'f', 'Critique redoutée du Figaro, plume acérée.' ),
					array( 'Félix Arnaud', '', 'Souffleur discret, la mémoire de la troupe.' ),
				),
			),
			'polaire' => array(
				'titre'   => 'Silence sur Hélios-7',
				'par'     => 'mj',
				'partage' => 'mj2',
				'genre'   => 'Science-fiction',
				'tw'      => 'Huis clos, mort',
				'resume'  => "Une station de recherche isolée sur une lune glacée. La tempête coupe les communications pour 72 heures, et la commandante vient d'être retrouvée sans vie dans le module serre. L'IA de bord, elle, refuse de dire ce qu'elle a vu.",
				'min'     => 5,
				'max'     => 7,
				'duree'   => '3 h 30',
				'auteur'  => 'Morgane',
				'note'    => "J'ai voulu écrire un huis clos où la peur vient moins du meurtre que de l'isolement : personne ne peut partir, personne ne peut appeler à l'aide.\n\nL'IA de bord est là pour semer le doute, pas pour donner les réponses. Chaque personnage a un secret, mais aucun n'est un monstre : j'avais envie d'une partie où l'on finit par comprendre tout le monde.",
				'persos'  => array(
					array( 'Dr Yara Okonkwo', 'f', 'Biologiste en chef, obsédée par ses cultures.' ),
					array( 'Ingénieur Malo Keller', 'm', 'Le seul à savoir réparer le réacteur.' ),
					array( 'Lieutenant Iris Vance', 'f', 'Officière de sécurité, loyale… à qui ?' ),
					array( 'Pilote Joaquim Reyes', 'm', 'Cloué au sol par la tempête, et ça l\'énerve.' ),
					array( 'Représentant·e Corp. Andersen', 'n', 'Envoyé·e par les financeurs, toujours une tablette à la main.' ),
					array( 'Technicien Ezra Holm', '', 'Dernier arrivé, trop curieux pour son propre bien.' ),
					array( 'Chercheuse invitée Lin Mei', 'f', 'Linguiste… sur une station sans extraterrestres ?' ),
				),
			),
			'manoir'  => array(
				'titre'   => 'Le testament du baron de Valcourt',
				'par'     => 'mj',
				'partage' => '',
				'genre'   => 'Gothique',
				'tw'      => 'Meurtre, folie',
				'resume'  => "1893, un manoir battu par la pluie en Bretagne. Le vieux baron réunit sa famille pour lire son testament… et meurt avant la fin du dîner. Héritiers, domestiques et invités inattendus vont devoir démêler secrets de famille et faux-semblants.",
				'min'     => 7,
				'max'     => 10,
				'duree'   => '5 h',
				'auteur'  => 'Théo',
				'persos'  => array(
					array( 'Héloïse de Valcourt', 'f', 'Fille aînée, gardienne du domaine.' ),
					array( 'Gaspard de Valcourt', 'm', 'Fils cadet, joueur invétéré revenu de Paris.' ),
					array( 'Margaux Lestrange', 'f', 'Nièce orpheline, recueillie par charité.' ),
					array( 'Maître Corentin', 'm', 'Notaire de la famille depuis quarante ans.' ),
					array( 'Anne-Lise', 'f', 'Gouvernante, au service du baron depuis toujours.' ),
					array( 'Le père Anselme', 'm', 'Curé du village, confesseur du baron.' ),
					array( 'Docteur Quémener', '', 'Médecin de campagne, appelé trop tard.' ),
					array( 'Lady Ashworth', 'f', 'Aristocrate anglaise, amie très proche du défunt.' ),
					array( 'Yann le jardinier', 'm', 'Il connaît chaque passage secret du parc.' ),
					array( 'Le voyageur', 'n', 'Inconnu trempé frappant à la porte en pleine tempête.' ),
				),
			),
		);

		$result = array();
		foreach ( $data as $key => $s ) {
			$id = wp_insert_post(
				array(
					'post_type'    => Scenario::TYPE,
					'post_status'  => 'publish',
					'post_author'  => $users[ $s['par'] ],
					'post_title'   => $s['titre'],
					'post_content' => $s['resume'],
					'post_excerpt' => wp_trim_words( $s['resume'], 25 ),
				)
			);
			self::mark_post( $id );
			if ( $s['partage'] ) {
				update_post_meta( $id, 'partage_ids', array( $users[ $s['partage'] ] ) );
			}
			update_post_meta( $id, 'joueurs_min', $s['min'] );
			update_post_meta( $id, 'joueurs_max', $s['max'] );
			update_post_meta( $id, 'duree', $s['duree'] );
			update_post_meta( $id, 'auteur', $s['auteur'] );
			if ( ! empty( $s['note'] ) ) {
				update_post_meta( $id, 'note_intention', $s['note'] );
			}
			wp_set_object_terms( $id, $s['genre'], Scenario::TAXONOMY );
			wp_set_object_terms( $id, array_map( 'trim', explode( ',', $s['tw'] ) ), Scenario::TAXONOMY_TW );

			$persos = array();
			foreach ( $s['persos'] as $order => [ $nom, $genre, $presentation ] ) {
				$pid = wp_insert_post(
					array(
						'post_type'    => Personnage::TYPE,
						'post_status'  => 'publish',
						'post_title'   => $nom,
						'post_content' => $presentation,
						'menu_order'   => $order,
					)
				);
				self::mark_post( $pid );
				update_post_meta( $pid, 'scenario_id', $id );
				update_post_meta( $pid, 'genre', $genre );
				$persos[] = $pid;
			}
			$result[ $key ] = array(
				'id'          => $id,
				'personnages' => $persos,
			);
		}
		return $result;
	}

	/**
	 * Parties à différents stades. Insertion directe (sans e-mails).
	 *
	 * @return array<string,int>
	 */
	private function parties( array $users, array $scenarios ): array {
		$j = static fn( int ...$n ) => array_map( static fn( $i ) => $users[ 'joueur' . $i ], $n );
		$p = array();

		// 1. Appel ouvert, 3 dates, candidatures avec dispos variées.
		$p['appel'] = $this->partie(
			$scenarios['theatre']['id'],
			$users['mj'],
			array(
				'statut'  => Partie::STATUT_APPEL,
				'lieu'    => 'Local de l\'asso — 12 rue des Lilas',
				'annonce' => "Costumes années 20 bienvenus ! Apéro dînatoire partagé : chacun apporte quelque chose.\n\nDébutants acceptés, briefing 30 min avant.",
				'dates'   => array( '+16 days 19:30', '+23 days 19:30', '+30 days 14:00' ),
				'limite'  => '+12 days 23:59',
			)
		);
		$this->candidatures(
			$p['appel'],
			array(
				array( $j( 2 )[0], array( 'oui', 'oui', 'non' ) ),
				array( $j( 3 )[0], array( 'peut_etre', 'oui', 'oui' ) ),
				array( $j( 4 )[0], array( 'non', 'oui', 'oui' ) ),
				array( $j( 5 )[0], array( 'oui', 'non', 'peut_etre' ) ),
				array( $j( 11 )[0], array( 'oui', 'oui', 'oui' ) ),
				array( $j( 12 )[0], array( 'non', 'peut_etre', 'oui' ) ),
			)
		);

		// 2. Date fixée, co-MJ, retenus + liste d'attente.
		$p['date_figee'] = $this->partie(
			$scenarios['polaire']['id'],
			$users['mj2'],
			array(
				'statut' => Partie::STATUT_DATE_FIGEE,
				'mj_ids' => array( $users['mj'] ),
				'persos' => Partie::PERSOS_RETENUS,
				'lieu'   => 'Salle des fêtes de Saint-Aubin',
				'dates'  => array( '+9 days 20:00', '+10 days 20:00' ),
				'fixe'   => 0,
			)
		);
		$this->candidatures(
			$p['date_figee'],
			array(
				array( $j( 1 )[0], array( 'oui', 'oui' ), Repository::STATUT_RETENU ),
				array( $j( 3 )[0], array( 'oui', 'non' ), Repository::STATUT_RETENU ),
				array( $j( 6 )[0], array( 'oui', 'oui' ), Repository::STATUT_RETENU ),
				array( $j( 7 )[0], array( 'peut_etre', 'oui' ), Repository::STATUT_RETENU ),
				array( $j( 8 )[0], array( 'oui', 'peut_etre' ), Repository::STATUT_RETENU ),
				array( $j( 13 )[0], array( 'oui', 'oui' ) ),
				array( $j( 9 )[0], array( 'non', 'oui' ), Repository::STATUT_ATTENTE ),
			)
		);

		// 3. Casting validé et publié, date proche.
		$p['casting'] = $this->partie(
			$scenarios['manoir']['id'],
			$users['mj'],
			array(
				'statut'  => Partie::STATUT_CASTING,
				'lieu'    => 'Manoir de Kerlann (gîte loué pour l\'occasion)',
				'annonce' => 'Week-end immersif : arrivée le samedi 14h, repas du soir inclus.',
				'dates'   => array( '+6 days 14:00' ),
				'fixe'    => 0,
				'publie'  => true,
			)
		);
		$persos = $scenarios['manoir']['personnages'];
		$cast   = array();
		foreach ( $j( 1, 2, 4, 5, 6, 7, 8, 9, 10 ) as $i => $uid ) {
			$cast[] = array( $uid, array( 'oui' ), Repository::STATUT_RETENU, $persos[ $i ] );
		}
		$this->candidatures( $p['casting'], $cast );

		// 4. Appel réservé aux adhérent·es.
		$p['adherents'] = $this->partie(
			$scenarios['theatre']['id'],
			$users['mj2'],
			array(
				'statut'    => Partie::STATUT_APPEL,
				'adherents' => true,
				'persos'    => Partie::PERSOS_PUBLICS,
				'lieu'      => 'Local de l\'asso',
				'annonce'   => 'Session réservée aux adhérent·es à jour de cotisation.',
				'dates'     => array( '+40 days 19:30', '+47 days 19:30' ),
			)
		);

		// 5 et 6. Parties jouées (historique).
		$p['jouee1'] = $this->partie(
			$scenarios['polaire']['id'],
			$users['mj'],
			array(
				'statut' => Partie::STATUT_JOUEE,
				'lieu'   => 'Local de l\'asso',
				'dates'  => array( '-60 days 20:00' ),
				'fixe'   => 0,
				'publie' => true,
			)
		);
		$persos = $scenarios['polaire']['personnages'];
		$cast   = array();
		foreach ( $j( 1, 2, 3, 4, 5, 11 ) as $i => $uid ) {
			$cast[] = array( $uid, array( 'oui' ), Repository::STATUT_RETENU, $persos[ $i ] );
		}
		$this->candidatures( $p['jouee1'], $cast );

		$p['jouee2'] = $this->partie(
			$scenarios['theatre']['id'],
			$users['mj2'],
			array(
				'statut' => Partie::STATUT_JOUEE,
				'lieu'   => 'Bar Le Chat Noir (salle du fond)',
				'distribution' => true,
				'dates'  => array( '-180 days 19:00' ),
				'fixe'   => 0,
				'publie' => true,
			)
		);
		$persos = $scenarios['theatre']['personnages'];
		$cast   = array();
		foreach ( $j( 1, 6, 7, 8, 12, 13, 14 ) as $i => $uid ) {
			$cast[] = array( $uid, array( 'oui' ), Repository::STATUT_RETENU, $persos[ $i ] );
		}
		$this->candidatures( $p['jouee2'], $cast );

		$this->reponses( $p['date_figee'] );
		$this->documents( $p['casting'] );
		$this->documents( $p['jouee1'] );
		$this->documents( $p['jouee2'] );
		$this->discord_messages( $scenarios );
		$this->contributions( $p );

		return $p;
	}

	/**
	 * Billetteries : partie à date fixée liée à une fausse billetterie à 10 / 8 / 5 € (deux billets pris),
	 * partie castée à payer après le casting, billetterie encore à lier.
	 */
	private function contributions( array $p ): void {
		global $wpdb;
		$tiers = array(
			array( 'label' => 'Non adhérent', 'price' => 1000 ),
			array( 'label' => 'Adhérent', 'price' => 800 ),
			array( 'label' => 'MJ adhérent', 'price' => 500 ),
		);
		update_post_meta( $p['date_figee'], 'billet_tarifs', array( 'tiers' => $tiers, 'lu' => \MurderManager\Util::now() ) );
		update_post_meta( $p['date_figee'], 'billet_moment', 'retenu' );
		update_post_meta( $p['date_figee'], 'billet_slug', 'seed-billetterie-test' );
		update_post_meta( $p['date_figee'], 'billet_url', 'https://www.helloasso-sandbox.com/associations/seed/evenements/seed-billetterie-test' );
		update_post_meta( $p['casting'], 'billet_moment', 'casting' );
		$retenus = Repository::for_partie( $p['date_figee'], array( Repository::STATUT_RETENU ) );
		foreach ( array_slice( $retenus, 0, 2 ) as $n => $c ) {
			$wpdb->insert(
				\MurderManager\Schema::table( 'paiements' ),
				array(
					'partie_id'      => $p['date_figee'],
					'candidature_id' => (int) $c->id,
					'user_id'        => (int) $c->user_id,
					'montant'        => $n ? 1000 : 500,
					'statut'         => 'paye',
					'moyen'          => $n ? 'liquide' : 'billetterie',
					'order_id'       => $n ? null : 'TEST-' . (int) $c->id,
					'item_id'        => $n ? null : 'TEST-' . (int) $c->id,
					'tarif'          => $n ? null : 'MJ adhérent',
					'tarif_attendu'  => $n ? '' : \MurderManager\HelloAsso\Billetterie::tarif_joueur( (int) $c->user_id ),
					'note'           => 'Données de test',
					'created_at'     => \MurderManager\Util::now(),
					'paye_le'        => \MurderManager\Util::now(),
				)
			);
		}
	}

	/** Faux messages Discord « à valider », comme s'ils venaient du salon d'annonces. */
	private function discord_messages( array $scenarios ): void {
		$base = time();
		$msgs = array(
			array( '100000000000000099', 'Morgane', "**🔪 Murder : Le testament du baron de Valcourt**\nJe relance le manoir ! Samedi 14 mars à 19h30\n📍 Lieu : chez moi, 3 impasse des Ormes\n8 places, réagissez avec ✅ si vous êtes chauds !", 2 ),
			array( '100000000000000004', 'dorian_discord', "Qui serait partant pour une murder SF le 21/02 ou le 28/02 vers 20h ? On pourrait faire Silence sur Hélios-7, il faut 6 joueurs.", 1 ),
			array( '100000000000000002', 'bastien_discord', "Retour sur la session d'hier : merci à tous, c'était génial ! On remet ça au printemps 😄 (Dernier acte au Théâtre des Lilas le 12 octobre)", 120 ),
		);
		foreach ( $msgs as $i => [ $author, $name, $content, $days_ago ] ) {
			\MurderManager\Discord\Importer::store_message(
				'999000000000000001',
				array(
					'id'        => (string) ( 1200000000000000000 + $i ),
					'content'   => $content,
					'timestamp' => gmdate( 'c', $base - $days_ago * DAY_IN_SECONDS ),
					'author'    => array( 'id' => $author, 'username' => $name ),
				)
			);
		}
	}

	/** Documents distribués : univers, règles et une fiche par personnage (PDF générés). */
	private function documents( int $partie_id ): void {
		$scenario = get_the_title( Partie::scenario_id( $partie_id ) );
		$tmp      = get_temp_dir();
		$make     = function ( string $titre, array $lignes ) use ( $tmp ): array {
			$path = $tmp . 'mm-seed-' . wp_generate_password( 8, false ) . '.pdf';
			file_put_contents( $path, self::pdf( $titre, $lignes ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			return array( 'name' => sanitize_file_name( remove_accents( $titre ) ) . '.pdf', 'tmp_name' => $path, 'error' => 0 );
		};
		$docs = array(
			array( Documents::TYPE_UNIVERS, null, 'Univers — ' . $scenario, array( 'Contexte historique et ambiance.', 'Lieux importants, rumeurs connues de tous.' ) ),
			array( Documents::TYPE_JEU, null, 'Règles du jeu', array( 'Durée : une soirée. Pas de violence physique.', 'Cartes objets, fouilles et accusation finale.' ) ),
		);
		foreach ( Scenario::personnages( Partie::scenario_id( $partie_id ) ) as $perso ) {
			$docs[] = array( Documents::TYPE_PERSONNAGE, (int) $perso->ID, 'Fiche de ' . $perso->post_title, array( 'Fiche secrète — ne pas montrer aux autres joueurs.', wp_strip_all_tags( $perso->post_content ), 'Vos objectifs : découvrir la vérité... ou la cacher.' ) );
		}
		foreach ( $docs as [ $type, $perso_id, $titre, $lignes ] ) {
			$file = $make( $titre, $lignes );
			Documents::add( $partie_id, $type, $perso_id, $titre, $file, null, false );
			wp_delete_file( $file['tmp_name'] );
		}
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . \MurderManager\Schema::table( 'documents' ) . ' SET distribue_le = %s WHERE partie_id = %d', \MurderManager\Util::now(), $partie_id ) ); // phpcs:ignore WordPress.DB
	}

	/** PDF minimal d'une page (Helvetica), suffisant pour des données de test. */
	public static function pdf( string $titre, array $lignes ): string {
		$esc   = static fn( string $s ) => str_replace( array( '\\', '(', ')' ), array( '\\\\', '\\(', '\\)' ), mb_convert_encoding( $s, 'Windows-1252', 'UTF-8' ) );
		$text  = "BT /F1 20 Tf 60 780 Td (" . $esc( $titre ) . ") Tj ET\n";
		$y     = 740;
		foreach ( $lignes as $l ) {
			foreach ( explode( "\n", wordwrap( $l, 85 ) ) as $part ) {
				$text .= "BT /F1 12 Tf 60 $y Td (" . $esc( $part ) . ") Tj ET\n";
				$y    -= 18;
			}
		}
		$objs = array(
			'<< /Type /Catalog /Pages 2 0 R >>',
			'<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
			'<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>',
			'<< /Length ' . strlen( $text ) . " >>\nstream\n" . $text . 'endstream',
			'<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
		);
		$pdf     = "%PDF-1.4\n";
		$offsets = array();
		foreach ( $objs as $i => $o ) {
			$offsets[] = strlen( $pdf );
			$pdf      .= ( $i + 1 ) . " 0 obj\n" . $o . "\nendobj\n";
		}
		$xref = strlen( $pdf );
		$pdf .= 'xref' . "\n0 " . ( count( $objs ) + 1 ) . "\n0000000000 65535 f \n";
		foreach ( $offsets as $off ) {
			$pdf .= sprintf( "%010d 00000 n \n", $off );
		}
		return $pdf . 'trailer << /Size ' . ( count( $objs ) + 1 ) . " /Root 1 0 R >>\nstartxref\n" . $xref . "\n%%EOF\n";
	}

	/** Réponses plausibles au questionnaire par défaut, pour une partie des joueurs retenus (les autres n'ont pas encore répondu). */
	private function reponses( int $partie_id ): void {
		$persos = array_map( static fn( $x ) => (int) $x->ID, Scenario::personnages( Partie::scenario_id( $partie_id ) ) );
		$exp    = array( 'Première fois', 'Quelques parties', 'Joueur·se aguerri·e' );
		$styles = array( 'Enquêter', 'Négocier / manipuler', 'Jouer un rôle très incarné', 'Action et rebondissements', 'Rester discret·e' );
		foreach ( Repository::for_partie( $partie_id, array( Repository::STATUT_RETENU ) ) as $n => $c ) {
			if ( 4 === $n ) {
				continue; // Un retenu n'a pas encore répondu.
			}
			$rot = array_merge( array_slice( $persos, $n % count( $persos ) ), array_slice( $persos, 0, $n % count( $persos ) ) );
			\MurderManager\Forms\FormSchema::save_responses(
				(int) $c->id,
				array(
					'voeux'       => array( 'choix' => array_slice( $rot, 0, 3 ), 'eviter' => array( end( $rot ) ) ),
					'experience'  => $exp[ $n % 3 ],
					'style'       => array( $styles[ $n % 5 ], $styles[ ( $n + 2 ) % 5 ] ),
					'aisance'     => 1 + ( $n % 5 ),
					'contraintes' => 0 === $n % 3 ? 'Pas de scènes de violence explicite, merci.' : '',
				)
			);
		}
	}

	private function partie( int $scenario_id, int $mj, array $o ): int {
		$o   = array_merge( array( 'mj_ids' => array(), 'lieu' => '', 'ville' => 'Rennes', 'annonce' => '', 'dates' => array(), 'adherents' => false, 'limite' => null, 'publie' => false ), $o );
		$tz  = wp_timezone();
		$fmt = static fn( string $rel ) => ( new \DateTimeImmutable( 'now', $tz ) )->modify( $rel )->format( 'Y-m-d H:i:00' );

		$first = $o['dates'] ? $fmt( $o['dates'][0] ) : null;
		$id    = wp_insert_post(
			array(
				'post_type'    => Partie::TYPE,
				'post_status'  => 'publish',
				'post_author'  => $mj,
				'post_title'   => get_the_title( $scenario_id ) . ( $first ? ' — ' . \MurderManager\Util::format_datetime( $first, 'j F Y' ) : '' ),
				'post_content' => $o['annonce'],
			)
		);
		self::mark_post( $id );
		update_post_meta( $id, 'scenario_id', $scenario_id );
		update_post_meta( $id, 'mj_ids', $o['mj_ids'] );
		update_post_meta( $id, 'lieu', $o['lieu'] );
		update_post_meta( $id, 'ville', $o['ville'] );
		update_post_meta( $id, 'persos_visibilite', $o['persos'] ?? Partie::PERSOS_MASQUES );
		update_post_meta( $id, 'distribution_visible', empty( $o['distribution'] ) ? 0 : 1 );
		update_post_meta( $id, 'reservee_adherents', $o['adherents'] ? 1 : 0 );
		update_post_meta( $id, 'statut', $o['statut'] );
		update_post_meta( $id, 'source', 'site' );
		if ( $o['limite'] ) {
			update_post_meta( $id, 'date_limite_candidature', $fmt( $o['limite'] ) );
		}
		Partie::save_dates( $id, array_map( static fn( $d ) => array( 'debut' => $fmt( $d ) ), $o['dates'] ) );
		if ( isset( $o['fixe'] ) ) {
			$dates = Partie::dates( $id );
			update_post_meta( $id, 'date_retenue_id', (int) $dates[ $o['fixe'] ]->id );
		}
		if ( $o['publie'] ) {
			update_post_meta( $id, 'casting_publie', 1 );
		}
		return $id;
	}

	/** @param array $rows liste de [user_id, dispos (dans l'ordre des dates), statut?, personnage_id?] */
	private function candidatures( int $partie_id, array $rows ): void {
		$dates = Partie::dates( $partie_id );
		foreach ( $rows as $n => $row ) {
			$cid    = Repository::insert(
				array(
					'partie_id'     => $partie_id,
					'user_id'       => $row[0],
					'statut'        => $row[2] ?? Repository::STATUT_CANDIDAT,
					'personnage_id' => $row[3] ?? null,
					'discord_id'    => get_user_meta( $row[0], 'mm_discord_id', true ) ?: null,
					'created_at'    => gmdate( 'Y-m-d H:i:s', time() - 86400 * ( 10 - $n ) ),
				)
			);
			$dispos = array();
			foreach ( $row[1] as $i => $r ) {
				if ( isset( $dates[ $i ] ) ) {
					$dispos[ (int) $dates[ $i ]->id ] = $r;
				}
			}
			Repository::save_dispos( $cid, $partie_id, $dispos );
		}
	}
}

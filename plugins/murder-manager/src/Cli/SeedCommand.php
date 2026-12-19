<?php
namespace MurderManager\Cli;

use MurderManager\PostTypes\Personnage;
use MurderManager\PostTypes\Scenario;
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
		$scenarios = $this->scenarios();
		WP_CLI::log( sprintf( '%d utilisateurs, %d scénarios.', count( $users ), count( $scenarios ) ) );

		/**
		 * Permet aux modules d'ajouter leurs données de test.
		 *
		 * @param array $users     login => user_id
		 * @param array $scenarios clé => ['id' => int, 'personnages' => int[]]
		 */
		do_action( 'mm_seed', $users, $scenarios );

		WP_CLI::success( 'Données de test créées. Comptes : admin/admin, mj/mj, joueur1..joueur15 (mot de passe = login).' );
	}

	private function reset(): void {
		foreach ( array( Scenario::TYPE, Personnage::TYPE, \MurderManager\PostTypes\Partie::TYPE ) as $type ) {
			$posts = get_posts( array( 'post_type' => $type, 'meta_key' => self::MARKER, 'posts_per_page' => -1, 'post_status' => 'any', 'fields' => 'ids' ) );
			foreach ( $posts as $id ) {
				wp_delete_post( $id, true );
			}
		}
		require_once ABSPATH . 'wp-admin/includes/user.php';
		foreach ( get_users( array( 'meta_key' => self::MARKER, 'fields' => 'ID' ) ) as $uid ) {
			wp_delete_user( (int) $uid );
		}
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
				'display_name' => 'Morgane (MJ)',
				'role'         => Roles::ROLE_MJ,
			)
		);
		if ( ! is_wp_error( $mj ) ) {
			update_user_meta( $mj, self::MARKER, 1 );
			get_userdata( $mj )->add_role( Roles::ROLE_ADHERENT );
			$users['mj'] = $mj;
		}

		$mj2 = wp_insert_user(
			array(
				'user_login'   => 'mj2',
				'user_pass'    => 'mj2',
				'user_email'   => 'mj2@localhost.test',
				'display_name' => 'Théo (MJ)',
				'role'         => Roles::ROLE_MJ,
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
	private function scenarios(): array {
		$data = array(
			'theatre' => array(
				'titre'   => 'Dernier acte au Théâtre des Lilas',
				'genre'   => 'Années folles',
				'resume'  => "Paris, 1926. Le soir de la générale, la vedette du Théâtre des Lilas s'effondre en coulisses. Toute la troupe est retenue jusqu'à l'arrivée de la police : chacun a une bonne raison de se taire… et une meilleure encore d'accuser les autres.",
				'min'     => 6,
				'max'     => 8,
				'duree'   => '4 h',
				'auteur'  => 'Collectif de l\'asso',
				'age'     => 16,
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
				'genre'   => 'Science-fiction',
				'resume'  => "Une station de recherche isolée sur une lune glacée. La tempête coupe les communications pour 72 heures, et la commandante vient d'être retrouvée sans vie dans le module serre. L'IA de bord, elle, refuse de dire ce qu'elle a vu.",
				'min'     => 5,
				'max'     => 7,
				'duree'   => '3 h 30',
				'auteur'  => 'Morgane',
				'age'     => 14,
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
				'genre'   => 'Gothique',
				'resume'  => "1893, un manoir battu par la pluie en Bretagne. Le vieux baron réunit sa famille pour lire son testament… et meurt avant la fin du dîner. Héritiers, domestiques et invités inattendus vont devoir démêler secrets de famille et faux-semblants.",
				'min'     => 7,
				'max'     => 10,
				'duree'   => '5 h',
				'auteur'  => 'Théo',
				'age'     => 12,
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
					'post_title'   => $s['titre'],
					'post_content' => $s['resume'],
					'post_excerpt' => wp_trim_words( $s['resume'], 25 ),
				)
			);
			self::mark_post( $id );
			update_post_meta( $id, 'joueurs_min', $s['min'] );
			update_post_meta( $id, 'joueurs_max', $s['max'] );
			update_post_meta( $id, 'duree', $s['duree'] );
			update_post_meta( $id, 'auteur', $s['auteur'] );
			update_post_meta( $id, 'age_min', $s['age'] );
			wp_set_object_terms( $id, $s['genre'], Scenario::TAXONOMY );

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
}

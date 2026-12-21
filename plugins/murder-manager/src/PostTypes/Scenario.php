<?php
namespace MurderManager\PostTypes;

defined( 'ABSPATH' ) || exit;

/**
 * Scénario de murder. Titre et résumé sont publics ; personnages et questionnaire modèle sont réservés
 * à l'auteur, aux personnes avec qui il le partage et aux MJ des parties qui l'utilisent (voir Roles).
 */
final class Scenario {

	public const TYPE     = 'mm_scenario';
	public const TAXONOMY = 'mm_genre';

	public const META = array(
		'joueurs_min' => 'integer',
		'joueurs_max' => 'integer',
		'duree'       => 'string',
		'auteur'      => 'string',
		'age_min'     => 'integer',
	);

	public static function register(): void {
		add_action( 'init', array( self::class, 'register_type' ) );
		add_action( 'add_meta_boxes_' . self::TYPE, array( self::class, 'add_meta_boxes' ) );
		add_action( 'save_post_' . self::TYPE, array( self::class, 'save' ), 10, 2 );
		add_filter( 'manage_' . self::TYPE . '_posts_columns', array( self::class, 'columns' ) );
		add_action( 'manage_' . self::TYPE . '_posts_custom_column', array( self::class, 'column' ), 10, 2 );
	}

	public static function register_type(): void {
		register_post_type(
			self::TYPE,
			array(
				'labels'       => array(
					'name'          => 'Scénarios',
					'singular_name' => 'Scénario',
					'add_new'       => 'Ajouter',
					'add_new_item'  => 'Nouveau scénario',
					'edit_item'     => 'Modifier le scénario',
					'all_items'     => 'Scénarios',
					'search_items'  => 'Rechercher un scénario',
				),
				'public'       => true,
				'has_archive'  => 'scenarios',
				'rewrite'      => array( 'slug' => 'scenario' ),
				'show_in_menu' => 'mm',
				'show_in_rest' => true,
				'supports'     => array( 'title', 'editor', 'thumbnail', 'excerpt', 'author' ),
				'map_meta_cap' => false,
				'capabilities' => self::caps(),
			)
		);

		register_taxonomy(
			self::TAXONOMY,
			array( self::TYPE ),
			array(
				'labels'            => array(
					'name'          => 'Genres',
					'singular_name' => 'Genre',
				),
				'hierarchical'      => true,
				'show_in_rest'      => true,
				'show_admin_column' => true,
				'rewrite'           => array( 'slug' => 'genre-murder' ),
				'capabilities'      => array(
					'manage_terms' => 'mm_organize',
					'edit_terms'   => 'mm_organize',
					'delete_terms' => 'mm_organize',
					'assign_terms' => 'mm_organize',
				),
			)
		);

		foreach ( self::META as $key => $type ) {
			register_post_meta(
				self::TYPE,
				$key,
				array(
					'type'          => $type,
					'single'        => true,
					'show_in_rest'  => true,
					'auth_callback' => static fn() => current_user_can( 'mm_organize' ),
				)
			);
		}
	}

	/** Écrans de l'admin et API REST : administrateurs seulement. Les membres passent par « J'organise ». */
	public static function caps(): array {
		$caps = array();
		foreach ( array( 'edit_post', 'read_post', 'delete_post', 'edit_posts', 'edit_others_posts', 'delete_posts', 'publish_posts', 'read_private_posts', 'delete_private_posts', 'delete_published_posts', 'delete_others_posts', 'edit_private_posts', 'edit_published_posts', 'create_posts' ) as $cap ) {
			$caps[ $cap ] = 'mm_organize';
		}
		$caps['read'] = 'read';
		return $caps;
	}

	public static function get( int $id, string $key ) {
		$value = get_post_meta( $id, $key, true );
		return 'integer' === ( self::META[ $key ] ?? '' ) ? (int) $value : (string) $value;
	}

	/** @return int[] membres avec qui le scénario est partagé */
	public static function partage_ids( int $id ): array {
		$ids = get_post_meta( $id, 'partage_ids', true );
		return array_values( array_unique( array_map( 'intval', is_array( $ids ) ? $ids : array() ) ) );
	}

	/** @return int[] parties qui utilisent ce scénario */
	public static function parties( int $id ): array {
		if ( ! $id ) {
			return array();
		}
		return array_map(
			'intval',
			get_posts(
				array(
					'post_type'      => Partie::TYPE,
					'post_status'    => array( 'publish', 'draft', 'pending', 'private', 'future' ),
					'posts_per_page' => -1,
					'fields'         => 'ids',
					'meta_key'       => 'scenario_id',
					'meta_value'     => $id,
				)
			)
		);
	}

	/** @return \WP_Post[] tous les scénarios, même hors catalogue public */
	public static function all(): array {
		return get_posts(
			array(
				'post_type'      => self::TYPE,
				'post_status'    => array( 'publish', 'draft', 'private' ),
				'posts_per_page' => -1,
				'orderby'        => 'title',
				'order'          => 'ASC',
			)
		);
	}

	/** @return \WP_Post[] scénarios que le membre peut modifier et utiliser dans ses parties */
	public static function editable_by( int $user_id ): array {
		return array_values( array_filter( self::all(), static fn( $s ) => \MurderManager\Roles::can_edit_scenario( $user_id, $s->ID ) ) );
	}

	/** @return \WP_Post[] scénarios avec lesquels le membre peut proposer une partie : les siens, partagés ou ouverts à tous */
	public static function utilisables_par( int $user_id ): array {
		return array_values( array_filter( self::all(), static fn( $s ) => \MurderManager\Roles::can_use_scenario( $user_id, $s->ID ) ) );
	}

	/** L'auteur permet à tout membre de proposer une partie avec ce scénario (et donc d'en lire les personnages). */
	public static function ouvert( int $id ): bool {
		return (bool) get_post_meta( $id, 'ouvert_mj', true );
	}

	/** Titre (HTML), avec un lien seulement si le scénario est affiché dans le catalogue public. */
	public static function link( int $id ): string {
		$titre = esc_html( get_the_title( $id ) );
		return 'publish' === get_post_status( $id ) ? sprintf( '<a href="%s">%s</a>', esc_url( get_permalink( $id ) ), $titre ) : $titre;
	}

	/** @return \WP_Post[] */
	public static function personnages( int $scenario_id ): array {
		return get_posts(
			array(
				'post_type'      => Personnage::TYPE,
				'post_status'    => array( 'publish', 'draft', 'private' ),
				'posts_per_page' => -1,
				'meta_key'       => 'scenario_id',
				'meta_value'     => $scenario_id,
				'orderby'        => array(
					'menu_order' => 'ASC',
					'title'      => 'ASC',
				),
			)
		);
	}

	public static function add_meta_boxes(): void {
		add_meta_box( 'mm_scenario_infos', 'Informations', array( self::class, 'render_infos' ), self::TYPE, 'side', 'high' );
		add_meta_box( 'mm_scenario_personnages', 'Personnages', array( self::class, 'render_personnages' ), self::TYPE, 'normal', 'high' );
	}

	public static function render_infos( \WP_Post $post ): void {
		wp_nonce_field( 'mm_save_scenario', 'mm_scenario_nonce' );
		$fields = array(
			'joueurs_min' => array( 'Joueurs min.', 'number' ),
			'joueurs_max' => array( 'Joueurs max.', 'number' ),
			'duree'       => array( 'Durée (ex. 4 h)', 'text' ),
			'auteur'      => array( 'Auteur·ice', 'text' ),
			'age_min'     => array( 'Âge minimum', 'number' ),
		);
		echo '<div class="mm-fields">';
		foreach ( $fields as $key => [ $label, $type ] ) {
			printf(
				'<p><label for="mm_%1$s"><strong>%2$s</strong></label><br><input type="%3$s" id="mm_%1$s" name="mm_data[%1$s]" value="%4$s" class="widefat" %5$s></p>',
				esc_attr( $key ),
				esc_html( $label ),
				esc_attr( $type ),
				esc_attr( (string) get_post_meta( $post->ID, $key, true ) ),
				'number' === $type ? 'min="0"' : ''
			);
		}
		$partage = self::partage_ids( $post->ID );
		echo '<p><label for="mm_partage"><strong>Partagé avec</strong></label><br><select id="mm_partage" name="mm_data[partage_ids][]" multiple size="5" class="widefat">';
		foreach ( get_users( array( 'orderby' => 'display_name' ) ) as $u ) {
			printf( '<option value="%d" %s>%s</option>', (int) $u->ID, selected( in_array( (int) $u->ID, $partage, true ), true, false ), esc_html( $u->display_name ) );
		}
		echo '</select><input type="hidden" name="mm_data[partage]" value="1"><br><span class="description">Ces membres peuvent modifier le scénario et l\'utiliser dans leurs parties. Les autres ne voient pas les personnages.</span></p></div>';
	}

	public static function render_personnages( \WP_Post $post ): void {
		if ( 'auto-draft' === $post->post_status ) {
			echo '<p>Enregistrez le scénario pour lui ajouter des personnages.</p>';
			return;
		}
		$persos = self::personnages( $post->ID );
		if ( $persos ) {
			echo '<table class="widefat striped"><thead><tr><th>Personnage</th><th>Genre</th><th>Présentation</th></tr></thead><tbody>';
			foreach ( $persos as $p ) {
				printf(
					'<tr><td><a href="%s"><strong>%s</strong></a></td><td>%s</td><td>%s</td></tr>',
					esc_url( get_edit_post_link( $p->ID ) ),
					esc_html( get_the_title( $p ) ),
					esc_html( Personnage::genre_label( (string) get_post_meta( $p->ID, 'genre', true ) ) ),
					esc_html( wp_trim_words( wp_strip_all_tags( $p->post_content ), 20 ) )
				);
			}
			echo '</tbody></table>';
		} else {
			echo '<p>Aucun personnage pour l\'instant.</p>';
		}
		printf(
			'<p><a class="button" href="%s">Ajouter un personnage</a></p>',
			esc_url( admin_url( 'post-new.php?post_type=' . Personnage::TYPE . '&scenario_id=' . $post->ID ) )
		);
	}

	public static function save( int $post_id, \WP_Post $post ): void {
		if ( ! isset( $_POST['mm_scenario_nonce'] ) || ! wp_verify_nonce( sanitize_key( $_POST['mm_scenario_nonce'] ), 'mm_save_scenario' ) ) {
			return;
		}
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		$data = isset( $_POST['mm_data'] ) ? wp_unslash( (array) $_POST['mm_data'] ) : array();
		\MurderManager\Organisation\Scenarios::save_infos( $post_id, $data );
		if ( isset( $data['partage'] ) ) {
			update_post_meta( $post_id, 'partage_ids', array_values( array_filter( array_map( 'absint', (array) ( $data['partage_ids'] ?? array() ) ) ) ) );
		}
	}

	public static function columns( array $columns ): array {
		$new = array();
		foreach ( $columns as $key => $label ) {
			$new[ $key ] = $label;
			if ( 'title' === $key ) {
				$new['mm_joueurs'] = 'Joueurs';
				$new['mm_persos']  = 'Personnages';
				$new['mm_duree']   = 'Durée';
			}
		}
		return $new;
	}

	public static function column( string $column, int $post_id ): void {
		switch ( $column ) {
			case 'mm_joueurs':
				$min = self::get( $post_id, 'joueurs_min' );
				$max = self::get( $post_id, 'joueurs_max' );
				echo esc_html( $min === $max ? (string) $max : "$min – $max" );
				break;
			case 'mm_persos':
				echo (int) count( self::personnages( $post_id ) );
				break;
			case 'mm_duree':
				echo esc_html( self::get( $post_id, 'duree' ) );
				break;
		}
	}
}

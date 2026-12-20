<?php
namespace MurderManager\PostTypes;

defined( 'ABSPATH' ) || exit;

/**
 * Personnage d'un scénario. Le contenu = présentation publique.
 * La fiche secrète est distribuée sous forme de document (voir Files\).
 */
final class Personnage {

	public const TYPE = 'mm_personnage';

	public const GENRES = array(
		''  => 'Indifférent',
		'f' => 'Féminin',
		'm' => 'Masculin',
		'n' => 'Neutre / non-binaire',
	);

	public static function register(): void {
		add_action( 'init', array( self::class, 'register_type' ) );
		add_action( 'add_meta_boxes_' . self::TYPE, array( self::class, 'add_meta_boxes' ) );
		add_action( 'save_post_' . self::TYPE, array( self::class, 'save' ) );
		add_filter( 'manage_' . self::TYPE . '_posts_columns', array( self::class, 'columns' ) );
		add_action( 'manage_' . self::TYPE . '_posts_custom_column', array( self::class, 'column' ), 10, 2 );
		add_action( 'restrict_manage_posts', array( self::class, 'filter_dropdown' ) );
		add_action( 'pre_get_posts', array( self::class, 'filter_query' ) );
	}

	public static function register_type(): void {
		register_post_type(
			self::TYPE,
			array(
				'labels'       => array(
					'name'          => 'Personnages',
					'singular_name' => 'Personnage',
					'add_new'       => 'Ajouter',
					'add_new_item'  => 'Nouveau personnage',
					'edit_item'     => 'Modifier le personnage',
					'all_items'     => 'Personnages',
				),
				'public'       => false,
				'show_ui'      => true,
				'show_in_menu' => 'mm',
				// Pas d'API REST : elle exposerait la liste des personnages à tout visiteur.
				'show_in_rest' => false,
				'supports'     => array( 'title', 'editor', 'thumbnail', 'page-attributes' ),
				'map_meta_cap' => false,
				'capabilities' => Scenario::caps(),
			)
		);
		foreach ( array( 'scenario_id' => 'integer', 'genre' => 'string' ) as $key => $type ) {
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

	public static function genre_label( string $genre ): string {
		return self::GENRES[ $genre ] ?? self::GENRES[''];
	}

	public static function scenario_id( int $personnage_id ): int {
		return (int) get_post_meta( $personnage_id, 'scenario_id', true );
	}

	public static function add_meta_boxes(): void {
		add_meta_box( 'mm_personnage_infos', 'Personnage', array( self::class, 'render' ), self::TYPE, 'side', 'high' );
	}

	public static function render( \WP_Post $post ): void {
		wp_nonce_field( 'mm_save_personnage', 'mm_personnage_nonce' );
		$scenario_id = self::scenario_id( $post->ID );
		if ( ! $scenario_id && isset( $_GET['scenario_id'] ) ) {
			$scenario_id = absint( $_GET['scenario_id'] );
		}
		$genre     = (string) get_post_meta( $post->ID, 'genre', true );
		$scenarios = get_posts(
			array(
				'post_type'      => Scenario::TYPE,
				'post_status'    => array( 'publish', 'draft', 'private' ),
				'posts_per_page' => -1,
				'orderby'        => 'title',
				'order'          => 'ASC',
			)
		);
		echo '<p><label for="mm_scenario_id"><strong>Scénario</strong></label><br><select id="mm_scenario_id" name="mm_data[scenario_id]" class="widefat" required><option value="">—</option>';
		foreach ( $scenarios as $s ) {
			printf( '<option value="%d" %s>%s</option>', (int) $s->ID, selected( $scenario_id, $s->ID, false ), esc_html( get_the_title( $s ) ) );
		}
		echo '</select></p>';
		echo '<p><label for="mm_genre"><strong>Genre du personnage</strong></label><br><select id="mm_genre" name="mm_data[genre]" class="widefat">';
		foreach ( self::GENRES as $value => $label ) {
			printf( '<option value="%s" %s>%s</option>', esc_attr( $value ), selected( $genre, $value, false ), esc_html( $label ) );
		}
		echo '</select></p>';
		echo '<p class="description">Le texte principal est la <strong>présentation publique</strong>, visible par les candidats. La fiche secrète se téléverse dans les documents de la partie.</p>';
	}

	public static function save( int $post_id ): void {
		if ( ! isset( $_POST['mm_personnage_nonce'] ) || ! wp_verify_nonce( sanitize_key( $_POST['mm_personnage_nonce'] ), 'mm_save_personnage' ) ) {
			return;
		}
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		$data = isset( $_POST['mm_data'] ) ? wp_unslash( (array) $_POST['mm_data'] ) : array();
		if ( isset( $data['scenario_id'] ) ) {
			update_post_meta( $post_id, 'scenario_id', absint( $data['scenario_id'] ) );
		}
		if ( isset( $data['genre'] ) && array_key_exists( $data['genre'], self::GENRES ) ) {
			update_post_meta( $post_id, 'genre', $data['genre'] );
		}
	}

	public static function columns( array $columns ): array {
		$columns = array_slice( $columns, 0, 2, true ) + array(
			'mm_scenario' => 'Scénario',
			'mm_genre'    => 'Genre',
		) + array_slice( $columns, 2, null, true );
		return $columns;
	}

	public static function column( string $column, int $post_id ): void {
		if ( 'mm_scenario' === $column ) {
			$sid = self::scenario_id( $post_id );
			echo $sid ? '<a href="' . esc_url( get_edit_post_link( $sid ) ) . '">' . esc_html( get_the_title( $sid ) ) . '</a>' : '—';
		} elseif ( 'mm_genre' === $column ) {
			echo esc_html( self::genre_label( (string) get_post_meta( $post_id, 'genre', true ) ) );
		}
	}

	public static function filter_dropdown( string $post_type ): void {
		if ( self::TYPE !== $post_type ) {
			return;
		}
		$current = isset( $_GET['mm_scenario'] ) ? absint( $_GET['mm_scenario'] ) : 0;
		echo '<select name="mm_scenario"><option value="">Tous les scénarios</option>';
		foreach ( get_posts( array( 'post_type' => Scenario::TYPE, 'posts_per_page' => -1, 'orderby' => 'title', 'order' => 'ASC' ) ) as $s ) {
			printf( '<option value="%d" %s>%s</option>', (int) $s->ID, selected( $current, $s->ID, false ), esc_html( get_the_title( $s ) ) );
		}
		echo '</select>';
	}

	public static function filter_query( \WP_Query $query ): void {
		if ( ! is_admin() || ! $query->is_main_query() || self::TYPE !== $query->get( 'post_type' ) || empty( $_GET['mm_scenario'] ) ) {
			return;
		}
		$query->set( 'meta_key', 'scenario_id' );
		$query->set( 'meta_value', absint( $_GET['mm_scenario'] ) );
	}
}

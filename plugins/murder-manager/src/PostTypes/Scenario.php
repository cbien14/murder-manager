<?php
namespace MurderManager\PostTypes;

defined( 'ABSPATH' ) || exit;

/**
 * Scénario de jeu : murder par défaut, ou JDR, GN… (type de jeu). Titre et résumé sont publics ; personnages et questionnaire modèle sont réservés
 * à l'auteur, aux personnes avec qui il le partage et aux MJ des parties qui l'utilisent (voir Roles).
 */
final class Scenario {

	public const TYPE     = 'mm_scenario';
	public const TAXONOMY = 'mm_genre';

	/** Type de jeu (Murder, JDR, GN…) : un seul par scénario, ses parties en héritent. */
	public const TAXONOMY_TYPE = 'mm_type_jeu';

	/** Type d'un scénario qui n'en a pas : tous les scénarios d'avant les types sont des murders. */
	public const TYPE_DEFAUT = 'murder';

	/** Types créés d'office ; les admins peuvent en ajouter d'autres. */
	public const TYPES_INITIAUX = array(
		'murder' => 'Murder',
		'jdr'    => 'JDR',
		'gn'     => 'GN',
		'autre'  => 'Autre',
	);

	/** Trigger warnings : saisis librement comme les genres, affichés avant de s'inscrire. */
	public const TAXONOMY_TW = 'mm_trigger_warning';

	public const META = array(
		'joueurs_min'    => 'integer',
		'joueurs_max'    => 'integer',
		'duree'          => 'string',
		'auteur'         => 'string',
		'note_intention' => 'string',
	);

	/** Métas en texte libre sur plusieurs lignes (les autres tiennent sur une ligne). */
	public const TEXTES = array( 'note_intention' );

	/** Longueur maximale d'un texte libre. */
	public const TEXTE_MAX = 10000;

	public static function register(): void {
		add_action( 'init', array( self::class, 'register_type' ) );
		add_action( 'init', array( self::class, 'register_catalogue_template' ) );
		add_filter( 'render_block_core/post-title', array( self::class, 'badge_catalogue' ), 10, 3 );
		add_filter( 'render_block_core/post-featured-image', array( self::class, 'image_catalogue' ), 10, 3 );
		add_action( 'add_meta_boxes_' . self::TYPE, array( self::class, 'add_meta_boxes' ) );
		// Éditeur classique, comme les parties et les personnages : mêmes encadrés, même mise en page.
		add_filter( 'use_block_editor_for_post_type', static fn( $use, $type ) => self::TYPE === $type ? false : $use, 10, 2 );
		add_action( 'save_post_' . self::TYPE, array( self::class, 'save' ), 10, 2 );
		add_filter( 'wp_insert_post_data', array( self::class, 'statut_catalogue' ), 10, 2 );
		add_action( 'quick_edit_custom_box', array( self::class, 'edition_rapide' ), 10, 2 );
		add_action( 'admin_footer-edit.php', array( self::class, 'edition_rapide_js' ) );
		add_filter( 'manage_' . self::TYPE . '_posts_columns', array( self::class, 'columns' ) );
		add_action( 'manage_' . self::TYPE . '_posts_custom_column', array( self::class, 'column' ), 10, 2 );
	}

	/**
	 * Gabarit du catalogue public (/scenarios/) pour les thèmes à blocs : grille avec l'image de chaque scénario.
	 * Un thème qui fournit son propre archive-mm_scenario garde la main.
	 */
	public static function register_catalogue_template(): void {
		if ( ! function_exists( 'register_block_template' ) ) {
			return;
		}
		$contenu = <<<'HTML'
<!-- wp:template-part {"slug":"header"} /-->

<!-- wp:group {"tagName":"main","className":"mm mm-catalogue","layout":{"type":"constrained"}} -->
<main class="wp-block-group mm mm-catalogue"><!-- wp:query-title {"type":"archive"} /-->

<!-- wp:query {"query":{"perPage":12,"pages":0,"offset":0,"postType":"mm_scenario","order":"asc","orderBy":"title","inherit":true},"align":"wide","layout":{"type":"default"}} -->
<div class="wp-block-query alignwide"><!-- wp:post-template {"layout":{"type":"grid","columnCount":3}} -->
<!-- wp:post-featured-image {"isLink":true,"aspectRatio":"4/3","sizeSlug":"medium_large"} /-->

<!-- wp:post-title {"level":2,"isLink":true,"fontSize":"large"} /-->

<!-- wp:post-excerpt {"showMoreOnNewLine":false} /-->
<!-- /wp:post-template -->

<!-- wp:query-pagination {"layout":{"type":"flex","justifyContent":"space-between"}} -->
<!-- wp:query-pagination-previous /-->

<!-- wp:query-pagination-numbers /-->

<!-- wp:query-pagination-next /-->
<!-- /wp:query-pagination -->

<!-- wp:query-no-results -->
<!-- wp:paragraph -->
<p>Aucun scénario dans le catalogue pour le moment.</p>
<!-- /wp:paragraph -->
<!-- /wp:query-no-results --></div>
<!-- /wp:query --></main>
<!-- /wp:group -->

<!-- wp:template-part {"slug":"footer"} /-->
HTML;
		register_block_template(
			'murder-manager//archive-' . self::TYPE,
			array(
				'title'       => 'Catalogue des scénarios',
				'description' => 'Liste publique des scénarios, avec leur image.',
				'content'     => $contenu,
				'post_types'  => array(),
			)
		);
	}

	/** Scénario affiché par un bloc du catalogue public, ou 0. */
	private static function scenario_du_catalogue( $instance ): int {
		$id = $instance instanceof \WP_Block ? (int) ( $instance->context['postId'] ?? 0 ) : 0;
		return $id && self::TYPE === get_post_type( $id ) && is_post_type_archive( self::TYPE ) ? $id : 0;
	}

	/**
	 * Catalogue : sous le titre, badges (type, genres) et « 3 à 15 joueureuses · 4 h » si renseignés.
	 * La taxonomie des types est privée : le bloc « termes » n'afficherait rien.
	 */
	public static function badge_catalogue( string $html, array $block, $instance = null ): string {
		$id = self::scenario_du_catalogue( $instance );
		if ( ! $id ) {
			return $html;
		}
		$html .= '<p class="mm-badges">' . self::badges_html( $id ) . '</p>';
		$infos = array_filter( array( self::joueurs_label( $id ) ? self::joueurs_label( $id ) . ' joueureuses' : '', self::get( $id, 'duree' ) ) );
		return $infos ? $html . '<p class="mm-catalogue-infos mm-muted">' . esc_html( implode( ' · ', $infos ) ) . '</p>' : $html;
	}

	/** Catalogue : image de remplacement pour un scénario sans image, pour garder une grille régulière. */
	public static function image_catalogue( string $html, array $block, $instance = null ): string {
		$id = self::scenario_du_catalogue( $instance );
		if ( ! $id || '' !== trim( $html ) ) {
			return $html;
		}
		return sprintf( '<figure class="wp-block-post-featured-image mm-catalogue-sans-image"><a href="%s" tabindex="-1" aria-hidden="true"><span>🔍</span></a></figure>', esc_url( get_permalink( $id ) ) );
	}

	/** Badges publics : type de jeu puis genres. */
	public static function badges_html( int $id ): string {
		$genres = $id ? wp_get_post_terms( $id, self::TAXONOMY, array( 'fields' => 'names' ) ) : array();
		$html   = self::type_badge_html( $id );
		foreach ( is_wp_error( $genres ) ? array() : $genres as $g ) {
			$html .= ' <span class="mm-badge mm-badge-genre">' . esc_html( $g ) . '</span>';
		}
		return $html;
	}

	/** « 3 à 15 », « 8 », « jusqu'à 10 », « à partir de 4 »… ou '' si rien n'est renseigné. */
	public static function joueurs_label( int $id ): string {
		$min = (int) self::get( $id, 'joueurs_min' );
		$max = (int) self::get( $id, 'joueurs_max' );
		if ( $min && $max ) {
			return $min === $max ? (string) $min : $min . ' à ' . $max;
		}
		if ( $max ) {
			return 'jusqu\'à ' . $max;
		}
		return $min ? 'à partir de ' . $min : '';
	}

	/** Fiche publique (joueureuses, durée, auteur·ice) : seulement les lignes renseignées, '' s'il n'y en a aucune. */
	public static function infos_html( int $id ): string {
		$lignes = array_filter(
			array(
				'Joueureuses' => self::joueurs_label( $id ),
				'Durée'       => trim( self::get( $id, 'duree' ) ),
				'Auteur·ice'  => trim( self::get( $id, 'auteur' ) ),
			)
		);
		if ( ! $lignes ) {
			return '';
		}
		$html = '';
		foreach ( $lignes as $label => $valeur ) {
			$html .= '<dt>' . esc_html( $label ) . '</dt><dd>' . esc_html( $valeur ) . '</dd>';
		}
		return '<dl class="mm-facts mm-scenario-infos">' . $html . '</dl>';
	}

	/**
	 * Page publique d'un scénario : badges, fiche, trigger warnings, puis la description — ou à défaut le résumé,
	 * ou une phrase d'attente —, et la note d'intention.
	 */
	public static function page_html( int $id, string $description ): string {
		$haut = '<div class="mm-badges">' . self::badges_html( $id ) . '</div>' . self::infos_html( $id ) . self::trigger_warnings_html( $id );
		if ( '' === trim( wp_strip_all_tags( $description ) ) ) {
			$resume      = trim( (string) get_post_field( 'post_excerpt', $id, 'raw' ) );
			$description = '' !== $resume
				? wpautop( esc_html( $resume ) )
				: '<p class="mm-muted">La présentation de ce scénario arrive bientôt.</p>';
		}
		$note = self::note_intention_html( $id );
		return '<div class="mm mm-scenario">' . $haut . '</div>' . $description . ( $note ? '<div class="mm">' . $note . '</div>' : '' );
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

		register_taxonomy(
			self::TAXONOMY_TYPE,
			array( self::TYPE ),
			array(
				'labels'            => array(
					'name'          => 'Types de jeu',
					'singular_name' => 'Type de jeu',
					'add_new_item'  => 'Ajouter un type de jeu',
					'menu_name'     => 'Types de jeu',
				),
				'hierarchical'      => false,
				'public'            => false,
				'show_ui'           => true,
				'show_in_rest'      => true,
				'show_admin_column' => true,
				'meta_box_cb'       => false, // Choix unique : liste déroulante dans « Informations ».
				'rewrite'           => false,
				'capabilities'      => array(
					'manage_terms' => 'mm_manage_all',
					'edit_terms'   => 'mm_manage_all',
					'delete_terms' => 'mm_manage_all',
					'assign_terms' => 'mm_organize',
				),
			)
		);
		self::types_initiaux();

		register_taxonomy(
			self::TAXONOMY_TW,
			array( self::TYPE ),
			array(
				'labels'            => array(
					'name'                       => 'Trigger warnings',
					'singular_name'              => 'Trigger warning',
					'add_new_item'               => 'Ajouter un trigger warning',
					'separate_items_with_commas' => 'Séparez les avertissements par des virgules',
					'choose_from_most_used'      => 'Choisir parmi les plus utilisés',
				),
				'hierarchical'      => false,
				'public'            => false,
				'show_ui'           => true,
				'show_in_rest'      => true,
				'show_admin_column' => true,
				'rewrite'           => false,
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

	/* ---- Types de jeu ---- */

	/**
	 * Crée les types de départ quand la liste est vide (installation). Un admin peut ensuite
	 * les renommer, en ajouter ou en supprimer : ils ne reviennent que si la liste est vidée.
	 */
	private static function types_initiaux(): void {
		if ( (int) wp_count_terms( array( 'taxonomy' => self::TAXONOMY_TYPE, 'hide_empty' => false ) ) > 0 ) {
			return;
		}
		foreach ( self::TYPES_INITIAUX as $slug => $nom ) {
			wp_insert_term( $nom, self::TAXONOMY_TYPE, array( 'slug' => $slug ) );
		}
	}

	/** @return array<string,string> slug => nom, Murder en premier */
	public static function types(): array {
		self::types_initiaux();
		$termes = get_terms( array( 'taxonomy' => self::TAXONOMY_TYPE, 'hide_empty' => false ) );
		$types  = array();
		foreach ( is_wp_error( $termes ) ? array() : $termes as $t ) {
			$types[ $t->slug ] = $t->name;
		}
		$ordre = array_flip( array_keys( self::TYPES_INITIAUX ) );
		uksort( $types, static fn( $a, $b ) => array( $ordre[ $a ] ?? 99, $types[ $a ] ) <=> array( $ordre[ $b ] ?? 99, $types[ $b ] ) );
		return $types ?: array( self::TYPE_DEFAUT => self::TYPES_INITIAUX[ self::TYPE_DEFAUT ] );
	}

	/** Slug du type de jeu du scénario (Murder s'il n'en a pas). */
	public static function type_jeu( int $id ): string {
		$slugs = $id ? wp_get_post_terms( $id, self::TAXONOMY_TYPE, array( 'fields' => 'slugs' ) ) : array();
		return ! is_wp_error( $slugs ) && $slugs ? (string) $slugs[0] : self::TYPE_DEFAUT;
	}

	public static function type_label( int $id ): string {
		$slug = self::type_jeu( $id );
		return self::types()[ $slug ] ?? self::TYPES_INITIAUX[ self::TYPE_DEFAUT ];
	}

	/** Change le type ; un type inconnu est ignoré. */
	public static function set_type( int $id, string $slug ): void {
		$slug = sanitize_key( $slug );
		if ( isset( self::types()[ $slug ] ) ) {
			wp_set_object_terms( $id, $slug, self::TAXONOMY_TYPE );
		}
	}

	/** Badge du type de jeu (HTML), Murder compris. */
	public static function type_badge_html( int $id ): string {
		return sprintf( '<span class="mm-badge mm-badge-type mm-type-%s">%s</span>', esc_attr( self::type_jeu( $id ) ), esc_html( self::type_label( $id ) ) );
	}

	/** Liste déroulante du type de jeu, pour les formulaires du site et de l'admin. */
	public static function type_select( int $id, string $html_id, string $class = '', string $choisi = '' ): string {
		$choisi = $choisi ?: self::type_jeu( $id );
		$html   = sprintf( '<select id="%s" name="mm_data[type_jeu]" class="%s">', esc_attr( $html_id ), esc_attr( $class ) );
		foreach ( self::types() as $slug => $nom ) {
			$html .= sprintf( '<option value="%s"%s>%s</option>', esc_attr( $slug ), selected( $slug, $choisi, false ), esc_html( $nom ) );
		}
		return $html . '</select>';
	}

	/** @return string[] trigger warnings du scénario */
	public static function trigger_warnings( int $id ): array {
		$noms = $id ? wp_get_post_terms( $id, self::TAXONOMY_TW, array( 'fields' => 'names' ) ) : array();
		return is_wp_error( $noms ) ? array() : $noms;
	}

	/** Bloc « Trigger warnings » (HTML), vide s'il n'y en a pas. */
	public static function trigger_warnings_html( int $id ): string {
		$tw = self::trigger_warnings( $id );
		if ( ! $tw ) {
			return '';
		}
		$badges = implode( ' ', array_map( static fn( $t ) => '<span class="mm-badge mm-badge-tw">' . esc_html( $t ) . '</span>', $tw ) );
		return '<div class="mm-tw" role="note"><strong>⚠️ Trigger warnings</strong> ' . $badges . '</div>';
	}

	/** Section « Note d'intention » (HTML), vide si l'auteur·ice n'en a pas écrit. Publique, comme le résumé. */
	public static function note_intention_html( int $id, string $titre = 'h2' ): string {
		$note = $id ? trim( (string) self::get( $id, 'note_intention' ) ) : '';
		if ( '' === $note ) {
			return '';
		}
		return sprintf( '<section class="mm-section mm-note-intention"><%1$s>Note d\'intention</%1$s>%2$s</section>', tag_escape( $titre ), wpautop( esc_html( $note ) ) );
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
		add_meta_box( 'mm_scenario_note', 'Note d\'intention', array( self::class, 'render_note' ), self::TYPE, 'normal', 'default' );
		// « Extrait » pour WordPress, « Résumé » partout ailleurs sur le site.
		remove_meta_box( 'postexcerpt', self::TYPE, 'normal' );
		add_meta_box( 'postexcerpt', 'Résumé', array( self::class, 'render_resume' ), self::TYPE, 'normal', 'high' );
	}

	public static function render_resume( \WP_Post $post ): void {
		printf(
			'<p class="description">Quelques lignes publiques, affichées dans le catalogue, sur la page de ses parties et dans l\'annonce Discord.</p><textarea name="excerpt" id="excerpt" rows="3" class="widefat">%s</textarea>',
			esc_textarea( $post->post_excerpt )
		);
	}

	public static function render_note( \WP_Post $post ): void {
		printf(
			'<p class="description">La démarche de l\'auteur·ice lors de l\'écriture. Publique : affichée sur la page du scénario et sur celle de ses parties, donc sans spoiler.</p><textarea name="mm_data[note_intention]" rows="8" class="widefat" maxlength="%d">%s</textarea>',
			(int) self::TEXTE_MAX,
			esc_textarea( (string) get_post_meta( $post->ID, 'note_intention', true ) )
		);
	}

	public static function render_infos( \WP_Post $post ): void {
		wp_nonce_field( 'mm_save_scenario', 'mm_scenario_nonce' );
		echo '<input type="hidden" name="mm_data[visibilite]" value="1">';
		printf(
			'<p><label><input type="checkbox" name="mm_data[catalogue]" value="1" %s> <strong>Afficher dans le catalogue public</strong></label><br><span class="description">Titre, résumé, description et image visibles de tous. Les personnages restent privés.</span></p>',
			checked( 'publish' === $post->post_status, true, false )
		);
		printf(
			'<p><label><input type="checkbox" name="mm_data[ouvert_mj]" value="1" %s> <strong>Tout membre peut proposer une partie avec ce scénario</strong></label><br><span class="description">Le MJ de cette partie verra ses personnages et son questionnaire modèle, sans pouvoir les modifier.</span></p>',
			checked( self::ouvert( $post->ID ), true, false )
		);
		printf( '<p><label for="mm_type_jeu"><strong>Type de jeu</strong></label><br>%s</p>', self::type_select( $post->ID, 'mm_type_jeu', 'widefat' ) ); // phpcs:ignore WordPress.Security.EscapeOutput
		$fields = array(
			'joueurs_min' => array( 'Joueureuses min.', 'number' ),
			'joueurs_max' => array( 'Joueureuses max.', 'number' ),
			'duree'       => array( 'Durée (ex. 4 h)', 'text' ),
			'auteur'      => array( 'Auteur·ice', 'text' ),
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
		if ( isset( $data['visibilite'] ) ) {
			update_post_meta( $post_id, 'ouvert_mj', empty( $data['ouvert_mj'] ) ? 0 : 1 );
		}
		if ( isset( $data['partage'] ) ) {
			update_post_meta( $post_id, 'partage_ids', array_values( array_filter( array_map( 'absint', (array) ( $data['partage_ids'] ?? array() ) ) ) ) );
		}
	}

	/**
	 * Case « catalogue public » de l'admin : le scénario est publié (affiché) ou mis en brouillon (masqué),
	 * comme depuis Mon espace.
	 */
	public static function statut_catalogue( array $data, array $postarr ): array {
		// phpcs:disable WordPress.Security.NonceVerification -- nonce vérifié ci-dessous
		if ( self::TYPE !== ( $data['post_type'] ?? '' ) || empty( $_POST['mm_data']['visibilite'] ) || ! isset( $_POST['mm_scenario_nonce'] ) ) {
			return $data;
		}
		if ( ! wp_verify_nonce( sanitize_key( $_POST['mm_scenario_nonce'] ), 'mm_save_scenario' ) || ! in_array( $data['post_status'] ?? '', array( 'publish', 'draft', 'pending', 'private' ), true ) ) {
			return $data;
		}
		if ( ! empty( $postarr['ID'] ) && ! current_user_can( 'edit_post', (int) $postarr['ID'] ) ) {
			return $data;
		}
		$data['post_status'] = empty( $_POST['mm_data']['catalogue'] ) ? 'draft' : 'publish';
		// phpcs:enable
		return $data;
	}

	/** Édition rapide de la liste des scénarios : les deux mêmes cases que sur la fiche. */
	public static function edition_rapide( string $column, string $post_type ): void {
		if ( self::TYPE !== $post_type || 'mm_ouvert' !== $column ) {
			return;
		}
		?>
		<fieldset class="inline-edit-col-right mm-edition-rapide">
			<div class="inline-edit-col">
				<?php wp_nonce_field( 'mm_save_scenario', 'mm_scenario_nonce' ); ?>
				<input type="hidden" name="mm_data[visibilite]" value="1">
				<label class="alignleft"><input type="checkbox" name="mm_data[catalogue]" value="1"> <span class="checkbox-title">Afficher dans le catalogue public</span></label>
				<br class="clear">
				<label class="alignleft"><input type="checkbox" name="mm_data[ouvert_mj]" value="1"> <span class="checkbox-title">Tout membre peut proposer une partie avec ce scénario</span></label>
			</div>
		</fieldset>
		<?php
	}

	/** Pré-remplit les cases de l'édition rapide et les garde d'accord avec la liste « État » de WordPress. */
	public static function edition_rapide_js(): void {
		if ( self::TYPE !== ( get_current_screen()->post_type ?? '' ) ) {
			return;
		}
		?>
		<script>
		( function ( $ ) {
			if ( ! window.inlineEditPost ) {
				return;
			}
			const edit = inlineEditPost.edit;
			inlineEditPost.edit = function ( id ) {
				edit.apply( this, arguments );
				const postId = typeof id === 'object' ? parseInt( this.getId( id ), 10 ) : id;
				const row    = $( '#post-' + postId );
				const form   = $( '#edit-' + postId );
				const statut = form.find( 'select[name="_status"]' );
				const catalogue = form.find( 'input[name="mm_data[catalogue]"]' );
				catalogue.prop( 'checked', $( '#inline_' + postId + ' ._status' ).text() === 'publish' );
				form.find( 'input[name="mm_data[ouvert_mj]"]' ).prop( 'checked', row.find( '.mm-ouvert' ).data( 'ouvert' ) == 1 );
				catalogue.on( 'change', function () {
					statut.val( this.checked ? 'publish' : 'draft' );
				} );
				statut.on( 'change', function () {
					catalogue.prop( 'checked', this.value === 'publish' );
				} );
			};
		} )( jQuery );
		</script>
		<?php
	}

	public static function columns( array $columns ): array {
		$new = array();
		foreach ( $columns as $key => $label ) {
			$new[ $key ] = $label;
			if ( 'title' === $key ) {
				$new['mm_joueurs'] = 'Joueureuses';
				$new['mm_persos']  = 'Personnages';
				$new['mm_duree']   = 'Durée';
				$new['mm_visible'] = 'Catalogue';
				$new['mm_ouvert']  = 'Ouvert à tout le monde';
			}
		}
		return $new;
	}

	public static function column( string $column, int $post_id ): void {
		switch ( $column ) {
			case 'mm_visible':
				echo 'publish' === get_post_status( $post_id ) ? 'Oui' : 'Non';
				break;
			case 'mm_ouvert':
				printf( '<span class="mm-ouvert" data-ouvert="%d">%s</span>', (int) self::ouvert( $post_id ), self::ouvert( $post_id ) ? 'Oui' : 'Non' );
				break;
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

<?php
namespace MurderManager\Admin;

use MurderManager\Forms\FormSchema;
use MurderManager\PostTypes\Partie;
use MurderManager\PostTypes\Scenario;

defined( 'ABSPATH' ) || exit;

/**
 * Constructeur de formulaire de casting : metabox sur les parties (formulaire spécifique)
 * et sur les scénarios (modèle réutilisé par toutes les parties du scénario).
 */
final class FormBuilder {

	public static function register(): void {
		add_action( 'add_meta_boxes_' . Partie::TYPE, array( self::class, 'add_partie_box' ) );
		add_action( 'add_meta_boxes_' . Scenario::TYPE, array( self::class, 'add_scenario_box' ) );
		add_action( 'save_post_' . Partie::TYPE, array( self::class, 'save_partie' ), 20 );
		add_action( 'save_post_' . Scenario::TYPE, array( self::class, 'save_scenario' ), 20 );
		add_action( 'admin_enqueue_scripts', array( self::class, 'assets' ) );
	}

	public static function assets( string $hook ): void {
		$screen   = get_current_screen();
		$edition  = $screen && in_array( $hook, array( 'post.php', 'post-new.php' ), true ) && in_array( $screen->post_type, array( Partie::TYPE, Scenario::TYPE ), true );
		$reglages = $screen && str_ends_with( $screen->id, '_page_' . SettingsPage::SLUG );
		if ( ! $edition && ! $reglages ) {
			return;
		}
		wp_enqueue_script( 'mm-form-builder', MM_URL . 'assets/js/form-builder.js', array(), MM_VERSION, true );
		wp_localize_script( 'mm-form-builder', 'mmFormBuilder', array( 'types' => FormSchema::TYPES ) );
	}

	public static function add_partie_box(): void {
		add_meta_box( 'mm_form_builder', 'Formulaire de casting', array( self::class, 'render_partie' ), Partie::TYPE, 'normal', 'default' );
	}

	public static function add_scenario_box(): void {
		add_meta_box( 'mm_form_builder', 'Modèle de formulaire de casting', array( self::class, 'render_scenario' ), Scenario::TYPE, 'normal', 'default' );
	}

	public static function render_partie( \WP_Post $post ): void {
		$own        = FormSchema::get( FormSchema::OBJET_PARTIE, $post->ID );
		$effective  = FormSchema::for_partie( $post->ID );
		$others     = get_posts(
			array(
				'post_type'      => Partie::TYPE,
				'post__not_in'   => array( $post->ID ),
				'posts_per_page' => 50,
				'post_status'    => 'any',
				'orderby'        => 'date',
			)
		);
		wp_nonce_field( 'mm_form_builder', 'mm_form_builder_nonce' );
		?>
		<p>
			<label><input type="radio" name="mm_form_mode" value="inherit" <?php checked( null === $own ); ?>> Utiliser le modèle du scénario (ou le questionnaire du site)</label><br>
			<label><input type="radio" name="mm_form_mode" value="custom" <?php checked( null !== $own ); ?>> Formulaire spécifique à cette partie</label><br>
			<label><input type="radio" name="mm_form_mode" value="copy"> Copier le formulaire d'une autre partie :</label>
			<select name="mm_form_copy_from">
				<option value="">—</option>
				<?php foreach ( $others as $o ) : ?>
					<option value="<?php echo (int) $o->ID; ?>"><?php echo esc_html( get_the_title( $o ) ); ?></option>
				<?php endforeach; ?>
			</select>
		</p>
		<?php
		self::builder( $effective );
		echo '<p class="description">Le questionnaire est proposé aux joueureuses <strong>une fois retenu·es</strong> (pas à la candidature), jusqu\'à la publication du casting. Les <strong>vœux de personnages</strong> ne sont posés que si les personnages sont visibles (réglage « Personnages » de la partie) ; ils proposent automatiquement les personnages du scénario. Modifier le formulaire n\'efface pas les réponses déjà reçues.</p>';
	}

	public static function render_scenario( \WP_Post $post ): void {
		$own = FormSchema::get( FormSchema::OBJET_SCENARIO, $post->ID );
		// Nouveau scénario : questionnaire propre et vide, à remplir ou à remplacer par celui du site.
		$nouveau = 'auto-draft' === $post->post_status;
		$propre  = null !== $own || $nouveau;
		wp_nonce_field( 'mm_form_builder', 'mm_form_builder_nonce' );
		?>
		<p>
			<label><input type="radio" name="mm_form_mode" value="custom" <?php checked( $propre ); ?>> Questionnaire propre à ce scénario, modifiable ci-dessous</label><br>
			<label><input type="radio" name="mm_form_mode" value="inherit" <?php checked( ! $propre ); ?>> Utiliser le questionnaire du site</label>
			<?php if ( current_user_can( 'mm_manage_all' ) ) : ?>
				(<a href="<?php echo esc_url( SettingsPage::url() . '#mm-questionnaire-site' ); ?>">le modifier</a>)
			<?php endif; ?>
		</p>
		<?php
		if ( $propre && ! $own ) {
			echo '<p class="description">Aucune question pour l\'instant : ajoute les tiennes ci-dessous, ou choisis « Utiliser le questionnaire du site ».</p>';
		}
		self::builder( $own ?? ( $nouveau ? array() : FormSchema::site_schema() ) );
	}

	/** Champs du constructeur (aussi utilisé par l'espace « J'organise »). */
	public static function builder( array $schema ): void {
		printf(
			'<div class="mm-form-builder" data-schema="%s"><div class="mm-fb-fields"></div><div class="mm-fb-add"></div></div><input type="hidden" name="mm_form_schema" class="mm-fb-input" value="%s">',
			esc_attr( wp_json_encode( $schema ) ),
			esc_attr( wp_json_encode( $schema ) )
		);
	}

	private static function verify( int $post_id ): bool {
		return isset( $_POST['mm_form_builder_nonce'] )
			&& wp_verify_nonce( sanitize_key( $_POST['mm_form_builder_nonce'] ), 'mm_form_builder' )
			&& ! ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE )
			&& current_user_can( 'edit_post', $post_id );
	}

	public static function save_partie( int $post_id ): void {
		self::save( FormSchema::OBJET_PARTIE, $post_id );
	}

	public static function save_scenario( int $post_id ): void {
		self::save( FormSchema::OBJET_SCENARIO, $post_id );
	}

	private static function save( string $objet, int $post_id ): void {
		if ( self::verify( $post_id ) ) {
			FormSchema::save_mode(
				$objet,
				$post_id,
				sanitize_key( $_POST['mm_form_mode'] ?? 'inherit' ),
				(string) wp_unslash( $_POST['mm_form_schema'] ?? '' ), // phpcs:ignore WordPress.Security -- nettoyé par FormSchema::sanitize
				absint( $_POST['mm_form_copy_from'] ?? 0 ),
				get_current_user_id()
			);
		}
	}
}

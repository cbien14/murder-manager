<?php
namespace MurderManager\Admin;

use MurderManager\Organisation\Parties;
use MurderManager\PostTypes\Partie;
use MurderManager\PostTypes\Scenario;
use MurderManager\Recruitment\Repository;
use MurderManager\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Écran d'édition d'une partie : réglages, dates proposées, liste admin.
 */
final class PartieMetabox {

	public static function register(): void {
		add_action( 'add_meta_boxes_' . Partie::TYPE, array( self::class, 'add_meta_boxes' ) );
		add_action( 'save_post_' . Partie::TYPE, array( self::class, 'save' ), 10, 2 );
		add_filter( 'wp_insert_post_data', array( self::class, 'auto_title' ), 10, 2 );
		add_filter( 'manage_' . Partie::TYPE . '_posts_columns', array( self::class, 'columns' ) );
		add_action( 'manage_' . Partie::TYPE . '_posts_custom_column', array( self::class, 'column' ), 10, 2 );
		add_filter( 'post_row_actions', array( self::class, 'row_actions' ), 10, 2 );
		add_action( 'admin_enqueue_scripts', array( self::class, 'assets' ) );
		add_action( 'edit_form_after_title', array( self::class, 'toolbar' ) );
		add_filter( 'wp_dropdown_users_args', array( self::class, 'tous_les_auteurs' ), 10, 2 );
	}

	/** Boîte « Auteur » d'une partie : tous les comptes du site, pas seulement ceux qui peuvent écrire des articles. */
	public static function tous_les_auteurs( array $query_args, array $args ): array {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( 'post_author_override' === ( $args['name'] ?? '' ) && $screen && Partie::TYPE === $screen->post_type ) {
			unset( $query_args['capability'], $query_args['who'] );
		}
		return $query_args;
	}

	public static function assets( string $hook ): void {
		$screen = get_current_screen();
		if ( $screen && Partie::TYPE === $screen->post_type && in_array( $hook, array( 'post.php', 'post-new.php' ), true ) ) {
			wp_enqueue_script( 'mm-admin-partie', MM_URL . 'assets/js/admin-partie.js', array(), MM_VERSION, true );
		}
	}

	public static function add_meta_boxes(): void {
		add_meta_box( 'mm_partie_reglages', 'Organisation', array( self::class, 'render_reglages' ), Partie::TYPE, 'normal', 'high' );
		add_meta_box( 'mm_partie_dates', 'Dates proposées', array( self::class, 'render_dates' ), Partie::TYPE, 'normal', 'high' );
		add_meta_box( 'mm_partie_statut', 'Statut', array( self::class, 'render_statut' ), Partie::TYPE, 'side', 'high' );
	}

	/** Barre de liens rapides au-dessus de l'éditeur. */
	public static function toolbar( \WP_Post $post ): void {
		if ( Partie::TYPE !== $post->post_type || 'auto-draft' === $post->post_status ) {
			return;
		}
		$links = array(
			admin_url( 'admin.php?page=mm-candidatures&partie=' . $post->ID ) => sprintf( 'Candidatures & dispos (%d)', count( Repository::for_partie( $post->ID, Repository::ACTIFS ) ) ),
		);
		/**
		 * Liens de la barre d'outils d'une partie (url => libellé).
		 */
		$links = apply_filters( 'mm_partie_toolbar_links', $links, $post->ID );
		echo '<p class="mm-toolbar">';
		foreach ( $links as $url => $label ) {
			printf( '<a class="button" href="%s">%s</a> ', esc_url( $url ), esc_html( $label ) );
		}
		echo '</p>';
	}

	public static function render_reglages( \WP_Post $post ): void {
		wp_nonce_field( 'mm_save_partie', 'mm_partie_nonce' );
		$scenario_id = Partie::scenario_id( $post->ID );
		$scenarios   = Scenario::all();
		$mjs         = get_users( array( 'orderby' => 'display_name' ) );
		$mj_ids      = Partie::mj_ids( $post->ID );
		?>
		<table class="form-table mm-form-table">
			<tr>
				<th><label for="mm_scenario_id">Scénario</label></th>
				<td>
					<select id="mm_scenario_id" name="mm_data[scenario_id]" required>
						<option value="">— Choisir —</option>
						<?php foreach ( $scenarios as $s ) : ?>
							<option value="<?php echo (int) $s->ID; ?>" data-max="<?php echo (int) Scenario::get( $s->ID, 'joueurs_max' ); ?>" <?php selected( $scenario_id, $s->ID ); ?>><?php echo esc_html( get_the_title( $s ) ); ?></option>
						<?php endforeach; ?>
					</select>
				</td>
			</tr>
			<tr>
				<th><label for="mm_mj_ids">Co-MJ</label></th>
				<td>
					<select id="mm_mj_ids" name="mm_data[mj_ids][]" multiple size="4" style="min-width:250px">
						<?php foreach ( $mjs as $u ) : ?>
							<option value="<?php echo (int) $u->ID; ?>" <?php selected( in_array( (int) $u->ID, $mj_ids, true ) ); ?>><?php echo esc_html( $u->display_name ); ?></option>
						<?php endforeach; ?>
					</select>
					<p class="description">L'auteur·ice de la partie est MJ d'office. Ctrl+clic pour en sélectionner plusieurs.</p>
				</td>
			</tr>
			<tr>
				<th><label for="mm_ville">Ville ou quartier</label></th>
				<td><input type="text" id="mm_ville" name="mm_data[ville]" value="<?php echo esc_attr( Partie::ville( $post->ID ) ); ?>" class="regular-text"><p class="description">Public (annonce, Discord).</p></td>
			</tr>
			<tr>
				<th><label for="mm_lieu">Adresse précise</label></th>
				<td><input type="text" id="mm_lieu" name="mm_data[lieu]" value="<?php echo esc_attr( Partie::lieu( $post->ID ) ); ?>" class="regular-text"><p class="description">Visible seulement des MJ et des joueureuses retenu·es.</p></td>
			</tr>
			<tr>
				<th><label for="mm_places_max">Places</label></th>
				<td><input type="number" min="1" id="mm_places_max" name="mm_data[places_max]" value="<?php echo esc_attr( (string) get_post_meta( $post->ID, 'places_max', true ) ); ?>" class="small-text"> <span class="description">vide = nombre max. de joueureuses du scénario</span></td>
			</tr>
			<tr>
				<th>Accès</th>
				<td><label><input type="checkbox" name="mm_data[reservee_adherents]" value="1" <?php checked( Partie::reservee_adherents( $post->ID ) ); ?>> Réservée aux adhérent·es</label></td>
			</tr>
			<tr>
				<th><label for="mm_questionnaire_moment">Questionnaire de casting</label></th>
				<td>
					<select id="mm_questionnaire_moment" name="mm_data[questionnaire_moment]">
						<?php foreach ( Partie::QUESTIONNAIRE_MOMENTS as $value => $label ) : ?>
							<option value="<?php echo esc_attr( $value ); ?>" <?php selected( Partie::questionnaire_moment( $post->ID ), $value ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
				</td>
			</tr>
			<tr>
				<th><label for="mm_persos_visibilite">Personnages</label></th>
				<td>
					<select id="mm_persos_visibilite" name="mm_data[persos_visibilite]">
						<?php foreach ( Partie::PERSOS_VISIBILITES as $value => $label ) : ?>
							<option value="<?php echo esc_attr( $value ); ?>" <?php selected( Partie::persos_visibilite( $post->ID ), $value ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
					<p class="description">Si les personnages sont masqués, la question « vœux de personnages » est retirée du questionnaire des joueureuses.</p>
					<label><input type="checkbox" name="mm_data[distribution_visible]" value="1" <?php checked( Partie::distribution_visible( $post->ID ) ); ?>> Une fois le casting publié, montrer aux joueureuses qui joue quel personnage</label>
					<p class="description">Sinon, chaque joueureuse ne voit que son propre personnage.</p>
				</td>
			</tr>
			<tr>
				<th><label for="mm_date_limite">Date limite de candidature</label></th>
				<td><input type="datetime-local" id="mm_date_limite" name="mm_data[date_limite_candidature]" value="<?php echo esc_attr( Util::mysql_to_input( Partie::date_limite( $post->ID ) ) ); ?>"></td>
			</tr>
		</table>
		<p class="description">Le texte principal de la partie est l'annonce visible par les joueureuses (ambiance, infos pratiques, costumes…).</p>
		<?php
	}

	public static function render_dates( \WP_Post $post ): void {
		$dates   = Partie::dates( $post->ID );
		$retenue = (int) get_post_meta( $post->ID, 'date_retenue_id', true );
		$totals  = $dates ? Repository::dispo_totals( $post->ID ) : array();
		?>
		<p class="description">Proposez une ou plusieurs dates : les joueureuses indiqueront leurs disponibilités en s'inscrivant. Vous fixerez ensuite la date depuis l'écran « Candidatures ».</p>
		<table class="widefat mm-dates">
			<thead><tr><th>Début</th><th>Fin (optionnel)</th><th>Dispos (oui / peut-être)</th><th></th></tr></thead>
			<tbody id="mm-dates-rows">
			<?php foreach ( $dates as $i => $d ) : ?>
				<?php self::date_row( (string) $i, $d, $totals[ (int) $d->id ] ?? null, (int) $d->id === $retenue ); ?>
			<?php endforeach; ?>
			</tbody>
		</table>
		<template id="mm-date-template"><?php self::date_row( '__i__', null, null, false ); ?></template>
		<p><button type="button" class="button" id="mm-add-date">+ Ajouter une date</button></p>
		<?php
	}

	/** Ligne de date (aussi utilisée par l'espace « J'organise »). */
	public static function date_row( string $i, ?object $d, ?array $t, bool $retenue ): void {
		?>
		<tr<?php echo $retenue ? ' class="mm-retenue"' : ''; ?>>
			<td data-label="Début">
				<input type="hidden" name="mm_dates[<?php echo esc_attr( $i ); ?>][id]" value="<?php echo $d ? (int) $d->id : ''; ?>">
				<input type="datetime-local" name="mm_dates[<?php echo esc_attr( $i ); ?>][debut]" value="<?php echo esc_attr( Util::mysql_to_input( $d->debut ?? null ) ); ?>">
				<?php echo $retenue ? ' <strong>✔ date retenue</strong>' : ''; ?>
			</td>
			<td data-label="Fin"><input type="datetime-local" name="mm_dates[<?php echo esc_attr( $i ); ?>][fin]" value="<?php echo esc_attr( Util::mysql_to_input( $d->fin ?? null ) ); ?>"></td>
			<td data-label="Dispos"><?php echo $t ? esc_html( $t['oui'] . ' / ' . $t['peut_etre'] ) : '—'; ?></td>
			<td><button type="button" class="button-link mm-remove-date" aria-label="Supprimer">✕</button></td>
		</tr>
		<?php
	}

	public static function render_statut( \WP_Post $post ): void {
		$statut = Partie::statut( $post->ID );
		echo '<p><select name="mm_data[statut]" class="widefat">';
		foreach ( Partie::STATUTS as $value => $label ) {
			printf( '<option value="%s" %s>%s</option>', esc_attr( $value ), selected( $statut, $value, false ), esc_html( $label ) );
		}
		echo '</select></p>';
		if ( 'publish' === $post->post_status ) {
			printf(
				'<p>%d / %d places attribuées<br>%d candidature(s) active(s)</p>',
				(int) Repository::count( $post->ID, Repository::STATUT_RETENU ),
				(int) Partie::places_max( $post->ID ),
				count( Repository::for_partie( $post->ID, Repository::ACTIFS ) )
			);
		}
		echo '<p class="description">« Appel à joueureuses ouvert » rend la candidature possible sur le site (la partie doit être publiée).</p>';
	}

	public static function save( int $post_id, \WP_Post $post ): void {
		if ( ! isset( $_POST['mm_partie_nonce'] ) || ! wp_verify_nonce( sanitize_key( $_POST['mm_partie_nonce'] ), 'mm_save_partie' ) ) {
			return;
		}
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_revision( $post_id ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		$data = isset( $_POST['mm_data'] ) ? wp_unslash( (array) $_POST['mm_data'] ) : array();

		Parties::save_reglages( $post_id, $data );

		$mj_ids = array_map( 'absint', (array) ( $data['mj_ids'] ?? array() ) );
		$mj_ids = array_values( array_filter( $mj_ids, static fn( $id ) => $id && get_userdata( $id ) && $id !== (int) $post->post_author ) );
		update_post_meta( $post_id, 'mj_ids', $mj_ids );

		Partie::save_dates( $post_id, Parties::parse_dates( (array) wp_unslash( $_POST['mm_dates'] ?? array() ) ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput

		if ( isset( $data['statut'] ) ) {
			Partie::set_statut( $post_id, sanitize_key( $data['statut'] ) );
		}
	}

	/** Titre automatique « Scénario — date » si laissé vide. */
	public static function auto_title( array $data, array $postarr ): array {
		if ( Partie::TYPE !== $data['post_type'] || '' !== trim( $data['post_title'] ) ) {
			return $data;
		}
		$sid = absint( $_POST['mm_data']['scenario_id'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification
		if ( $sid ) {
			$data['post_title'] = wp_slash( Parties::titre_auto( $sid, Parties::parse_dates( (array) wp_unslash( $_POST['mm_dates'] ?? array() ) ) ) ); // phpcs:ignore WordPress.Security
		}
		return $data;
	}

	public static function columns( array $columns ): array {
		unset( $columns['date'] );
		$columns['mm_scenario'] = 'Scénario';
		$columns['mm_date']     = 'Date';
		$columns['mm_statut']   = 'Statut';
		$columns['mm_places']   = 'Retenu·es / places';
		$columns['mm_cands']    = 'Candidatures';
		$columns['mm_mj']       = 'MJ';
		return $columns;
	}

	public static function column( string $column, int $post_id ): void {
		switch ( $column ) {
			case 'mm_scenario':
				$sid = Partie::scenario_id( $post_id );
				echo $sid ? esc_html( get_the_title( $sid ) ) : '—';
				break;
			case 'mm_date':
				$retenue = Partie::date_retenue( $post_id );
				if ( $retenue ) {
					echo esc_html( Util::format_datetime( $retenue->debut, 'D j M Y H:i' ) );
				} else {
					$n = count( Partie::dates( $post_id ) );
					echo esc_html( $n ? "$n date(s) proposée(s)" : '—' );
				}
				break;
			case 'mm_statut':
				printf( '<span class="mm-badge mm-statut-%s">%s</span>', esc_attr( Partie::statut( $post_id ) ), esc_html( Partie::statut_label( $post_id ) ) );
				break;
			case 'mm_places':
				echo (int) Repository::count( $post_id, Repository::STATUT_RETENU ) . ' / ' . (int) Partie::places_max( $post_id );
				break;
			case 'mm_cands':
				$n = count( Repository::for_partie( $post_id, Repository::ACTIFS ) );
				printf( '<a href="%s">%d</a>', esc_url( admin_url( 'admin.php?page=mm-candidatures&partie=' . $post_id ) ), (int) $n );
				break;
			case 'mm_mj':
				echo esc_html( implode( ', ', array_map( array( Util::class, 'user_name' ), Partie::all_mj_ids( $post_id ) ) ) );
				break;
		}
	}

	public static function row_actions( array $actions, \WP_Post $post ): array {
		if ( Partie::TYPE === $post->post_type && current_user_can( 'edit_post', $post->ID ) ) {
			$actions['mm_candidatures'] = sprintf( '<a href="%s">Candidatures</a>', esc_url( admin_url( 'admin.php?page=mm-candidatures&partie=' . $post->ID ) ) );
		}
		return $actions;
	}
}

<?php
namespace MurderManager\Admin;

use MurderManager\Files\Documents;
use MurderManager\Mj\Router;
use MurderManager\PostTypes\Scenario;
use MurderManager\Roles;
use MurderManager\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Documents d'un scénario dans wp-admin : un bloc sur la fiche scénario (liste) et un écran dédié
 * (ajout, retrait), comme l'écran Documents des parties. Mêmes règles que dans J'organise.
 *
 * L'ajout n'est pas fait dans la fiche : l'éditeur de blocs y enregistre les blocs du bas sans recharger
 * la page, la liste ne se mettrait pas à jour et le fichier pourrait partir deux fois.
 */
final class ScenarioDocuments {

	public const SLUG = 'mm-scenario-documents';

	public static function register(): void {
		add_action( 'add_meta_boxes_' . Scenario::TYPE, array( self::class, 'add_box' ) );
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_post_mm_scenario_doc_upload', array( self::class, 'upload' ) );
		add_action( 'admin_post_mm_scenario_doc_delete', array( self::class, 'delete' ) );
	}

	public static function menu(): void {
		add_submenu_page( Menu::SLUG, 'Documents du scénario', 'Documents du scénario', 'mm_organize', self::SLUG, array( self::class, 'render_page' ) );
		add_action( 'admin_head', static fn() => remove_submenu_page( Menu::SLUG, self::SLUG ) );
	}

	public static function url( int $scenario_id, array $args = array() ): string {
		return add_query_arg( array_map( 'rawurlencode', array_merge( array( 'page' => self::SLUG, 'scenario' => $scenario_id ), $args ) ), admin_url( 'admin.php' ) );
	}

	public static function add_box(): void {
		add_meta_box( 'mm_scenario_documents', 'Documents du scénario', array( self::class, 'render_box' ), Scenario::TYPE, 'normal', 'default' );
	}

	public static function render_box( \WP_Post $post ): void {
		if ( 'auto-draft' === $post->post_status ) {
			echo '<p>Enregistrez le scénario pour lui ajouter des documents.</p>';
			return;
		}
		self::table( $post->ID, false );
		printf(
			'<p><a class="button" href="%s">%s</a></p>',
			esc_url( self::url( $post->ID ) ),
			Roles::can_edit_scenario( get_current_user_id(), $post->ID ) ? 'Ajouter ou retirer des documents' : 'Voir les documents'
		);
	}

	/** Liste des documents, avec ou sans liens « Retirer ». */
	private static function table( int $scenario_id, bool $actions ): void {
		$docs = Documents::for_scenario( $scenario_id );
		echo '<p class="description">Le matériel de jeu : fiches personnage, règles, univers. Ils sont copiés dans chaque nouvelle partie de ce scénario, où les MJ les distribuent aux joueureuses. Les documents MJ (solution, déroulé, notes…) sont copiés aussi, mais ne sont jamais distribués. Seul·es l\'auteur·ice, les personnes du partage et les MJ de ses parties les voient.</p>';
		if ( ! $docs ) {
			echo '<p>Aucun document pour l\'instant.</p>';
			return;
		}
		echo '<table class="widefat striped"><thead><tr><th>Document</th><th>Type</th><th>Pour</th><th>Taille</th>' . ( $actions ? '<th></th>' : '' ) . '</tr></thead><tbody>';
		foreach ( $docs as $d ) {
			printf(
				'<tr><td><a href="%s"><strong>%s</strong></a></td><td>%s</td><td>%s</td><td>%s</td>',
				esc_url( Documents::url( (int) $d->id ) ),
				esc_html( $d->titre ),
				esc_html( Documents::TYPES[ $d->type ] ?? $d->type ),
				esc_html( Documents::destinataire( $d ) ),
				esc_html( size_format( (int) $d->taille ) )
			);
			if ( $actions ) {
				printf(
					'<td><a class="button-link-delete" href="%s" onclick="return confirm(\'Retirer ce document du scénario ? Les copies déjà faites dans les parties restent.\');">Retirer</a></td>',
					esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=mm_scenario_doc_delete&doc=' . (int) $d->id ), 'mm_scenario_doc_delete_' . (int) $d->id ) )
				);
			}
			echo '</tr>';
		}
		echo '</tbody></table>';
	}

	public static function render_page(): void {
		$sid = absint( $_GET['scenario'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification
		if ( Scenario::TYPE !== get_post_type( $sid ) || ! Roles::can_read_scenario( get_current_user_id(), $sid ) ) {
			wp_die( 'Accès refusé.', 'Accès refusé', array( 'response' => 403 ) );
		}
		$modifiable = Roles::can_edit_scenario( get_current_user_id(), $sid );
		?>
		<div class="wrap">
			<h1 class="wp-heading-inline">Documents — <?php echo esc_html( get_the_title( $sid ) ); ?></h1>
			<a class="page-title-action" href="<?php echo esc_url( get_edit_post_link( $sid ) ); ?>">Retour au scénario</a>
			<a class="page-title-action" href="<?php echo esc_url( Router::scenario_url( $sid ) . '#mm-docs-scenario' ); ?>">Voir dans J'organise</a>
			<hr class="wp-header-end">
			<?php
			foreach ( array( 'mm_ok' => 'success', 'mm_err' => 'error' ) as $key => $type ) {
				if ( ! empty( $_GET[ $key ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
					printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr( $type ), esc_html( sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) ) ); // phpcs:ignore WordPress.Security.NonceVerification
				}
			}
			self::table( $sid, $modifiable );
			if ( $modifiable ) :
				?>
				<h2>Ajouter un document</h2>
				<form method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<?php wp_nonce_field( 'mm_scenario_doc_upload_' . $sid ); ?>
					<input type="hidden" name="action" value="mm_scenario_doc_upload">
					<input type="hidden" name="scenario" value="<?php echo (int) $sid; ?>">
					<table class="form-table">
						<tr><th><label for="mm-sdoc-type">Type</label></th><td><select id="mm-sdoc-type" name="type">
							<?php foreach ( Documents::TYPES as $k => $label ) : ?><option value="<?php echo esc_attr( $k ); ?>"><?php echo esc_html( $label ); ?></option><?php endforeach; ?>
						</select></td></tr>
						<tr><th><label for="mm-sdoc-perso">Personnage</label></th><td><select id="mm-sdoc-perso" name="personnage">
							<option value="0">—</option>
							<?php foreach ( Scenario::personnages( $sid ) as $p ) : ?><option value="<?php echo (int) $p->ID; ?>"><?php echo esc_html( get_the_title( $p ) ); ?></option><?php endforeach; ?>
						</select><p class="description">Pour une fiche personnage seulement.</p></td></tr>
						<tr><th><label for="mm-sdoc-titre">Titre</label></th><td><input type="text" id="mm-sdoc-titre" name="titre" maxlength="200" class="regular-text"><p class="description">Vide = nom du fichier.</p></td></tr>
						<tr><th><label for="mm-sdoc-file">Fichier</label></th><td><input type="file" id="mm-sdoc-file" name="fichier" required accept=".pdf,.doc,.docx,.odt,.txt,.md,.jpg,.jpeg,.png,.webp,.mp3,.zip">
							<p class="description"><?php echo esc_html( size_format( min( wp_max_upload_size(), max( 1, (int) Settings::get( 'doc_max_mo' ) ) * MB_IN_BYTES ) ) ); ?> maximum.</p></td></tr>
					</table>
					<?php submit_button( 'Ajouter au scénario' ); ?>
				</form>
			<?php endif; ?>
		</div>
		<?php
	}

	public static function upload(): void {
		$sid = absint( $_POST['scenario'] ?? 0 );
		check_admin_referer( 'mm_scenario_doc_upload_' . $sid );
		if ( ! Roles::can_edit_scenario( get_current_user_id(), $sid ) ) {
			wp_die( 'Accès refusé.', 'Accès refusé', array( 'response' => 403 ) );
		}
		// phpcs:disable WordPress.Security.ValidatedSanitizedInput -- jeton vérifié, fichier contrôlé par Documents
		$r = Documents::add_scenario(
			$sid,
			sanitize_key( wp_unslash( $_POST['type'] ?? '' ) ),
			absint( $_POST['personnage'] ?? 0 ) ?: null,
			sanitize_text_field( wp_unslash( $_POST['titre'] ?? '' ) ),
			(array) ( $_FILES['fichier'] ?? array() )
		);
		// phpcs:enable
		self::back( $sid, $r, 'Document ajouté au scénario. Il sera copié dans ses prochaines parties.' );
	}

	public static function delete(): void {
		$doc_id = absint( $_GET['doc'] ?? 0 );
		check_admin_referer( 'mm_scenario_doc_delete_' . $doc_id );
		$doc = Documents::get( $doc_id );
		$sid = $doc ? (int) $doc->scenario_id : 0;
		if ( ! $doc || (int) $doc->partie_id || ! Roles::can_edit_scenario( get_current_user_id(), $sid ) ) {
			wp_die( 'Document introuvable.', 'Accès refusé', array( 'response' => 403 ) );
		}
		Documents::delete( $doc_id );
		self::back( $sid, true, 'Document retiré du scénario. Les copies déjà faites dans les parties restent.' );
	}

	private static function back( int $scenario_id, $result, string $ok ): void {
		wp_safe_redirect( self::url( $scenario_id, is_wp_error( $result ) ? array( 'mm_err' => $result->get_error_message() ) : array( 'mm_ok' => $ok ) ) );
		exit;
	}
}

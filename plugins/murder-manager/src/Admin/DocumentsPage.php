<?php
namespace MurderManager\Admin;

use MurderManager\Casting\Service as Casting;
use MurderManager\Files\Documents;
use MurderManager\Front\Pages;
use MurderManager\Mail;
use MurderManager\PostTypes\Partie;
use MurderManager\Recruitment\Repository;
use MurderManager\Roles;
use MurderManager\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Écran MJ « Documents » : téléversement des fiches et distribution aux joueurs.
 */
final class DocumentsPage {

	public const SLUG = 'mm-documents';

	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_post_mm_doc_upload', array( self::class, 'handle_upload' ) );
		add_action( 'admin_post_mm_doc_delete', array( self::class, 'handle_delete' ) );
		add_action( 'admin_post_mm_doc_distribute', array( self::class, 'handle_distribute' ) );
		add_action( 'mm_documents_distributed', array( self::class, 'notify' ), 10, 2 );
		add_filter( 'mm_partie_toolbar_links', array( self::class, 'toolbar' ), 20, 2 );
		add_filter( 'mm_dashboard_card_links', array( self::class, 'card_link' ), 20, 2 );
	}

	public static function menu(): void {
		add_submenu_page( Menu::SLUG, 'Documents', 'Documents', 'mm_organize', self::SLUG, array( self::class, 'render' ) );
		add_action( 'admin_head', static fn() => remove_submenu_page( Menu::SLUG, self::SLUG ) );
	}

	public static function url( int $partie_id, array $args = array() ): string {
		return add_query_arg( array_merge( array( 'page' => self::SLUG, 'partie' => $partie_id ), $args ), admin_url( 'admin.php' ) );
	}

	public static function toolbar( array $links, int $partie_id ): array {
		$links[ self::url( $partie_id ) ] = sprintf( 'Documents (%d)', count( Documents::for_partie( $partie_id ) ) );
		return $links;
	}

	public static function card_link( string $html, int $partie_id ): string {
		return $html . sprintf( ' <a class="button button-small" href="%s">Documents</a>', esc_url( self::url( $partie_id ) ) );
	}

	private static function guard( int $partie_id ): void {
		if ( ! $partie_id || Partie::TYPE !== get_post_type( $partie_id ) || ! Roles::can_manage_partie( get_current_user_id(), $partie_id ) ) {
			wp_die( 'Accès refusé.', 'Accès refusé', array( 'response' => 403 ) );
		}
	}

	public static function render(): void {
		$partie_id = absint( $_GET['partie'] ?? 0 );
		self::guard( $partie_id );
		$docs     = Documents::for_partie( $partie_id );
		$persos   = Casting::personnages( $partie_id );
		$retenus  = Repository::for_partie( $partie_id, array( Repository::STATUT_RETENU ) );
		$by_perso = array();
		foreach ( $retenus as $c ) {
			if ( $c->personnage_id ) {
				$by_perso[ (int) $c->personnage_id ] = Repository::display_name( $c );
			}
		}
		$pending = count( array_filter( $docs, static fn( $d ) => ! $d->distribue_le && ! Documents::pour_mj( $d ) ) );
		$covered = array_map( static fn( $d ) => (int) $d->personnage_id, array_filter( $docs, static fn( $d ) => Documents::TYPE_PERSONNAGE === $d->type ) );
		$missing = array_diff( array_keys( $by_perso ), $covered );
		?>
		<div class="wrap">
			<h1 class="wp-heading-inline">Documents — <?php echo esc_html( get_the_title( $partie_id ) ); ?></h1>
			<a class="page-title-action" href="<?php echo esc_url( CastingPage::url( $partie_id ) ); ?>">Casting</a>
			<a class="page-title-action" href="<?php echo esc_url( get_edit_post_link( $partie_id ) ); ?>">Modifier la partie</a>
			<hr class="wp-header-end">
			<?php
			foreach ( array( 'mm_ok' => 'success', 'mm_err' => 'error' ) as $key => $type ) {
				if ( ! empty( $_GET[ $key ] ) ) {
					printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr( $type ), esc_html( sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) ) );
				}
			}
			if ( ! Partie::casting_publie( $partie_id ) ) {
				echo '<div class="notice notice-warning inline"><p>Le casting n\'est pas encore publié : les fiches personnage ne seront visibles par les joueureuses qu\'après sa publication.</p></div>';
			}
			if ( $missing ) {
				printf( '<div class="notice notice-info inline"><p>Fiche manquante pour : %s</p></div>', esc_html( implode( ', ', array_map( 'get_the_title', $missing ) ) ) );
			}
			?>

			<table class="widefat striped">
				<thead><tr><th>Document</th><th>Type</th><th>Pour</th><th>Disponibilité</th><th>Téléchargé par</th><th></th></tr></thead>
				<tbody>
				<?php if ( ! $docs ) : ?>
					<tr><td colspan="6">Aucun document pour l'instant.</td></tr>
				<?php endif; ?>
				<?php foreach ( $docs as $d ) : ?>
					<tr>
						<td><a href="<?php echo esc_url( Documents::url( (int) $d->id ) ); ?>"><strong><?php echo esc_html( $d->titre ); ?></strong></a><br><small><?php echo esc_html( $d->nom_original . ' · ' . size_format( (int) $d->taille ) ); ?></small></td>
						<td><?php echo esc_html( Documents::TYPES[ $d->type ] ?? $d->type ); ?></td>
						<td>
							<?php
							if ( Documents::TYPE_PERSONNAGE === $d->type ) {
								echo esc_html( get_the_title( (int) $d->personnage_id ) );
								echo isset( $by_perso[ (int) $d->personnage_id ] ) ? '<br><small>→ ' . esc_html( $by_perso[ (int) $d->personnage_id ] ) . '</small>' : '<br><small>(non attribué)</small>';
							} else {
								echo esc_html( Documents::destinataire( $d ) );
							}
							?>
						</td>
						<td>
							<?php
							if ( Documents::pour_mj( $d ) ) {
								echo '<em>Jamais distribué</em>';
							} elseif ( ! $d->distribue_le ) {
								echo '<em>Non distribué</em>';
							} else {
								echo esc_html( 'Distribué le ' . Util::format_datetime( $d->distribue_le, 'j M Y' ) );
								if ( $d->visible_a_partir && ! Documents::is_available( $d ) ) {
									echo '<br><small>' . esc_html( 'visible à partir du ' . Util::format_datetime( $d->visible_a_partir, 'j M Y H:i' ) ) . '</small>';
								}
							}
							?>
						</td>
						<td><?php echo esc_html( implode( ', ', array_map( array( Util::class, 'user_name' ), Documents::downloaders( (int) $d->id ) ) ) ?: '—' ); ?></td>
						<td><a class="button-link-delete" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=mm_doc_delete&doc=' . $d->id ), 'mm_doc_delete_' . $d->id ) ); ?>" onclick="return confirm('Supprimer ce document ?');">Supprimer</a></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>

			<?php if ( $pending ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:1em" onsubmit="return confirm('<?php echo esc_js( 'Distribuer les documents ?' . \MurderManager\Emails::si_actif( 'documents', ' Chaque joueureuse retenu·e recevra un e-mail.' ) ); ?>');">
					<?php wp_nonce_field( 'mm_doc_distribute_' . $partie_id ); ?>
					<input type="hidden" name="action" value="mm_doc_distribute">
					<input type="hidden" name="partie" value="<?php echo (int) $partie_id; ?>">
					<button class="button button-primary">Distribuer <?php echo (int) $pending; ?> document(s) aux joueureuses</button>
				</form>
			<?php endif; ?>

			<h2>Ajouter un document</h2>
			<form method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'mm_doc_upload_' . $partie_id ); ?>
				<input type="hidden" name="action" value="mm_doc_upload">
				<input type="hidden" name="partie" value="<?php echo (int) $partie_id; ?>">
				<table class="form-table">
					<tr><th><label for="mm-doc-type">Type</label></th><td>
						<select name="type" id="mm-doc-type">
							<?php foreach ( Documents::TYPES as $k => $label ) : ?><option value="<?php echo esc_attr( $k ); ?>"><?php echo esc_html( $label ); ?></option><?php endforeach; ?>
						</select>
					</td></tr>
					<tr><th><label for="mm-doc-perso">Personnage</label></th><td>
						<select name="personnage" id="mm-doc-perso">
							<option value="0">—</option>
							<?php foreach ( $persos as $pid ) : ?>
								<option value="<?php echo (int) $pid; ?>"><?php echo esc_html( get_the_title( $pid ) . ( isset( $by_perso[ $pid ] ) ? ' → ' . $by_perso[ $pid ] : '' ) ); ?></option>
							<?php endforeach; ?>
						</select>
						<p class="description">Uniquement pour une fiche personnage.</p>
					</td></tr>
					<tr><th><label for="mm-doc-titre">Titre</label></th><td><input type="text" name="titre" id="mm-doc-titre" class="regular-text" placeholder="ex. Fiche de Rose Dalmaine"></td></tr>
					<tr><th><label for="mm-doc-visible">Visible à partir du</label></th><td><input type="datetime-local" name="visible" id="mm-doc-visible"> <span class="description">optionnel, après distribution</span></td></tr>
					<tr><th><label for="mm-doc-file">Fichier</label></th><td><input type="file" name="fichier" id="mm-doc-file" required accept=".pdf,.doc,.docx,.odt,.txt,.md,.jpg,.jpeg,.png,.webp,.mp3,.zip"></td></tr>
				</table>
				<p><button class="button button-primary">Téléverser</button></p>
			</form>
		</div>
		<?php
	}

	private static function back( int $partie_id, $result, string $ok ): void {
		$arg = is_wp_error( $result ) ? array( 'mm_err' => $result->get_error_message() ) : array( 'mm_ok' => $ok );
		wp_safe_redirect( self::url( $partie_id, $arg ) );
		exit;
	}

	public static function handle_upload(): void {
		$partie_id = absint( $_POST['partie'] ?? 0 );
		check_admin_referer( 'mm_doc_upload_' . $partie_id );
		self::guard( $partie_id );
		$result = Documents::add(
			$partie_id,
			sanitize_key( $_POST['type'] ?? '' ),
			absint( $_POST['personnage'] ?? 0 ) ?: null,
			sanitize_text_field( wp_unslash( $_POST['titre'] ?? '' ) ),
			$_FILES['fichier'] ?? array(), // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- validé par ProtectedStorage
			Util::input_to_mysql( sanitize_text_field( wp_unslash( $_POST['visible'] ?? '' ) ) )
		);
		self::back( $partie_id, $result, 'Document ajouté (pas encore distribué).' );
	}

	public static function handle_delete(): void {
		$doc_id = absint( $_GET['doc'] ?? 0 );
		check_admin_referer( 'mm_doc_delete_' . $doc_id );
		$doc = Documents::get( $doc_id );
		if ( ! $doc ) {
			wp_die( 'Document introuvable.' );
		}
		self::guard( (int) $doc->partie_id );
		Documents::delete( $doc_id );
		self::back( (int) $doc->partie_id, true, 'Document supprimé.' );
	}

	public static function handle_distribute(): void {
		$partie_id = absint( $_POST['partie'] ?? 0 );
		check_admin_referer( 'mm_doc_distribute_' . $partie_id );
		self::guard( $partie_id );
		$n = Documents::distribute( $partie_id );
		self::back( $partie_id, true, sprintf( '%d document(s) distribué(s)' . \MurderManager\Emails::si_actif( 'documents', ', les joueureuses ont été prévenu·es' ) . '.', $n ) );
	}

	public static function notify( int $partie_id, int $n ): void {
		if ( ! $n ) {
			return;
		}
		foreach ( Repository::for_partie( $partie_id, array( Repository::STATUT_RETENU ) ) as $c ) {
			if ( ! $c->user_id ) {
				continue;
			}
			\MurderManager\Emails::envoyer(
				'documents',
				(int) $c->user_id,
				array( 'partie' => get_the_title( $partie_id ) ),
				Mail::link( Pages::espace_url( $partie_id ), 'Ouvrir mon espace' )
			);
		}
	}
}

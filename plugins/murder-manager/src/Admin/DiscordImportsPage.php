<?php
namespace MurderManager\Admin;

use MurderManager\Discord\Importer;
use MurderManager\PostTypes\Scenario;
use MurderManager\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Écran « Imports Discord » : relecture des annonces trouvées sur Discord avant création des parties.
 */
final class DiscordImportsPage {

	public const SLUG = 'mm-discord-imports';

	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ), 15 );
		add_action( 'admin_post_mm_import_convert', array( self::class, 'handle_convert' ) );
		add_action( 'admin_post_mm_import_ignore', array( self::class, 'handle_ignore' ) );
		add_action( 'mm_dashboard_top', array( self::class, 'dashboard_notice' ) );
	}

	public static function menu(): void {
		$count = count( Importer::pending() );
		$label = 'Imports Discord' . ( $count ? ' <span class="awaiting-mod">' . (int) $count . '</span>' : '' );
		add_submenu_page( Menu::SLUG, 'Imports Discord', $label, 'mm_organize', self::SLUG, array( self::class, 'render' ) );
	}

	public static function url( array $args = array() ): string {
		return add_query_arg( array_merge( array( 'page' => self::SLUG ), $args ), admin_url( 'admin.php' ) );
	}

	public static function dashboard_notice(): void {
		$count = count( Importer::pending() );
		if ( $count ) {
			printf( '<div class="notice notice-info inline"><p>%d annonce(s) trouvée(s) sur Discord attendent votre relecture. <a href="%s">Voir les imports</a></p></div>', (int) $count, esc_url( self::url() ) );
		}
	}

	public static function render(): void {
		$imports   = Importer::pending();
		$scenarios = get_posts( array( 'post_type' => Scenario::TYPE, 'posts_per_page' => -1, 'orderby' => 'title', 'order' => 'ASC' ) );
		$mjs       = get_users( array( 'capability' => 'mm_organize', 'orderby' => 'display_name' ) );
		?>
		<div class="wrap">
			<h1>Imports Discord</h1>
			<?php
			foreach ( array( 'mm_ok' => 'success', 'mm_err' => 'error' ) as $key => $type ) {
				if ( ! empty( $_GET[ $key ] ) ) {
					printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr( $type ), esc_html( sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) ) );
				}
			}
			?>
			<p>Les messages du salon Discord qui ressemblent à une annonce de partie apparaissent ici. Vérifiez les informations devinées, puis créez la partie : les réactions déjà posées sur le message deviennent des candidatures (ou des participations si la partie est passée).</p>
			<?php if ( ! $imports ) : ?>
				<p><em>Rien à relire.</em> <?php if ( current_user_can( 'mm_manage_all' ) ) : ?><a href="<?php echo esc_url( admin_url( 'admin.php?page=' . SettingsPage::SLUG ) ); ?>">Réglages Discord</a><?php endif; ?></p>
			<?php endif; ?>

			<?php foreach ( $imports as $imp ) : ?>
				<?php
				$d     = json_decode( (string) $imp->donnees_json, true ) ?: array();
				$dates = (array) ( $d['dates'] ?? array() );
				$mj    = Importer::user_for_discord( $imp->auteur_discord_id );
				?>
				<div class="postbox" style="padding:12px 16px;margin-top:16px">
					<h2 style="margin-top:0">Message de <?php echo esc_html( $imp->auteur_nom ); ?> — <?php echo esc_html( Util::format_datetime( $imp->poste_le, 'j M Y H:i' ) ); ?></h2>
					<div style="display:grid;grid-template-columns:1fr 1fr;gap:20px">
						<blockquote style="white-space:pre-wrap;background:#f6f7f7;padding:10px;margin:0;border-left:4px solid #5865f2;max-height:320px;overflow:auto"><?php echo esc_html( $imp->contenu ); ?></blockquote>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<?php wp_nonce_field( 'mm_import_' . $imp->id ); ?>
							<input type="hidden" name="action" value="mm_import_convert">
							<input type="hidden" name="import" value="<?php echo (int) $imp->id; ?>">
							<p><label>Scénario<br>
								<select name="scenario_id" required>
									<option value="">— Choisir —</option>
									<?php foreach ( $scenarios as $s ) : ?>
										<option value="<?php echo (int) $s->ID; ?>" <?php selected( (int) ( $d['scenario_id'] ?? 0 ), $s->ID ); ?>><?php echo esc_html( get_the_title( $s ) ); ?></option>
									<?php endforeach; ?>
								</select></label>
								<a href="<?php echo esc_url( admin_url( 'post-new.php?post_type=' . Scenario::TYPE ) ); ?>" target="_blank">+ nouveau scénario</a>
							</p>
							<p><label>Titre<br><input type="text" name="titre" class="widefat" value="<?php echo esc_attr( (string) ( $d['titre'] ?? '' ) ); ?>"></label></p>
							<p>Dates<br>
								<?php foreach ( array_pad( $dates, max( 1, count( $dates ) ) + 1, '' ) as $date ) : ?>
									<input type="datetime-local" name="dates[]" value="<?php echo esc_attr( Util::mysql_to_input( $date ) ); ?>"><br>
								<?php endforeach; ?>
								<span class="description">Une seule date = date fixée. Date passée = partie jouée (historique).</span>
							</p>
							<p><label>Lieu<br><input type="text" name="lieu" class="widefat" value="<?php echo esc_attr( (string) ( $d['lieu'] ?? '' ) ); ?>"></label></p>
							<p><label>Places <input type="number" name="places" min="0" class="small-text" value="<?php echo (int) ( $d['places'] ?? 0 ) ?: ''; ?>"></label></p>
							<p><label>MJ<br>
								<select name="mj_id">
									<?php foreach ( $mjs as $u ) : ?>
										<option value="<?php echo (int) $u->ID; ?>" <?php selected( $mj ?: get_current_user_id(), $u->ID ); ?>><?php echo esc_html( $u->display_name ); ?></option>
									<?php endforeach; ?>
								</select></label>
								<?php if ( ! $mj ) : ?><br><span class="description">L'auteur Discord n'a pas encore relié son compte au site.</span><?php endif; ?>
							</p>
							<p>
								<button class="button button-primary">Créer la partie</button>
								<a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=mm_import_ignore&import=' . $imp->id ), 'mm_import_ignore_' . $imp->id ) ); ?>">Ignorer</a>
							</p>
						</form>
					</div>
				</div>
			<?php endforeach; ?>
		</div>
		<?php
	}

	public static function handle_convert(): void {
		$id = absint( $_POST['import'] ?? 0 );
		check_admin_referer( 'mm_import_' . $id );
		if ( ! current_user_can( 'mm_organize' ) ) {
			wp_die( 'Accès refusé.', 'Accès refusé', array( 'response' => 403 ) );
		}
		$mj = absint( $_POST['mj_id'] ?? 0 );
		if ( ! current_user_can( 'mm_manage_all' ) ) {
			$mj = get_current_user_id(); // Un MJ ne crée des parties que pour lui-même.
		}
		$result = Importer::convert(
			$id,
			array(
				'scenario_id' => absint( $_POST['scenario_id'] ?? 0 ),
				'titre'       => sanitize_text_field( wp_unslash( $_POST['titre'] ?? '' ) ),
				'dates'       => array_map( static fn( $v ) => Util::input_to_mysql( sanitize_text_field( $v ) ), (array) wp_unslash( $_POST['dates'] ?? array() ) ),
				'lieu'        => sanitize_text_field( wp_unslash( $_POST['lieu'] ?? '' ) ),
				'places'      => absint( $_POST['places'] ?? 0 ),
				'mj_id'       => $mj,
			)
		);
		if ( is_wp_error( $result ) ) {
			wp_safe_redirect( self::url( array( 'mm_err' => $result->get_error_message() ) ) );
		} else {
			wp_safe_redirect( admin_url( 'post.php?action=edit&post=' . $result ) );
		}
		exit;
	}

	public static function handle_ignore(): void {
		$id = absint( $_GET['import'] ?? 0 );
		check_admin_referer( 'mm_import_ignore_' . $id );
		if ( ! current_user_can( 'mm_organize' ) ) {
			wp_die( 'Accès refusé.', 'Accès refusé', array( 'response' => 403 ) );
		}
		Importer::set_status( $id, Importer::STATUT_IGNORE );
		wp_safe_redirect( self::url( array( 'mm_ok' => 'Message ignoré.' ) ) );
		exit;
	}
}

<?php
namespace MurderManager\Admin;

use MurderManager\Discord\Importer;
use MurderManager\PostTypes\Scenario;
use MurderManager\Roles;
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
		add_action( 'admin_post_mm_import_ignore_all', array( self::class, 'handle_ignore_all' ) );
	}

	public static function menu(): void {
		$count = Importer::count_pending();
		$label = 'Imports Discord' . ( $count ? ' <span class="awaiting-mod">' . (int) $count . '</span>' : '' );
		add_submenu_page( Menu::SLUG, 'Imports Discord', $label, 'mm_organize', self::SLUG, array( self::class, 'render' ) );
	}

	public static function url( array $args = array() ): string {
		return add_query_arg( array_merge( array( 'page' => self::SLUG ), $args ), admin_url( 'admin.php' ) );
	}

	/** Section du bloc « À traiter ». */
	public static function section_a_relire(): void {
		echo '<p>Des messages du salon Discord ressemblent à des annonces de partie : vérifiez ce qui a été deviné, puis créez la partie ou ignorez le message.</p>';
		printf( '<p><a class="button button-primary" href="%s">Relire les annonces</a></p>', esc_url( self::url() ) );
	}

	public static function render(): void {
		$total     = Importer::count_pending();
		$pages     = max( 1, (int) ceil( $total / Importer::PAR_PAGE ) );
		$page      = min( $pages, max( 1, absint( $_GET['paged'] ?? 1 ) ) ); // phpcs:ignore WordPress.Security.NonceVerification
		$imports   = Importer::pending( null, Importer::PAR_PAGE, ( $page - 1 ) * Importer::PAR_PAGE );
		$pagination = paginate_links(
			array(
				'base'    => add_query_arg( 'paged', '%#%', self::url() ),
				'format'  => '',
				'current' => $page,
				'total'   => $pages,
			)
		);
		$scenarios = Scenario::all();
		$mjs       = get_users( array( 'orderby' => 'display_name' ) );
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
			<?php else : ?>
				<p><strong><?php echo (int) $total; ?> annonce(s) à relire</strong><?php echo $pages > 1 ? esc_html( sprintf( ', page %d sur %d', $page, $pages ) ) : ''; ?>.</p>
				<?php self::form_ignore_all(); ?>
				<?php if ( $pagination ) : ?><div class="tablenav"><div class="tablenav-pages"><?php echo wp_kses_post( $pagination ); ?></div></div><?php endif; ?>
			<?php endif; ?>

			<?php foreach ( $imports as $imp ) : ?>
				<?php
				$d     = json_decode( (string) $imp->donnees_json, true ) ?: array();
				$dates = (array) ( $d['dates'] ?? array() );
				$auteur = Importer::user_for_discord( $imp->auteur_discord_id );
				$mj     = $auteur && Roles::can_propose( $auteur ) ? $auteur : 0;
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
								<?php if ( ! $auteur ) : ?><br><span class="description">L'auteur·ice Discord n'a pas encore relié son compte au site.</span><?php endif; ?>
								<?php if ( $auteur && ! $mj ) : ?><br><span class="description"><strong><?php echo esc_html( get_userdata( $auteur )->display_name ); ?></strong> n'est pas adhérent·e : il ou elle ne peut pas être MJ d'une partie à venir. Choisissez un·e autre MJ (une partie déjà jouée peut garder son auteur·ice).</span><?php endif; ?>
							</p>
							<p>
								<button class="button button-primary">Créer la partie</button>
								<a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=mm_import_ignore&import=' . $imp->id ), 'mm_import_ignore_' . $imp->id ) ); ?>">Ignorer</a>
							</p>
						</form>
					</div>
				</div>
			<?php endforeach; ?>
			<?php if ( $pagination ) : ?><div class="tablenav"><div class="tablenav-pages"><?php echo wp_kses_post( $pagination ); ?></div></div><?php endif; ?>
		</div>
		<?php
	}

	/** Formulaire pour ignorer d'un coup les annonces (toutes, ou celles postées avant une date). */
	private static function form_ignore_all(): void {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="mm-ignore-all" style="margin:8px 0" onsubmit="return confirm('Ignorer ces annonces ? Elles ne seront plus proposées.');">
			<?php wp_nonce_field( 'mm_import_ignore_all' ); ?>
			<input type="hidden" name="action" value="mm_import_ignore_all">
			<label>Ignorer les annonces postées avant le <input type="date" name="avant"></label>
			<button class="button">Ignorer</button>
			<span class="description">Date vide : toutes les annonces à relire.</span>
		</form>
		<?php
	}

	public static function handle_ignore_all(): void {
		check_admin_referer( 'mm_import_ignore_all' );
		if ( ! current_user_can( 'mm_organize' ) ) {
			wp_die( 'Accès refusé.', 'Accès refusé', array( 'response' => 403 ) );
		}
		$n = Importer::ignore_all( get_current_user_id(), Importer::date_avant( sanitize_text_field( wp_unslash( $_POST['avant'] ?? '' ) ) ) );
		wp_safe_redirect( self::url( array( 'mm_ok' => sprintf( '%d annonce(s) ignorée(s).', $n ) ) ) );
		exit;
	}

	public static function handle_convert(): void {
		$id = absint( $_POST['import'] ?? 0 );
		check_admin_referer( 'mm_import_' . $id );
		if ( ! current_user_can( 'mm_organize' ) ) {
			wp_die( 'Accès refusé.', 'Accès refusé', array( 'response' => 403 ) );
		}
		$mj = absint( $_POST['mj_id'] ?? 0 );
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

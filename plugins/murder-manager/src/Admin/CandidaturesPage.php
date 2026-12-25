<?php
namespace MurderManager\Admin;

use MurderManager\PostTypes\Partie;
use MurderManager\Recruitment\Repository;
use MurderManager\Recruitment\Service;
use MurderManager\Roles;
use MurderManager\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Écran MJ : tableau des candidats × dates proposées, choix de la date, sélection des joueurs.
 */
final class CandidaturesPage {

	public const SLUG = 'mm-candidatures';

	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_post_mm_fix_date', array( self::class, 'handle_fix_date' ) );
		add_action( 'admin_post_mm_cand_status', array( self::class, 'handle_status' ) );
		add_action( 'admin_post_mm_cand_add', array( self::class, 'handle_add' ) );
	}

	public static function menu(): void {
		// Page cachée du menu (accessible depuis la liste des parties) : enregistrée puis retirée du menu.
		add_submenu_page( Menu::SLUG, 'Candidatures', 'Candidatures', 'mm_organize', self::SLUG, array( self::class, 'render' ) );
		add_action( 'admin_head', static fn() => remove_submenu_page( Menu::SLUG, self::SLUG ) );
	}

	public static function url( int $partie_id, array $args = array() ): string {
		return add_query_arg( array_merge( array( 'page' => self::SLUG, 'partie' => $partie_id ), $args ), admin_url( 'admin.php' ) );
	}

	private static function guard( int $partie_id ): void {
		if ( ! $partie_id || Partie::TYPE !== get_post_type( $partie_id ) ) {
			wp_die( 'Partie introuvable.' );
		}
		if ( ! Roles::can_manage_partie( get_current_user_id(), $partie_id ) ) {
			wp_die( 'Vous n\'êtes pas MJ de cette partie.', 'Accès refusé', array( 'response' => 403 ) );
		}
	}

	public static function render(): void {
		$partie_id = absint( $_GET['partie'] ?? 0 );
		self::guard( $partie_id );

		$dates    = Partie::dates( $partie_id );
		$totals   = Repository::dispo_totals( $partie_id );
		$best     = Repository::best_date( $partie_id );
		$retenue  = (int) get_post_meta( $partie_id, 'date_retenue_id', true );
		$cands    = Service::pour_mj( $partie_id );
		$places   = Partie::places_max( $partie_id );
		$retenus  = Repository::count( $partie_id, Repository::STATUT_RETENU );
		?>
		<div class="wrap mm-candidatures">
			<h1 class="wp-heading-inline">Candidatures — <?php echo esc_html( get_the_title( $partie_id ) ); ?></h1>
			<a class="page-title-action" href="<?php echo esc_url( get_edit_post_link( $partie_id ) ); ?>">Modifier la partie</a>
			<a class="page-title-action" href="<?php echo esc_url( get_permalink( $partie_id ) ); ?>">Voir la page</a>
			<hr class="wp-header-end">
			<?php self::notices(); ?>

			<p>
				<span class="mm-badge mm-statut-<?php echo esc_attr( Partie::statut( $partie_id ) ); ?>"><?php echo esc_html( Partie::statut_label( $partie_id ) ); ?></span>
				&nbsp; <strong><?php echo (int) $retenus; ?> / <?php echo (int) $places; ?></strong> places attribuées
				<?php if ( Partie::reservee_adherents( $partie_id ) ) : ?>&nbsp;· réservée aux adhérent·es<?php endif; ?>
			</p>

			<?php if ( ! $dates ) : ?>
				<div class="notice notice-warning inline"><p>Aucune date proposée : ajoutez-en dans l'écran de la partie.</p></div>
			<?php endif; ?>

			<table class="widefat mm-dispo-grid">
				<thead>
					<tr>
						<th>Joueur</th>
						<th>Statut</th>
						<?php foreach ( $dates as $d ) : ?>
							<th class="mm-date-col<?php echo (int) $d->id === $retenue ? ' mm-retenue' : ( (int) $d->id === $best && ! $retenue ? ' mm-best' : '' ); ?>">
								<?php echo esc_html( Util::format_datetime( $d->debut, 'D j M' ) ); ?><br>
								<small><?php echo esc_html( Util::format_datetime( $d->debut, 'H\hi' ) ); ?></small>
							</th>
						<?php endforeach; ?>
						<th>Infos</th>
						<th>Actions</th>
					</tr>
				</thead>
				<tbody>
				<?php if ( ! $cands ) : ?>
					<tr><td colspan="<?php echo 4 + count( $dates ); ?>">Aucune candidature pour l'instant.</td></tr>
				<?php endif; ?>
				<?php foreach ( $cands as $c ) : ?>
					<?php $dispos = Repository::dispos( (int) $c->id ); ?>
					<tr class="mm-cand mm-cand-<?php echo esc_attr( $c->statut ); ?>">
						<td>
							<strong><?php echo esc_html( Repository::display_name( $c ) ); ?></strong>
							<?php if ( 'discord' === $c->source ) : ?><span class="mm-tag">Discord</span><?php endif; ?>
						</td>
						<td><?php echo esc_html( Repository::STATUTS[ $c->statut ] ?? $c->statut ); ?></td>
						<?php foreach ( $dates as $d ) : ?>
							<?php $r = $dispos[ (int) $d->id ] ?? ''; ?>
							<td class="mm-dispo mm-dispo-<?php echo esc_attr( $r ?: 'vide' ); ?>"><?php echo esc_html( $r ? Repository::DISPOS[ $r ] : '?' ); ?></td>
						<?php endforeach; ?>
						<td class="mm-infos">
							<?php
							echo wp_kses_post( implode( '<br>', Service::infos( $c ) ) );
							?>
						</td>
						<td class="mm-actions">
							<?php
							foreach ( Service::actions_possibles( $c ) as $statut => $label ) {
								printf(
									'<a class="button button-small" href="%s">%s</a> ',
									esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=mm_cand_status&cand=' . $c->id . '&statut=' . $statut ), 'mm_cand_status_' . $c->id ) ),
									esc_html( $label )
								);
							}
							?>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
				<?php if ( $dates ) : ?>
				<tfoot>
					<tr>
						<th colspan="2">Total oui / peut-être</th>
						<?php foreach ( $dates as $d ) : ?>
							<?php $t = $totals[ (int) $d->id ]; ?>
							<th class="mm-date-col<?php echo (int) $d->id === $retenue ? ' mm-retenue' : ( (int) $d->id === $best && ! $retenue ? ' mm-best' : '' ); ?>">
								<strong><?php echo (int) $t['oui']; ?></strong> / <?php echo (int) $t['peut_etre']; ?>
							</th>
						<?php endforeach; ?>
						<th colspan="2"></th>
					</tr>
					<tr>
						<th colspan="2"></th>
						<?php foreach ( $dates as $d ) : ?>
							<th class="mm-date-col">
								<?php if ( (int) $d->id === $retenue ) : ?>
									<strong>✔ Date retenue</strong>
								<?php else : ?>
									<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm('<?php echo esc_js( 'Fixer cette date ? Les candidat·es indisponibles passeront en liste d\'attente' . \MurderManager\Emails::si_actif( 'date_fixee', ' et tout le monde sera prévenu' ) . '.' ); ?>');">
										<?php wp_nonce_field( 'mm_fix_date_' . $partie_id ); ?>
										<input type="hidden" name="action" value="mm_fix_date">
										<input type="hidden" name="partie" value="<?php echo (int) $partie_id; ?>">
										<input type="hidden" name="date" value="<?php echo (int) $d->id; ?>">
										<button class="button <?php echo (int) $d->id === $best ? 'button-primary' : ''; ?>">Fixer cette date</button>
									</form>
								<?php endif; ?>
							</th>
						<?php endforeach; ?>
						<th colspan="2"></th>
					</tr>
				</tfoot>
				<?php endif; ?>
			</table>

			<h2>Ajouter un·e joueureuse manuellement</h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="mm-inline-form">
				<?php wp_nonce_field( 'mm_cand_add_' . $partie_id ); ?>
				<input type="hidden" name="action" value="mm_cand_add">
				<input type="hidden" name="partie" value="<?php echo (int) $partie_id; ?>">
				<?php
				wp_dropdown_users(
					array(
						'name'             => 'user',
						'show_option_none' => '— Choisir un membre —',
						'orderby'          => 'display_name',
					)
				);
				?>
				<label><input type="checkbox" name="retenir" value="1" checked> retenir directement</label>
				<button class="button">Ajouter</button>
			</form>
		</div>
		<?php
	}

	private static function notices(): void {
		if ( ! empty( $_GET['mm_ok'] ) ) {
			printf( '<div class="notice notice-success is-dismissible"><p>%s</p></div>', esc_html( sanitize_text_field( wp_unslash( $_GET['mm_ok'] ) ) ) );
		}
		if ( ! empty( $_GET['mm_err'] ) ) {
			printf( '<div class="notice notice-error is-dismissible"><p>%s</p></div>', esc_html( sanitize_text_field( wp_unslash( $_GET['mm_err'] ) ) ) );
		}
	}

	private static function back( int $partie_id, $result, string $ok ): void {
		$arg = is_wp_error( $result ) ? array( 'mm_err' => $result->get_error_message() ) : array( 'mm_ok' => $ok );
		wp_safe_redirect( self::url( $partie_id, $arg ) );
		exit;
	}

	public static function handle_fix_date(): void {
		$partie_id = absint( $_POST['partie'] ?? 0 );
		check_admin_referer( 'mm_fix_date_' . $partie_id );
		self::guard( $partie_id );
		self::back( $partie_id, Service::fix_date( $partie_id, absint( $_POST['date'] ?? 0 ) ), 'Date fixée' . \MurderManager\Emails::si_actif( 'date_fixee', ', les candidat·es ont été prévenu·es' ) . '.' );
	}

	public static function handle_status(): void {
		$cand_id = absint( $_GET['cand'] ?? 0 );
		check_admin_referer( 'mm_cand_status_' . $cand_id );
		$c = Repository::get( $cand_id );
		if ( ! $c ) {
			wp_die( 'Candidature introuvable.' );
		}
		self::guard( (int) $c->partie_id );
		self::back( (int) $c->partie_id, Service::set_status( $cand_id, sanitize_key( $_GET['statut'] ?? '' ) ), 'Statut mis à jour.' );
	}

	public static function handle_add(): void {
		$partie_id = absint( $_POST['partie'] ?? 0 );
		check_admin_referer( 'mm_cand_add_' . $partie_id );
		self::guard( $partie_id );
		self::back( $partie_id, Service::add_player( $partie_id, absint( $_POST['user'] ?? 0 ), ! empty( $_POST['retenir'] ) ), 'Joueureuse ajouté·e.' );
	}
}

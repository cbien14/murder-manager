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
		$cands    = Repository::for_partie( $partie_id );
		$scenario = Partie::scenario_id( $partie_id );
		$places   = Partie::places_max( $partie_id );
		$retenus  = Repository::count( $partie_id, Repository::STATUT_RETENU );

		// Ordre d'affichage : retenus, candidats, attente, puis le reste.
		$order = array_flip( array( Repository::STATUT_RETENU, Repository::STATUT_CANDIDAT, Repository::STATUT_ATTENTE, Repository::STATUT_REFUSE, Repository::STATUT_DESISTE ) );
		usort( $cands, static fn( $a, $b ) => ( $order[ $a->statut ] ?? 9 ) <=> ( $order[ $b->statut ] ?? 9 ) ?: strcmp( $a->created_at, $b->created_at ) );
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
					<?php
					$dispos = Repository::dispos( (int) $c->id );
					$actif  = in_array( $c->statut, Repository::ACTIFS, true );
					?>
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
							$infos = array();
							if ( $c->user_id && $scenario && Repository::has_played_scenario( (int) $c->user_id, $scenario, $partie_id ) ) {
								$infos[] = '<span class="mm-warn">⚠ a déjà joué ce scénario</span>';
							}
							if ( $c->user_id && Partie::reservee_adherents( $partie_id ) && ! \MurderManager\Membership::is_adherent( (int) $c->user_id ) ) {
								$infos[] = '<span class="mm-warn">non adhérent·e</span>';
							}
							if ( $c->commentaire ) {
								$infos[] = '<em>« ' . esc_html( $c->commentaire ) . ' »</em>';
							}
							/**
							 * Infos supplémentaires affichées pour une candidature (HTML).
							 */
							$infos = apply_filters( 'mm_candidature_admin_infos', $infos, $c );
							echo wp_kses_post( implode( '<br>', $infos ) );
							?>
						</td>
						<td class="mm-actions">
							<?php
							$buttons = array();
							if ( Repository::STATUT_RETENU !== $c->statut && $actif ) {
								$buttons[ Repository::STATUT_RETENU ] = 'Retenir';
							}
							if ( Repository::STATUT_ATTENTE !== $c->statut && $actif ) {
								$buttons[ Repository::STATUT_ATTENTE ] = 'Attente';
							}
							if ( $actif ) {
								$buttons[ Repository::STATUT_REFUSE ] = 'Refuser';
							} else {
								$buttons[ Repository::STATUT_CANDIDAT ] = 'Réintégrer';
							}
							foreach ( $buttons as $statut => $label ) {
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
									<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm('Fixer cette date ? Les candidats indisponibles passeront en liste d\'attente et tout le monde sera prévenu.');">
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

			<h2>Ajouter un joueur manuellement</h2>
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
		self::back( $partie_id, Service::fix_date( $partie_id, absint( $_POST['date'] ?? 0 ) ), 'Date fixée, les candidats ont été prévenus.' );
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
		$user_id = absint( $_POST['user'] ?? 0 );
		if ( ! $user_id || ! get_userdata( $user_id ) ) {
			self::back( $partie_id, new \WP_Error( 'mm', 'Choisissez un membre.' ), '' );
		}
		$c  = Repository::find( $partie_id, $user_id );
		$id = $c ? (int) $c->id : Repository::insert( array( 'partie_id' => $partie_id, 'user_id' => $user_id, 'source' => 'mj' ) );
		if ( $c && ! in_array( $c->statut, Repository::ACTIFS, true ) ) {
			Repository::update( $id, array( 'statut' => Repository::STATUT_CANDIDAT ) );
		}
		$result = ! empty( $_POST['retenir'] ) ? Service::set_status( $id, Repository::STATUT_RETENU ) : true;
		self::back( $partie_id, $result, 'Joueur ajouté.' );
	}
}

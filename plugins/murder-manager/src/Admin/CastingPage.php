<?php
namespace MurderManager\Admin;

use MurderManager\Casting\Service as Casting;
use MurderManager\Forms\FormSchema;
use MurderManager\Forms\Questionnaire;
use MurderManager\Forms\Validator;
use MurderManager\PostTypes\Partie;
use MurderManager\Recruitment\Repository;
use MurderManager\Roles;

defined( 'ABSPATH' ) || exit;

/**
 * Écran MJ « Casting » : réponses aux questionnaires, vœux, attribution des personnages.
 */
final class CastingPage {

	public const SLUG = 'mm-casting';

	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_post_mm_casting_save', array( self::class, 'handle_save' ) );
		add_action( 'admin_post_mm_questionnaire_remind', array( self::class, 'handle_remind' ) );
		add_filter( 'mm_partie_toolbar_links', array( self::class, 'toolbar' ), 10, 2 );
		add_filter( 'mm_dashboard_card_links', array( self::class, 'card_link' ), 10, 2 );
		add_filter( 'mm_candidature_admin_infos', array( self::class, 'candidature_infos' ), 10, 2 );
	}

	public static function menu(): void {
		add_submenu_page( Menu::SLUG, 'Casting', 'Casting', 'mm_organize', self::SLUG, array( self::class, 'render' ) );
		add_action( 'admin_head', static fn() => remove_submenu_page( Menu::SLUG, self::SLUG ) );
	}

	public static function url( int $partie_id, array $args = array() ): string {
		return add_query_arg( array_merge( array( 'page' => self::SLUG, 'partie' => $partie_id ), $args ), admin_url( 'admin.php' ) );
	}

	public static function toolbar( array $links, int $partie_id ): array {
		$links[ self::url( $partie_id ) ] = 'Casting';
		return $links;
	}

	public static function card_link( string $html, int $partie_id ): string {
		return $html . sprintf( ' <a class="button button-small" href="%s">Casting</a>', esc_url( self::url( $partie_id ) ) );
	}

	/** Résumé des vœux dans l'écran Candidatures. */
	public static function candidature_infos( array $infos, object $c ): array {
		$v = Casting::voeux( (int) $c->partie_id, (int) $c->id );
		if ( $v['choix'] ) {
			$infos[] = 'Vœux : ' . esc_html( implode( ', ', array_map( 'get_the_title', $v['choix'] ) ) );
		}
		return $infos;
	}

	public static function render(): void {
		$partie_id = absint( $_GET['partie'] ?? 0 );
		if ( ! $partie_id || ! Roles::can_manage_partie( get_current_user_id(), $partie_id ) ) {
			wp_die( 'Accès refusé.', 'Accès refusé', array( 'response' => 403 ) );
		}
		$retenus = Repository::for_partie( $partie_id, array( Repository::STATUT_RETENU ) );
		$persos  = Casting::personnages( $partie_id );
		$schema  = FormSchema::for_partie( $partie_id );
		$suggest = ! empty( $_GET['suggest'] ) ? Casting::suggest( $partie_id ) : null;
		$publie  = Partie::casting_publie( $partie_id );

		$assigned = array();
		foreach ( $retenus as $c ) {
			$pid = $suggest ? ( $suggest[ (int) $c->id ] ?? 0 ) : (int) $c->personnage_id;
			if ( $pid ) {
				$assigned[] = $pid;
			}
		}
		$libres = array_diff( $persos, $assigned );
		?>
		<div class="wrap mm-casting">
			<h1 class="wp-heading-inline">Casting — <?php echo esc_html( get_the_title( $partie_id ) ); ?></h1>
			<a class="page-title-action" href="<?php echo esc_url( CandidaturesPage::url( $partie_id ) ); ?>">Candidatures</a>
			<a class="page-title-action" href="<?php echo esc_url( get_edit_post_link( $partie_id ) ); ?>">Modifier la partie</a>
			<hr class="wp-header-end">
			<?php
			foreach ( array( 'mm_ok' => 'success', 'mm_err' => 'error' ) as $key => $type ) {
				if ( ! empty( $_GET[ $key ] ) ) {
					printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr( $type ), esc_html( sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) ) );
				}
			}
			?>
			<p>
				<?php echo count( $retenus ); ?> joueur(s) retenu(s) · <?php echo count( $persos ); ?> personnage(s) dans le scénario.
				<?php if ( $publie ) : ?><span class="mm-badge mm-statut-casting">Casting publié</span><?php endif; ?>
			</p>
			<?php
			$sans_reponse = array_filter( $retenus, static fn( $c ) => ! Questionnaire::is_filled( (int) $c->id ) );
			if ( $sans_reponse && ! $publie ) :
				?>
				<div class="notice notice-warning inline"><p>
					<?php echo (int) count( $sans_reponse ); ?> joueur(s) retenu(s) n'ont pas encore rempli le questionnaire de casting.
					<a class="button button-small" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=mm_questionnaire_remind&partie=' . $partie_id ), 'mm_remind_' . $partie_id ) ); ?>">Leur envoyer un rappel</a>
				</p></div>
			<?php endif; ?>
			<?php if ( $suggest ) : ?>
				<div class="notice notice-info inline"><p>Proposition automatique affichée d'après les vœux : vérifiez puis enregistrez.</p></div>
			<?php endif; ?>

			<?php if ( ! $retenus ) : ?>
				<p>Retenez d'abord des joueurs dans l'écran <a href="<?php echo esc_url( CandidaturesPage::url( $partie_id ) ); ?>">Candidatures</a>.</p>
			<?php else : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'mm_casting_' . $partie_id ); ?>
				<input type="hidden" name="action" value="mm_casting_save">
				<input type="hidden" name="partie" value="<?php echo (int) $partie_id; ?>">
				<table class="widefat striped">
					<thead><tr><th style="width:18%">Joueur</th><th style="width:22%">Personnage</th><th>Vœux</th><th>Réponses au questionnaire</th></tr></thead>
					<tbody>
					<?php foreach ( $retenus as $c ) : ?>
						<?php
						$voeux   = Casting::voeux( $partie_id, (int) $c->id );
						$current = $suggest ? ( $suggest[ (int) $c->id ] ?? 0 ) : (int) $c->personnage_id;
						$resp    = FormSchema::responses( (int) $c->id );
						?>
						<tr>
							<td>
								<strong><?php echo esc_html( Repository::display_name( $c ) ); ?></strong>
								<?php if ( ! Questionnaire::is_filled( (int) $c->id ) ) : ?><br><span class="mm-warn">questionnaire non rempli</span><?php endif; ?>
							</td>
							<td>
								<select name="cast[<?php echo (int) $c->id; ?>]" class="mm-cast-select">
									<option value="0">— Aucun —</option>
									<?php foreach ( $persos as $pid ) : ?>
										<?php
										$rang  = Casting::rang( $voeux, $pid );
										$label = get_the_title( $pid ) . ( is_int( $rang ) ? " (vœu n°$rang)" : ( 'evite' === $rang ? ' (à éviter !)' : '' ) );
										?>
										<option value="<?php echo (int) $pid; ?>" <?php selected( $current, $pid ); ?>><?php echo esc_html( $label ); ?></option>
									<?php endforeach; ?>
								</select>
								<?php
								$rang = $current ? Casting::rang( $voeux, $current ) : null;
								if ( is_int( $rang ) ) {
									printf( '<br><span class="mm-voeu-%d">✔ vœu n°%d</span>', min( 3, $rang ), (int) $rang );
								} elseif ( 'evite' === $rang ) {
									echo '<br><span class="mm-voeu-evite">⚠ personnage à éviter</span>';
								}
								?>
							</td>
							<td>
								<?php if ( $voeux['choix'] ) : ?>
									<ol style="margin:0 0 0 1.2em"><?php foreach ( $voeux['choix'] as $pid ) : ?><li><?php echo esc_html( get_the_title( $pid ) ); ?></li><?php endforeach; ?></ol>
								<?php else : ?>—<?php endif; ?>
								<?php if ( $voeux['eviter'] ) : ?>
									<p class="mm-voeu-evite">Éviter : <?php echo esc_html( implode( ', ', array_map( 'get_the_title', $voeux['eviter'] ) ) ); ?></p>
								<?php endif; ?>
							</td>
							<td>
								<dl class="mm-reponses">
								<?php foreach ( $schema as $f ) : ?>
									<?php
									if ( 'voeux' === $f['type'] ) {
										continue;
									}
									?>
									<dt><?php echo esc_html( $f['label'] ); ?></dt>
									<dd><?php echo esc_html( Validator::format( $f, $resp[ $f['id'] ] ?? null ) ); ?></dd>
								<?php endforeach; ?>
								<?php if ( $c->commentaire ) : ?>
									<dt>Commentaire</dt><dd><?php echo esc_html( $c->commentaire ); ?></dd>
								<?php endif; ?>
								</dl>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
				<?php if ( $libres ) : ?>
					<p><strong>Personnages non attribués :</strong> <?php echo esc_html( implode( ', ', array_map( 'get_the_title', $libres ) ) ); ?></p>
				<?php endif; ?>
				<p class="submit">
					<button class="button button-primary" name="do" value="save">Enregistrer</button>
					<button class="button button-primary" name="do" value="publish" onclick="return confirm('Valider le casting et prévenir chaque joueur de son personnage ?');"><?php echo $publie ? 'Enregistrer et renvoyer les personnages' : 'Valider et publier le casting'; ?></button>
					<a class="button" href="<?php echo esc_url( self::url( $partie_id, array( 'suggest' => 1 ) ) ); ?>">Proposition automatique d'après les vœux</a>
				</p>
			</form>
			<script>
			( function () {
				const selects = document.querySelectorAll( '.mm-cast-select' );
				const check = function () {
					const counts = {};
					selects.forEach( function ( s ) { if ( s.value !== '0' ) { counts[ s.value ] = ( counts[ s.value ] || 0 ) + 1; } } );
					selects.forEach( function ( s ) { s.classList.toggle( 'mm-dup', counts[ s.value ] > 1 ); } );
				};
				selects.forEach( function ( s ) { s.addEventListener( 'change', check ); } );
				check();
			} )();
			</script>
			<?php endif; ?>
		</div>
		<?php
	}

	public static function handle_save(): void {
		$partie_id = absint( $_POST['partie'] ?? 0 );
		check_admin_referer( 'mm_casting_' . $partie_id );
		if ( ! Roles::can_manage_partie( get_current_user_id(), $partie_id ) ) {
			wp_die( 'Accès refusé.', 'Accès refusé', array( 'response' => 403 ) );
		}
		$map = array();
		foreach ( (array) ( $_POST['cast'] ?? array() ) as $cid => $pid ) {
			$map[ absint( $cid ) ] = absint( $pid );
		}
		$result = Casting::assign( $partie_id, $map );
		$msg    = 'Casting enregistré.';
		if ( ! is_wp_error( $result ) && 'publish' === sanitize_key( $_POST['do'] ?? '' ) ) {
			$result = Casting::publish( $partie_id );
			$msg    = 'Casting publié : les joueurs ont été prévenus.';
		}
		$arg = is_wp_error( $result ) ? array( 'mm_err' => $result->get_error_message() ) : array( 'mm_ok' => $msg );
		wp_safe_redirect( self::url( $partie_id, $arg ) );
		exit;
	}

	public static function handle_remind(): void {
		$partie_id = absint( $_GET['partie'] ?? 0 );
		check_admin_referer( 'mm_remind_' . $partie_id );
		if ( ! Roles::can_manage_partie( get_current_user_id(), $partie_id ) ) {
			wp_die( 'Accès refusé.', 'Accès refusé', array( 'response' => 403 ) );
		}
		$users = array();
		foreach ( Repository::for_partie( $partie_id, array( Repository::STATUT_RETENU ) ) as $c ) {
			if ( $c->user_id && ! Questionnaire::is_filled( (int) $c->id ) ) {
				$users[] = (int) $c->user_id;
			}
		}
		$n = \MurderManager\Mail::to_users(
			$users,
			'Rappel : ton questionnaire de casting pour ' . get_the_title( $partie_id ),
			sprintf( '<p>Les MJ de <em>%s</em> préparent le casting : il leur manque tes réponses au questionnaire.</p>', esc_html( get_the_title( $partie_id ) ) )
				. \MurderManager\Mail::link( \MurderManager\Front\Pages::espace_url( $partie_id ) . '#mm-questionnaire', 'Remplir le questionnaire' )
		);
		wp_safe_redirect( self::url( $partie_id, array( 'mm_ok' => sprintf( 'Rappel envoyé à %d joueur(s).', $n ) ) ) );
		exit;
	}
}

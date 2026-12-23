<?php
namespace MurderManager\Admin;

use MurderManager\Organisation\Parties;
use MurderManager\PostTypes\Partie;
use MurderManager\Recruitment\Repository;
use MurderManager\Roles;
use MurderManager\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Page d'accueil du menu Murders : les parties en cours de l'utilisateur.
 */
final class Dashboard {

	public static function register(): void {
		add_action( 'admin_post_mm_validation', array( self::class, 'handle_validation' ) );
	}

	/** Parties dont l'ouverture attend l'accord d'un administrateur (section du bloc « À traiter »). */
	public static function section_validations(): void {
		$ids = Parties::a_valider();
		echo '<p>Ces parties ont été proposées par des MJ qui ont besoin de l\'accord d\'un·e admin pour ouvrir l\'appel.</p>';
		echo '<table class="widefat striped"><thead><tr><th>Partie</th><th>Proposée par</th><th>Réponse</th></tr></thead><tbody>';
		foreach ( $ids as $id ) {
			$lien = static fn( string $rep ) => esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=mm_validation&reponse=' . $rep . '&partie=' . $id ), 'mm_validation_' . $id ) );
			printf(
				'<tr><td><a href="%s"><strong>%s</strong></a></td><td>%s</td><td><a class="button button-primary" href="%s">Valider et ouvrir l\'appel</a> <a class="button" href="%s">Refuser</a></td></tr>',
				esc_url( get_edit_post_link( $id ) ),
				esc_html( get_the_title( $id ) ),
				esc_html( Util::user_name( (int) get_post_field( 'post_author', $id ) ) ),
				$lien( 'oui' ), // phpcs:ignore WordPress.Security.EscapeOutput
				$lien( 'non' ) // phpcs:ignore WordPress.Security.EscapeOutput
			);
		}
		echo '</tbody></table>';
	}

	public static function handle_validation(): void {
		$id = absint( $_GET['partie'] ?? 0 );
		check_admin_referer( 'mm_validation_' . $id );
		if ( ! Roles::is_admin( get_current_user_id() ) ) {
			wp_die( 'Accès refusé.', 'Accès refusé', array( 'response' => 403 ) );
		}
		Parties::repondre_validation( $id, 'oui' === ( $_GET['reponse'] ?? '' ) );
		wp_safe_redirect( admin_url( 'admin.php?page=' . Menu::SLUG ) );
		exit;
	}

	public static function render(): void {
		$user_id = get_current_user_id();
		$all     = current_user_can( 'mm_manage_all' );
		$ids     = get_posts(
			array(
				'post_type'      => Partie::TYPE,
				'post_status'    => array( 'publish', 'draft', 'pending', 'private' ),
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'meta_query'     => array(
					array(
						'key'     => 'statut',
						'value'   => array( Partie::STATUT_JOUEE, Partie::STATUT_ANNULEE ),
						'compare' => 'NOT IN',
					),
				),
			)
		);
		$mine   = array_values( array_filter( $ids, static fn( $id ) => Roles::is_mj_of( $user_id, $id ) ) );
		$others = $all ? array_values( array_diff( $ids, $mine ) ) : array();
		?>
		<div class="wrap mm-dashboard">
			<h1 class="wp-heading-inline">Murders</h1>
			<a class="page-title-action" href="<?php echo esc_url( admin_url( 'post-new.php?post_type=' . Partie::TYPE ) ); ?>">Organiser une partie</a>
			<hr class="wp-header-end">
			<?php
			ATraiter::render( ATraiter::pour( $user_id ), 'Rien à traiter pour le moment.' );
			/**
			 * Informations complémentaires sous le bloc « À traiter » (ex. adhésions sans compte).
			 */
			do_action( 'mm_dashboard_top' );
			?>
			<h2>Mes parties en cours</h2>
			<?php self::cards( $mine, 'Vous n\'êtes MJ d\'aucune partie en cours.' ); ?>
			<?php if ( $all ) : ?>
				<h2>Autres parties en cours</h2>
				<?php self::cards( $others, 'Aucune.' ); ?>
			<?php endif; ?>
		</div>
		<?php
	}

	private static function cards( array $ids, string $empty ): void {
		if ( ! $ids ) {
			echo '<p>' . esc_html( $empty ) . '</p>';
			return;
		}
		echo '<div class="mm-cards">';
		foreach ( $ids as $id ) {
			$ref = Partie::date_reference( $id );
			printf(
				'<div class="mm-card"><h3><a href="%s">%s</a></h3><p><span class="mm-badge mm-statut-%s">%s</span></p><p>%s<br>%d / %d retenu·es · %d candidature(s)</p><p><a class="button button-small" href="%s">Candidatures</a> %s</p></div>',
				esc_url( get_edit_post_link( $id ) ),
				esc_html( get_the_title( $id ) ),
				esc_attr( Partie::statut( $id ) ),
				esc_html( Partie::statut_label( $id ) ),
				esc_html( $ref ? ( Partie::date_retenue( $id ) ? '' : 'à partir du ' ) . Util::format_datetime( $ref, 'D j M Y H:i' ) : 'Pas de date' ),
				(int) Repository::count( $id, Repository::STATUT_RETENU ),
				(int) Partie::places_max( $id ),
				count( Repository::for_partie( $id, Repository::ACTIFS ) ),
				esc_url( CandidaturesPage::url( $id ) ),
				wp_kses_post( (string) apply_filters( 'mm_dashboard_card_links', '', $id ) )
			);
		}
		echo '</div>';
	}
}

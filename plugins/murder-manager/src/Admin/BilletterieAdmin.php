<?php
namespace MurderManager\Admin;

use MurderManager\HelloAsso\Billetterie;
use MurderManager\HelloAsso\Client;
use MurderManager\HelloAsso\Contributions;
use MurderManager\PostTypes\Partie;
use MurderManager\Recruitment\Repository;
use MurderManager\Roles;
use MurderManager\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Murders › Billetteries : les admins relient chaque partie à sa billetterie HelloAsso, créée dans HelloAsso.
 */
final class BilletterieAdmin {

	public const SLUG = 'mm-billetteries';

	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ), 12 );
		add_action( 'admin_post_mm_billetterie_save', array( self::class, 'save' ) );
		add_filter( 'mm_partie_toolbar_links', array( self::class, 'toolbar' ), 10, 2 );
	}

	public static function url( int $partie_id = 0, array $args = array() ): string {
		$args = array_merge( array( 'page' => self::SLUG ), $partie_id ? array( 'partie' => $partie_id ) : array(), $args );
		return add_query_arg( array_map( 'rawurlencode', $args ), admin_url( 'admin.php' ) );
	}

	public static function menu(): void {
		$n     = HelloAssoAdmin::nb_a_traiter();
		$label = 'Billetteries' . ( $n ? ' <span class="awaiting-mod">' . $n . '</span>' : '' );
		add_submenu_page( Menu::SLUG, 'Billetteries', $label, 'mm_manage_all', self::SLUG, array( self::class, 'render' ) );
	}

	public static function toolbar( array $links, int $partie_id ): array {
		if ( Roles::is_admin( get_current_user_id() ) ) {
			$links[ self::url( $partie_id ) ] = 'Billetterie : ' . Billetterie::ETATS[ Billetterie::etat( $partie_id ) ];
		}
		return $links;
	}

	private static function garde(): void {
		if ( ! Roles::is_admin( get_current_user_id() ) ) {
			wp_die( 'Accès refusé.', 'Accès refusé', array( 'response' => 403 ) );
		}
	}

	public static function save(): void {
		$id = absint( $_POST['partie'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification
		check_admin_referer( 'mm_billetterie_save_' . $id );
		self::garde();
		if ( Partie::TYPE !== get_post_type( $id ) ) {
			wp_die( 'Partie introuvable.', 'Murders', array( 'response' => 404 ) );
		}
		$r = Billetterie::save_reglages( $id, wp_unslash( (array) ( $_POST['mm_billet'] ?? array() ) ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		wp_safe_redirect( self::url( $id, is_wp_error( $r ) ? array( 'mm_err' => $r->get_error_message() ) : array( 'mm_ok' => $r ) ) );
		exit;
	}

	private static function notices(): void {
		// phpcs:disable WordPress.Security.NonceVerification
		foreach ( array( 'mm_ok' => 'success', 'mm_err' => 'error' ) as $key => $type ) {
			if ( ! empty( $_GET[ $key ] ) ) {
				printf( '<div class="notice notice-%s"><p>%s</p></div>', esc_attr( $type ), esc_html( sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) ) );
			}
		}
		// phpcs:enable
	}

	public static function render(): void {
		self::garde();
		$id = absint( $_GET['partie'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification
		echo '<div class="wrap">';
		if ( $id && Partie::TYPE === get_post_type( $id ) ) {
			self::render_partie( $id );
		} else {
			self::render_liste();
		}
		echo '</div>';
	}

	private static function render_liste(): void {
		echo '<h1>Billetteries</h1>';
		self::notices();
		if ( ! Client::is_configured() ) {
			printf( '<div class="notice notice-warning inline"><p>HelloAsso n\'est pas configuré : <a href="%s">Réglages</a>.</p></div>', esc_url( SettingsPage::url() ) );
		}
		ATraiter::render( ATraiter::billetteries(), 'Rien à traiter : toutes les billetteries sont prêtes et tous les PAF sont en ordre.' );

		echo '<h2>Toutes les billetteries</h2>';
		echo '<p class="description">Chaque partie payante a sa billetterie, créée dans HelloAsso avec les tarifs « Non adhérent·e », « Adhérent·e » et « MJ adhérent·e ». Collez son adresse sur la page de la partie : le site relit ses tarifs et les PAF payés.</p>';
		$ids = get_posts(
			array(
				'post_type'      => Partie::TYPE,
				'post_status'    => 'any',
				'posts_per_page' => 200,
				'fields'         => 'ids',
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery
					array(
						'key'     => 'statut',
						'value'   => array( Partie::STATUT_ANNULEE ),
						'compare' => 'NOT IN',
					),
				),
			)
		);
		$ids = array_values( array_filter( array_map( 'intval', $ids ), static fn( $pid ) => Partie::STATUT_JOUEE !== Partie::statut( $pid ) || '' !== Billetterie::slug( $pid ) ) );
		self::trier( $ids );
		if ( ! $ids ) {
			echo '<p>Aucune partie à venir.</p>';
			return;
		}
		echo '<table class="widefat striped mm-billetteries"><thead><tr><th>Partie</th><th>Date</th><th>Statut</th><th>Billetterie</th><th>Tarifs</th><th>Payé</th></tr></thead><tbody>';
		foreach ( $ids as $pid ) {
			$etat    = Billetterie::etat( $pid );
			$prix    = Billetterie::prix( $pid );
			$retenus = Repository::for_partie( $pid, array( Repository::STATUT_RETENU ) );
			$payes   = count( array_filter( $retenus, static fn( $c ) => Contributions::est_paye( (int) $c->id ) ) );
			$date    = Partie::date_reference( $pid );
			printf(
				'<tr class="%s"><td><a href="%s"><strong>%s</strong></a></td><td>%s</td><td>%s</td><td><span class="mm-badge mm-billet-%s">%s</span></td><td>%s</td><td>%s</td></tr>',
				esc_attr( 'a_lier' === $etat ? 'mm-a-lier' : '' ),
				esc_url( self::url( $pid ) ),
				esc_html( get_the_title( $pid ) ),
				esc_html( $date ? Util::format_datetime( $date, 'j M Y' ) : '—' ),
				esc_html( Partie::statut_label( $pid ) ),
				esc_attr( $etat ),
				esc_html( Billetterie::ETATS[ $etat ] ),
				esc_html( $prix ? implode( ' / ', array_map( array( Contributions::class, 'euros' ), $prix ) ) : '—' ),
				'ouverte' === $etat ? sprintf( '<span class="%s">%d / %d</span>', $retenus && $payes < count( $retenus ) ? 'mm-warn' : '', (int) $payes, count( $retenus ) ) : '—'
			);
		}
		echo '</tbody></table>';
	}

	/** Par date de la partie, celles sans date à la fin. */
	private static function trier( array &$ids ): void {
		usort(
			$ids,
			static function ( $a, $b ) {
				$da = (string) Partie::date_reference( $a );
				$db = (string) Partie::date_reference( $b );
				if ( '' === $da || '' === $db ) {
					return ( '' === $da ) <=> ( '' === $db );
				}
				return strcmp( $da, $db );
			}
		);
	}

	/** Section « Billetteries à lier » du bloc « À traiter ». */
	public static function section_a_lier(): void {
		$preparer = Billetterie::a_preparer();
		self::trier( $preparer );
		echo '<p>Créez la billetterie dans HelloAsso puis collez son adresse, ou marquez la partie gratuite.</p>';
		echo '<table class="widefat striped"><thead><tr><th>Partie</th><th>Date</th><th>Statut</th><th>Retenu·es</th><th></th></tr></thead><tbody>';
		foreach ( $preparer as $pid ) {
			$date = Partie::date_reference( $pid );
			printf(
				'<tr><td><strong>%s</strong></td><td>%s</td><td>%s</td><td>%d / %d</td><td><a class="button button-primary" href="%s">Lier la billetterie</a></td></tr>',
				esc_html( get_the_title( $pid ) ),
				esc_html( $date ? Util::format_datetime( $date, 'j M Y' ) : 'pas encore de date' ),
				esc_html( Partie::statut_label( $pid ) ),
				count( Repository::for_partie( $pid, array( Repository::STATUT_RETENU ) ) ),
				(int) Partie::places_max( $pid ),
				esc_url( self::url( $pid ) )
			);
		}
		echo '</tbody></table>';
	}

	/** Rappel de ce qu'il faut faire dans HelloAsso. */
	private static function marche_a_suivre( int $pid ): void {
		$date = Partie::date_retenue( $pid );
		echo '<div class="notice notice-info inline"><p><strong>Créer la billetterie dans HelloAsso</strong> (Mon espace › Créer une campagne › Billetterie) :</p><ol>';
		printf( '<li>Date : %s', esc_html( $date ? Util::format_datetime( $date->debut, 'l j F Y à H\hi' ) : 'pas encore figée' ) );
		if ( Partie::places_max( $pid ) ) {
			printf( ' ; places : %d', (int) Partie::places_max( $pid ) );
		}
		echo '.</li><li>Des tarifs nommés « Non adhérent·e », « Adhérent·e » et « MJ adhérent·e » (adhérent·e ayant mené une partie jouée cette saison). Un tarif absent reprend le plus proche ; un tarif unique vaut pour tous.</li>';
		echo '<li>Publiez-la, puis collez son adresse publique ci-dessous.</li></ol></div>';
	}

	private static function render_partie( int $pid ): void {
		$etat  = Billetterie::etat( $pid );
		$tiers = Billetterie::tiers( $pid );
		printf( '<h1>Billetterie : %s</h1>', esc_html( get_the_title( $pid ) ) );
		printf( '<p><a href="%s">← Toutes les billetteries</a> · <a href="%s">Modifier la partie</a></p>', esc_url( self::url() ), esc_url( (string) get_edit_post_link( $pid ) ) );
		self::notices();
		printf( '<p>État : <strong>%s</strong>', esc_html( Billetterie::ETATS[ $etat ] ) );
		if ( 'ouverte' === $etat ) {
			$url = Billetterie::url( $pid );
			printf( ' — <a href="%s" target="_blank" rel="noopener">%s</a>', esc_url( $url ), esc_html( $url ) );
			$lu = (string) get_post_meta( $pid, 'billet_lu', true );
			printf( '<br><span class="description">Paiements relus %s.</span>', esc_html( $lu ? 'le ' . Util::format_datetime( $lu ) : 'jamais' ) );
		}
		echo '</p>';
		if ( 'a_lier' === $etat ) {
			self::marche_a_suivre( $pid );
		}
		if ( 'ouverte' === $etat ) {
			echo '<h2>Tarifs relus chez HelloAsso</h2>';
			if ( ! $tiers ) {
				echo '<p>' . esc_html( null === $tiers ? 'Pas encore relus : cliquez sur « Relire la billetterie ».' : 'La billetterie n\'a aucun tarif.' ) . '</p>';
			} else {
				echo '<table class="widefat striped" style="max-width:40em"><thead><tr><th>Tarif HelloAsso</th><th>Prix</th><th>Pour</th></tr></thead><tbody>';
				foreach ( $tiers as $t ) {
					$tarif = Billetterie::tarif_du_label( (string) $t['label'] );
					printf( '<tr><td>%s</td><td>%s</td><td>%s</td></tr>', esc_html( $t['label'] ), esc_html( Contributions::euros( (int) $t['price'] ) ), esc_html( $tarif ? Billetterie::TARIFS[ $tarif ] : 'non reconnu' ) );
				}
				echo '</tbody></table>';
				$manque = Billetterie::tarifs_manquants( $pid );
				if ( $manque ) {
					printf( '<p class="description">Pas de tarif « %s » : le tarif le plus proche s\'applique (%s).</p>', esc_html( implode( ' », « ', $manque ) ), esc_html( Billetterie::resume_tarifs( $pid ) ) );
				}
			}
		}
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="mm_billetterie_save">
			<input type="hidden" name="partie" value="<?php echo (int) $pid; ?>">
			<?php wp_nonce_field( 'mm_billetterie_save_' . $pid ); ?>
			<table class="form-table">
				<tr><th><label for="mm-billet-url">Adresse de la billetterie HelloAsso</label></th><td>
					<input type="url" class="regular-text" id="mm-billet-url" name="mm_billet[billet_url]" value="<?php echo esc_attr( Billetterie::url( $pid ) ); ?>" placeholder="https://www.helloasso.com/associations/…/evenements/…">
					<p class="description">Adresse publique de l'événement. La vider détache la billetterie de la partie.</p>
				</td></tr>
				<tr><th><label for="mm-billet-moment">À payer</label></th><td>
					<select id="mm-billet-moment" name="mm_billet[billet_moment]">
						<?php foreach ( Billetterie::MOMENTS as $value => $label ) : ?>
							<option value="<?php echo esc_attr( $value ); ?>" <?php selected( Billetterie::moment( $pid ), $value ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
				</td></tr>
				<tr><th>Partie gratuite</th><td><label><input type="checkbox" name="mm_billet[gratuite]" value="1" <?php checked( 'gratuite' === $etat ); ?>> Pas de billetterie pour cette partie</label></td></tr>
			</table>
			<?php submit_button( 'Enregistrer', 'primary', 'submit', false ); ?>
			<?php if ( 'ouverte' === $etat ) : ?>
				<a class="button" href="<?php echo esc_url( Billetterie::lien( 'relire', $pid ) ); ?>">Relire la billetterie</a>
			<?php endif; ?>
		</form>
		<?php
		$prix = Billetterie::prix( $pid );
		$retenus = Repository::for_partie( $pid, array( Repository::STATUT_RETENU ) );
		if ( ! $retenus ) {
			return;
		}
		echo '<h2>Joueureuses retenu·es</h2><table class="widefat striped"><thead><tr><th>Joueureuse</th><th>Tarif</th><th>Paiement</th><th></th></tr></thead><tbody>';
		foreach ( $retenus as $c ) {
			$tarif = $c->user_id ? Billetterie::tarif_joueur( (int) $c->user_id ) : '';
			$paie  = Contributions::pour( (int) $c->id );
			printf(
				'<tr><td>%s</td><td>%s</td><td>%s</td><td>',
				esc_html( Repository::display_name( $c ) ),
				esc_html( $tarif ? Billetterie::TARIFS[ $tarif ] . ( $prix && 'ouverte' === $etat ? ' — ' . Contributions::euros( $prix[ $tarif ] ) : '' ) : 'Sans compte' ),
				esc_html( Contributions::doit_payer( $c ) || $paie ? Contributions::libelle( $paie ) : '—' )
			);
			if ( Contributions::doit_payer( $c ) ) {
				printf( '<a class="button button-small" href="%s">PAF payé hors HelloAsso</a>', esc_url( Billetterie::lien( 'liquide', (int) $c->id ) ) );
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
	}
}

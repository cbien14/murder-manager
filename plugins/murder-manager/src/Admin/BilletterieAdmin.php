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
 * Murders › Billetteries : les admins fixent les prix de chaque partie et créent sa billetterie HelloAsso.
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
		$n     = count( Billetterie::a_preparer() );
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
		wp_safe_redirect( self::url( $id, is_wp_error( $r ) ? array( 'mm_err' => $r->get_error_message() ) : array( 'mm_ok' => 'Billetterie enregistrée.' ) ) );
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
		echo '<p>Chaque partie payante a sa billetterie HelloAsso avec trois tarifs : non adhérent, adhérent, MJ adhérent. Les MJ ne fixent pas les prix.</p>';
		if ( ! Client::is_configured() ) {
			printf( '<div class="notice notice-warning inline"><p>HelloAsso n\'est pas configuré : <a href="%s">Réglages</a>.</p></div>', esc_url( SettingsPage::url() ) );
		}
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
		usort( $ids, static fn( $a, $b ) => strcmp( (string) Partie::date_reference( $a ), (string) Partie::date_reference( $b ) ) );
		if ( ! $ids ) {
			echo '<p>Aucune partie à venir.</p>';
			return;
		}
		echo '<table class="widefat striped"><thead><tr><th>Partie</th><th>Date</th><th>Statut</th><th>Billetterie</th><th>Prix</th><th>Payé</th></tr></thead><tbody>';
		foreach ( $ids as $pid ) {
			$prix    = Billetterie::prix( $pid );
			$retenus = Repository::for_partie( $pid, array( Repository::STATUT_RETENU ) );
			$date    = Partie::date_reference( $pid );
			printf(
				'<tr><td><a href="%s"><strong>%s</strong></a></td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td></tr>',
				esc_url( self::url( $pid ) ),
				esc_html( get_the_title( $pid ) ),
				esc_html( $date ? Util::format_datetime( $date, 'j M Y' ) : '—' ),
				esc_html( Partie::statut_label( $pid ) ),
				esc_html( Billetterie::ETATS[ Billetterie::etat( $pid ) ] ),
				esc_html( $prix ? implode( ' / ', array_map( array( Contributions::class, 'euros' ), $prix ) ) : '—' ),
				esc_html( $prix && max( $prix ) ? sprintf( '%d / %d', count( array_filter( $retenus, static fn( $c ) => Contributions::est_paye( (int) $c->id ) ) ), count( $retenus ) ) : '—' )
			);
		}
		echo '</tbody></table>';
	}

	/** Ce qu'il faut saisir dans HelloAsso pour créer la billetterie à la main. */
	private static function marche_a_suivre( int $pid, array $prix ): void {
		$date = Partie::date_retenue( $pid );
		echo '<div class="notice notice-info inline"><p><strong>Créer la billetterie dans HelloAsso</strong> (Mon espace › Créer une campagne › Billetterie) :</p><ol>';
		printf( '<li>Titre : <code>%s</code></li>', esc_html( Billetterie::titre( $pid ) ) );
		printf( '<li>Date : %s</li>', esc_html( $date ? Util::format_datetime( $date->debut, 'l j F Y à H\hi' ) : 'pas encore figée' ) );
		if ( Partie::places_max( $pid ) ) {
			printf( '<li>Nombre de places : %d</li>', (int) Partie::places_max( $pid ) );
		}
		echo '<li>Trois tarifs, nommés exactement :<ul>';
		foreach ( Billetterie::TARIFS as $tarif => $label ) {
			printf( '<li>« %s » : %s</li>', esc_html( $label ), esc_html( Contributions::euros( (int) ( $prix[ $tarif ] ?? 0 ) ) ) );
		}
		echo '</ul></li><li>Publiez-la, puis collez son adresse publique ci-dessous et enregistrez.</li></ol></div>';
	}

	private static function render_partie( int $pid ): void {
		$prix   = Billetterie::prix( $pid );
		$valeur = $prix ?? Billetterie::prix_defaut();
		$etat   = Billetterie::etat( $pid );
		$slug   = Billetterie::slug( $pid );
		printf( '<h1>Billetterie : %s</h1>', esc_html( get_the_title( $pid ) ) );
		printf( '<p><a href="%s">← Toutes les billetteries</a> · <a href="%s">Modifier la partie</a></p>', esc_url( self::url() ), esc_url( (string) get_edit_post_link( $pid ) ) );
		self::notices();
		printf( '<p>État : <strong>%s</strong>', esc_html( Billetterie::ETATS[ $etat ] ) );
		if ( $slug ) {
			$url = Billetterie::url( $pid );
			printf( ' — %s', $url ? '<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener">' . esc_html( $url ) . '</a>' : esc_html( $slug ) );
			$lu = (string) get_post_meta( $pid, 'billet_lu', true );
			printf( '<br><span class="description">Billets relus %s.</span>', esc_html( $lu ? 'le ' . Util::format_datetime( $lu ) : 'jamais' ) );
		}
		echo '</p>';
		if ( 'prete' === $etat && ! Billetterie::creation_api() ) {
			self::marche_a_suivre( $pid, (array) $prix );
		}
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="mm_billetterie_save">
			<input type="hidden" name="partie" value="<?php echo (int) $pid; ?>">
			<?php wp_nonce_field( 'mm_billetterie_save_' . $pid ); ?>
			<table class="form-table">
				<?php foreach ( Billetterie::TARIFS as $tarif => $label ) : ?>
					<tr><th><label for="mm-prix-<?php echo esc_attr( $tarif ); ?>">Prix <?php echo esc_html( mb_strtolower( $label ) ); ?> (€)</label></th><td>
						<input type="text" inputmode="decimal" class="small-text" id="mm-prix-<?php echo esc_attr( $tarif ); ?>" name="mm_billet[billet_prix][<?php echo esc_attr( $tarif ); ?>]" value="<?php echo esc_attr( null === $prix && ! $valeur[ $tarif ] ? '' : Contributions::saisie( $valeur[ $tarif ] ) ); ?>">
						<?php if ( 'mj_adherent' === $tarif ) : ?><p class="description">Adhérent ayant mené au moins une partie jouée depuis le début de la saison.</p><?php endif; ?>
					</td></tr>
				<?php endforeach; ?>
				<tr><th>Partie gratuite</th><td><label><input type="checkbox" name="mm_billet[gratuite]" value="1" <?php checked( 'gratuite' === $etat ); ?>> Pas de billetterie : les prix vides valent 0 €</label></td></tr>
				<tr><th><label for="mm-billet-moment">À payer</label></th><td>
					<select id="mm-billet-moment" name="mm_billet[billet_moment]">
						<?php foreach ( Billetterie::MOMENTS as $value => $label ) : ?>
							<option value="<?php echo esc_attr( $value ); ?>" <?php selected( Billetterie::moment( $pid ), $value ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
				</td></tr>
				<tr><th><label for="mm-billet-url">Adresse de la billetterie HelloAsso</label></th><td>
					<input type="url" class="regular-text" id="mm-billet-url" name="mm_billet[billet_url]" value="<?php echo esc_attr( Billetterie::url( $pid ) ); ?>" placeholder="https://www.helloasso.com/associations/…/evenements/…">
					<p class="description">Adresse publique de l'événement, une fois créé dans HelloAsso<?php echo Billetterie::creation_api() ? ' (inutile si le site le crée lui-même)' : ''; ?>.</p>
				</td></tr>
			</table>
			<?php if ( $slug ) : ?>
				<p class="description">La billetterie existe déjà : changer un prix ici ne le change pas chez HelloAsso. Modifiez aussi le tarif dans HelloAsso.</p>
			<?php endif; ?>
			<?php submit_button( 'Enregistrer', 'primary', 'submit', false ); ?>
		</form>
		<p>
			<?php if ( 'prete' === $etat && Billetterie::creation_api() ) : ?>
				<a class="button button-primary" href="<?php echo esc_url( Billetterie::lien( 'creer', $pid ) ); ?>">Créer la billetterie HelloAsso</a>
			<?php endif; ?>
			<?php if ( $slug ) : ?>
				<a class="button" href="<?php echo esc_url( Billetterie::lien( 'relire', $pid ) ); ?>">Relire les billets</a>
			<?php endif; ?>
		</p>
		<?php
		$retenus = Repository::for_partie( $pid, array( Repository::STATUT_RETENU ) );
		if ( ! $retenus ) {
			return;
		}
		echo '<h2>Joueurs retenus</h2><table class="widefat striped"><thead><tr><th>Joueur·se</th><th>Tarif</th><th>Paiement</th><th></th></tr></thead><tbody>';
		foreach ( $retenus as $c ) {
			$tarif = $c->user_id ? Billetterie::tarif_joueur( (int) $c->user_id ) : '';
			$paie  = Contributions::pour( (int) $c->id );
			printf(
				'<tr><td>%s</td><td>%s</td><td>%s</td><td>',
				esc_html( Repository::display_name( $c ) ),
				esc_html( $tarif ? Billetterie::TARIFS[ $tarif ] . ( $prix ? ' — ' . Contributions::euros( $prix[ $tarif ] ) : '' ) : 'Sans compte' ),
				esc_html( Contributions::doit_payer( $c ) || $paie ? Contributions::libelle( $paie ) : '—' )
			);
			if ( Contributions::doit_payer( $c ) ) {
				printf( '<a class="button button-small" href="%s">Payé hors billetterie</a>', esc_url( Billetterie::lien( 'liquide', (int) $c->id ) ) );
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
	}
}

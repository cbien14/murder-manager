<?php
namespace MurderManager\Admin;

use MurderManager\Emails;

defined( 'ABSPATH' ) || exit;

/**
 * E-mails : les admins choisissent ceux qui partent et en modifient le texte.
 */
final class EmailsPage {

	public const SLUG = 'mm-emails';

	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ), 19 );
		add_action( 'admin_post_mm_emails_reglages', array( self::class, 'save_reglages' ) );
		add_action( 'admin_post_mm_email_texte', array( self::class, 'save_texte' ) );
	}

	public static function menu(): void {
		add_submenu_page( Menu::SLUG, 'E-mails', 'E-mails', 'mm_manage_all', self::SLUG, array( self::class, 'render' ) );
	}

	public static function url( array $args = array() ): string {
		return add_query_arg( array_map( 'rawurlencode', array_merge( array( 'page' => self::SLUG ), $args ) ), admin_url( 'admin.php' ) );
	}

	private static function garde( string $nonce ): void {
		if ( ! current_user_can( 'mm_manage_all' ) ) {
			wp_die( 'Accès refusé.', 'Accès refusé', array( 'response' => 403 ) );
		}
		check_admin_referer( $nonce );
	}

	private static function cle(): string {
		$key = sanitize_key( wp_unslash( $_REQUEST['email'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification
		return isset( Emails::catalogue()[ $key ] ) ? $key : '';
	}

	public static function render(): void {
		if ( ! current_user_can( 'mm_manage_all' ) ) {
			wp_die( 'Accès refusé.', 'Accès refusé', array( 'response' => 403 ) );
		}
		echo '<div class="wrap mm-emails">';
		foreach ( array( 'mm_ok' => 'success', 'mm_err' => 'error' ) as $arg => $type ) {
			if ( ! empty( $_GET[ $arg ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
				printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr( $type ), esc_html( sanitize_text_field( wp_unslash( $_GET[ $arg ] ) ) ) ); // phpcs:ignore WordPress.Security.NonceVerification
			}
		}
		$key = self::cle();
		$key ? self::render_email( $key ) : self::render_liste();
		echo '</div>';
	}

	private static function render_liste(): void {
		$cat = Emails::catalogue();
		?>
		<h1>E-mails</h1>
		<p>Choisis les e-mails que le site envoie et modifie leur texte. Un bouton vers la bonne page du site est ajouté sous chaque message.</p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="mm_emails_reglages">
			<?php wp_nonce_field( 'mm_emails_reglages' ); ?>
			<?php foreach ( Emails::GROUPES as $groupe => $titre ) : ?>
				<h2><?php echo esc_html( $titre ); ?></h2>
				<table class="widefat striped mm-emails-table">
					<thead><tr><th class="mm-col-envoi">Envoyer</th><th>E-mail</th><th>Objet</th><th></th></tr></thead>
					<tbody>
					<?php foreach ( $cat as $key => $e ) : ?>
						<?php
						if ( $e['groupe'] !== $groupe ) {
							continue;
						}
						$force = ! empty( $e['force'] );
						?>
						<tr>
							<td class="mm-col-envoi">
								<?php if ( $force ) : ?>
									<input type="checkbox" checked disabled aria-label="Toujours envoyé">
								<?php else : ?>
									<input type="checkbox" name="actifs[]" value="<?php echo esc_attr( $key ); ?>" id="mm-actif-<?php echo esc_attr( $key ); ?>" <?php checked( Emails::actif( $key ) ); ?>>
								<?php endif; ?>
							</td>
							<td>
								<label for="mm-actif-<?php echo esc_attr( $key ); ?>"><strong><?php echo esc_html( $e['titre'] ); ?></strong></label>
								<?php if ( Emails::personnalise( $key ) ) : ?><span class="mm-pill">Texte modifié</span><?php endif; ?>
								<p class="description"><?php echo esc_html( $e['quand'] ); ?><?php echo $force ? ' Toujours envoyé : c\'est le ou la MJ qui le demande.' : ''; ?></p>
							</td>
							<td><?php echo esc_html( Emails::sujet( $key ) ); ?></td>
							<td><a class="button button-small" href="<?php echo esc_url( self::url( array( 'email' => $key ) ) ); ?>">Modifier le texte</a></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			<?php endforeach; ?>

			<h2>Pour tous les e-mails</h2>
			<table class="form-table">
				<tr>
					<th><label for="mm-accueil">Formule d'accueil</label></th>
					<td><input type="text" class="regular-text" id="mm-accueil" name="accueil" value="<?php echo esc_attr( Emails::accueil() ); ?>">
						<p class="description"><code>{nom}</code> : nom de la personne qui reçoit l'e-mail.</p></td>
				</tr>
				<tr>
					<th><label for="mm-pied">Pied de page</label></th>
					<td><input type="text" class="regular-text" id="mm-pied" name="pied" value="<?php echo esc_attr( Emails::pied() ); ?>">
						<p class="description">Laisse vide pour reprendre le nom du site.</p></td>
				</tr>
			</table>
			<?php submit_button( 'Enregistrer' ); ?>
		</form>
		<?php
	}

	private static function render_email( string $key ): void {
		$e = Emails::catalogue()[ $key ];
		?>
		<p><a href="<?php echo esc_url( self::url() ); ?>">← Tous les e-mails</a></p>
		<h1><?php echo esc_html( $e['titre'] ); ?></h1>
		<p><?php echo esc_html( Emails::GROUPES[ $e['groupe'] ] . ' · ' . $e['quand'] ); ?></p>
		<?php if ( ! Emails::actif( $key ) ) : ?>
			<div class="notice notice-warning inline"><p>Cet e-mail n'est pas envoyé en ce moment. Active-le dans la liste des e-mails.</p></div>
		<?php endif; ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="mm_email_texte">
			<input type="hidden" name="email" value="<?php echo esc_attr( $key ); ?>">
			<?php wp_nonce_field( 'mm_email_' . $key ); ?>
			<table class="form-table">
				<tr>
					<th><label for="mm-sujet">Objet</label></th>
					<td><input type="text" class="large-text" id="mm-sujet" name="sujet" value="<?php echo esc_attr( Emails::sujet( $key ) ); ?>"></td>
				</tr>
				<tr>
					<th>Message</th>
					<td>
						<p class="description">Après « <?php echo esc_html( Emails::accueil() ); ?> ». Le bouton vers le site est ajouté en dessous.</p>
						<?php
						wp_editor(
							Emails::corps( $key ),
							'mm_email_corps',
							array(
								'textarea_name' => 'corps',
								'textarea_rows' => 8,
								'media_buttons' => false,
								'teeny'         => true,
								'quicktags'     => false,
							)
						);
						?>
					</td>
				</tr>
				<tr>
					<th>Variables</th>
					<td>
						<ul class="mm-emails-vars">
							<?php foreach ( $e['vars'] as $v ) : ?>
								<li><code>{<?php echo esc_html( $v ); ?>}</code> : <?php echo esc_html( Emails::VARIABLES[ $v ] ); ?></li>
							<?php endforeach; ?>
						</ul>
					</td>
				</tr>
			</table>
			<p class="submit">
				<button type="submit" class="button button-primary" name="do" value="save">Enregistrer</button>
				<button type="submit" class="button" name="do" value="test">Enregistrer et m'envoyer un test</button>
				<?php if ( Emails::personnalise( $key ) ) : ?>
					<button type="submit" class="button button-link-delete" name="do" value="reset" onclick="return confirm('Remettre le texte d\'origine de cet e-mail ?');">Rétablir le texte d'origine</button>
				<?php endif; ?>
			</p>
		</form>
		<?php
	}

	public static function save_reglages(): void {
		self::garde( 'mm_emails_reglages' );
		$actifs = array_map( 'sanitize_key', (array) wp_unslash( $_POST['actifs'] ?? array() ) );
		Emails::set_actifs( $actifs );
		Emails::set_commun( (string) wp_unslash( $_POST['accueil'] ?? '' ), (string) wp_unslash( $_POST['pied'] ?? '' ) );
		wp_safe_redirect( self::url( array( 'mm_ok' => 'Réglages des e-mails enregistrés.' ) ) );
		exit;
	}

	public static function save_texte(): void {
		$key = self::cle();
		self::garde( 'mm_email_' . $key );
		if ( ! $key ) {
			wp_die( 'E-mail inconnu.', 'Murders', array( 'response' => 404 ) );
		}
		$do = sanitize_key( $_POST['do'] ?? 'save' );
		if ( 'reset' === $do ) {
			Emails::retablir( $key );
			$msg = 'Texte d\'origine rétabli.';
		} else {
			Emails::set_texte( $key, (string) wp_unslash( $_POST['sujet'] ?? '' ), (string) wp_unslash( $_POST['corps'] ?? '' ) );
			$msg = 'Texte enregistré.';
			if ( 'test' === $do ) {
				$user = wp_get_current_user();
				$msg .= Emails::tester( $key, $user->ID ) ? ' Un e-mail de test est parti vers ' . $user->user_email . '.' : ' L\'e-mail de test n\'a pas pu partir.';
			}
		}
		wp_safe_redirect( self::url( array( 'email' => $key, 'mm_ok' => $msg ) ) );
		exit;
	}
}

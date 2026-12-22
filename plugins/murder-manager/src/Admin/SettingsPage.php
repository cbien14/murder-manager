<?php
namespace MurderManager\Admin;

use MurderManager\Discord\Client;
use MurderManager\Discord\Importer;
use MurderManager\Discord\OAuth;
use MurderManager\Roles;
use MurderManager\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Réglages : adhérents, pages, Discord.
 */
final class SettingsPage {

	public const SLUG = 'mm-reglages';

	private const SECRETS = array( 'discord_client_secret', 'discord_bot_token', 'helloasso_client_secret' );

	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ), 20 );
		add_action( 'admin_post_mm_save_settings', array( self::class, 'save' ) );
		add_action( 'admin_post_mm_discord_test', array( self::class, 'test' ) );
		add_action( 'admin_post_mm_discord_import_now', array( self::class, 'import_now' ) );
		add_action( 'admin_post_mm_questionnaire_site', array( self::class, 'save_questionnaire' ) );
	}

	public static function menu(): void {
		add_submenu_page( Menu::SLUG, 'Réglages', 'Réglages', 'mm_manage_all', self::SLUG, array( self::class, 'render' ) );
	}

	public static function url( array $args = array() ): string {
		// Valeurs encodées : sinon la redirection retire apostrophes et accents des messages.
		return add_query_arg( array_map( 'rawurlencode', array_merge( array( 'page' => self::SLUG ), $args ) ), admin_url( 'admin.php' ) );
	}

	private static function locked( string $key ): bool {
		return defined( 'MM_' . strtoupper( $key ) );
	}

	private static function field( string $key, string $label, string $help = '', string $type = 'text' ): void {
		$value  = (string) Settings::get( $key );
		$locked = self::locked( $key );
		$secret = in_array( $key, self::SECRETS, true );
		echo '<tr><th><label for="mm-' . esc_attr( $key ) . '">' . esc_html( $label ) . '</label></th><td>';
		if ( 'checkbox' === $type ) {
			printf( '<label><input type="checkbox" id="mm-%1$s" name="mm_settings[%1$s]" value="1" %2$s %3$s> %4$s</label>', esc_attr( $key ), checked( (bool) $value, true, false ), disabled( $locked, true, false ), esc_html( $help ) );
		} else {
			printf(
				'<input type="%1$s" id="mm-%2$s" name="mm_settings[%2$s]" value="%3$s" class="regular-text" autocomplete="off" %4$s %5$s>',
				$secret ? 'password' : 'text',
				esc_attr( $key ),
				$secret ? '' : esc_attr( $value ),
				$secret && $value ? 'placeholder="•••••••• (enregistré)"' : '',
				disabled( $locked, true, false )
			);
			if ( $help ) {
				echo '<p class="description">' . wp_kses_post( $help ) . '</p>';
			}
		}
		if ( $locked ) {
			echo '<p class="description">Défini dans wp-config.php (MM_' . esc_html( strtoupper( $key ) ) . ').</p>';
		}
		echo '</td></tr>';
	}

	public static function render(): void {
		if ( ! current_user_can( 'mm_manage_all' ) ) {
			wp_die( 'Accès refusé.', 'Accès refusé', array( 'response' => 403 ) );
		}
		$roles = wp_roles()->get_names();
		$last  = get_option( 'mm_discord_last_import' );
		?>
		<div class="wrap">
			<h1>Réglages — Murders</h1>
			<?php
			foreach ( array( 'mm_ok' => 'success', 'mm_err' => 'error' ) as $key => $type ) {
				if ( ! empty( $_GET[ $key ] ) ) {
					printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr( $type ), esc_html( sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) ) );
				}
			}
			?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'mm_save_settings' ); ?>
				<input type="hidden" name="action" value="mm_save_settings">

				<h2>Adhérent·es</h2>
				<table class="form-table">
					<tr><th><label for="mm-adherent_role">Rôle WordPress adhérent·e</label></th><td>
						<select id="mm-adherent_role" name="mm_settings[adherent_role]">
							<option value="">— aucun —</option>
							<?php foreach ( $roles as $slug => $name ) : ?>
								<option value="<?php echo esc_attr( $slug ); ?>" <?php selected( Settings::get( 'adherent_role' ), $slug ); ?>><?php echo esc_html( translate_user_role( $name ) ); ?></option>
							<?php endforeach; ?>
						</select>
						<p class="description">Les membres ayant ce rôle peuvent candidater aux parties réservées aux adhérent·es.</p>
					</td></tr>
					<?php self::field( 'adherent_meta_key', 'Ou méta utilisateur', 'Clé de méta utilisateur (ex. renseignée par un plugin d\'adhésion). Laisser vide si inutile.' ); ?>
					<?php self::field( 'adherent_meta_value', 'Valeur attendue', 'Vide = n\'importe quelle valeur non vide.' ); ?>
				</table>

				<h2>Organisation des parties</h2>
				<table class="form-table">
					<tr><th><label for="mm-proposer_partie">Qui peut proposer une partie</label></th><td>
						<select id="mm-proposer_partie" name="mm_settings[proposer_partie]">
							<?php foreach ( array( 'membres' => 'Les membres connecté·es', 'adherents' => 'Les adhérent·es seulement' ) as $value => $label ) : ?>
								<option value="<?php echo esc_attr( $value ); ?>" <?php selected( Settings::get( 'proposer_partie' ), $value ); ?>><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
						</select>
						<p class="description">La personne qui propose une partie en devient le MJ, pour cette partie seulement.</p>
					</td></tr>
					<?php
					self::field( 'validation_requise', 'Validation', 'Demander l\'accord d\'un·e admin avant d\'ouvrir un appel à joueureuses', 'checkbox' );
					self::field( 'doc_max_mo', 'Taille maximum d\'un document (Mo)', 'La limite du serveur s\'applique aussi : ' . esc_html( size_format( wp_max_upload_size() ) ) . '.' );
					self::field( 'doc_max_nombre', 'Documents maximum par partie' );
					?>
				</table>

				<h2>HelloAsso</h2>
				<p>Dans HelloAsso › Mon compte › Intégrations et API : créez une clé d'API, et déclarez l'adresse de notification ci-dessous. Gardez le <strong>mode test</strong> tant que vous utilisez un compte de la sandbox HelloAsso (aucun vrai paiement).</p>
				<p>Adresse de notification : <code><?php echo esc_html( \MurderManager\HelloAsso\Contributions::webhook_url() ); ?></code></p>
				<table class="form-table">
					<?php
					self::field( 'helloasso_sandbox', 'Mode test', 'Utiliser la sandbox HelloAsso (api.helloasso-sandbox.com)', 'checkbox' );
					self::field( 'helloasso_client_id', 'Identifiant de l\'API (client id)' );
					self::field( 'helloasso_client_secret', 'Secret de l\'API', 'Laisser vide pour conserver la valeur enregistrée. En production, préférez la constante MM_HELLOASSO_CLIENT_SECRET dans wp-config.php.' );
					self::field( 'helloasso_org', 'Organisation', 'Nom court de l\'association dans ses adresses HelloAsso : helloasso.com/associations/<strong>nom-court</strong>.' );
					self::field( 'helloasso_forms_adhesion', 'Formulaires d\'adhésion', 'Nom(s) court(s) des campagnes d\'adhésion, séparés par des virgules : …/adhesions/<strong>nom-court</strong>. Vide = pas de détection des adhérent·es.' );
					self::field( 'helloasso_saison_debut', 'Début de saison', 'Jour/mois où les adhésions repartent (ex. 01/09). Une adhésion vaut jusqu\'à la veille de la saison suivante.' );
					self::field( 'helloasso_grace_jours', 'Délai de grâce (jours)', 'Après la fin de saison, le statut adhérent·e est gardé ce nombre de jours avant d\'être retiré.' );
					self::field( 'helloasso_page_adhesion', 'Page d\'adhésion', 'Adresse de la page HelloAsso où adhérer, proposée dans Mon espace aux non-adhérent·es.' );
					?>
				</table>

				<h2>Billetteries des parties</h2>
				<p>Chaque partie payante a sa billetterie, créée dans HelloAsso avec les tarifs « Non adhérent·e », « Adhérent·e » et « MJ adhérent·e » (adhérent·e ayant mené une partie jouée cette saison), puis liée à la partie dans Murders › Billetteries.</p>
				<table class="form-table">
					<?php
					self::field( 'billet_apres_casting', 'Moment du paiement', 'Par défaut, faire payer après la publication du casting (sinon dès que la personne est retenue)', 'checkbox' );
					?>
				</table>

				<h2>Pages</h2>
				<table class="form-table">
					<?php foreach ( array( 'page_appels' => 'Page « Appels à joueureuses »', 'page_espace' => 'Page « Mon espace »' ) as $key => $label ) : ?>
						<tr><th><?php echo esc_html( $label ); ?></th><td>
							<?php wp_dropdown_pages( array( 'name' => 'mm_settings[' . $key . ']', 'selected' => (int) Settings::get( $key ), 'show_option_none' => '—', 'option_none_value' => 0 ) ); ?>
						</td></tr>
					<?php endforeach; ?>
				</table>

				<h2>Discord</h2>
				<p>Créez une application sur le <a href="https://discord.com/developers/applications" target="_blank" rel="noopener">portail développeur Discord</a>, ajoutez un bot, activez l'intent <strong>Message Content</strong>, puis invitez le bot sur le serveur avec les permissions « Voir les salons », « Lire l'historique », « Envoyer des messages », « Intégrer des liens », « Ajouter des réactions », « Créer des fils publics » et « Envoyer des messages dans les fils ».</p>
				<p>URL de redirection OAuth2 à déclarer : <code><?php echo esc_html( OAuth::redirect_uri() ); ?></code></p>
				<table class="form-table">
					<?php
					self::field( 'discord_client_id', 'Client ID (Application ID)' );
					self::field( 'discord_client_secret', 'Client secret', 'Laisser vide pour conserver la valeur enregistrée.' );
					self::field( 'discord_bot_token', 'Jeton du bot', 'Laisser vide pour conserver la valeur enregistrée. En production, préférez la constante MM_DISCORD_BOT_TOKEN dans wp-config.php.' );
					self::field( 'discord_guild_id', 'ID du serveur', 'Clic droit sur le serveur → « Copier l\'identifiant » (mode développeur activé).' );
					self::field( 'discord_announce_channel', 'Salon d\'annonces', 'ID du salon où le site publie les appels à joueureuses.' );
					self::field( 'discord_import_channels', 'Salons à lire', 'IDs séparés par des virgules. Vide = salon d\'annonces.' );
					self::field( 'discord_signup_emoji', 'Emoji d\'inscription', 'Réaction qui vaut manifestation d\'intérêt (ex. ✅).' );
					self::field( 'discord_adherent_role_id', 'ID du rôle Discord « adhérent·e »', 'Optionnel : à la connexion avec Discord, ce rôle donne le rôle adhérent·e sur le site.' );
					?>
					<tr><th><label for="mm-discord_inscription">Création de compte par Discord</label></th><td>
						<select id="mm-discord_inscription" name="mm_settings[discord_inscription]" <?php disabled( self::locked( 'discord_inscription' ) ); ?>>
							<?php foreach ( OAuth::INSCRIPTIONS as $value => $label ) : ?>
								<option value="<?php echo esc_attr( $value ); ?>" <?php selected( Settings::get( 'discord_inscription' ), $value ); ?>><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
						</select>
						<p class="description">Qui peut se créer un compte sur le site avec « Se connecter avec Discord ». « Membres du serveur » demande l'ID du serveur ci-dessus. Une personne qui a déjà un compte peut toujours relier Discord.</p>
					</td></tr>
					<?php
					self::field( 'discord_publish_enabled', 'Publication', 'Publier les appels à joueureuses sur Discord', 'checkbox' );
					self::field( 'discord_import_enabled', 'Import', 'Lire les salons toutes les 15 minutes (annonces et réactions)', 'checkbox' );
					?>
				</table>
				<?php submit_button( 'Enregistrer' ); ?>
			</form>

			<h2 id="mm-questionnaire-site">Questionnaire du site</h2>
			<p>Questionnaire de casting commun à l'association. Il sert de point de départ à chaque nouveau scénario, et s'applique tel quel aux scénarios qui choisissent « Utiliser le questionnaire du site ». Le modifier change le questionnaire de leurs parties, sans effacer les réponses déjà reçues.</p>
			<?php $site = \MurderManager\Forms\FormSchema::get( \MurderManager\Forms\FormSchema::OBJET_SITE, 0 ); ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'mm_questionnaire_site' ); ?>
				<input type="hidden" name="action" value="mm_questionnaire_site">
				<?php FormBuilder::builder( $site ?? \MurderManager\Forms\FormSchema::default_schema() ); ?>
				<p>
					<?php submit_button( 'Enregistrer le questionnaire', 'primary', 'enregistrer', false ); ?>
					<?php if ( null !== $site ) : ?>
						<button type="submit" name="reinitialiser" value="1" class="button" onclick="return confirm( 'Revenir au questionnaire livré avec le plugin ?' );">Revenir au questionnaire d'origine</button>
					<?php endif; ?>
				</p>
			</form>

			<h2>Outils HelloAsso</h2>
			<p>
				<?php foreach ( array( 'test' => 'Tester la connexion', 'adhesions' => 'Lire les adhésions maintenant', 'billets' => 'Relire les billetteries' ) as $outil => $label ) : ?>
					<a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=mm_helloasso&outil=' . $outil ), 'mm_helloasso_' . $outil ) ); ?>"><?php echo esc_html( $label ); ?></a>
				<?php endforeach; ?>
			</p>
			<?php $sync = get_option( 'mm_helloasso_last_sync' ); ?>
			<?php if ( $sync ) : ?>
				<p class="description">Dernière lecture des adhésions : <?php echo esc_html( \MurderManager\Util::format_datetime( $sync['date'] ) . ' — ' . $sync['report']['lues'] . ' adhésion(s), ' . $sync['report']['reliees'] . ' compte(s) adhérent·e(s)' ); ?></p>
			<?php endif; ?>

			<h2>Outils Discord</h2>
			<p>
				<a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=mm_discord_test' ), 'mm_discord_test' ) ); ?>">Tester la connexion du bot</a>
				<a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=mm_discord_import_now' ), 'mm_discord_import_now' ) ); ?>">Lire les salons maintenant</a>
			</p>
			<?php if ( $last ) : ?>
				<p class="description">
					Dernier import : <?php echo esc_html( $last['date'] ); ?> —
					<?php echo (int) $last['report']['messages']; ?> message(s) lu(s), <?php echo (int) $last['report']['annonces']; ?> annonce(s), <?php echo (int) $last['report']['candidatures']; ?> candidature(s).
					<?php if ( $last['report']['erreurs'] ) : ?><br><span class="mm-warn"><?php echo esc_html( implode( ' | ', $last['report']['erreurs'] ) ); ?></span><?php endif; ?>
				</p>
			<?php endif; ?>
			<p class="description">Reprendre l'historique : <code>wp mm discord import --depuis=2024-09-01</code></p>
		</div>
		<?php
	}

	public static function save(): void {
		check_admin_referer( 'mm_save_settings' );
		if ( ! current_user_can( 'mm_manage_all' ) ) {
			wp_die( 'Accès refusé.', 'Accès refusé', array( 'response' => 403 ) );
		}
		$input   = wp_unslash( (array) ( $_POST['mm_settings'] ?? array() ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$current = Settings::all();
		$clean   = $current;
		foreach ( Settings::defaults() as $key => $default ) {
			if ( self::locked( $key ) ) {
				continue;
			}
			if ( is_int( $default ) ) {
				$clean[ $key ] = isset( $input[ $key ] ) ? absint( $input[ $key ] ) : 0;
				continue;
			}
			if ( ! array_key_exists( $key, $input ) ) {
				continue;
			}
			$value = trim( sanitize_text_field( (string) $input[ $key ] ) );
			if ( in_array( $key, self::SECRETS, true ) && '' === $value ) {
				continue; // Secret laissé vide : on garde l'ancien.
			}
			if ( 'discord_inscription' === $key && ! isset( OAuth::INSCRIPTIONS[ $value ] ) ) {
				$value = 'serveur';
			}
			$clean[ $key ] = 'adherent_role' === $key && $value && ! get_role( $value ) ? Roles::ROLE_ADHERENT : $value;
		}
		update_option( Settings::OPTION, $clean );
		Importer::schedule();
		\MurderManager\HelloAsso\Client::forget_token();
		\MurderManager\HelloAsso\Adhesions::schedule();
		\MurderManager\HelloAsso\Billetterie::schedule();
		wp_safe_redirect( self::url( array( 'mm_ok' => 'Réglages enregistrés.' ) ) );
		exit;
	}

	public static function save_questionnaire(): void {
		check_admin_referer( 'mm_questionnaire_site' );
		if ( ! current_user_can( 'mm_manage_all' ) ) {
			wp_die( 'Accès refusé.', 'Accès refusé', array( 'response' => 403 ) );
		}
		$ok = \MurderManager\Forms\FormSchema::save_mode(
			\MurderManager\Forms\FormSchema::OBJET_SITE,
			0,
			empty( $_POST['reinitialiser'] ) ? 'custom' : 'inherit',
			(string) wp_unslash( $_POST['mm_form_schema'] ?? '' ) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- schéma nettoyé par FormSchema::sanitize
		);
		$arg = is_wp_error( $ok ) ? array( 'mm_err' => $ok->get_error_message() ) : array( 'mm_ok' => empty( $_POST['reinitialiser'] ) ? 'Questionnaire du site enregistré.' : 'Questionnaire d\'origine rétabli.' );
		wp_safe_redirect( self::url( $arg ) . '#mm-questionnaire-site' );
		exit;
	}

	public static function test(): void {
		check_admin_referer( 'mm_discord_test' );
		if ( ! current_user_can( 'mm_manage_all' ) ) {
			wp_die( 'Accès refusé.', 'Accès refusé', array( 'response' => 403 ) );
		}
		$me = Client::is_configured() ? Client::me() : new \WP_Error( 'mm', 'Jeton du bot manquant.' );
		$arg = is_wp_error( $me ) ? array( 'mm_err' => $me->get_error_message() ) : array( 'mm_ok' => 'Connecté en tant que ' . ( $me['username'] ?? '?' ) . '.' );
		wp_safe_redirect( self::url( $arg ) );
		exit;
	}

	public static function import_now(): void {
		check_admin_referer( 'mm_discord_import_now' );
		if ( ! current_user_can( 'mm_manage_all' ) ) {
			wp_die( 'Accès refusé.', 'Accès refusé', array( 'response' => 403 ) );
		}
		$r   = Importer::run();
		$msg = sprintf( '%d message(s) lu(s), %d annonce(s) à valider, %d candidature(s) créée(s).', $r['messages'], $r['annonces'], $r['candidatures'] );
		$arg = $r['erreurs'] ? array( 'mm_err' => $msg . ' Erreurs : ' . implode( ' | ', $r['erreurs'] ) ) : array( 'mm_ok' => $msg );
		wp_safe_redirect( self::url( $arg ) );
		exit;
	}
}

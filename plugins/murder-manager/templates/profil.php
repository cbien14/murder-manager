<?php
/**
 * Mon profil : nom, e-mail, mot de passe, Discord, adhésion.
 * Surchargeable : {theme}/murder-manager/profil.php
 *
 * @var WP_User     $user
 * @var string[]    $noms        noms que l'on peut afficher
 * @var array|false $en_attente  changement d'e-mail à confirmer (méta _new_email)
 * @var bool        $provisoire  compte créé par Discord, sans vraie adresse
 * @var int         $sessions    nombre de connexions ouvertes
 */

use MurderManager\Discord\OAuth;
use MurderManager\Front\Pages;
use MurderManager\Front\Profil;
use MurderManager\Front\Templates;
use MurderManager\HelloAsso\Adhesions;
use MurderManager\Membership;

defined( 'ABSPATH' ) || exit;

$form = static function ( string $section ) use ( $user ): void {
	printf( '<form method="post" action="%s" class="mm-form">', esc_url( admin_url( 'admin-post.php' ) ) );
	printf( '<input type="hidden" name="action" value="%s"><input type="hidden" name="section" value="%s">', esc_attr( Profil::ACTION ), esc_attr( $section ) );
	wp_nonce_field( Profil::ACTION . '_' . $user->ID );
};
$email_reel = $provisoire ? '' : $user->user_email;
?>
<div class="mm mm-espace mm-profil">
	<?php echo \MurderManager\Mj\Router::volets( '' ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
	<p><a href="<?php echo esc_url( Pages::espace_url() ); ?>">← Mon espace</a></p>
	<h2>Mon profil</h2>
	<?php echo Templates::flash_html(); // phpcs:ignore WordPress.Security.EscapeOutput ?>

	<section class="mm-section mm-card">
		<h3>Mon nom</h3>
		<?php $form( 'nom' ); ?>
			<p><label for="mm-prenom">Prénom</label><input type="text" id="mm-prenom" name="first_name" value="<?php echo esc_attr( $user->first_name ); ?>" autocomplete="given-name"></p>
			<p><label for="mm-nom">Nom</label><input type="text" id="mm-nom" name="last_name" value="<?php echo esc_attr( $user->last_name ); ?>" autocomplete="family-name"></p>
			<p><label for="mm-pseudo">Pseudo <span class="mm-muted">(obligatoire)</span></label><input type="text" id="mm-pseudo" name="nickname" value="<?php echo esc_attr( $user->nickname ); ?>" required autocomplete="nickname"></p>
			<p>
				<label for="mm-affiche">Nom affiché sur le site</label>
				<select id="mm-affiche" name="display_name">
					<?php foreach ( $noms as $n ) : ?>
						<option value="<?php echo esc_attr( $n ); ?>" <?php selected( $user->display_name, $n ); ?>><?php echo esc_html( $n ); ?></option>
					<?php endforeach; ?>
				</select>
				<span class="mm-help">C'est le nom que voient les MJ et les autres joueureuses. Enregistre d'abord un prénom ou un nom pour pouvoir l'afficher.</span>
			</p>
			<p><button type="submit" class="mm-button">Enregistrer</button></p>
		</form>
	</section>

	<section class="mm-section mm-card">
		<h3>Mon e-mail</h3>
		<?php if ( $provisoire ) : ?>
			<p class="mm-notice">Ton compte a été créé avec Discord et n'a pas encore d'adresse e-mail : ajoutes-en une pour recevoir les nouvelles de tes parties.</p>
		<?php endif; ?>
		<?php if ( is_array( $en_attente ) && ! empty( $en_attente['newemail'] ) ) : ?>
			<div class="mm-notice">
				<p>En attente de confirmation : <strong><?php echo esc_html( $en_attente['newemail'] ); ?></strong>. Ouvre le lien reçu à cette adresse.</p>
				<?php $form( 'email_annuler' ); ?><button type="submit" class="mm-button mm-button-small mm-button-light">Annuler ce changement</button></form>
			</div>
		<?php endif; ?>
		<?php $form( 'email' ); ?>
			<p><label for="mm-email">Adresse e-mail</label><input type="email" id="mm-email" name="email" value="<?php echo esc_attr( $email_reel ); ?>" required autocomplete="email"></p>
			<p class="mm-help">Un lien de confirmation est envoyé à la nouvelle adresse : elle ne remplace l'ancienne qu'une fois ce lien ouvert.</p>
			<p><button type="submit" class="mm-button">Changer d'adresse</button></p>
		</form>
	</section>

	<section class="mm-section mm-card">
		<h3>Mon mot de passe</h3>
		<?php $form( 'mdp' ); ?>
			<p><label for="mm-pass1">Nouveau mot de passe</label><input type="password" id="mm-pass1" name="pass1" required autocomplete="new-password"></p>
			<p><label for="mm-pass2">Le même, encore une fois</label><input type="password" id="mm-pass2" name="pass2" required autocomplete="new-password"></p>
			<p><button type="submit" class="mm-button">Changer de mot de passe</button></p>
		</form>
		<?php if ( $sessions > 1 ) : ?>
			<?php $form( 'sessions' ); ?>
				<p class="mm-muted">Tu es connecté·e sur <?php echo (int) $sessions; ?> appareils ou navigateurs.
				<button type="submit" class="mm-button mm-button-small mm-button-light">Me déconnecter partout ailleurs</button></p>
			</form>
		<?php endif; ?>
	</section>

	<?php if ( OAuth::is_configured() ) : ?>
		<section class="mm-section mm-card">
			<h3>Discord</h3>
			<?php $discord = (string) get_user_meta( $user->ID, 'mm_discord_username', true ); ?>
			<?php if ( $discord ) : ?>
				<p>Compte relié : <strong><?php echo esc_html( $discord ); ?></strong></p>
				<p>
					<a class="mm-button mm-button-light" href="<?php echo esc_url( OAuth::start_url( Profil::url(), true ) ); ?>">Changer de compte Discord</a>
					<?php OAuth::form_delier( $user->ID, 'mm-button mm-button-light', 'Délier Discord' ); ?>
				</p>
			<?php else : ?>
				<p>Relie ton compte Discord pour que tes inscriptions faites sur le serveur apparaissent dans ton espace.</p>
				<p><a class="mm-button mm-button-discord" href="<?php echo esc_url( OAuth::start_url( Profil::url(), true ) ); ?>">Relier Discord</a></p>
			<?php endif; ?>
		</section>
	<?php endif; ?>

	<section class="mm-section mm-card">
		<h3>Mon adhésion</h3>
		<?php if ( Membership::is_adherent( $user->ID ) && ! get_user_meta( $user->ID, Adhesions::META_FIN, true ) ) : ?>
			<p>Tu es adhérent·e de l'association.</p>
		<?php elseif ( ! Membership::is_adherent( $user->ID ) && ! \MurderManager\Settings::get( 'helloasso_page_adhesion' ) ) : ?>
			<p class="mm-muted">Tu n'es pas adhérent·e de l'association.</p>
		<?php endif; ?>
		<?php Adhesions::statut_html( $user->ID ); ?>
	</section>

	<p class="mm-muted"><a href="<?php echo esc_url( wp_logout_url( home_url( '/' ) ) ); ?>">Me déconnecter</a></p>
</div>

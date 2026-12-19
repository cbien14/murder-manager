<?php
/**
 * Invitation à se connecter.
 *
 * @var string $redirect
 */
defined( 'ABSPATH' ) || exit;
?>
<div class="mm mm-login">
	<p>Connecte-toi pour retrouver tes parties, tes personnages et tes documents.</p>
	<p class="mm-login-buttons">
		<a class="mm-button" href="<?php echo esc_url( wp_login_url( $redirect ) ); ?>">Se connecter</a>
		<?php do_action( 'mm_login_buttons', $redirect ); ?>
	</p>
</div>

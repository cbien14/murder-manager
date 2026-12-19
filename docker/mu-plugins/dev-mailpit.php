<?php
/**
 * Plugin Name: Dev — Mailpit
 * Description: Environnement local uniquement : tous les e-mails partent vers Mailpit (http://localhost:8025).
 */

if ( 'local' !== wp_get_environment_type() ) {
	return;
}

add_action(
	'phpmailer_init',
	static function ( $phpmailer ) {
		$phpmailer->isSMTP();
		$phpmailer->Host     = 'mailpit';
		$phpmailer->Port     = 1025;
		$phpmailer->SMTPAuth = false;
		$phpmailer->SMTPAutoTLS = false;
	}
);

add_filter( 'wp_mail_from', static fn() => 'murders-dev@localhost.test' );

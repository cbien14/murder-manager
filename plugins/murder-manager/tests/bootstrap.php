<?php
/**
 * Bootstrap PHPUnit : bibliothèque de tests WordPress (wp-phpunit) + plugin.
 * À lancer dans le conteneur : ./dev.ps1 test
 */

require dirname( __DIR__ ) . '/vendor/autoload.php';

putenv( 'WP_PHPUNIT__TESTS_CONFIG=' . __DIR__ . '/wp-tests-config.php' );
$mm_tests_dir = getenv( 'WP_PHPUNIT__DIR' );

require_once $mm_tests_dir . '/includes/functions.php';

tests_add_filter(
	'muplugins_loaded',
	static function () {
		require dirname( __DIR__ ) . '/murder-manager.php';
	}
);

tests_add_filter(
	'init',
	static function () {
		// Tables et rôles, comme à l'activation.
		\MurderManager\Schema::install();
		\MurderManager\Roles::install();
	},
	0
);

require $mm_tests_dir . '/includes/bootstrap.php';
require __DIR__ . '/TestCase.php';

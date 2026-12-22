<?php
/**
 * Plugin Name:       Murder Manager
 * Description:       Organisation des parties de murder : appels à joueurs, sondage de dates, formulaires de casting, distribution des fiches, synchronisation Discord.
 * Version:           0.2.3
 * Requires at least: 6.4
 * Requires PHP:      8.1
 * License:           GPL-2.0-or-later
 * Text Domain:       murder-manager
 */

defined( 'ABSPATH' ) || exit;

define( 'MM_VERSION', '0.2.3' );
define( 'MM_FILE', __FILE__ );
define( 'MM_DIR', plugin_dir_path( __FILE__ ) );
define( 'MM_URL', plugin_dir_url( __FILE__ ) );

// Autoload PSR-4 autonome : le plugin ne dépend pas de composer en production.
spl_autoload_register(
	static function ( string $class ): void {
		$prefix = 'MurderManager\\';
		if ( 0 !== strncmp( $class, $prefix, strlen( $prefix ) ) ) {
			return;
		}
		$file = MM_DIR . 'src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
		if ( is_readable( $file ) ) {
			require $file;
		}
	}
);

register_activation_hook( __FILE__, array( \MurderManager\Plugin::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( \MurderManager\Plugin::class, 'deactivate' ) );

add_action( 'plugins_loaded', array( \MurderManager\Plugin::class, 'boot' ) );

<?php
namespace MurderManager\Front;

defined( 'ABSPATH' ) || exit;

/**
 * Gabarits front, surchargeables par le thème dans {theme}/murder-manager/{nom}.php.
 */
final class Templates {

	public static function render( string $name, array $vars = array() ): string {
		$file = locate_template( 'murder-manager/' . $name . '.php' );
		if ( ! $file ) {
			$file = MM_DIR . 'templates/' . $name . '.php';
		}
		if ( ! is_readable( $file ) ) {
			return '';
		}
		ob_start();
		( static function ( string $__file, array $__vars ) {
			extract( $__vars, EXTR_SKIP ); // phpcs:ignore WordPress.PHP.DontExtract
			include $__file;
		} )( $file, $vars );
		return (string) ob_get_clean();
	}

	/** Message flash (une seule lecture) pour l'utilisateur courant. */
	public static function flash( ?string $message = null, string $type = 'ok' ): ?array {
		$uid = get_current_user_id();
		if ( ! $uid ) {
			return null;
		}
		$key = 'mm_flash_' . $uid;
		if ( null !== $message ) {
			set_transient( $key, array( 'type' => $type, 'message' => $message ), 120 );
			return null;
		}
		$flash = get_transient( $key );
		if ( $flash ) {
			delete_transient( $key );
		}
		return $flash ?: null;
	}

	public static function flash_html(): string {
		$flash = self::flash();
		if ( ! $flash ) {
			return '';
		}
		return sprintf( '<div class="mm-notice mm-notice-%s" role="status">%s</div>', esc_attr( $flash['type'] ), esc_html( $flash['message'] ) );
	}
}

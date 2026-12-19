<?php
namespace MurderManager\Files;

defined( 'ABSPATH' ) || exit;

/**
 * Téléchargement contrôlé : admin-post.php?action=mm_download&doc=ID
 */
final class DownloadController {

	public static function register(): void {
		add_action( 'admin_post_mm_download', array( self::class, 'download' ) );
		add_action( 'admin_post_nopriv_mm_download', array( self::class, 'login' ) );
	}

	public static function login(): void {
		wp_safe_redirect( wp_login_url( Documents::url( absint( $_GET['doc'] ?? 0 ) ) ) );
		exit;
	}

	public static function download(): void {
		$doc     = Documents::get( absint( $_GET['doc'] ?? 0 ) );
		$user_id = get_current_user_id();
		if ( ! $doc || ! Documents::can_download( $user_id, $doc ) ) {
			wp_die( 'Ce document n\'est pas (encore) disponible pour vous.', 'Accès refusé', array( 'response' => 403 ) );
		}
		$path = ProtectedStorage::path( $doc->fichier );
		if ( ! is_readable( $path ) ) {
			wp_die( 'Fichier introuvable.', '', array( 'response' => 404 ) );
		}
		Documents::log_download( (int) $doc->id, $user_id );

		$inline = in_array( $doc->mime, array( 'application/pdf', 'image/jpeg', 'image/png', 'image/webp', 'text/plain' ), true );
		nocache_headers();
		header( 'Content-Type: ' . $doc->mime );
		header( 'Content-Length: ' . filesize( $path ) );
		header( 'Content-Disposition: ' . ( $inline ? 'inline' : 'attachment' ) . '; filename="' . rawurlencode( $doc->nom_original ) . '"; filename*=UTF-8\'\'' . rawurlencode( $doc->nom_original ) );
		header( 'X-Content-Type-Options: nosniff' );
		while ( ob_get_level() ) {
			ob_end_clean();
		}
		readfile( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		exit;
	}
}

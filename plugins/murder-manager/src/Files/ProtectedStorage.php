<?php
namespace MurderManager\Files;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Stockage des documents dans uploads/murder-manager/, protégé contre l'accès direct
 * (.htaccess pour Apache + noms de fichiers aléatoires pour les autres serveurs).
 */
final class ProtectedStorage {

	/** Extensions autorisées => type MIME. */
	public const MIMES = array(
		'pdf'  => 'application/pdf',
		'doc'  => 'application/msword',
		'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
		'odt'  => 'application/vnd.oasis.opendocument.text',
		'txt'  => 'text/plain',
		'md'   => 'text/plain',
		'jpg'  => 'image/jpeg',
		'jpeg' => 'image/jpeg',
		'png'  => 'image/png',
		'webp' => 'image/webp',
		'mp3'  => 'audio/mpeg',
		'zip'  => 'application/zip',
	);

	public static function dir(): string {
		$dir = trailingslashit( wp_upload_dir( null, false )['basedir'] ) . 'murder-manager/';
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}
		if ( ! file_exists( $dir . '.htaccess' ) ) {
			file_put_contents( $dir . '.htaccess', "# Murder Manager : accès direct interdit\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
		if ( ! file_exists( $dir . 'index.php' ) ) {
			file_put_contents( $dir . 'index.php', "<?php // Silence.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
		return $dir;
	}

	/**
	 * @return array{fichier:string,mime:string,taille:int}|WP_Error
	 */
	public static function store( array $file, bool $is_upload = true ): array|WP_Error {
		if ( ! empty( $file['error'] ) ) {
			return new WP_Error( 'mm_upload', 'Erreur lors du téléversement (code ' . (int) $file['error'] . ').' );
		}
		$tmp = (string) ( $file['tmp_name'] ?? '' );
		if ( ! $tmp || ! file_exists( $tmp ) || ( $is_upload && ! is_uploaded_file( $tmp ) ) ) {
			return new WP_Error( 'mm_upload', 'Fichier manquant.' );
		}
		$check = wp_check_filetype_and_ext( $tmp, (string) $file['name'], self::MIMES );
		if ( ! $check['ext'] || ! $check['type'] ) {
			return new WP_Error( 'mm_upload', 'Type de fichier non autorisé (PDF, documents texte, images, audio ou zip).' );
		}
		$name = wp_generate_password( 32, false ) . '.' . $check['ext'];
		$dest = self::dir() . $name;
		$ok   = $is_upload ? move_uploaded_file( $tmp, $dest ) : copy( $tmp, $dest );
		if ( ! $ok ) {
			return new WP_Error( 'mm_upload', 'Impossible d\'enregistrer le fichier.' );
		}
		return array(
			'fichier' => $name,
			'mime'    => $check['type'],
			'taille'  => (int) filesize( $dest ),
		);
	}

	public static function path( string $fichier ): string {
		return self::dir() . basename( $fichier );
	}

	public static function remove( string $fichier ): void {
		$path = self::path( $fichier );
		if ( is_file( $path ) ) {
			wp_delete_file( $path );
		}
	}
}

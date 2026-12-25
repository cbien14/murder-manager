<?php
namespace MurderManager;

defined( 'ABSPATH' ) || exit;

/**
 * Envoi d'e-mails HTML simples aux joueurs et MJ.
 */
final class Mail {

	/**
	 * @param int|int[] $user_ids
	 * @param string    $subject
	 * @param string    $body_html contenu (paragraphes HTML), échappé par l'appelant
	 */
	public static function to_users( $user_ids, string $subject, string $body_html ): int {
		$sent = 0;
		foreach ( array_unique( array_filter( array_map( 'intval', (array) $user_ids ) ) ) as $uid ) {
			$user = get_userdata( $uid );
			if ( ! $user || ! is_email( $user->user_email ) ) {
				continue;
			}
			$html = self::wrap( '<p>' . Emails::remplacer( esc_html( Emails::accueil() ), array( 'nom' => $user->display_name ), true ) . '</p>' . $body_html );
			if ( wp_mail( $user->user_email, '[' . wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) . '] ' . $subject, $html, array( 'Content-Type: text/html; charset=UTF-8' ) ) ) {
				++$sent;
			}
		}
		return $sent;
	}

	public static function link( string $url, string $label ): string {
		return sprintf( '<p><a href="%s" style="display:inline-block;padding:10px 18px;background:#5b2a86;color:#fff;text-decoration:none;border-radius:4px">%s</a></p>', esc_url( $url ), esc_html( $label ) );
	}

	private static function wrap( string $content ): string {
		return '<div style="font-family:Georgia,serif;max-width:600px;margin:auto;color:#222;line-height:1.5">'
			. $content
			. '<hr style="border:none;border-top:1px solid #ddd"><p style="font-size:12px;color:#777">' . esc_html( Emails::pied() ) . '</p></div>';
	}
}

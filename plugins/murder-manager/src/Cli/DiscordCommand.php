<?php
namespace MurderManager\Cli;

use MurderManager\Discord\Client;
use MurderManager\Discord\Importer;
use MurderManager\Discord\Publisher;
use WP_CLI;

defined( 'ABSPATH' ) || exit;

/**
 * Outils Discord.
 */
final class DiscordCommand {

	/**
	 * Lit les salons Discord configurés (annonces → imports à valider, réactions → candidatures).
	 *
	 * ## OPTIONS
	 *
	 * [--depuis=<date>]
	 * : Reprendre l'historique depuis cette date (AAAA-MM-JJ), pour récupérer les anciennes orgas.
	 *
	 * ## EXAMPLES
	 *
	 *     wp mm discord import --depuis=2024-09-01
	 *
	 * @param array $args
	 * @param array $assoc
	 */
	public function import( $args, $assoc ): void {
		$since = null;
		if ( ! empty( $assoc['depuis'] ) ) {
			$since = strtotime( $assoc['depuis'] . ' 00:00:00' );
			if ( ! $since ) {
				WP_CLI::error( 'Date invalide.' );
			}
		}
		$r = Importer::run( $since );
		foreach ( $r['erreurs'] as $e ) {
			WP_CLI::warning( $e );
		}
		WP_CLI::success( sprintf( '%d message(s) lu(s), %d annonce(s) à valider, %d candidature(s) créée(s).', $r['messages'], $r['annonces'], $r['candidatures'] ) );
	}

	/**
	 * Publie ou met à jour l'annonce Discord d'une partie.
	 *
	 * <partie_id>
	 * : ID de la partie.
	 */
	public function publish( $args ): void {
		$r = Publisher::sync( (int) $args[0] );
		is_wp_error( $r ) ? WP_CLI::error( $r->get_error_message() ) : WP_CLI::success( 'Annonce publiée / mise à jour.' );
	}

	/**
	 * Vérifie le jeton du bot.
	 */
	public function test(): void {
		$me = Client::me();
		is_wp_error( $me ) ? WP_CLI::error( $me->get_error_message() ) : WP_CLI::success( 'Bot connecté : ' . ( $me['username'] ?? '?' ) );
	}
}

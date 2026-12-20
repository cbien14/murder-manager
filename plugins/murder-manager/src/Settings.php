<?php
namespace MurderManager;

defined( 'ABSPATH' ) || exit;

/**
 * Accès aux réglages (option unique mm_settings).
 */
final class Settings {

	public const OPTION = 'mm_settings';

	public static function defaults(): array {
		return array(
			'adherent_role'          => Roles::ROLE_ADHERENT,
			'adherent_meta_key'      => '',
			'adherent_meta_value'    => '',
			// 'membres' ou 'adherents' ; accord d'un administrateur avant l'ouverture de l'appel ; limites des documents.
			'proposer_partie'        => 'membres',
			'validation_requise'     => 0,
			'doc_max_mo'             => 20,
			'doc_max_nombre'         => 60,
			'page_espace'            => 0,
			'page_appels'            => 0,
			'discord_client_id'      => '',
			'discord_client_secret'  => '',
			'discord_bot_token'      => '',
			'discord_guild_id'       => '',
			'discord_announce_channel' => '',
			'discord_import_channels'  => '',
			'discord_signup_emoji'     => '✅',
			'discord_adherent_role_id' => '',
			'discord_import_enabled'   => 0,
			'discord_publish_enabled'  => 0,
		);
	}

	public static function all(): array {
		$saved = get_option( self::OPTION, array() );
		return array_merge( self::defaults(), is_array( $saved ) ? $saved : array() );
	}

	public static function get( string $key ) {
		// Les réglages Discord peuvent être fixés dans wp-config.php (ex. MM_DISCORD_BOT_TOKEN) : recommandé en production.
		$constant = 'MM_' . strtoupper( $key );
		if ( str_starts_with( $key, 'discord_' ) && defined( $constant ) ) {
			return constant( $constant );
		}
		$all = self::all();
		return $all[ $key ] ?? null;
	}

	public static function set( string $key, $value ): void {
		$all         = self::all();
		$all[ $key ] = $value;
		update_option( self::OPTION, $all );
	}
}

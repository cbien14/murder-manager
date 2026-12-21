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
			'helloasso_client_id'      => '',
			'helloasso_client_secret'  => '',
			'helloasso_org'            => '',
			// Mode test (sandbox HelloAsso) activé par défaut : aucun vrai paiement tant qu'on ne le décoche pas.
			'helloasso_sandbox'        => 1,
			'helloasso_forms_adhesion' => '',
			'helloasso_saison_debut'   => '01/09',
			'helloasso_grace_jours'    => 30,
			'helloasso_page_adhesion'  => '',
			// Création des billetteries par l'API : demande le privilège FormAdministration, réservé aux partenaires HelloAsso.
			'helloasso_creation_api'   => 0,
			// Prix par défaut des billetteries (euros saisis), proposés pour chaque nouvelle partie.
			'billet_prix_non_adherent' => '',
			'billet_prix_adherent'     => '',
			'billet_prix_mj_adherent'  => '',
			'billet_apres_casting'     => 0,
		);
	}

	public static function all(): array {
		$saved = get_option( self::OPTION, array() );
		return array_merge( self::defaults(), is_array( $saved ) ? $saved : array() );
	}

	public static function get( string $key ) {
		// Les réglages Discord peuvent être fixés dans wp-config.php (ex. MM_DISCORD_BOT_TOKEN) : recommandé en production.
		$constant = 'MM_' . strtoupper( $key );
		if ( ( str_starts_with( $key, 'discord_' ) || str_starts_with( $key, 'helloasso_' ) ) && defined( $constant ) ) {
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

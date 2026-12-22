<?php
namespace MurderManager;

defined( 'ABSPATH' ) || exit;

/**
 * Tables custom du plugin. Les migrations passent par dbDelta, pilotées par l'option mm_db_version.
 */
final class Schema {

	public const DB_VERSION = '7';

	/** Noms courts des tables (sans préfixe). */
	public const TABLES = array(
		'dates',
		'candidatures',
		'disponibilites',
		'formulaires',
		'reponses',
		'documents',
		'telechargements',
		'discord_imports',
		'adhesions',
		'paiements',
	);

	public static function table( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . 'mm_' . $name;
	}

	public static function maybe_upgrade(): void {
		if ( get_option( 'mm_db_version' ) !== self::DB_VERSION ) {
			self::install();
		}
	}

	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset = $wpdb->get_charset_collate();
		$t       = array_combine( self::TABLES, array_map( array( self::class, 'table' ), self::TABLES ) );

		// dbDelta exige : deux espaces après PRIMARY KEY, une colonne par ligne.
		$sql = array();

		$sql[] = "CREATE TABLE {$t['dates']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  partie_id bigint(20) unsigned NOT NULL,
  debut datetime NOT NULL,
  fin datetime NULL,
  PRIMARY KEY  (id),
  KEY partie_id (partie_id)
) $charset;";

		$sql[] = "CREATE TABLE {$t['candidatures']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  partie_id bigint(20) unsigned NOT NULL,
  user_id bigint(20) unsigned NULL,
  discord_id varchar(32) NULL,
  discord_nom varchar(100) NULL,
  statut varchar(20) NOT NULL DEFAULT 'candidat',
  personnage_id bigint(20) unsigned NULL,
  source varchar(20) NOT NULL DEFAULT 'site',
  commentaire text NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY partie_user (partie_id,user_id),
  UNIQUE KEY partie_discord (partie_id,discord_id),
  KEY user_id (user_id),
  KEY statut (statut)
) $charset;";

		$sql[] = "CREATE TABLE {$t['disponibilites']} (
  candidature_id bigint(20) unsigned NOT NULL,
  date_id bigint(20) unsigned NOT NULL,
  reponse varchar(12) NOT NULL,
  PRIMARY KEY  (candidature_id,date_id),
  KEY date_id (date_id)
) $charset;";

		$sql[] = "CREATE TABLE {$t['formulaires']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  objet_type varchar(20) NOT NULL,
  objet_id bigint(20) unsigned NOT NULL,
  schema_json longtext NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY objet (objet_type,objet_id)
) $charset;";

		$sql[] = "CREATE TABLE {$t['reponses']} (
  candidature_id bigint(20) unsigned NOT NULL,
  reponses_json longtext NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (candidature_id)
) $charset;";

		$sql[] = "CREATE TABLE {$t['documents']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  partie_id bigint(20) unsigned NOT NULL,
  scenario_id bigint(20) unsigned NOT NULL DEFAULT 0,
  source_id bigint(20) unsigned NULL,
  type varchar(20) NOT NULL,
  personnage_id bigint(20) unsigned NULL,
  titre varchar(200) NOT NULL,
  fichier varchar(255) NOT NULL,
  nom_original varchar(255) NOT NULL,
  mime varchar(100) NOT NULL,
  taille bigint(20) unsigned NOT NULL DEFAULT 0,
  visible_a_partir datetime NULL,
  distribue_le datetime NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY partie_id (partie_id),
  KEY scenario_id (scenario_id)
) $charset;";

		$sql[] = "CREATE TABLE {$t['telechargements']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  document_id bigint(20) unsigned NOT NULL,
  user_id bigint(20) unsigned NOT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY document_id (document_id)
) $charset;";

		$sql[] = "CREATE TABLE {$t['discord_imports']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  message_id varchar(32) NOT NULL,
  channel_id varchar(32) NOT NULL,
  auteur_discord_id varchar(32) NOT NULL,
  auteur_nom varchar(100) NOT NULL,
  contenu longtext NOT NULL,
  poste_le datetime NOT NULL,
  donnees_json longtext NULL,
  partie_id bigint(20) unsigned NULL,
  statut varchar(20) NOT NULL DEFAULT 'a_valider',
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY message_id (message_id),
  KEY statut (statut)
) $charset;";

		// Adhésions lues sur HelloAsso (une ligne par adhésion payée).
		$sql[] = "CREATE TABLE {$t['adhesions']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  item_id varchar(32) NOT NULL,
  form_slug varchar(150) NOT NULL,
  email varchar(190) NOT NULL,
  nom varchar(150) NOT NULL DEFAULT '',
  tarif varchar(150) NOT NULL DEFAULT '',
  date_adhesion datetime NOT NULL,
  fin datetime NOT NULL,
  user_id bigint(20) unsigned NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY item_id (item_id),
  KEY email (email),
  KEY fin (fin)
) $charset;";

		// Contributions des joueurs aux parties (montants en centimes).
		$sql[] = "CREATE TABLE {$t['paiements']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  partie_id bigint(20) unsigned NOT NULL,
  candidature_id bigint(20) unsigned NOT NULL,
  user_id bigint(20) unsigned NULL,
  montant int(10) unsigned NOT NULL,
  statut varchar(20) NOT NULL,
  moyen varchar(20) NOT NULL DEFAULT 'helloasso',
  checkout_id varchar(32) NULL,
  order_id varchar(32) NULL,
  item_id varchar(32) NULL,
  tarif varchar(100) NULL,
  tarif_attendu varchar(20) NOT NULL DEFAULT '',
  note varchar(255) NULL,
  created_at datetime NOT NULL,
  paye_le datetime NULL,
  PRIMARY KEY  (id),
  KEY candidature_id (candidature_id),
  KEY partie_id (partie_id),
  KEY statut (statut),
  UNIQUE KEY item_id (item_id)
) $charset;";

		foreach ( $sql as $statement ) {
			dbDelta( $statement );
		}

		self::migrer_contributions();
		self::migrer_prix_billetterie();
		self::migrer_inclusif();
		// v6 : le tarif des adhésions HelloAsso n'est plus conservé.
		$wpdb->query( 'UPDATE ' . self::table( 'adhesions' ) . " SET tarif = '' WHERE tarif <> ''" ); // phpcs:ignore WordPress.DB
		update_option( 'mm_db_version', self::DB_VERSION );
	}

	/**
	 * Version 3 : l'ancien montant unique fixé par le MJ disparaît (les prix sont désormais ceux de la
	 * billetterie HelloAsso) ; seul le moment du paiement est gardé.
	 */
	private static function migrer_contributions(): void {
		global $wpdb;
		$rows = $wpdb->get_results( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = 'contribution'" ); // phpcs:ignore WordPress.DB
		foreach ( $rows as $row ) {
			$pid = (int) $row->post_id;
			if ( (int) $row->meta_value > 0 ) {
				$moment = (string) get_post_meta( $pid, 'contribution_moment', true );
				update_post_meta( $pid, 'billet_moment', 'casting' === $moment ? 'casting' : 'retenu' );
			}
			delete_post_meta( $pid, 'contribution' );
			delete_post_meta( $pid, 'contribution_moment' );
		}
		$wpdb->query( 'UPDATE ' . self::table( 'paiements' ) . " SET statut = 'ignore' WHERE statut IN ('en_cours', 'abandonne')" ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Version 4 : les prix ne se saisissent plus sur le site, ils sont relus dans la billetterie HelloAsso.
	 * Une partie dont tous les prix valaient 0 reste gratuite.
	 */
	private static function migrer_prix_billetterie(): void {
		global $wpdb;
		$rows = $wpdb->get_results( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = 'billet_prix'" ); // phpcs:ignore WordPress.DB
		foreach ( $rows as $row ) {
			$prix = maybe_unserialize( $row->meta_value );
			if ( is_array( $prix ) && 0 === (int) max( array_map( 'intval', $prix ?: array( 0 ) ) ) ) {
				update_post_meta( (int) $row->post_id, 'billet_gratuite', 1 );
			}
			delete_post_meta( (int) $row->post_id, 'billet_prix' );
		}
		$reglages = get_option( 'mm_settings' );
		if ( is_array( $reglages ) ) {
			foreach ( array( 'billet_prix_non_adherent', 'billet_prix_adherent', 'billet_prix_mj_adherent', 'helloasso_creation_api' ) as $cle ) {
				unset( $reglages[ $cle ] );
			}
			update_option( 'mm_settings', $reglages );
		}
	}

	/** Version 5 : écriture inclusive des noms créés par le plugin, s'ils n'ont pas été changés depuis. */
	private static function migrer_inclusif(): void {
		$page = (int) Settings::get( 'page_appels' );
		if ( $page && 'Appels à joueurs' === get_post_field( 'post_title', $page ) ) {
			wp_update_post( array( 'ID' => $page, 'post_title' => 'Appels à joueureuses' ) );
		}
		$roles = wp_roles();
		if ( isset( $roles->roles[ Roles::ROLE_ADHERENT ] ) && 'Adhérent' === $roles->roles[ Roles::ROLE_ADHERENT ]['name'] ) {
			$roles->roles[ Roles::ROLE_ADHERENT ]['name'] = 'Adhérent·e';
			update_option( $roles->role_key, $roles->roles );
		}
	}

	public static function uninstall(): void {
		global $wpdb;
		foreach ( self::TABLES as $name ) {
			$wpdb->query( 'DROP TABLE IF EXISTS ' . self::table( $name ) ); // phpcs:ignore WordPress.DB
		}
		delete_option( 'mm_db_version' );
	}
}

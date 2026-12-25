<?php
namespace MurderManager;

defined( 'ABSPATH' ) || exit;

final class Plugin {

	/** Modules disposant d'une méthode statique register(). */
	private const MODULES = array(
		Roles::class,
		PostTypes\Scenario::class,
		PostTypes\Personnage::class,
		PostTypes\Partie::class,
		Admin\Menu::class,
		Admin\PartieMetabox::class,
		Admin\CandidaturesPage::class,
		Recruitment\Notifications::class,
		Front\Pages::class,
		Front\AdminAccess::class,
		Mj\Router::class,
		Mj\Actions::class,
		Admin\Dashboard::class,
		Front\PartieView::class,
		Front\FormHandler::class,
		Front\Shortcodes::class,
		Admin\FormBuilder::class,
		Admin\CastingPage::class,
		Casting\Notifications::class,
		Files\Documents::class,
		Files\DownloadController::class,
		Admin\DocumentsPage::class,
		Admin\ScenarioDocuments::class,
		Front\Espace::class,
		Front\Profil::class,
		Lifecycle::class,
		Discord\OAuth::class,
		Discord\Publisher::class,
		Discord\Importer::class,
		Admin\SettingsPage::class,
		Admin\EmailsPage::class,
		Admin\DiscordImportsPage::class,
		HelloAsso\Adhesions::class,
		HelloAsso\Contributions::class,
		HelloAsso\Billetterie::class,
		Admin\BilletterieAdmin::class,
		Admin\HelloAssoAdmin::class,
		Admin\StatsPage::class,
		Privacy::class,
	);

	public static function boot(): void {
		Schema::maybe_upgrade();
		foreach ( self::MODULES as $module ) {
			$module::register();
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'mm seed', Cli\SeedCommand::class );
			\WP_CLI::add_command( 'mm discord', Cli\DiscordCommand::class );
		}
	}

	public static function activate(): void {
		Schema::install();
		Roles::install();
		PostTypes\Scenario::register_type();
		PostTypes\Personnage::register_type();
		PostTypes\Partie::register_type();
		Front\Pages::ensure();
		Front\Pages::endpoint();
		Mj\Router::endpoint();
		Lifecycle::schedule();
		flush_rewrite_rules();
	}

	public static function deactivate(): void {
		wp_clear_scheduled_hook( Lifecycle::HOOK );
		wp_clear_scheduled_hook( Discord\Importer::HOOK );
		wp_clear_scheduled_hook( Privacy::HOOK );
		flush_rewrite_rules();
	}
}

<?php
/**
 * The plugin: its hooks, its modules and its lifecycle.
 *
 * @package WPDoctor\AstroHeadlessBridge
 */

namespace WPDoctor\AstroHeadlessBridge;

use WPDoctor\AstroHeadlessBridge\Admin\SettingsPage;
use WPDoctor\AstroHeadlessBridge\Redirects\RedirectsModule;
use WPDoctor\AstroHeadlessBridge\Updater\CheckForUpdates;
use WPDoctor\AstroHeadlessBridge\Updater\DetailsWindow;
use WPDoctor\AstroHeadlessBridge\Updater\Updater;

/**
 * Starts the plugin once its requirements are met: adds the activation and deactivation hooks,
 * the settings screen, the translations and the updater, and registers the modules that are on.
 */
final class Plugin {

	/**
	 * The text domain, which is also the plugin's slug.
	 */
	public const TEXT_DOMAIN = 'wpdoctor-astro-headless-bridge';

	/**
	 * The running plugin, once start() has run.
	 *
	 * @var Plugin|null
	 */
	private static ?Plugin $instance = null;

	/**
	 * The module registry, built on first use and again after the module settings change.
	 *
	 * @var ModuleRegistry|null
	 */
	private ?ModuleRegistry $modules = null;

	/**
	 * Sets up the plugin.
	 *
	 * @param string $file The main plugin file.
	 */
	public function __construct( private readonly string $file ) {
	}

	/**
	 * Starts the plugin, once: the main plugin file calls this.
	 *
	 * @param string $file The main plugin file.
	 * @return Plugin The running plugin.
	 */
	public static function start( string $file ): self {
		if ( null === self::$instance ) {
			self::$instance = new self( $file );
			self::$instance->load();
		}
		return self::$instance;
	}

	/**
	 * The running plugin.
	 *
	 * @return Plugin|null Null before start().
	 */
	public static function instance(): ?self {
		return self::$instance;
	}

	/**
	 * Every module the plugin has, on or off.
	 *
	 * @return list<Module>
	 */
	public static function all_modules(): array {
		return array( new RedirectsModule() );
	}

	/**
	 * Adds the hooks that must exist before plugins_loaded.
	 *
	 * @return void
	 */
	public function load(): void {
		register_activation_hook( $this->file, array( $this, 'activate' ) );
		register_deactivation_hook( $this->file, array( $this, 'deactivate' ) );
		add_action( 'plugins_loaded', array( $this, 'boot' ) );
	}

	/**
	 * Adds the rest of the hooks and registers the modules that are on. Runs on plugins_loaded.
	 *
	 * @return void
	 */
	public function boot(): void {
		add_action( 'init', array( $this, 'load_textdomain' ) );
		add_action( 'update_option_' . ModuleRegistry::OPTION, array( $this, 'modules_changed' ), 10, 2 );
		( new SettingsPage( $this ) )->register();
		$updater = new Updater( $this->file );
		$updater->register();
		( new DetailsWindow( $updater ) )->register();
		( new CheckForUpdates( $updater ) )->register();

		$this->modules()->register();
	}

	/**
	 * The module registry, with what the wpdoctor_modules option says.
	 *
	 * @return ModuleRegistry
	 */
	public function modules(): ModuleRegistry {
		if ( null === $this->modules ) {
			$this->modules = new ModuleRegistry( self::all_modules(), get_option( ModuleRegistry::OPTION, array() ) );
		}
		return $this->modules;
	}

	/**
	 * The main plugin file.
	 *
	 * @return string
	 */
	public function file(): string {
		return $this->file;
	}

	/**
	 * On activation: stores the module defaults, unless the site has module settings already
	 * (from an earlier activation).
	 *
	 * @return void
	 */
	public function activate(): void {
		add_option( ModuleRegistry::OPTION, $this->modules()->states() );
	}

	/**
	 * On deactivation: each module cleans up what it keeps running. Settings stay, so a
	 * reactivated plugin works as before; uninstalling removes them.
	 *
	 * @return void
	 */
	public function deactivate(): void {
		foreach ( $this->modules()->all() as $module ) {
			$module->deactivate();
		}
	}

	/**
	 * After the module settings change: the modules switched off clean up, and the registry is
	 * read again.
	 *
	 * @param mixed $old_value The option's value before the change.
	 * @param mixed $new_value The option's value after it.
	 * @return void
	 */
	public function modules_changed( mixed $old_value, mixed $new_value ): void {
		foreach ( $this->modules()->switched_off( $old_value, $new_value ) as $module ) {
			$module->deactivate();
		}
		$this->modules = null;
	}

	/**
	 * Loads the translations: from wp-content/languages/plugins/, and else from the plugin's own
	 * languages folder.
	 *
	 * @return void
	 */
	public function load_textdomain(): void {
		load_plugin_textdomain( self::TEXT_DOMAIN, false, dirname( plugin_basename( $this->file ) ) . '/languages' );
	}
}

<?php
/**
 * The plugin: its hooks and its lifecycle.
 *
 * @package WPDoctor\RedirectionSync
 */

namespace WPDoctor\RedirectionSync;

use WPDoctor\RedirectionSync\Admin\SettingsPage;
use WPDoctor\RedirectionSync\Redirects\RedirectSync;
use WPDoctor\RedirectionSync\Updater\CheckForUpdates;
use WPDoctor\RedirectionSync\Updater\DetailsWindow;
use WPDoctor\RedirectionSync\Updater\Updater;

/**
 * Starts the plugin once its requirements are met: adds the deactivation hook, the settings
 * screen, the translations, the updater and redirect sync.
 */
final class Plugin {

	/**
	 * The text domain, which is also the plugin's slug.
	 */
	public const TEXT_DOMAIN = 'wpdoctor-redirection-sync-for-astro';

	/**
	 * The running plugin, once start() has run.
	 *
	 * @var Plugin|null
	 */
	private static ?Plugin $instance = null;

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
	 * Adds the hooks that must exist before plugins_loaded.
	 *
	 * @return void
	 */
	public function load(): void {
		register_deactivation_hook( $this->file, array( $this, 'deactivate' ) );
		add_action( 'plugins_loaded', array( $this, 'boot' ) );
	}

	/**
	 * Adds the rest of the hooks and registers redirect sync. Runs on plugins_loaded.
	 *
	 * @return void
	 */
	public function boot(): void {
		add_action( 'init', array( $this, 'load_textdomain' ) );
		( new SettingsPage( $this ) )->register();
		$updater = new Updater( $this->file );
		$updater->register();
		( new DetailsWindow( $updater ) )->register();
		( new CheckForUpdates( $updater ) )->register();
		( new RedirectSync() )->register();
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
	 * On deactivation: redirect sync cleans up what it keeps running. Settings stay, so a
	 * reactivated plugin works as before; uninstalling removes them.
	 *
	 * @return void
	 */
	public function deactivate(): void {
		( new RedirectSync() )->deactivate();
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

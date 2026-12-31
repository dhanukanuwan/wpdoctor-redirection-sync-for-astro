<?php
/**
 * Integration tests: the plugin's start, its modules and its lifecycle hooks, inside WordPress.
 *
 * @package WPDoctor\AstroHeadlessBridge
 */

namespace WPDoctor\AstroHeadlessBridge\Tests\Integration;

use WP_UnitTestCase;
use WPDoctor\AstroHeadlessBridge\ModuleRegistry;
use WPDoctor\AstroHeadlessBridge\Plugin;
use WPDoctor\AstroHeadlessBridge\Requirements;

/**
 * The plugin starts on plugins_loaded, with its modules switched by the wpdoctor_modules option.
 */
final class PluginBootTest extends WP_UnitTestCase {

	/**
	 * The running plugin.
	 *
	 * @return Plugin
	 */
	private function plugin(): Plugin {
		$plugin = Plugin::instance();
		$this->assertNotNull( $plugin, 'the plugin did not start' );
		return $plugin;
	}

	/**
	 * The plugin started and added its hooks, and the redirect module is on.
	 */
	public function test_plugin_boots_with_the_redirect_module_on(): void {
		$plugin = $this->plugin();

		$this->assertSame( 1, did_action( 'plugins_loaded' ) );
		$this->assertSame( 10, has_action( 'init', array( $plugin, 'load_textdomain' ) ) );
		$this->assertSame( 10, has_action( 'update_option_wpdoctor_modules', array( $plugin, 'modules_changed' ) ) );
		$this->assertTrue( $plugin->modules()->is_enabled( 'redirects' ) );
	}

	/**
	 * Activating through WordPress's hook stores the module defaults.
	 */
	public function test_activation_stores_the_module_defaults(): void {
		delete_option( ModuleRegistry::OPTION );

		do_action( 'activate_' . plugin_basename( WPDOCTOR_AHB_FILE ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own activation hook for this plugin.

		$this->assertSame( array( 'redirects' => true ), get_option( ModuleRegistry::OPTION ) );
	}

	/**
	 * Activating again keeps the site's own module settings.
	 */
	public function test_activation_keeps_existing_module_settings(): void {
		update_option( ModuleRegistry::OPTION, array( 'redirects' => false ) );

		$this->plugin()->activate();

		$this->assertSame( array( 'redirects' => false ), get_option( ModuleRegistry::OPTION ) );
	}

	/**
	 * Deactivating through WordPress's hook runs without errors and keeps the settings.
	 */
	public function test_deactivation_keeps_the_settings(): void {
		update_option( ModuleRegistry::OPTION, array( 'redirects' => true ) );

		do_action( 'deactivate_' . plugin_basename( WPDOCTOR_AHB_FILE ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own deactivation hook for this plugin.

		$this->assertSame( array( 'redirects' => true ), get_option( ModuleRegistry::OPTION ) );
	}

	/**
	 * After the option changes, the registry follows it.
	 */
	public function test_registry_follows_a_change_of_the_option(): void {
		$plugin = $this->plugin();
		update_option( ModuleRegistry::OPTION, array( 'redirects' => true ) );
		$this->assertTrue( $plugin->modules()->is_enabled( 'redirects' ) );

		update_option( ModuleRegistry::OPTION, array( 'redirects' => false ) );
		$this->assertFalse( $plugin->modules()->is_enabled( 'redirects' ) );

		update_option( ModuleRegistry::OPTION, array( 'redirects' => true ) );
		$this->assertTrue( $plugin->modules()->is_enabled( 'redirects' ) );
	}

	/**
	 * Loading the translations runs without errors; the plugin ships none yet.
	 */
	public function test_translations_load_with_the_text_domain(): void {
		$this->plugin()->load_textdomain();

		$this->assertSame( 'Redirect sync', __( 'Redirect sync', 'wpdoctor-astro-headless-bridge' ) );
	}

	/**
	 * The notice for unmet requirements names what is too old, to users who manage plugins only.
	 */
	public function test_requirements_notice_shows_to_plugin_managers_only(): void {
		Requirements::show_notice( Requirements::unmet( '8.2.27', '6.6.2' ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( '', $this->admin_notices() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$notice = $this->admin_notices();
		$this->assertStringContainsString( 'notice-error', $notice );
		$this->assertStringContainsString( 'It needs PHP 8.3 or later; this site runs PHP 8.2.27.', $notice );
		$this->assertStringContainsString( 'It needs WordPress 6.7 or later; this site runs WordPress 6.6.2.', $notice );
	}

	/**
	 * The notice for a copy without its vendor folder says how to fix it.
	 */
	public function test_missing_autoloader_notice_says_how_to_fix_it(): void {
		Requirements::show_missing_autoloader_notice();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->assertStringContainsString( 'Run composer install', $this->admin_notices() );
	}

	/**
	 * What the admin_notices action prints.
	 *
	 * @return string
	 */
	private function admin_notices(): string {
		ob_start();
		do_action( 'admin_notices' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own action, which prints the notices.
		return (string) ob_get_clean();
	}
}

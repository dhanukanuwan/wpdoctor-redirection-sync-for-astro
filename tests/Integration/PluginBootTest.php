<?php
/**
 * Integration tests: the plugin's start and its lifecycle hooks, inside WordPress.
 *
 * @package WPDoctor\RedirectionSync
 */

namespace WPDoctor\RedirectionSync\Tests\Integration;

use WP_UnitTestCase;
use WPDoctor\RedirectionSync\Core\FrontendUrls;
use WPDoctor\RedirectionSync\Plugin;
use WPDoctor\RedirectionSync\Redirects\RetryQueue;
use WPDoctor\RedirectionSync\Redirects\RulesEndpoint;
use WPDoctor\RedirectionSync\Requirements;

/**
 * The plugin starts on plugins_loaded and always registers redirect sync.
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
	 * The plugin started, added its hooks and registered redirect sync, with nothing to switch it
	 * on: its REST route exists. Activating stores nothing, so there is no activation hook.
	 */
	public function test_plugin_boots_with_redirect_sync(): void {
		$plugin = $this->plugin();

		$this->assertSame( 1, did_action( 'plugins_loaded' ) );
		$this->assertSame( 10, has_action( 'init', array( $plugin, 'load_textdomain' ) ) );
		$this->assertArrayHasKey( '/' . RulesEndpoint::REST_NAMESPACE . RulesEndpoint::ROUTE, rest_get_server()->get_routes() );
		$this->assertFalse( has_action( 'activate_' . plugin_basename( WPDOCTOR_RSA_FILE ) ) );
		$this->assertFalse( get_option( 'wpdoctor_modules' ) );
	}

	/**
	 * Deactivating through WordPress's hook cancels the pending retries and keeps the settings.
	 */
	public function test_deactivation_cancels_retries_and_keeps_the_settings(): void {
		update_option( FrontendUrls::OPTION, array( 'https://www.example.com' ) );
		( new RetryQueue() )->schedule( 'https://www.example.com', 1, time() );
		$this->assertNotNull( ( new RetryQueue() )->next( 'https://www.example.com' ) );

		do_action( 'deactivate_' . plugin_basename( WPDOCTOR_RSA_FILE ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own deactivation hook for this plugin.

		$this->assertNull( ( new RetryQueue() )->next( 'https://www.example.com' ) );
		$this->assertSame( array( 'https://www.example.com' ), get_option( FrontendUrls::OPTION ) );
	}

	/**
	 * Loading the translations runs without errors; the plugin ships none yet.
	 */
	public function test_translations_load_with_the_text_domain(): void {
		$this->plugin()->load_textdomain();

		$this->assertSame( 'Redirect sync', __( 'Redirect sync', 'wpdoctor-redirection-sync-for-astro' ) );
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

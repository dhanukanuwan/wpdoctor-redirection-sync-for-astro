<?php
/**
 * Integration tests: uninstalling the plugin.
 *
 * @package WPDoctor\AstroHeadlessBridge
 */

namespace WPDoctor\AstroHeadlessBridge\Tests\Integration;

use WP_UnitTestCase;
use WPDoctor\AstroHeadlessBridge\Admin\SettingsPage;
use WPDoctor\AstroHeadlessBridge\Core\FrontendUrls;
use WPDoctor\AstroHeadlessBridge\Core\Secret;
use WPDoctor\AstroHeadlessBridge\ModuleRegistry;
use WPDoctor\AstroHeadlessBridge\Plugin;
use WPDoctor\AstroHeadlessBridge\Redirects\NotifyResult;
use WPDoctor\AstroHeadlessBridge\Redirects\RetryQueue;
use WPDoctor\AstroHeadlessBridge\Redirects\RuleSource;
use WPDoctor\AstroHeadlessBridge\Redirects\StatusStore;
use WPDoctor\AstroHeadlessBridge\Redirects\SyncPath;
use WPDoctor\AstroHeadlessBridge\Uninstaller;
use WPDoctor\AstroHeadlessBridge\Updater\Updater;

/**
 * After uninstall.php, nothing of the plugin's is left on the network or any site: no option,
 * transient, site transient or scheduled event. Others' data stays. The multisite suite (phpunit.multisite.xml.dist) runs this
 * file on a network of three sites.
 */
final class UninstallTest extends WP_UnitTestCase {

	/**
	 * Runs uninstall.php as WordPress does.
	 *
	 * @return void
	 */
	private static function uninstall(): void {
		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', 'wpdoctor-astro-headless-bridge/wpdoctor-astro-headless-bridge.php' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress's own constant, which uninstall.php checks.
		}
		require dirname( __DIR__, 2 ) . '/uninstall.php';
	}

	/**
	 * The current site's options and transients whose names start with "wpdoctor_", read from the
	 * database. The test tables' own prefix, wpdoctortests_, isn't the plugin's.
	 *
	 * @return list<string>
	 */
	private static function stored_names(): array {
		global $wpdb;
		wp_cache_flush();
		$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_name", '%' . $wpdb->esc_like( 'wpdoctor_' ) . '%' ) );
		return array_values( array_filter( array_map( 'strval', $names ), static fn( string $name ): bool => 1 === preg_match( '/^(_(site_)?transient_(timeout_)?)?wpdoctor_/', $name ) ) );
	}

	/**
	 * The network's site transients whose names start with "wpdoctor_", read from the database:
	 * the network's own table on multisite, the site's options on a single site.
	 *
	 * @return list<string>
	 */
	private static function network_names(): array {
		global $wpdb;
		wp_cache_flush();
		$names = is_multisite()
			? $wpdb->get_col( $wpdb->prepare( "SELECT meta_key FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s ORDER BY meta_key", '%' . $wpdb->esc_like( 'wpdoctor_' ) . '%' ) )
			: $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_name", '%' . $wpdb->esc_like( 'wpdoctor_' ) . '%' ) );
		return array_values( array_filter( array_map( 'strval', $names ), static fn( string $name ): bool => 1 === preg_match( '/^_site_transient_(timeout_)?wpdoctor_/', $name ) ) );
	}

	/**
	 * The current site's scheduled events whose hooks start with "wpdoctor".
	 *
	 * @return list<string>
	 */
	private static function scheduled_hooks(): array {
		$hooks = array();
		foreach ( _get_cron_array() as $events ) {
			foreach ( array_keys( $events ) as $hook ) {
				if ( str_starts_with( (string) $hook, 'wpdoctor' ) ) {
					$hooks[] = (string) $hook;
				}
			}
		}
		return $hooks;
	}

	/**
	 * Uses the current site as the plugin does: frontends, modules, a sync path, a generated
	 * secret not yet seen, a result and a pending retry.
	 *
	 * @return void
	 */
	private function use_site(): void {
		update_option( FrontendUrls::OPTION, array( 'https://www.example.com' ) );
		update_option( ModuleRegistry::OPTION, array( 'redirects' => '1' ) );
		update_option( SyncPath::OPTION, '/hooks/redirect-sync' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( SettingsPage::GENERATE_SECRET_ACTION );
		$plugin               = Plugin::instance();
		$this->assertNotNull( $plugin );
		( new SettingsPage( $plugin ) )->generate_secret();
		unset( $_REQUEST['_wpnonce'] );

		( new StatusStore() )->put( 'https://www.example.com', new NotifyResult( NotifyResult::UNREACHABLE ), time(), 0 );
		( new RetryQueue() )->schedule( 'https://www.example.com', 1, time() );
	}

	/**
	 * Runs a check on a site: switched to it on a network, as it is on a single site.
	 *
	 * @param int      $site  The site's ID.
	 * @param callable $check The check.
	 * @return void
	 */
	private static function on_site( int $site, callable $check ): void {
		if ( ! is_multisite() ) {
			$check();
			return;
		}
		switch_to_blog( $site );
		$check();
		restore_current_blog();
	}

	/**
	 * Every name in the uninstaller is the one the plugin stores it under.
	 */
	public function test_the_uninstaller_names_what_the_plugin_stores(): void {
		$this->assertSame(
			array( FrontendUrls::OPTION, ModuleRegistry::OPTION, Secret::OPTION, StatusStore::OPTION, SyncPath::OPTION ),
			Uninstaller::OPTIONS
		);
		$this->assertSame( array( RetryQueue::HOOK ), Uninstaller::CRON_HOOKS );
		$this->assertSame( array( Updater::CACHE ), Uninstaller::SITE_TRANSIENTS );
	}

	/**
	 * After the plugin was used on every site, uninstalling leaves nothing of it on any. On a
	 * single site that is the one site; in the multisite suite, a network of three.
	 */
	public function test_nothing_is_left_on_any_site(): void {
		if ( '1' === getenv( 'WP_MULTISITE' ) ) {
			$this->assertTrue( is_multisite() );
		}
		$sites = is_multisite()
			? array( get_current_blog_id(), self::factory()->blog->create(), self::factory()->blog->create() )
			: array( get_current_blog_id() );

		foreach ( $sites as $site ) {
			self::on_site(
				$site,
				function () use ( $site ): void {
					$this->use_site();
					$this->assertContains( '_transient_wpdoctor_new_secret_' . get_current_user_id(), self::stored_names(), "site {$site}" );
					$this->assertSame( array( RetryQueue::HOOK ), self::scheduled_hooks(), "site {$site}" );
				}
			);
		}

		// The updater's last check, once for the network.
		set_site_transient( Updater::CACHE, array( 'repository' => 'example/plugin' ), Updater::CACHE_TIME );
		$this->assertSame( array( '_site_transient_timeout_' . Updater::CACHE, '_site_transient_' . Updater::CACHE ), self::network_names() );

		self::uninstall();

		$this->assertSame( array(), self::network_names() );
		foreach ( $sites as $site ) {
			self::on_site(
				$site,
				function () use ( $site ): void {
					$this->assertSame( array(), self::stored_names(), "site {$site}" );
					$this->assertSame( array(), self::scheduled_hooks(), "site {$site}" );
				}
			);
		}
	}

	/**
	 * Redirection's settings, another plugin's option with a similar name and another plugin's
	 * events stay.
	 */
	public function test_others_data_stays(): void {
		update_option( RuleSource::OPTIONS, array( 'flag_case' => true ) );
		update_option( 'wpdoctor_other_plugin', 'kept' );
		wp_schedule_single_event( time() + 60, 'other_plugin_event' );

		self::uninstall();

		$this->assertSame( array( 'flag_case' => true ), get_option( RuleSource::OPTIONS ) );
		$this->assertSame( 'kept', get_option( 'wpdoctor_other_plugin' ) );
		$this->assertNotFalse( wp_next_scheduled( 'other_plugin_event' ) );
	}
}

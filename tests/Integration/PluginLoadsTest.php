<?php
/**
 * Integration tests: the plugin inside WordPress.
 *
 * @package WPDoctor\RedirectionSync
 */

namespace WPDoctor\RedirectionSync\Tests\Integration;

use WP_UnitTestCase;

/**
 * WordPress loads the plugin, and reads the same facts from its header as the plugin states.
 */
final class PluginLoadsTest extends WP_UnitTestCase {

	/**
	 * WordPress loaded the plugin from its plugins folder, and the plugin defined its constants.
	 */
	public function test_plugin_loads_and_defines_its_constants(): void {
		$this->assertSame( WPDOCTOR_RSA_VERSION, get_file_data( WPDOCTOR_RSA_FILE, array( 'Version' => 'Version' ) )['Version'] );
		$this->assertSame( 'wpdoctor-redirection-sync-for-astro/wpdoctor-redirection-sync-for-astro.php', plugin_basename( WPDOCTOR_RSA_FILE ) );
	}

	/**
	 * WordPress reads the plugin header the way the plugin expects.
	 */
	public function test_wordpress_reads_the_plugin_header(): void {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';

		$data = get_plugin_data( WPDOCTOR_RSA_FILE, false, false );

		$this->assertSame( 'WPDoctor Redirection Sync for Astro', $data['Name'] );
		$this->assertSame( 'wpdoctor-redirection-sync-for-astro', $data['TextDomain'] );
		$this->assertSame( '8.3', $data['RequiresPHP'] );
		$this->assertSame( '6.7', $data['RequiresWP'] );
		$this->assertSame( 'redirection', $data['RequiresPlugins'] );
	}

	/**
	 * The plugin runs on the WordPress and PHP versions it says it needs, or newer.
	 */
	public function test_environment_meets_the_plugin_requirements(): void {
		$this->assertTrue( is_php_version_compatible( '8.3' ) );
		$this->assertTrue( is_wp_version_compatible( '6.7' ) );
	}
}

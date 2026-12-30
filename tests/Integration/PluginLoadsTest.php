<?php
/**
 * Integration tests: the plugin inside WordPress.
 *
 * @package WPDoctor\AstroHeadlessBridge
 */

namespace WPDoctor\AstroHeadlessBridge\Tests\Integration;

use WP_UnitTestCase;

/**
 * WordPress loads the plugin, and reads the same facts from its header as the plugin states.
 */
final class PluginLoadsTest extends WP_UnitTestCase {

	/**
	 * WordPress loaded the plugin from its plugins folder, and the plugin defined its constants.
	 */
	public function test_plugin_loads_and_defines_its_constants(): void {
		$this->assertSame( WPDOCTOR_AHB_VERSION, get_file_data( WPDOCTOR_AHB_FILE, array( 'Version' => 'Version' ) )['Version'] );
		$this->assertSame( 'wpdoctor-astro-headless-bridge/wpdoctor-astro-headless-bridge.php', plugin_basename( WPDOCTOR_AHB_FILE ) );
	}

	/**
	 * WordPress reads the plugin header the way the plugin expects.
	 */
	public function test_wordpress_reads_the_plugin_header(): void {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';

		$data = get_plugin_data( WPDOCTOR_AHB_FILE, false, false );

		$this->assertSame( 'WPDoctor Astro Headless Bridge', $data['Name'] );
		$this->assertSame( 'wpdoctor-astro-headless-bridge', $data['TextDomain'] );
		$this->assertSame( '8.3', $data['RequiresPHP'] );
		$this->assertSame( '6.7', $data['RequiresWP'] );
	}

	/**
	 * The plugin runs on the WordPress and PHP versions it says it needs, or newer.
	 */
	public function test_environment_meets_the_plugin_requirements(): void {
		$this->assertTrue( is_php_version_compatible( '8.3' ) );
		$this->assertTrue( is_wp_version_compatible( '6.7' ) );
	}
}

<?php
/**
 * Unit tests for the main plugin file.
 *
 * @package WPDoctor\RedirectionSync
 */

namespace WPDoctor\RedirectionSync\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WPDoctor\RedirectionSync\Plugin;

/**
 * The plugin loads, defines its constants, and its header agrees with the other places that state
 * the same facts.
 */
final class PluginFileTest extends TestCase {

	/**
	 * The plugin's directory.
	 */
	private const PLUGIN_DIR = __DIR__ . '/../..';

	/**
	 * The plugin defines its version and the path of its main file. (Loading it is the bootstrap's
	 * job: a constant that is missing stops the suite before this test runs.)
	 */
	public function test_plugin_defines_its_constants(): void {
		$this->assertMatchesRegularExpression( '/^\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?$/', WPDOCTOR_RSA_VERSION );
		$this->assertSame( realpath( self::PLUGIN_DIR . '/wpdoctor-redirection-sync-for-astro.php' ), realpath( WPDOCTOR_RSA_FILE ) );
	}

	/**
	 * On a supported PHP and WordPress, with the autoloader in place, the main file starts the
	 * plugin: activation, deactivation and plugins_loaded, all on the one running instance.
	 */
	public function test_main_file_starts_the_plugin(): void {
		$plugin = Plugin::instance();
		$this->assertNotNull( $plugin );
		$this->assertSame( realpath( WPDOCTOR_RSA_FILE ), realpath( $plugin->file() ) );

		$hooks = array();
		foreach ( $GLOBALS['wpdoctor_unit_hooks'] as $hook ) {
			$hooks[ $hook[0] ] = $hook[1];
		}
		$this->assertSame(
			array(
				'activate_wpdoctor-redirection-sync-for-astro.php' => array( $plugin, 'activate' ),
				'deactivate_wpdoctor-redirection-sync-for-astro.php' => array( $plugin, 'deactivate' ),
				'plugins_loaded' => array( $plugin, 'boot' ),
			),
			$hooks
		);
		$this->assertSame( $plugin, Plugin::start( WPDOCTOR_RSA_FILE ), 'starting again gives the same plugin' );
	}

	/**
	 * The Version header, the constant, the readme's Stable tag and the workspace package (which
	 * changesets bumps) agree.
	 */
	public function test_versions_agree(): void {
		$package = $this->read_json( 'package.json' );

		$this->assertSame( WPDOCTOR_RSA_VERSION, $this->header( 'Version' ) );
		$this->assertSame( WPDOCTOR_RSA_VERSION, $this->header( 'Stable tag', 'readme.txt' ) );
		$this->assertSame( WPDOCTOR_RSA_VERSION, $package['version'] ?? null );
	}

	/**
	 * The readme states the same requirements as the plugin header.
	 */
	public function test_readme_requirements_match_the_header(): void {
		foreach ( array( 'Requires at least', 'Requires PHP', 'License' ) as $field ) {
			$this->assertSame( $this->header( $field ), $this->header( $field, 'readme.txt' ), $field );
		}
	}

	/**
	 * The minimum PHP version in the header matches Composer's requirement.
	 */
	public function test_minimum_php_version_agrees_with_composer(): void {
		$composer = $this->read_json( 'composer.json' );
		$require  = is_array( $composer['require'] ?? null ) ? $composer['require'] : array();

		$this->assertSame( '>=' . $this->header( 'Requires PHP' ), $require['php'] ?? null );
	}

	/**
	 * The header names the text domain that the coding standards check translations against.
	 */
	public function test_text_domain_matches_the_plugin_slug(): void {
		$this->assertSame( 'wpdoctor-redirection-sync-for-astro', $this->header( 'Text Domain' ) );
	}

	/**
	 * Reads one header field, the way WordPress's get_file_data() does.
	 *
	 * @param string $field The header field, such as "Version".
	 * @param string $file  The file in the plugin's directory. Default: the main plugin file.
	 * @return string The field's value, or an empty string if the file doesn't have it.
	 */
	private function header( string $field, string $file = 'wpdoctor-redirection-sync-for-astro.php' ): string {
		$contents = (string) file_get_contents( self::PLUGIN_DIR . '/' . $file, false, null, 0, 8192 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file, and there is no WordPress in the unit suite.
		$pattern  = '/^(?:[ \t]*<\?php)?[ \t\/*#@]*' . preg_quote( $field, '/' ) . ':(.*)$/mi';

		return 1 === preg_match( $pattern, $contents, $matches ) ? trim( $matches[1] ) : '';
	}

	/**
	 * Reads a JSON file in the plugin's directory.
	 *
	 * @param string $name The file name.
	 * @return array<mixed> The decoded file.
	 */
	private function read_json( string $name ): array {
		$data = json_decode( (string) file_get_contents( self::PLUGIN_DIR . '/' . $name ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file, and there is no WordPress in the unit suite.
		$this->assertIsArray( $data, "{$name} is not valid JSON." );

		return $data;
	}
}

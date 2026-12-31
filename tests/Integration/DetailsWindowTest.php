<?php
/**
 * Integration tests: the plugin's "View details" window.
 *
 * @package WPDoctor\AstroHeadlessBridge
 */

namespace WPDoctor\AstroHeadlessBridge\Tests\Integration;

use stdClass;
use WP_Error;
use WP_UnitTestCase;
use WPDoctor\AstroHeadlessBridge\Updater\DetailsWindow;
use WPDoctor\AstroHeadlessBridge\Updater\Release;
use WPDoctor\AstroHeadlessBridge\Updater\Updater;

/**
 * WordPress's plugins_api() answers for the plugin from its GitHub releases: the newest release's details,
 * its readme's description and every checked release's notes. GitHub is answered through
 * pre_http_request. WordPress's own window, which ends the request when it has rendered, is
 * opened by the smoke script.
 */
final class DetailsWindowTest extends WP_UnitTestCase {

	use FakeGitHub;

	/**
	 * No cached check, and HTTP answered.
	 */
	public function set_up(): void {
		parent::set_up();
		require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
		delete_site_transient( Updater::CACHE );
		$this->fake_github();
	}

	/**
	 * What plugins_api() answers for the plugin.
	 *
	 * @return mixed
	 */
	private static function information(): mixed {
		return plugins_api( 'plugin_information', array( 'slug' => Updater::SLUG ) );
	}

	/**
	 * The plugin registers the window.
	 */
	public function test_the_window_is_hooked(): void {
		$this->assertTrue( false !== has_filter( 'plugins_api' ) );
	}

	/**
	 * The window shows the newest release: its version, requirements, date and zip, the plugin's
	 * name, author and homepage, and the readme's description.
	 */
	public function test_the_newest_releases_details(): void {
		$this->github_has_v010();

		$information = self::information();

		$this->assertInstanceOf( stdClass::class, $information );
		$this->assertSame( 'WPDoctor Astro Headless Bridge', $information->name );
		$this->assertSame( Updater::SLUG, $information->slug );
		$this->assertSame( '0.1.0', $information->version );
		$this->assertSame( '<a href="https://wpdoctor.se/">Dhanuka Gunarathna</a>', $information->author );
		$this->assertSame( 'https://wpdoctor.se/', $information->homepage );
		$this->assertSame( '6.8', $information->requires );
		$this->assertSame( '8.4', $information->requires_php );
		$this->assertSame( '7.3', $information->tested );
		$this->assertSame( '2027-01-15T10:00:00Z', $information->last_updated );
		$this->assertSame( Release::package_url( self::REPOSITORY, 'v0.1.0' ), $information->download_link );
		$this->assertTrue( $information->external, 'No link to a wordpress.org page.' );
		$this->assertSame( array( 'description', 'changelog' ), array_keys( $information->sections ) );
		$this->assertSame( '<p>Keeps the frontend&apos;s redirects in sync.</p>', $information->sections['description'] );
	}

	/**
	 * The changelog lists each release checked, newest first, with its date and notes, and links
	 * to every release on GitHub.
	 */
	public function test_the_changelog(): void {
		$this->answers[ self::RELEASES_URL ]           = self::response(
			200,
			array(
				self::release( 'v0.2.0', array( 'draft' => true ) ),
				self::release( 'v0.0.9', array( 'body' => '' ) ),
				self::release( 'v0.1.0', array( 'body' => "### Minor Changes\n\n- Adds **this**." ) ),
			)
		);
		$this->answers[ self::readme_url( 'v0.1.0' ) ] = self::response( 200, self::README );

		$information = self::information();

		$this->assertInstanceOf( stdClass::class, $information );
		$this->assertSame(
			'<h4>0.1.0</h4><p><em>January 15, 2027</em></p><h5>Minor Changes</h5>' . "\n" . '<ul><li>Adds <strong>this</strong>.</li></ul>'
			. '<h4>0.0.9</h4><p><em>January 15, 2027</em></p><p>No release notes.</p>'
			. '<p><a href="https://github.com/' . self::REPOSITORY . '/releases">Every release on GitHub</a></p>',
			$information->sections['changelog']
		);
	}

	/**
	 * Without a Description section in the readme, the plugin header's description is shown.
	 */
	public function test_the_description_without_a_readme_section(): void {
		$this->github_has_v010();
		$this->answers[ self::readme_url( 'v0.1.0' ) ] = self::response( 200, "=== Name ===\nRequires PHP: 8.3\n" );

		$information = self::information();

		$this->assertInstanceOf( stdClass::class, $information );
		$this->assertSame( '<p>Connects WordPress to a headless Astro frontend. Keeps the frontend&#039;s redirects in sync with the Redirection plugin.</p>', $information->sections['description'] );
		$this->assertSame( '', $information->tested );
	}

	/**
	 * The window uses the updater's cached check: opening it twice asks GitHub once.
	 */
	public function test_the_window_uses_the_cached_check(): void {
		$this->github_has_v010();

		self::information();
		self::information();

		$this->assertCount( 2, $this->sent, 'The releases and the readme, once.' );
	}

	/**
	 * When the check fails, the window says why.
	 */
	public function test_a_failed_check(): void {
		$this->answers[ self::RELEASES_URL ] = self::response( 500, '' );

		$information = self::information();

		$this->assertInstanceOf( WP_Error::class, $information );
		$this->assertSame( 'plugins_api_failed', $information->get_error_code() );
		$this->assertSame( 'GitHub answered with HTTP 500.', $information->get_error_message() );
	}

	/**
	 * With no release to offer, the window says so.
	 */
	public function test_no_release(): void {
		$this->answers[ self::RELEASES_URL ] = self::response( 200, array() );

		$information = self::information();

		$this->assertInstanceOf( WP_Error::class, $information );
		$this->assertSame( 'No release of the plugin is published on GitHub yet.', $information->get_error_message() );
	}

	/**
	 * Other plugins and other requests are left as they are, without asking GitHub.
	 */
	public function test_other_requests_are_left_alone(): void {
		$window = new DetailsWindow( new Updater( WPDOCTOR_AHB_FILE ) );
		$other  = (object) array( 'name' => 'Other' );
		$args   = (object) array( 'slug' => Updater::SLUG );

		$this->assertSame( $other, $window->information( $other, 'plugin_information', (object) array( 'slug' => 'hello-dolly' ) ) );
		$this->assertFalse( $window->information( false, 'query_plugins', $args ) );
		$this->assertFalse( $window->information( false, 'plugin_information', (object) array() ) );
		$this->assertFalse( $window->information( false, 'plugin_information', array( 'slug' => Updater::SLUG ) ) );
		$this->assertSame( array(), $this->sent );
	}
}

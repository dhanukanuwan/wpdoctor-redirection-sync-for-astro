<?php
/**
 * Integration tests: the "Check for updates" link.
 *
 * @package WPDoctor\AstroHeadlessBridge
 */

namespace WPDoctor\AstroHeadlessBridge\Tests\Integration;

use WP_UnitTestCase;
use WPDieException;
use WPDoctor\AstroHeadlessBridge\Updater\CheckForUpdates;
use WPDoctor\AstroHeadlessBridge\Updater\Updater;

/**
 * The plugin's row has a "Check for updates" link for users who may update plugins. The link
 * needs its nonce and that capability; it forgets the cached checks, checks again at once and
 * goes back to the Plugins screen, where a notice says how the check went. GitHub and
 * wordpress.org are answered through pre_http_request.
 */
final class CheckForUpdatesTest extends WP_UnitTestCase {

	use FakeGitHub;

	/**
	 * An administrator, no cached checks, and HTTP answered.
	 */
	public function set_up(): void {
		parent::set_up();
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		self::grant_super_admin_on_multisite( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		delete_site_transient( Updater::CACHE );
		delete_site_transient( 'update_plugins' );
		wp_clean_plugins_cache();
		$this->fake_github();
	}

	/**
	 * Logs a user in, as a super admin on a network, where only they may update plugins.
	 *
	 * @param int $user The user's ID.
	 * @return void
	 */
	private static function grant_super_admin_on_multisite( int $user ): void {
		if ( is_multisite() ) {
			grant_super_admin( $user );
		}
		wp_set_current_user( $user );
	}

	/**
	 * Request variables, and the referer, are left as they were.
	 */
	public function tear_down(): void {
		unset( $_REQUEST['_wpnonce'], $_REQUEST['_wp_http_referer'], $_GET[ CheckForUpdates::RESULT_ARG ] );
		wp_clean_plugins_cache();
		parent::tear_down();
	}

	/**
	 * The link for the module's own updater.
	 *
	 * @return CheckForUpdates
	 */
	private static function link(): CheckForUpdates {
		return new CheckForUpdates( new Updater( WPDOCTOR_AHB_FILE ) );
	}

	/**
	 * Presses the link: with its nonce, from the Plugins screen.
	 *
	 * @return string Where the link goes next.
	 */
	private static function press(): string {
		$_REQUEST['_wpnonce']         = wp_create_nonce( CheckForUpdates::ACTION );
		$_REQUEST['_wp_http_referer'] = '/wp-admin/plugins.php?plugin_status=all&' . CheckForUpdates::RESULT_ARG . '=failed';
		return self::link()->check_now();
	}

	/**
	 * The notice on a screen, after a check that went a way.
	 *
	 * @param string $result How the check went.
	 * @param string $screen The screen.
	 * @return string
	 */
	private static function notice( string $result, string $screen = 'plugins' ): string {
		$_GET[ CheckForUpdates::RESULT_ARG ] = $result;
		set_current_screen( $screen );
		ob_start();
		self::link()->notice();
		return (string) ob_get_clean();
	}

	/**
	 * The plugin registers the link, its handler and its notice.
	 */
	public function test_the_link_is_hooked(): void {
		$this->assertTrue( false !== has_filter( 'plugin_row_meta' ) );
		$this->assertTrue( has_action( 'admin_post_' . CheckForUpdates::ACTION ) );
		$this->assertTrue( has_action( 'admin_notices' ) );
		$this->assertTrue( has_action( 'network_admin_notices' ) );
	}

	/**
	 * The plugin's row gets the link, with a nonce; another plugin's doesn't.
	 */
	public function test_the_plugins_row_has_the_link(): void {
		$links = self::link()->row_meta( array( 'Version 0.0.0' ), plugin_basename( WPDOCTOR_AHB_FILE ) );

		$this->assertIsArray( $links );
		$this->assertCount( 2, $links );
		$this->assertSame( '<a href="' . esc_url( CheckForUpdates::url() ) . '">Check for updates</a>', $links[1] );
		$this->assertStringContainsString( 'admin-post.php?action=' . CheckForUpdates::ACTION . '&_wpnonce=', CheckForUpdates::url() );
		$this->assertSame( array( 'Version 1.0' ), self::link()->row_meta( array( 'Version 1.0' ), 'hello-dolly/hello.php' ) );
	}

	/**
	 * A user who may not update plugins gets no link.
	 */
	public function test_no_link_without_the_capability(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertSame( array( 'Version 0.0.0' ), self::link()->row_meta( array( 'Version 0.0.0' ), plugin_basename( WPDOCTOR_AHB_FILE ) ) );
	}

	/**
	 * The link needs its nonce.
	 */
	public function test_the_link_needs_its_nonce(): void {
		$_REQUEST['_wpnonce'] = 'not-a-nonce';
		try {
			self::link()->check_now();
			$this->fail( 'The check ran without its nonce.' );
		} catch ( WPDieException $e ) {
			$this->assertSame( array(), $this->sent );
		}
	}

	/**
	 * The link needs the capability to update plugins.
	 */
	public function test_the_link_needs_the_capability(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		try {
			self::press();
			$this->fail( 'The check ran for a user who may not update plugins.' );
		} catch ( WPDieException $e ) {
			$this->assertSame( 'Sorry, you are not allowed to update plugins for this site.', $e->getMessage() );
			$this->assertSame( array(), $this->sent );
		}
	}

	/**
	 * Pressing the link forgets both cached checks and asks GitHub again at once, then goes back
	 * to where it was pressed, saying a newer version is available. The release is a major version
	 * past the plugin's own, whatever version the plugin is at.
	 */
	public function test_the_link_checks_again_at_once(): void {
		$newer = ( intval( explode( '.', WPDOCTOR_AHB_VERSION )[0] ) + 1 ) . '.0.0';

		$this->answers[ self::RELEASES_URL ]               = self::response( 200, array( self::release( 'v' . $newer ) ) );
		$this->answers[ self::readme_url( 'v' . $newer ) ] = self::response( 200, self::README );
		( new Updater( WPDOCTOR_AHB_FILE ) )->check( self::REPOSITORY );
		$this->assertCount( 2, $this->sent );

		$next = self::press();

		$this->assertCount( 4, $this->sent, 'Asked GitHub again, though the check was cached.' );
		$this->assertSame( '/wp-admin/plugins.php?plugin_status=all&' . CheckForUpdates::RESULT_ARG . '=available', $next );
		$updates = get_site_transient( 'update_plugins' );
		$this->assertIsObject( $updates );
		$this->assertSame( $newer, $updates->response[ self::PLUGIN ]->new_version ?? null, 'WordPress knows of the update at once.' );
	}

	/**
	 * Without a newer release the link says the plugin is up to date, and after a failure that
	 * it failed. Without a referer it goes to the Plugins screen.
	 */
	public function test_the_link_says_how_the_check_went(): void {
		$this->answers[ self::RELEASES_URL ]           = self::response( 200, array( self::release( 'v0.0.0' ) ) );
		$this->answers[ self::readme_url( 'v0.0.0' ) ] = self::response( 200, self::README );
		$this->assertStringEndsWith( CheckForUpdates::RESULT_ARG . '=up-to-date', self::press() );

		$this->answers[ self::RELEASES_URL ] = self::response( 500, '' );
		$_REQUEST['_wpnonce']                = wp_create_nonce( CheckForUpdates::ACTION );
		unset( $_REQUEST['_wp_http_referer'] );
		$this->assertSame( admin_url( 'plugins.php?' . CheckForUpdates::RESULT_ARG . '=failed' ), self::link()->check_now() );
	}

	/**
	 * The notice after each kind of check, on the Plugins screen.
	 */
	public function test_the_notices(): void {
		$this->github_has_v010();
		$this->assertSame( '<div class="notice notice-warning is-dismissible"><p>WPDoctor Astro Headless Bridge 0.1.0 is available.</p></div>', self::notice( CheckForUpdates::AVAILABLE ) );
		$this->assertSame( '<div class="notice notice-success is-dismissible"><p>WPDoctor Astro Headless Bridge is up to date.</p></div>', self::notice( CheckForUpdates::UP_TO_DATE ) );

		delete_site_transient( Updater::CACHE );
		$this->answers[ self::RELEASES_URL ] = self::response( 404, '{}' );
		$this->assertSame(
			'<div class="notice notice-error is-dismissible"><p>Could not check for updates to WPDoctor Astro Headless Bridge: GitHub has no repository ' . self::REPOSITORY . ', or it is private.</p></div>',
			self::notice( CheckForUpdates::FAILED )
		);
	}

	/**
	 * A failure's reason, which may hold an apostrophe, is shown once escaped, not twice.
	 */
	public function test_a_reason_is_escaped_once(): void {
		$this->answers[ self::RELEASES_URL ] = self::response(
			403,
			'{}',
			array(
				'x-ratelimit-remaining' => '0',
			)
		);

		$notice = self::notice( CheckForUpdates::FAILED );
		$this->assertStringContainsString( 'GitHub&#39;s rate limit for this server is used up.', $notice );
		$this->assertStringNotContainsString( '&amp;', $notice );
	}

	/**
	 * No notice on other screens, for an unknown result, or for a user who may not update
	 * plugins.
	 */
	public function test_no_notice_elsewhere(): void {
		$this->github_has_v010();
		$this->assertSame( '', self::notice( CheckForUpdates::AVAILABLE, 'dashboard' ) );
		$this->assertSame( '', self::notice( 'something-else' ) );
		$this->assertSame( '', self::notice( '' ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( '', self::notice( CheckForUpdates::AVAILABLE ) );
	}
}

<?php
/**
 * Integration tests: the shared secret on the settings screen.
 *
 * @package WPDoctor\AstroHeadlessBridge
 */

namespace WPDoctor\AstroHeadlessBridge\Tests\Integration;

use WP_UnitTestCase;
use WPDieException;
use WPDoctor\AstroHeadlessBridge\Admin\SettingsPage;
use WPDoctor\AstroHeadlessBridge\Core\Secret;
use WPDoctor\AstroHeadlessBridge\Plugin;

/**
 * The screen shows where the secret comes from, never the secret itself, except a new one once;
 * the Generate button needs its nonce and manage_options, and is refused while WPDOCTOR_SECRET
 * is defined.
 */
final class SecretSettingsTest extends WP_UnitTestCase {

	/**
	 * A secret long enough to use.
	 */
	private const STORED = 'stored-secret-that-is-long-enough-0123456789';

	/**
	 * Tears down each test.
	 */
	public function tear_down(): void {
		unset( $_REQUEST['_wpnonce'], $_POST['_wpnonce'] );
		parent::tear_down();
	}

	/**
	 * A screen whose secret is the given one, or the site's.
	 *
	 * @param Secret|null $secret The secret, or null for the site's own.
	 * @return SettingsPage
	 */
	private function page( ?Secret $secret = null ): SettingsPage {
		$plugin = Plugin::instance();
		$this->assertNotNull( $plugin );
		return new SettingsPage( $plugin, null === $secret ? null : static fn (): Secret => $secret );
	}

	/**
	 * Logs in a new user with a role.
	 *
	 * @param string $role The role.
	 * @return void
	 */
	private function log_in_as( string $role ): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
	}

	/**
	 * The screen as printed.
	 *
	 * @param SettingsPage $page The screen.
	 * @return string
	 */
	private function render( SettingsPage $page ): string {
		ob_start();
		$page->render();
		return (string) ob_get_clean();
	}

	/**
	 * Generates a secret as the Generate button does, and returns where it goes next.
	 *
	 * @param SettingsPage $page The screen.
	 * @return string
	 */
	private function generate( SettingsPage $page ): string {
		return $page->generate_secret();
	}

	/**
	 * Generating stores a new 64-character secret that isn't autoloaded, and goes back to the
	 * screen.
	 */
	public function test_generate_stores_a_new_secret(): void {
		$this->log_in_as( 'administrator' );
		$_REQUEST['_wpnonce'] = wp_create_nonce( SettingsPage::GENERATE_SECRET_ACTION );

		$location = $this->generate( $this->page() );

		$this->assertSame( SettingsPage::url(), $location );
		$stored = get_option( Secret::OPTION );
		$this->assertIsString( $stored );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{64}$/', $stored );
		$this->assertArrayNotHasKey( Secret::OPTION, wp_load_alloptions(), 'the secret is autoloaded' );
		$this->assertSame( Secret::SOURCE_OPTION, Secret::from_wordpress()->source() );
	}

	/**
	 * Generating again replaces the secret.
	 */
	public function test_generate_replaces_an_existing_secret(): void {
		update_option( Secret::OPTION, self::STORED, false );
		$this->log_in_as( 'administrator' );
		$_REQUEST['_wpnonce'] = wp_create_nonce( SettingsPage::GENERATE_SECRET_ACTION );

		$this->generate( $this->page() );

		$this->assertNotSame( self::STORED, get_option( Secret::OPTION ) );
		$this->assertArrayNotHasKey( Secret::OPTION, wp_load_alloptions() );
	}

	/**
	 * The new secret is shown once, to the user who generated it, and never again.
	 */
	public function test_the_new_secret_is_shown_once(): void {
		$this->log_in_as( 'administrator' );
		$_REQUEST['_wpnonce'] = wp_create_nonce( SettingsPage::GENERATE_SECRET_ACTION );
		$page                 = $this->page();
		$this->generate( $page );
		$secret = (string) get_option( Secret::OPTION );

		$first = $this->render( $page );
		$this->assertStringContainsString( 'value="' . $secret . '"', $first );
		$this->assertStringContainsString( 'it is not shown again', $first );

		$this->assertStringNotContainsString( $secret, $this->render( $page ) );
	}

	/**
	 * Another administrator never sees it.
	 */
	public function test_the_new_secret_is_not_shown_to_another_user(): void {
		$this->log_in_as( 'administrator' );
		$_REQUEST['_wpnonce'] = wp_create_nonce( SettingsPage::GENERATE_SECRET_ACTION );
		$page                 = $this->page();
		$this->generate( $page );

		$this->log_in_as( 'administrator' );
		$this->assertStringNotContainsString( (string) get_option( Secret::OPTION ), $this->render( $page ) );
	}

	/**
	 * Without a valid nonce, nothing is generated.
	 */
	public function test_generate_needs_its_nonce(): void {
		$this->log_in_as( 'administrator' );
		$_REQUEST['_wpnonce'] = 'not-a-nonce';

		try {
			$this->page()->generate_secret();
			$this->fail( 'The handler ran without a valid nonce.' );
		} catch ( WPDieException $e ) {
			$this->assertFalse( get_option( Secret::OPTION ) );
		}
	}

	/**
	 * A user who can't manage options can't generate one, even with a nonce of their own.
	 */
	public function test_generate_needs_manage_options(): void {
		$this->log_in_as( 'editor' );
		$_REQUEST['_wpnonce'] = wp_create_nonce( SettingsPage::GENERATE_SECRET_ACTION );

		try {
			$this->page()->generate_secret();
			$this->fail( 'The handler ran for an editor.' );
		} catch ( WPDieException $e ) {
			$this->assertStringContainsString( 'not allowed', $e->getMessage() );
			$this->assertFalse( get_option( Secret::OPTION ) );
		}
	}

	/**
	 * While WPDOCTOR_SECRET is defined, the button is gone and the handler refuses.
	 */
	public function test_generate_is_refused_while_the_constant_is_defined(): void {
		$this->log_in_as( 'administrator' );
		$page = $this->page( Secret::resolve( 'constant-secret-that-is-long-enough-0123', false ) );

		$html = $this->render( $page );
		$this->assertStringContainsString( 'A secret is set, by WPDOCTOR_SECRET in wp-config.php.', $html );
		$this->assertStringNotContainsString( SettingsPage::GENERATE_SECRET_ACTION, $html );

		$_REQUEST['_wpnonce'] = wp_create_nonce( SettingsPage::GENERATE_SECRET_ACTION );
		try {
			$page->generate_secret();
			$this->fail( 'The handler ran while the constant is defined.' );
		} catch ( WPDieException $e ) {
			$this->assertStringContainsString( 'no secret was generated', $e->getMessage() );
			$this->assertFalse( get_option( Secret::OPTION ) );
		}
	}

	/**
	 * The screen says where the secret comes from and never prints a stored one.
	 */
	public function test_the_screen_shows_the_source_not_the_secret(): void {
		$this->log_in_as( 'administrator' );
		update_option( Secret::OPTION, self::STORED, false );

		$html = $this->render( $this->page() );

		$this->assertStringContainsString( 'A secret is set, in the settings.', $html );
		$this->assertStringContainsString( 'Replace the secret', $html );
		$this->assertStringContainsString( 'name="action" value="wpdoctor_generate_secret"', $html );
		$this->assertStringContainsString( 'id="_wpnonce"', $html );
		$this->assertStringNotContainsString( self::STORED, $html );
	}

	/**
	 * Without a secret, the screen says so and offers to generate one.
	 */
	public function test_the_screen_offers_to_generate_a_secret(): void {
		$this->log_in_as( 'administrator' );

		$html = $this->render( $this->page() );

		$this->assertStringContainsString( 'No secret is set, so nothing is signed.', $html );
		$this->assertStringContainsString( 'Generate a secret', $html );
	}

	/**
	 * Each source and state has its own sentence.
	 */
	public function test_secret_status_for_each_source(): void {
		$short = str_repeat( 's', Secret::MIN_LENGTH - 1 );

		$this->assertStringContainsString( 'defined in wp-config.php but empty', SettingsPage::secret_status( Secret::resolve( '', self::STORED ) ) );
		$this->assertStringContainsString( 'WPDOCTOR_SECRET in wp-config.php is shorter than 32 characters', SettingsPage::secret_status( Secret::resolve( $short, false ) ) );
		$this->assertStringContainsString( 'The secret in the settings is shorter than 32 characters', SettingsPage::secret_status( Secret::resolve( null, $short ) ) );
		$this->assertStringContainsString( 'A secret is set, in the settings.', SettingsPage::secret_status( Secret::resolve( null, self::STORED ) ) );
		$this->assertStringContainsString( 'No secret is set', SettingsPage::secret_status( Secret::resolve( null, false ) ) );
	}

	/**
	 * The button's handler answers on admin-post.php, for logged-in users only.
	 */
	public function test_handler_is_hooked_on_admin_post(): void {
		$this->assertTrue( has_action( 'admin_post_' . SettingsPage::GENERATE_SECRET_ACTION ) );
		$this->assertFalse( has_action( 'admin_post_nopriv_' . SettingsPage::GENERATE_SECRET_ACTION ) );
	}
}

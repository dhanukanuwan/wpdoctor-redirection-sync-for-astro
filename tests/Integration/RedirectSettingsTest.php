<?php
/**
 * Integration tests: the redirect sync module's settings.
 *
 * @package WPDoctor\AstroHeadlessBridge
 */

namespace WPDoctor\AstroHeadlessBridge\Tests\Integration;

use WP_UnitTestCase;
use WPDoctor\AstroHeadlessBridge\Admin\SettingsPage;
use WPDoctor\AstroHeadlessBridge\Plugin;
use WPDoctor\AstroHeadlessBridge\Redirects\RedirectSettings;
use WPDoctor\AstroHeadlessBridge\Redirects\SyncPath;

/**
 * The sync path is saved with the settings screen's form, checked however it is saved, and
 * refused with a message when it isn't valid.
 */
final class RedirectSettingsTest extends WP_UnitTestCase {

	/**
	 * Starts each test without settings errors.
	 */
	public function set_up(): void {
		parent::set_up();
		$GLOBALS['wp_settings_errors'] = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Each test starts without the errors of the one before.
	}

	/**
	 * The option is in the screen's group, and the default until a path is saved.
	 */
	public function test_the_sync_path_is_registered_in_the_group(): void {
		$settings = get_registered_settings();

		$this->assertSame( SettingsPage::GROUP, $settings[ SyncPath::OPTION ]['group'] ?? null );
		$this->assertSame( SyncPath::DEFAULT, get_option( SyncPath::OPTION ) );
		$this->assertSame( SyncPath::DEFAULT, SyncPath::stored() );
	}

	/**
	 * A valid path is saved trimmed; an empty field saves the default.
	 */
	public function test_saving_a_path_and_clearing_it(): void {
		update_option( SyncPath::OPTION, " /hooks/redirect-sync\n" );
		$this->assertSame( '/hooks/redirect-sync', get_option( SyncPath::OPTION ) );
		$this->assertSame( '/hooks/redirect-sync', SyncPath::stored() );

		update_option( SyncPath::OPTION, '' );
		$this->assertSame( SyncPath::DEFAULT, SyncPath::stored() );
		$this->assertSame( array(), get_settings_errors( SyncPath::OPTION ) );
	}

	/**
	 * An invalid path changes nothing, and the error names it, escaped, once.
	 */
	public function test_an_invalid_path_is_refused_and_named(): void {
		update_option( SyncPath::OPTION, '/hooks/redirect-sync' );

		update_option( SyncPath::OPTION, '/<b>sync</b>/' );

		$this->assertSame( '/hooks/redirect-sync', get_option( SyncPath::OPTION ) );
		$errors = get_settings_errors( SyncPath::OPTION );
		$this->assertCount( 1, $errors );
		$this->assertSame( 'invalid-sync-path', $errors[0]['code'] );
		$this->assertStringContainsString( 'because /&lt;b&gt;sync&lt;/b&gt;/ is not a valid path', $errors[0]['message'] );
	}

	/**
	 * A stored path that isn't valid, as after a direct edit of the database, reads as the
	 * default.
	 */
	public function test_an_invalid_stored_path_reads_as_the_default(): void {
		remove_all_filters( 'sanitize_option_' . SyncPath::OPTION );
		update_option( SyncPath::OPTION, '/sync/' );

		$this->assertSame( SyncPath::DEFAULT, SyncPath::stored() );
	}

	/**
	 * The settings screen shows the field with the stored path, under Redirect sync.
	 */
	public function test_the_screen_shows_the_field(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		update_option( SyncPath::OPTION, '/hooks/redirect-sync' );
		$plugin = Plugin::instance();
		$this->assertNotNull( $plugin );
		$page = new SettingsPage( $plugin );
		$page->register_fields();
		( new RedirectSettings() )->register_fields();

		ob_start();
		$page->render();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( '>Redirect sync</h2>', $html );
		$this->assertStringContainsString( 'name="wpdoctor_redirects_sync_path" class="regular-text code" value="/hooks/redirect-sync" placeholder="/_wpdoctor/redirect-sync"', $html );
		$this->assertStringContainsString( '<code>https://www.example.com/hooks/redirect-sync</code>', $html );
	}
}

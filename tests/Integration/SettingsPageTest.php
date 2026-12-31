<?php
/**
 * Integration tests: the settings screen.
 *
 * @package WPDoctor\AstroHeadlessBridge
 */

namespace WPDoctor\AstroHeadlessBridge\Tests\Integration;

use WP_UnitTestCase;
use WPDieException;
use WPDoctor\AstroHeadlessBridge\Admin\SettingsPage;
use WPDoctor\AstroHeadlessBridge\Core\FrontendUrls;
use WPDoctor\AstroHeadlessBridge\ModuleRegistry;
use WPDoctor\AstroHeadlessBridge\Plugin;

/**
 * Settings → WPDoctor Astro Headless Bridge saves the frontend URLs and module switches, refuses
 * invalid URLs, and is only for users who can manage options.
 */
final class SettingsPageTest extends WP_UnitTestCase {

	/**
	 * A settings screen of the running plugin.
	 *
	 * @var SettingsPage
	 */
	private SettingsPage $page;

	/**
	 * Sets up each test with a fresh screen and no settings errors.
	 */
	public function set_up(): void {
		parent::set_up();
		$plugin = Plugin::instance();
		$this->assertNotNull( $plugin );
		$this->page                    = new SettingsPage( $plugin );
		$GLOBALS['wp_settings_errors'] = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Each test starts without the errors of the one before.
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
	 * Both options are registered in the screen's group, with their sanitizing, outside wp-admin
	 * too.
	 */
	public function test_options_are_registered_in_the_group(): void {
		$settings = get_registered_settings();

		$this->assertSame( SettingsPage::GROUP, $settings[ FrontendUrls::OPTION ]['group'] ?? null );
		$this->assertSame( SettingsPage::GROUP, $settings[ ModuleRegistry::OPTION ]['group'] ?? null );
		$this->assertSame( array(), get_option( FrontendUrls::OPTION ) );
	}

	/**
	 * Saving URLs stores them normalized, without repeats.
	 */
	public function test_saving_frontend_urls_stores_them_normalized(): void {
		update_option( FrontendUrls::OPTION, "https://WWW.example.com/\nhttp://localhost:4321/\n\nhttps://www.example.com" );

		$this->assertSame( array( 'https://www.example.com', 'http://localhost:4321' ), get_option( FrontendUrls::OPTION ) );
		$this->assertSame( array(), get_settings_errors( FrontendUrls::OPTION ) );
	}

	/**
	 * Saving an empty field removes every frontend.
	 */
	public function test_saving_an_empty_field_clears_the_list(): void {
		update_option( FrontendUrls::OPTION, 'https://www.example.com' );
		update_option( FrontendUrls::OPTION, '' );

		$this->assertSame( array(), get_option( FrontendUrls::OPTION ) );
	}

	/**
	 * An invalid URL changes nothing, and the error names it, escaped.
	 */
	public function test_an_invalid_url_is_refused_and_named(): void {
		update_option( FrontendUrls::OPTION, 'https://www.example.com' );

		update_option( FrontendUrls::OPTION, "https://new.example.com\nhttp://staging.example.com\n<b>bold</b>" );

		$this->assertSame( array( 'https://www.example.com' ), get_option( FrontendUrls::OPTION ) );
		$errors = get_settings_errors( FrontendUrls::OPTION );
		$this->assertCount( 1, $errors );
		$this->assertSame( 'invalid-url', $errors[0]['code'] );
		$this->assertSame( 'error', $errors[0]['type'] );
		$this->assertStringContainsString( 'these URLs are not valid: http://staging.example.com, &lt;b&gt;bold&lt;/b&gt;.', $errors[0]['message'] );
	}

	/**
	 * On a site with no frontends yet, WordPress runs the sanitizing twice (add_option inside
	 * update_option); the error is still shown once.
	 */
	public function test_the_error_is_shown_once_when_the_option_is_new(): void {
		delete_option( FrontendUrls::OPTION );

		update_option( FrontendUrls::OPTION, 'http://www.example.com' );

		$this->assertFalse( get_option( FrontendUrls::OPTION, false ) );
		$this->assertCount( 1, get_settings_errors( FrontendUrls::OPTION ) );
	}

	/**
	 * The module switches store a boolean per module; an unchecked box is off.
	 */
	public function test_saving_module_switches(): void {
		update_option( ModuleRegistry::OPTION, array( 'redirects' => '1' ) );
		$this->assertSame( array( 'redirects' => true ), get_option( ModuleRegistry::OPTION ) );

		update_option( ModuleRegistry::OPTION, null );
		$this->assertSame( array( 'redirects' => false ), get_option( ModuleRegistry::OPTION ) );
	}

	/**
	 * Administrators get the screen under Settings; editors don't.
	 */
	public function test_only_users_who_manage_options_get_the_screen(): void {
		global $submenu;

		$this->log_in_as( 'editor' );
		$this->page->add_page();
		$this->assertNotContains( SettingsPage::SLUG, array_column( $submenu['options-general.php'] ?? array(), 2 ) );

		$this->log_in_as( 'administrator' );
		$this->page->add_page();
		$this->assertContains( SettingsPage::SLUG, array_column( $submenu['options-general.php'] ?? array(), 2 ) );
	}

	/**
	 * The form saves through options.php, which asks for manage_options for this group.
	 */
	public function test_saving_needs_manage_options(): void {
		$this->assertSame( 'manage_options', SettingsPage::CAPABILITY );
		$this->assertSame( SettingsPage::CAPABILITY, apply_filters( 'option_page_capability_' . SettingsPage::GROUP, 'manage_options' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own filter, which options.php applies.
	}

	/**
	 * Printing the screen for a user who can't manage options stops with a 403.
	 */
	public function test_the_screen_refuses_other_users(): void {
		$this->log_in_as( 'editor' );

		try {
			$this->page->render();
			$this->fail( 'The screen printed for an editor.' );
		} catch ( WPDieException $e ) {
			$this->assertStringContainsString( 'not allowed', $e->getMessage() );
		}
	}

	/**
	 * The screen shows the form with its nonce, the stored URLs, the module switch and the
	 * documentation link.
	 */
	public function test_the_screen_shows_the_form(): void {
		$this->log_in_as( 'administrator' );
		update_option( FrontendUrls::OPTION, "https://www.example.com\nhttp://localhost:4321" );
		update_option( ModuleRegistry::OPTION, array( 'redirects' => '1' ) );
		$this->page->register_fields();

		ob_start();
		$this->page->render();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'action="' . admin_url( 'options.php' ) . '"', $html );
		$this->assertStringContainsString( "name='option_page' value='wpdoctor_settings'", $html );
		$this->assertStringContainsString( 'name="_wpnonce"', $html );
		$this->assertStringContainsString( ">https://www.example.com\nhttp://localhost:4321</textarea>", $html );
		$this->assertMatchesRegularExpression( '/<input type="checkbox" id="wpdoctor-module-redirects" name="wpdoctor_modules\[redirects\]" value="1"\s+checked=\'checked\'>/', $html );
		$this->assertStringContainsString( 'href="' . SettingsPage::DOCS_URL . '"', $html );
	}

	/**
	 * The plugin's row on the Plugins screen links to the settings, for administrators.
	 */
	public function test_plugin_row_links_to_the_settings(): void {
		$this->log_in_as( 'administrator' );
		$links = $this->page->action_links( array( 'deactivate' => '<a href="#">Deactivate</a>' ) );
		$this->assertStringContainsString( 'options-general.php?page=wpdoctor-astro-headless-bridge', $links[0] );
		$this->assertArrayHasKey( 'deactivate', $links );

		$this->log_in_as( 'editor' );
		$this->assertCount( 1, $this->page->action_links( array( 'deactivate' => '<a href="#">Deactivate</a>' ) ) );
	}
}

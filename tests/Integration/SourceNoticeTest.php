<?php
/**
 * Integration tests: the admin notice about Redirection.
 *
 * @package WPDoctor\AstroHeadlessBridge
 */

namespace WPDoctor\AstroHeadlessBridge\Tests\Integration;

use WP_UnitTestCase;
use WPDoctor\AstroHeadlessBridge\Redirects\RuleSource;
use WPDoctor\AstroHeadlessBridge\Redirects\SourceNotice;
use WPDoctor\AstroHeadlessBridge\Redirects\SourceState;

/**
 * Administrators see a notice on the Dashboard, the Plugins screen and the settings screen
 * when Redirection is inactive or its table is missing; nobody else, and nowhere else.
 */
final class SourceNoticeTest extends WP_UnitTestCase {

	/**
	 * Logs in a new user with a role, on a wp-admin screen.
	 *
	 * @param string $role   The role.
	 * @param string $screen The screen's ID.
	 * @return void
	 */
	private function on_screen_as( string $role, string $screen ): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
		set_current_screen( $screen );
	}

	/**
	 * What the notice prints, for a rule source.
	 *
	 * @param bool   $redirection_active Whether Redirection is loaded.
	 * @param string $prefix             The table prefix, or an empty string for the site's own.
	 * @return string
	 */
	private static function rendered( bool $redirection_active, string $prefix = '' ): string {
		$notice = new SourceNotice( static fn(): RuleSource => new RuleSource( RedirectionTable::database(), $redirection_active ) );
		$render = static function () use ( $notice ): string {
			ob_start();
			$notice->render();
			return (string) ob_get_clean();
		};

		return '' === $prefix ? $render() : RedirectionTable::with_prefix( $prefix, $render );
	}

	/**
	 * The module adds the notice to admin_notices.
	 */
	public function test_the_module_adds_the_notice(): void {
		$found = false;
		foreach ( $GLOBALS['wp_filter']['admin_notices']->callbacks as $callbacks ) {
			foreach ( $callbacks as $callback ) {
				$found = $found || ( is_array( $callback['function'] ) && $callback['function'][0] instanceof SourceNotice );
			}
		}
		$this->assertTrue( $found );
	}

	/**
	 * With Redirection inactive, administrators are told, on each of the three screens.
	 */
	public function test_tells_administrators_when_redirection_is_inactive(): void {
		foreach ( SourceNotice::SCREENS as $screen ) {
			$this->on_screen_as( 'administrator', $screen );
			$this->assertStringContainsString( 'needs the Redirection plugin', self::rendered( false ), $screen );
		}
	}

	/**
	 * With the table missing, the notice names the table.
	 */
	public function test_names_the_missing_table(): void {
		$this->on_screen_as( 'administrator', 'dashboard' );

		$output = self::rendered( true, 'wpdoctormissing_' );

		$this->assertStringContainsString( 'wpdoctormissing_redirection_items', $output );
		$this->assertStringContainsString( 'notice-warning', $output );
	}

	/**
	 * When the rules can be read, there is no notice.
	 */
	public function test_says_nothing_when_the_rules_can_be_read(): void {
		$this->on_screen_as( 'administrator', 'plugins' );

		$this->assertSame( '', self::rendered( true ) );
	}

	/**
	 * Other screens, and users who can't manage options, see nothing.
	 */
	public function test_says_nothing_elsewhere_or_to_others(): void {
		$this->on_screen_as( 'administrator', 'edit-post' );
		$this->assertSame( '', self::rendered( false ) );

		$this->on_screen_as( 'editor', 'dashboard' );
		$this->assertSame( '', self::rendered( false ) );
	}

	/**
	 * Each state that needs saying has its own text; Ready has none.
	 */
	public function test_has_a_message_for_each_problem(): void {
		$messages = array();
		foreach ( SourceState::cases() as $state ) {
			$messages[ $state->value ] = SourceNotice::message( $state, 'wp_redirection_items' );
		}

		$this->assertNull( $messages['ready'] );
		$this->assertCount( 3, array_unique( array_filter( $messages ) ) );
	}
}

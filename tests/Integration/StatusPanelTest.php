<?php
/**
 * Integration tests: the sync status panel and Sync now.
 *
 * @package WPDoctor\AstroHeadlessBridge
 */

namespace WPDoctor\AstroHeadlessBridge\Tests\Integration;

use WP_Error;
use WP_UnitTestCase;
use WPDieException;
use WPDoctor\AstroHeadlessBridge\Admin\SettingsPage;
use WPDoctor\AstroHeadlessBridge\Core\FrontendUrls;
use WPDoctor\AstroHeadlessBridge\Core\Secret;
use WPDoctor\AstroHeadlessBridge\Plugin;
use WPDoctor\AstroHeadlessBridge\Redirects\Notifier;
use WPDoctor\AstroHeadlessBridge\Redirects\NotifyResult;
use WPDoctor\AstroHeadlessBridge\Redirects\RetryQueue;
use WPDoctor\AstroHeadlessBridge\Redirects\StatusPanel;
use WPDoctor\AstroHeadlessBridge\Redirects\StatusStore;
use WPDoctor\AstroHeadlessBridge\Redirects\SyncPath;

/**
 * The panel shows each frontend's last result, clock skew as clock skew, and the rules a frontend
 * can't compile linked to Redirection. Sync now needs its nonce and manage_options, and notifies
 * every frontend or the one named. HTTP is answered through pre_http_request.
 */
final class StatusPanelTest extends WP_UnitTestCase {

	/**
	 * Two frontends.
	 */
	private const FRONTENDS = array( 'https://www.example.com', 'https://example.com/shop' );

	/**
	 * The time of the notify, in Unix seconds.
	 */
	private const NOW = 1798761600;

	/**
	 * The URLs notified, in order.
	 *
	 * @var list<string>
	 */
	private array $sent = array();

	/**
	 * The frontends that answer 200; the others are unreachable.
	 *
	 * @var list<string>
	 */
	private array $up = array();

	/**
	 * A secret, two frontends, and HTTP answered from $up.
	 */
	public function set_up(): void {
		parent::set_up();
		update_option( Secret::OPTION, str_repeat( 'a', 64 ) );
		update_option( FrontendUrls::OPTION, self::FRONTENDS );
		$this->sent = array();
		$this->up   = self::FRONTENDS;
		add_filter( 'pre_http_request', array( $this, 'answer_request' ), 10, 3 );
	}

	/**
	 * Tears down each test.
	 */
	public function tear_down(): void {
		unset( $_REQUEST['_wpnonce'], $_POST[ StatusPanel::FRONTEND_FIELD ], $_GET[ StatusPanel::SENT_ARG ], $_GET[ StatusPanel::SYNCED_ARG ] );
		( new RetryQueue() )->cancel_all();
		parent::tear_down();
	}

	/**
	 * Answers a notify: 200 with the contract's synced body for a frontend in $up, otherwise a
	 * refused connection. Runs on pre_http_request.
	 *
	 * @param mixed $preempt What another filter returned.
	 * @param mixed $args    The request's arguments.
	 * @param mixed $url     The request's URL.
	 * @return array<string, mixed>|WP_Error
	 */
	public function answer_request( mixed $preempt, mixed $args, mixed $url ): array|WP_Error {
		$url          = is_string( $url ) ? $url : '';
		$this->sent[] = $url;
		$frontend     = substr( $url, 0, -strlen( SyncPath::DEFAULT ) );
		if ( ! in_array( $frontend, $this->up, true ) ) {
			return new WP_Error( 'http_request_failed', 'cURL error 7: Connection refused' );
		}
		foreach ( ContractData::read( 'notify.json' )['answers'] as $answer ) {
			if ( 'synced' === $answer['name'] ) {
				return array(
					'headers'  => array(),
					'body'     => (string) wp_json_encode( $answer['body'] ),
					'response' => array(
						'code'    => 200,
						'message' => 'OK',
					),
					'cookies'  => array(),
					'filename' => null,
				);
			}
		}
		self::fail( 'notify.json has no synced answer.' );
	}

	/**
	 * A panel whose notifier and clock are at NOW.
	 *
	 * @return StatusPanel
	 */
	private static function panel(): StatusPanel {
		$status   = new StatusStore();
		$notifier = new Notifier( $status, skipped: static fn(): int => 4, clock: static fn(): int => self::NOW );
		return new StatusPanel( $notifier, $status, clock: static fn(): int => self::NOW + 90 );
	}

	/**
	 * The panel as printed.
	 *
	 * @return string
	 */
	private static function render(): string {
		ob_start();
		self::panel()->render();
		return (string) ob_get_clean();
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
	 * The panel prints at the top of the settings screen, and Sync now is handled on
	 * admin-post.php.
	 */
	public function test_the_panel_and_its_handler_are_hooked(): void {
		$this->assertNotFalse( has_action( SettingsPage::BEFORE_FORM ) );
		$this->assertNotFalse( has_action( 'admin_post_' . StatusPanel::SYNC_NOW_ACTION ) );

		$this->log_in_as( 'administrator' );
		$plugin = Plugin::instance();
		$this->assertNotNull( $plugin );
		ob_start();
		( new SettingsPage( $plugin ) )->render();
		$html = (string) ob_get_clean();
		$this->assertLessThan( strpos( $html, 'options.php' ), strpos( $html, '<h2>Sync status</h2>' ) );
	}

	/**
	 * Without a valid nonce, nothing is sent.
	 */
	public function test_sync_now_needs_its_nonce(): void {
		$this->log_in_as( 'administrator' );
		$_REQUEST['_wpnonce'] = 'not-a-nonce';

		try {
			self::panel()->sync_now();
			$this->fail( 'Sync now ran without a valid nonce.' );
		} catch ( WPDieException $e ) {
			$this->assertSame( array(), $this->sent );
		}
	}

	/**
	 * A user who can't manage options can't sync, even with a nonce of their own.
	 */
	public function test_sync_now_needs_manage_options(): void {
		$this->log_in_as( 'editor' );
		$_REQUEST['_wpnonce'] = wp_create_nonce( StatusPanel::SYNC_NOW_ACTION );

		try {
			self::panel()->sync_now();
			$this->fail( 'Sync now ran for an editor.' );
		} catch ( WPDieException $e ) {
			$this->assertStringContainsString( 'not allowed', $e->getMessage() );
			$this->assertSame( array(), $this->sent );
		}
	}

	/**
	 * Sync now notifies every frontend, records each result, and goes back to the screen with
	 * how many were notified and how many synced.
	 */
	public function test_sync_now_notifies_every_frontend(): void {
		$this->log_in_as( 'administrator' );
		$_REQUEST['_wpnonce'] = wp_create_nonce( StatusPanel::SYNC_NOW_ACTION );
		$this->up             = array( self::FRONTENDS[0] );

		$next = self::panel()->sync_now();

		$this->assertSame( SettingsPage::url() . '&wpdoctor-sent=2&wpdoctor-synced=1', $next );
		$this->assertSame( array_map( static fn( string $frontend ): string => $frontend . SyncPath::DEFAULT, self::FRONTENDS ), $this->sent );
		$status = ( new StatusStore() )->all();
		$this->assertSame( NotifyResult::OK, $status[ self::FRONTENDS[0] ]['result']->result );
		$this->assertSame( NotifyResult::UNREACHABLE, $status[ self::FRONTENDS[1] ]['result']->result );
	}

	/**
	 * A row's Sync button notifies its frontend alone. A frontend that isn't in the settings is
	 * refused, and nothing is sent.
	 */
	public function test_sync_now_notifies_one_frontend(): void {
		$this->log_in_as( 'administrator' );
		$_REQUEST['_wpnonce']                 = wp_create_nonce( StatusPanel::SYNC_NOW_ACTION );
		$_POST[ StatusPanel::FRONTEND_FIELD ] = 'https://Example.com/shop/';

		$this->assertSame( SettingsPage::url() . '&wpdoctor-sent=1&wpdoctor-synced=1', self::panel()->sync_now() );
		$this->assertSame( array( self::FRONTENDS[1] . SyncPath::DEFAULT ), $this->sent );

		$this->sent                           = array();
		$_POST[ StatusPanel::FRONTEND_FIELD ] = 'https://attacker.example';
		try {
			self::panel()->sync_now();
			$this->fail( 'A frontend not in the settings was notified.' );
		} catch ( WPDieException $e ) {
			$this->assertStringContainsString( 'not in the settings', $e->getMessage() );
			$this->assertSame( array(), $this->sent );
		}
	}

	/**
	 * With no frontends, the panel says so and offers no button.
	 */
	public function test_the_panel_without_frontends(): void {
		update_option( FrontendUrls::OPTION, array() );

		$html = self::render();

		$this->assertStringContainsString( 'No frontend URLs are set', $html );
		$this->assertStringNotContainsString( 'Sync now', $html );
	}

	/**
	 * Before any notify, each frontend has a row that says so, with its own Sync button, and the
	 * form carries its action and nonce.
	 */
	public function test_the_panel_without_status_data(): void {
		$html = self::render();

		$this->assertStringContainsString( 'action="' . admin_url( 'admin-post.php' ) . '"', $html );
		$this->assertStringContainsString( 'name="action" value="wpdoctor_redirects_sync_now"', $html );
		$this->assertStringContainsString( 'name="_wpnonce"', $html );
		$this->assertSame( 2, substr_count( $html, 'Not notified yet.' ) );
		foreach ( self::FRONTENDS as $frontend ) {
			$this->assertStringContainsString( 'name="frontend" value="' . $frontend . '"', $html );
		}
		$this->assertStringContainsString( 'value="Sync now"', $html );
	}

	/**
	 * After a sync, a row shows the time, the result, the rule and skipped counts, and the rules
	 * the frontend can't compile, each linked to the rule in Redirection.
	 */
	public function test_the_panel_shows_a_sync(): void {
		$version = str_repeat( 'b', 64 );
		( new StatusStore() )->put( self::FRONTENDS[0], new NotifyResult( NotifyResult::OK, 200, $version, 8, true, array( 13, 21 ) ), self::NOW, 4 );

		$html = self::render();

		$this->assertStringContainsString( '<strong>Synced: new rules</strong>', $html );
		$this->assertStringContainsString( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), self::NOW ) . ' (2 minutes ago)', $html );
		$this->assertStringContainsString( '<td>8</td><td>4</td>', $html );
		$this->assertStringContainsString( '<a href="' . admin_url( 'tools.php?page=redirection.php&#38;filterby%5Bid%5D=13' ) . '">13</a>, <a href="', $html );
		$this->assertStringContainsString( '>21</a></td>', $html );
		$this->assertSame( admin_url( 'tools.php?page=redirection.php&filterby%5Bid%5D=13' ), StatusPanel::rule_url( 13 ) );
		$this->assertSame( 1, substr_count( $html, 'Not notified yet.' ) );
	}

	/**
	 * A frontend's trailingSlash setting is shown in its row, with the rules it keeps from firing
	 * linked to them in Redirection, and a warning below the table says how to fix them. A status
	 * stored before the plugin knew of the setting shows a dash.
	 */
	public function test_the_rules_trailing_slash_keeps_from_firing(): void {
		$version = str_repeat( 'b', 64 );
		( new StatusStore() )->put( self::FRONTENDS[0], new NotifyResult( NotifyResult::OK, 200, $version, 8, true, trailing_slash: 'always', unreachable: array( 2, 7 ) ), self::NOW, 4 );
		( new StatusStore() )->put( self::FRONTENDS[1], new NotifyResult( NotifyResult::OK, 200, $version, 8, true, trailing_slash: 'never', unreachable: array( 5 ) ), self::NOW, 4 );

		$html = self::render();

		$this->assertStringContainsString( '<th scope="col">Trailing slash</th>', $html );
		$this->assertStringContainsString( '<code>always</code><br><strong>2 rules never fire:</strong> <a href="' . admin_url( 'tools.php?page=redirection.php&#38;filterby%5Bid%5D=2' ) . '">2</a>, <a href="', $html );
		$this->assertStringContainsString( '<code>never</code><br><strong>1 rule never fires:</strong> <a href="', $html );
		$this->assertSame( 2, substr_count( $html, 'notice notice-warning inline' ) );
		$this->assertStringContainsString( 'These Redirection rules never fire on <code>' . self::FRONTENDS[0] . '</code>: <a href="', $html );
		$this->assertStringContainsString( 'Its Astro site has trailingSlash: &#39;always&#39;, so it adds a trailing slash to every URL before it tries the redirects', $html );
		$this->assertStringContainsString( 'This Redirection rule never fires on <code>' . self::FRONTENDS[1] . '</code>: <a href="', $html );
		$this->assertStringContainsString( 'For a regex rule, end the pattern with /?$ rather than /$.', $html );

		( new StatusStore() )->put( self::FRONTENDS[0], new NotifyResult( NotifyResult::OK, 200, $version, 8, false, trailing_slash: 'ignore' ), self::NOW, 4 );
		( new StatusStore() )->put( self::FRONTENDS[1], new NotifyResult( NotifyResult::OK, 200, $version, 8, false ), self::NOW, 4 );

		$html = self::render();

		$this->assertStringContainsString( '<td><code>ignore</code></td>', $html );
		$this->assertStringContainsString( '<td>None</td><td>—</td>', $html );
		$this->assertStringNotContainsString( 'notice-warning', $html );
	}

	/**
	 * A 401 that names `expired` is clock skew, not a refused signature. The frontend's message is
	 * shown escaped, with the retry pending.
	 */
	public function test_clock_skew_is_shown_as_clock_skew(): void {
		$skew = NotifyResult::from_answer(
			401,
			(string) wp_json_encode(
				array(
					'error'     => 'signature',
					'signature' => 'expired',
					'message'   => '<script>old</script>',
				)
			)
		);
		$this->assertSame( NotifyResult::CLOCK_SKEW, $skew->result );
		( new StatusStore() )->put( self::FRONTENDS[1], $skew, self::NOW, 4, 2 );
		( new RetryQueue() )->schedule( self::FRONTENDS[1], 3, self::NOW );

		$html = self::render();

		$this->assertStringContainsString( '<strong>Clock skew</strong>', $html );
		$this->assertStringContainsString( 'The secret is right, but this site&#039;s clock and the frontend&#039;s are more than 5 minutes apart.', $html );
		$this->assertStringNotContainsString( 'Signature refused', $html );
		$this->assertStringContainsString( 'Said: &lt;script&gt;old&lt;/script&gt;', $html );
		$this->assertStringNotContainsString( '<script>', $html );
		$this->assertStringContainsString( 'Retry 2', $html );
		$this->assertStringContainsString( 'Retry 3 of 10 in 2 minutes', $html );
	}

	/**
	 * After Sync now, the screen says how it went.
	 */
	public function test_the_notice_after_sync_now(): void {
		$_GET[ StatusPanel::SENT_ARG ]   = '2';
		$_GET[ StatusPanel::SYNCED_ARG ] = '2';
		$this->assertStringContainsString( '<div class="notice notice-success inline"><p>2 frontends synced.</p></div>', self::render() );

		$_GET[ StatusPanel::SYNCED_ARG ] = '1';
		$this->assertStringContainsString( '<div class="notice notice-warning inline"><p>1 of 2 frontend failed to sync. Its result is below.</p></div>', self::render() );
	}

	/**
	 * Every result has a name of its own, and those that fail have help, apart from those whose
	 * name says enough.
	 */
	public function test_every_result_has_a_label(): void {
		$labels = array();
		foreach ( NotifyResult::RESULTS as $name ) {
			$result          = new NotifyResult( $name, 500 );
			$labels[ $name ] = StatusPanel::label( $result );
			$this->assertNotSame( $name, $labels[ $name ], $name );
		}
		$this->assertCount( count( NotifyResult::RESULTS ), array_unique( $labels ) );
		$this->assertSame( 'HTTP error 500', $labels[ NotifyResult::HTTP_ERROR ] );
		$this->assertSame( 'Synced: already up to date', StatusPanel::label( new NotifyResult( NotifyResult::OK, 200, changed: false ) ) );
		$this->assertSame( '', StatusPanel::help( new NotifyResult( NotifyResult::OK ) ) );
		$this->assertNotSame( '', StatusPanel::help( new NotifyResult( NotifyResult::UNAUTHORIZED ) ) );
	}
}

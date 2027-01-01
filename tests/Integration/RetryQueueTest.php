<?php
/**
 * Integration tests: retrying a failed notify.
 *
 * @package WPDoctor\AstroHeadlessBridge
 */

namespace WPDoctor\AstroHeadlessBridge\Tests\Integration;

use WP_Error;
use WP_UnitTestCase;
use WPDoctor\AstroHeadlessBridge\Core\FrontendUrls;
use WPDoctor\AstroHeadlessBridge\Core\Secret;
use WPDoctor\AstroHeadlessBridge\Redirects\Notifier;
use WPDoctor\AstroHeadlessBridge\Redirects\NotifyResult;
use WPDoctor\AstroHeadlessBridge\Redirects\RedirectsModule;
use WPDoctor\AstroHeadlessBridge\Redirects\RetryQueue;
use WPDoctor\AstroHeadlessBridge\Redirects\StatusStore;
use WPDoctor\AstroHeadlessBridge\Redirects\SyncPath;

/**
 * A failed notify is retried by WP-Cron, a minute later each time, at most ten times, for each
 * frontend on its own; a success or a newer change cancels the pending retry.
 */
final class RetryQueueTest extends WP_UnitTestCase {

	/**
	 * Two frontends.
	 */
	private const ONE = 'https://one.example.com';

	/**
	 * The other.
	 */
	private const TWO = 'https://two.example.com';

	/**
	 * When the first notify is sent.
	 */
	private const START = 1798761600;

	/**
	 * The time the notifier sees, in Unix seconds.
	 *
	 * @var int
	 */
	private int $now = self::START;

	/**
	 * Which frontends answer with success; the others refuse the connection.
	 *
	 * @var array<string, bool>
	 */
	private array $up = array();

	/**
	 * The frontends sent a notify, in order.
	 *
	 * @var list<string>
	 */
	private array $sent = array();

	/**
	 * A secret, both frontends, no cron events, and HTTP answered from $up.
	 */
	public function set_up(): void {
		parent::set_up();
		update_option( Secret::OPTION, str_repeat( 'a', 64 ) );
		update_option( FrontendUrls::OPTION, array( self::ONE, self::TWO ) );
		_set_cron_array( array() );
		$this->now  = self::START;
		$this->up   = array();
		$this->sent = array();
		add_filter( 'pre_http_request', array( $this, 'answer_request' ), 10, 3 );
	}

	/**
	 * Answers a notify: success from a frontend that is up, a refused connection otherwise. Runs
	 * on pre_http_request.
	 *
	 * @param mixed $preempt What another filter returned.
	 * @param mixed $args    The request's arguments.
	 * @param mixed $url     The request's URL.
	 * @return array<string, mixed>|WP_Error
	 */
	public function answer_request( mixed $preempt, mixed $args, mixed $url ): array|WP_Error {
		$frontend     = substr( is_string( $url ) ? $url : '', 0, -strlen( SyncPath::DEFAULT ) );
		$this->sent[] = $frontend;
		if ( ! ( $this->up[ $frontend ] ?? false ) ) {
			return new WP_Error( 'http_request_failed', 'cURL error 7: Connection refused' );
		}
		return array(
			'headers'  => array(),
			'body'     => (string) wp_json_encode(
				array(
					'version'       => str_repeat( 'c', 64 ),
					'count'         => 1,
					'changed'       => true,
					'uncompilable'  => array(),
					'trailingSlash' => array(
						'setting'     => 'ignore',
						'unreachable' => array(),
					),
				)
			),
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/**
	 * A notifier at the test's clock.
	 *
	 * @return Notifier
	 */
	private function notifier(): Notifier {
		return new Notifier( new StatusStore(), skipped: static fn(): int => 0, clock: fn(): int => $this->now );
	}

	/**
	 * When a frontend's retry runs, or null.
	 *
	 * @param string $frontend The frontend.
	 * @return int|null
	 */
	private static function next( string $frontend ): ?int {
		return ( new RetryQueue() )->next( $frontend );
	}

	/**
	 * A frontend's last recorded attempt.
	 *
	 * @param string $frontend The frontend.
	 * @return int|null
	 */
	private static function attempt( string $frontend ): ?int {
		return ( new StatusStore() )->get( $frontend )['attempt'] ?? null;
	}

	/**
	 * Every scheduled retry, as [time, frontend].
	 *
	 * @return list<array{int, mixed}>
	 */
	private static function events(): array {
		$events = array();
		foreach ( _get_cron_array() as $time => $hooks ) {
			foreach ( $hooks[ RetryQueue::HOOK ] ?? array() as $event ) {
				$events[] = array( $time, $event['args'][0] ?? null );
			}
		}
		return $events;
	}

	/**
	 * Retry n runs n minutes after the attempt before it failed, and the tenth is the last.
	 */
	public function test_retries_wait_a_minute_longer_each_time_up_to_ten(): void {
		$notifier = $this->notifier();
		$notifier->notify_all();
		$this->assertSame( self::START + 60, self::next( self::ONE ) );
		$this->assertSame( 0, self::attempt( self::ONE ) );

		$waits = array();
		for ( $attempt = 1; $attempt <= RetryQueue::MAX_ATTEMPTS; $attempt++ ) {
			$due = self::next( self::ONE );
			$this->assertNotNull( $due, "retry {$attempt} is scheduled" );
			$waits[]   = $due - $this->now;
			$this->now = $due + 5;
			$notifier->retry( self::ONE );
			$this->assertSame( $attempt, self::attempt( self::ONE ) );
		}

		$this->assertSame( array( 60, 120, 180, 240, 300, 360, 420, 480, 540, 600 ), $waits );
		$this->assertNull( self::next( self::ONE ), 'No retry after the tenth.' );
		$this->assertCount( 12, $this->sent, 'Two first notifies, then ten retries of one frontend.' );
		$this->assertSame( RetryQueue::MAX_ATTEMPTS, self::attempt( self::ONE ) );
	}

	/**
	 * Each frontend has its own retry: one that is up gets none, and retrying one leaves the
	 * other's alone.
	 */
	public function test_frontends_retry_separately(): void {
		$this->up[ self::TWO ] = true;
		$notifier              = $this->notifier();
		$notifier->notify_all();
		$this->assertSame( array( array( self::START + 60, self::ONE ) ), self::events() );

		unset( $this->up[ self::TWO ] );
		$this->now += 30;
		$notifier->notify( self::TWO );
		$this->assertSame(
			array( array( self::START + 60, self::ONE ), array( self::START + 90, self::TWO ) ),
			self::events()
		);

		$this->now  = self::START + 60;
		$this->sent = array();
		$notifier->retry( self::ONE );
		$this->assertSame( array( self::ONE ), $this->sent );
		$this->assertSame( self::START + 180, self::next( self::ONE ) );
		$this->assertSame( self::START + 90, self::next( self::TWO ), 'The other frontend\'s retry is untouched.' );
		$this->assertSame( 0, self::attempt( self::TWO ) );
	}

	/**
	 * A retry that succeeds leaves no retry pending.
	 */
	public function test_a_success_cancels_the_retry(): void {
		$notifier = $this->notifier();
		$notifier->notify_all();
		$this->up[ self::ONE ] = true;
		$this->now             = self::START + 60;

		$notifier->retry( self::ONE );

		$this->assertNull( self::next( self::ONE ) );
		$this->assertSame( 1, self::attempt( self::ONE ) );
		$status = ( new StatusStore() )->get( self::ONE );
		$this->assertNotNull( $status );
		$this->assertTrue( $status['result']->succeeded() );
		$this->assertNotNull( self::next( self::TWO ) );
	}

	/**
	 * A newer change replaces the pending retry and starts the count again.
	 */
	public function test_a_newer_change_starts_the_retries_again(): void {
		$notifier = $this->notifier();
		$notifier->notify_all();
		$this->now = self::START + 60;
		$notifier->retry( self::ONE );
		$this->assertSame( self::START + 180, self::next( self::ONE ) );

		$this->now = self::START + 100;
		$notifier->notify_all();

		$this->assertSame( self::START + 160, self::next( self::ONE ) );
		$this->assertSame( 0, self::attempt( self::ONE ) );
		$this->assertCount( 2, self::events(), 'One pending retry per frontend.' );

		$this->up[ self::ONE ] = true;
		$this->up[ self::TWO ] = true;
		$notifier->notify_all();
		$this->assertSame( array(), self::events() );
	}

	/**
	 * A frontend removed from the settings loses its retry at the next round, and a retry left
	 * for it sends nothing.
	 */
	public function test_a_removed_frontend_is_not_retried(): void {
		$notifier = $this->notifier();
		$notifier->notify_all();
		update_option( FrontendUrls::OPTION, array( self::TWO ) );

		$this->sent = array();
		$notifier->retry( self::ONE );
		$notifier->retry( 7 );
		$this->assertSame( array(), $this->sent );

		$notifier->notify_all();
		$this->assertNull( self::next( self::ONE ) );
		$this->assertNotNull( self::next( self::TWO ) );
	}

	/**
	 * Without a secret nothing can be sent, so nothing is retried.
	 */
	public function test_nothing_is_retried_without_a_secret(): void {
		delete_option( Secret::OPTION );

		$this->notifier()->notify_all();

		$this->assertSame( array(), self::events() );
		$this->assertSame( NotifyResult::NO_SECRET, ( new StatusStore() )->get( self::ONE )['result']->result ?? null );
	}

	/**
	 * The queue refuses attempts outside 1 to 10.
	 */
	public function test_the_queue_schedules_only_attempts_one_to_ten(): void {
		$queue = new RetryQueue();
		$this->assertNull( $queue->schedule( self::ONE, 0, self::START ) );
		$this->assertNull( $queue->schedule( self::ONE, 11, self::START ) );
		$this->assertSame( self::START + 600, $queue->schedule( self::ONE, 10, self::START ) );
		$this->assertNull( $queue->schedule( self::ONE, 11, self::START ), 'Scheduling past the cap cancels the pending retry.' );
		$this->assertNull( $queue->next( self::ONE ) );
	}

	/**
	 * The module runs the cron hook, and its deactivation cancels every pending retry.
	 */
	public function test_the_module_runs_retries_and_cancels_them_when_it_stops(): void {
		$this->notifier()->notify_all();
		$this->assertCount( 2, self::events() );

		$this->sent = array();
		do_action( RetryQueue::HOOK, self::ONE ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- The plugin's own cron hook, by its constant.
		$this->assertSame( array( self::ONE ), $this->sent );

		( new RedirectsModule() )->deactivate();
		$this->assertSame( array(), self::events() );
	}
}

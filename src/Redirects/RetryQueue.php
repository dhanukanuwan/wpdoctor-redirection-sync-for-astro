<?php
/**
 * Retries a failed notify, for each frontend on its own.
 *
 * @package WPDoctor\RedirectionSync
 */

namespace WPDoctor\RedirectionSync\Redirects;

/**
 * The WP-Cron events that retry a failed notify: one single event per frontend, the HOOK with the
 * frontend's URL as its only argument, so each frontend's retry is scheduled, found and cancelled
 * without touching the others'.
 *
 * Retry n runs n minutes after the attempt before it failed (1, 2, … 10 minutes), up to
 * MAX_ATTEMPTS, so the last runs about 55 minutes after the change. The attempt count is kept
 * with the frontend's status, not in the event. WP-Cron only runs when the site gets traffic, so
 * on a quiet site the retries come later.
 *
 * WP-Cron keeps every event in one autoloaded option, and writes the whole list from the copy the
 * request loaded when it started. Frontends report in requests of their own, often two at once,
 * so each change here reads the list from the database first: from a copy loaded earlier, one
 * request would put back the retry another had just cancelled.
 */
final class RetryQueue {

	/**
	 * The cron hook. Its one argument is the frontend's URL.
	 */
	public const HOOK = 'wpdoctor_redirects_retry';

	/**
	 * The most retries after the first notify fails.
	 */
	public const MAX_ATTEMPTS = 10;

	/**
	 * How much longer, in seconds, each retry waits than the one before.
	 */
	public const STEP = 60;

	/**
	 * How long retry n waits after the attempt before it failed.
	 *
	 * @param int $attempt The retry's number, from 1.
	 * @return int Seconds.
	 */
	public static function delay( int $attempt ): int {
		return $attempt * self::STEP;
	}

	/**
	 * Schedules a frontend's retry, in place of any it has.
	 *
	 * @param string $frontend  The frontend's URL.
	 * @param int    $attempt   The retry's number, from 1.
	 * @param int    $failed_at When the attempt before it failed, in Unix seconds.
	 * @return int|null When the retry runs, or null when it is past MAX_ATTEMPTS or WP-Cron
	 *                  refused it.
	 */
	public function schedule( string $frontend, int $attempt, int $failed_at ): ?int {
		$this->cancel( $frontend );
		self::read_again();
		if ( $attempt < 1 || $attempt > self::MAX_ATTEMPTS ) {
			return null;
		}
		$time = $failed_at + self::delay( $attempt );
		return true === wp_schedule_single_event( $time, self::HOOK, array( $frontend ) ) ? $time : null;
	}

	/**
	 * Cancels a frontend's pending retry, if it has one.
	 *
	 * @param string $frontend The frontend's URL.
	 * @return void
	 */
	public function cancel( string $frontend ): void {
		self::read_again();
		wp_clear_scheduled_hook( self::HOOK, array( $frontend ) );
	}

	/**
	 * When a frontend's next retry runs.
	 *
	 * @param string $frontend The frontend's URL.
	 * @return int|null In Unix seconds, or null when none is pending.
	 */
	public function next( string $frontend ): ?int {
		$time = wp_next_scheduled( self::HOOK, array( $frontend ) );
		return false === $time ? null : $time;
	}

	/**
	 * Cancels every frontend's pending retry, as when the plugin is deactivated.
	 *
	 * @return void
	 */
	public function cancel_all(): void {
		self::read_again();
		wp_unschedule_hook( self::HOOK );
	}

	/**
	 * Makes WP-Cron read its events from the database again, as other requests may have written
	 * them since this one loaded them: the `cron` option, autoloaded or not.
	 *
	 * @return void
	 */
	private static function read_again(): void {
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'cron', 'options' );
	}
}

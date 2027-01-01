<?php
/**
 * The last sync result for each frontend.
 *
 * @package WPDoctor\RedirectionSync
 */

namespace WPDoctor\RedirectionSync\Redirects;

/**
 * Keeps each frontend's last notify result in one option, wpdoctor_redirects_status, which isn't
 * autoloaded: only the status panel, WP-CLI and the report endpoint read it. Keyed by the
 * frontend's normalized URL, with the ID of the last notify sent to it.
 *
 * Reports come in their own requests, often while the request that sent the notifies is still
 * writing the next frontend's entry, so every change is made as one compare-and-swap on the row:
 * read it, change it, and write it only if it is still what was read, else read it again. It
 * is read from the database each time, not from the object cache, so a WP-CLI command waiting
 * for a report sees it come.
 *
 * @phpstan-import-type NotifyFields from NotifyResult
 * @phpstan-type Status array{frontend: string, time: int, result: NotifyResult, skipped: int|null, attempt: int, id: string|null}
 */
final class StatusStore {

	/**
	 * The option.
	 */
	public const OPTION = 'wpdoctor_redirects_status';

	/**
	 * What record_report() did: recorded the report.
	 */
	public const RECORDED = 'recorded';

	/**
	 * What record_report() did: nothing, since that report was recorded already.
	 */
	public const AGAIN = 'again';

	/**
	 * What record_report() did: nothing, since no frontend's last notify has that ID.
	 */
	public const STALE = 'stale';

	/**
	 * How many times a change is tried when other requests keep changing the row first.
	 */
	private const TRIES = 10;

	/**
	 * Every frontend's last result, by frontend URL. Entries that don't read, as after a direct
	 * edit of the database, are left out.
	 *
	 * @return array<string, array>
	 * @phpstan-return array<string, Status>
	 */
	public function all(): array {
		$all = array();
		foreach ( self::decode( self::raw() ) as $frontend => $entry ) {
			$status = is_string( $frontend ) && is_array( $entry ) ? self::read( $frontend, $entry ) : null;
			if ( null !== $status ) {
				$all[ $frontend ] = $status;
			}
		}
		return $all;
	}

	/**
	 * One frontend's last result.
	 *
	 * @param string $frontend The frontend's URL.
	 * @return array|null Null when there is none.
	 * @phpstan-return Status|null
	 */
	public function get( string $frontend ): ?array {
		return $this->all()[ $frontend ] ?? null;
	}

	/**
	 * Records a frontend's result.
	 *
	 * @param string       $frontend The frontend's URL.
	 * @param NotifyResult $result   The result.
	 * @param int          $time     When the notify was sent, in Unix seconds.
	 * @param int|null     $skipped  How many enabled rules the payload leaves out, or null when
	 *                               they couldn't be read.
	 * @param int          $attempt  0 for a notify after a change, n for retry n.
	 * @param string|null  $id       The notify's ID, or null when none was sent.
	 * @return void
	 */
	public function put( string $frontend, NotifyResult $result, int $time, ?int $skipped, int $attempt = 0, ?string $id = null ): void {
		$this->change(
			static function ( array $stored ) use ( $frontend, $result, $time, $skipped, $attempt, $id ): array {
				$stored[ $frontend ] = self::entry( $result, $time, $skipped, $attempt, $id );
				return $stored;
			}
		);
	}

	/**
	 * Replaces a frontend's pending result, as when the frontend answered the notify with an
	 * error, but only while its entry is still that notify's and pending.
	 *
	 * @param string       $frontend The frontend's URL.
	 * @param string       $id       The notify's ID.
	 * @param NotifyResult $result   The result.
	 * @return bool Whether it was replaced.
	 */
	public function settle( string $frontend, string $id, NotifyResult $result ): bool {
		return $this->change(
			static function ( array $stored ) use ( $frontend, $id, $result ): ?array {
				$entry = $stored[ $frontend ] ?? null;
				if ( ! is_array( $entry ) || ( $entry['id'] ?? null ) !== $id || NotifyResult::PENDING !== ( $entry['result'] ?? null ) ) {
					return null;
				}
				$stored[ $frontend ] = self::entry( $result, self::int( $entry['time'] ?? null ), self::nullable_int( $entry['skipped'] ?? null ), self::int( $entry['attempt'] ?? null ), $id );
				return $stored;
			}
		);
	}

	/**
	 * Records a frontend's report of the notify with an ID: in place of the pending result, once.
	 *
	 * @param string       $id     The notify's ID.
	 * @param NotifyResult $result What the report says.
	 * @param int          $time   When it came, in Unix seconds.
	 * @return array{0: string, 1: string|null} What was done (RECORDED, AGAIN or STALE), and the
	 *                                          frontend, unless STALE.
	 */
	public function record_report( string $id, NotifyResult $result, int $time ): array {
		$outcome = array( self::STALE, null );
		$this->change(
			static function ( array $stored ) use ( $id, $result, $time, &$outcome ): ?array {
				foreach ( $stored as $frontend => $entry ) {
					if ( ! is_string( $frontend ) || ! is_array( $entry ) || ( $entry['id'] ?? null ) !== $id ) {
						continue;
					}
					if ( NotifyResult::PENDING !== ( $entry['result'] ?? null ) ) {
						$outcome = array( self::AGAIN, $frontend );
						return null;
					}
					$outcome             = array( self::RECORDED, $frontend );
					$stored[ $frontend ] = self::entry( $result, $time, self::nullable_int( $entry['skipped'] ?? null ), self::int( $entry['attempt'] ?? null ), $id );
					return $stored;
				}
				$outcome = array( self::STALE, null );
				return null;
			}
		);
		return $outcome;
	}

	/**
	 * Forgets the frontends that aren't in a list, as after they were removed from the settings.
	 *
	 * @param array $frontends The frontends to keep.
	 * @phpstan-param list<string> $frontends
	 * @return void
	 */
	public function keep( array $frontends ): void {
		$this->change(
			static function ( array $stored ) use ( $frontends ): ?array {
				$kept = array_intersect_key( $stored, array_flip( $frontends ) );
				return count( $kept ) === count( $stored ) ? null : $kept;
			}
		);
	}

	/**
	 * Changes the stored entries as one compare-and-swap, tried again while another request
	 * changes them first.
	 *
	 * @param callable $change Gives the new entries from the stored ones, or null to change nothing.
	 * @phpstan-param callable(array<mixed>): (array<mixed>|null) $change
	 * @return bool Whether the entries were changed.
	 */
	private function change( callable $change ): bool {
		global $wpdb;
		for ( $try = 0; $try < self::TRIES; $try++ ) {
			$raw = self::raw();
			if ( null === $raw ) {
				// No row yet: create it empty, then change it like any other. If another request
				// created it first, add_option() does nothing and the next read finds that row.
				add_option( self::OPTION, array(), '', false );
				continue;
			}
			$changed = $change( self::decode( $raw ) );
			if ( null === $changed ) {
				return false;
			}
			$value = maybe_serialize( $changed );
			if ( $value === $raw ) {
				return true;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A compare-and-swap, which update_option() can't do: the row changes only if no other request changed it since it was read. The cache is cleared below.
			$updated = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $value, self::OPTION, $raw ) );
			if ( 1 === $updated ) {
				wp_cache_delete( self::OPTION, 'options' );
				return true;
			}
		}
		return false;
	}

	/**
	 * The option's value as stored, read from the database.
	 *
	 * @return string|null Null when there is no row.
	 */
	private static function raw(): ?string {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read past the object cache: reports change the row from other requests.
		$raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", self::OPTION ) );
		return is_string( $raw ) ? $raw : null;
	}

	/**
	 * The stored entries, from the option's value as stored.
	 *
	 * @param string|null $raw The value, or null when there is no row.
	 * @return array<mixed>
	 */
	private static function decode( ?string $raw ): array {
		$stored = null === $raw ? array() : maybe_unserialize( $raw );
		return is_array( $stored ) ? $stored : array();
	}

	/**
	 * One entry, for storage.
	 *
	 * @param NotifyResult $result  The result.
	 * @param int          $time    When.
	 * @param int|null     $skipped The skipped count.
	 * @param int          $attempt The attempt.
	 * @param string|null  $id      The notify's ID.
	 * @return array<string, mixed>
	 */
	private static function entry( NotifyResult $result, int $time, ?int $skipped, int $attempt, ?string $id ): array {
		return array(
			'time'    => $time,
			'skipped' => $skipped,
			'attempt' => $attempt,
			'id'      => $id,
		) + $result->to_array();
	}

	/**
	 * A stored whole number, or 0.
	 *
	 * @param mixed $value The value.
	 * @return int
	 */
	private static function int( mixed $value ): int {
		return is_int( $value ) ? $value : 0;
	}

	/**
	 * A stored whole number, or null.
	 *
	 * @param mixed $value The value.
	 * @return int|null
	 */
	private static function nullable_int( mixed $value ): ?int {
		return is_int( $value ) ? $value : null;
	}

	/**
	 * One stored entry.
	 *
	 * @param string       $frontend The frontend's URL.
	 * @param array<mixed> $entry    The stored fields.
	 * @return array|null Null when it doesn't read.
	 * @phpstan-return Status|null
	 */
	private static function read( string $frontend, array $entry ): ?array {
		$result = NotifyResult::from_array( $entry );
		$time   = $entry['time'] ?? null;
		if ( null === $result || ! is_int( $time ) ) {
			return null;
		}
		$skipped = $entry['skipped'] ?? null;
		$attempt = $entry['attempt'] ?? 0;
		$id      = $entry['id'] ?? null;
		return array(
			'frontend' => $frontend,
			'time'     => $time,
			'result'   => $result,
			'skipped'  => is_int( $skipped ) ? $skipped : null,
			'attempt'  => is_int( $attempt ) && $attempt > 0 ? $attempt : 0,
			'id'       => is_string( $id ) && 1 === preg_match( NotifyResult::ID_PATTERN, $id ) ? $id : null,
		);
	}
}

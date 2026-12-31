<?php
/**
 * The last sync result for each frontend.
 *
 * @package WPDoctor\AstroHeadlessBridge
 */

namespace WPDoctor\AstroHeadlessBridge\Redirects;

/**
 * Keeps each frontend's last notify result in one option, wpdoctor_redirects_status, which isn't
 * autoloaded: only the status panel and WP-CLI read it. Keyed by the frontend's normalized URL.
 *
 * @phpstan-import-type NotifyFields from NotifyResult
 * @phpstan-type Status array{frontend: string, time: int, result: NotifyResult, skipped: int|null, attempt: int}
 */
final class StatusStore {

	/**
	 * The option.
	 */
	public const OPTION = 'wpdoctor_redirects_status';

	/**
	 * Every frontend's last result, by frontend URL. Entries that don't read, as after a direct
	 * edit of the database, are left out.
	 *
	 * @return array<string, array>
	 * @phpstan-return array<string, Status>
	 */
	public function all(): array {
		$stored = get_option( self::OPTION, array() );
		$all    = array();
		foreach ( is_array( $stored ) ? $stored : array() as $frontend => $entry ) {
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
	 * @return void
	 */
	public function put( string $frontend, NotifyResult $result, int $time, ?int $skipped, int $attempt = 0 ): void {
		$stored              = $this->stored();
		$stored[ $frontend ] = array(
			'time'    => $time,
			'skipped' => $skipped,
			'attempt' => $attempt,
		) + $result->to_array();
		update_option( self::OPTION, $stored, false );
	}

	/**
	 * Forgets the frontends that aren't in a list, as after they were removed from the settings.
	 *
	 * @param array $frontends The frontends to keep.
	 * @phpstan-param list<string> $frontends
	 * @return void
	 */
	public function keep( array $frontends ): void {
		$stored = $this->stored();
		$kept   = array_intersect_key( $stored, array_flip( $frontends ) );
		if ( count( $kept ) !== count( $stored ) ) {
			update_option( self::OPTION, $kept, false );
		}
	}

	/**
	 * The option's value as an array.
	 *
	 * @return array<mixed>
	 */
	private function stored(): array {
		$stored = get_option( self::OPTION, array() );
		return is_array( $stored ) ? $stored : array();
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
		return array(
			'frontend' => $frontend,
			'time'     => $time,
			'result'   => $result,
			'skipped'  => is_int( $skipped ) ? $skipped : null,
			'attempt'  => is_int( $attempt ) && $attempt > 0 ? $attempt : 0,
		);
	}
}

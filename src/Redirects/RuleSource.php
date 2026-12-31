<?php
/**
 * Reads Redirection's rules and settings from the database.
 *
 * @package WPDoctor\AstroHeadlessBridge
 */

namespace WPDoctor\AstroHeadlessBridge\Redirects;

use wpdb;

/**
 * Reads the enabled rules from Redirection's `{prefix}redirection_items` table, and its
 * site-wide defaults from the `redirection_options` option.
 *
 * It reads them directly, not through Redirection's classes: Redirection 5.10 ships two code
 * trees, switched by REDIRECTION_REFACTOR, and the table and option are what both share. Like
 * Redirection's front end, which looks rules up with Red_Item::get_for_matched_url(), it takes
 * every enabled rule, whatever its group, and orders them by position, then by ID.
 *
 * @phpstan-import-type RuleRow from RuleRows
 */
final class RuleSource {

	/**
	 * Redirection's rules table, without the table prefix.
	 */
	public const TABLE = 'redirection_items';

	/**
	 * Redirection's settings, with the site-wide default flags.
	 */
	public const OPTIONS = 'redirection_options';

	/**
	 * Sets up the source.
	 *
	 * @param wpdb $db                 The database, whose prefix names the table.
	 * @param bool $redirection_active Whether Redirection is loaded.
	 */
	public function __construct(
		private readonly wpdb $db,
		private readonly bool $redirection_active,
	) {
	}

	/**
	 * The site's source: its database, and Redirection as loaded in this request.
	 *
	 * @return RuleSource
	 */
	public static function from_wordpress(): self {
		global $wpdb;
		return new self( $wpdb, defined( 'REDIRECTION_VERSION' ) );
	}

	/**
	 * The rules table's full name.
	 *
	 * @return string
	 */
	public function table(): string {
		return $this->db->prefix . self::TABLE;
	}

	/**
	 * Whether the rules can be read, without reading them: Redirection is active and its table
	 * exists.
	 *
	 * @return SourceState Ready, RedirectionInactive or TableMissing.
	 */
	public function state(): SourceState {
		if ( ! $this->redirection_active ) {
			return SourceState::RedirectionInactive;
		}

		$suppressed = $this->db->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Whether another plugin's table exists, asked once per request that needs it.
		$found = $this->db->get_var( $this->db->prepare( 'SHOW TABLES LIKE %s', $this->db->esc_like( $this->table() ) ) );
		$this->db->suppress_errors( $suppressed );

		return null === $found ? SourceState::TableMissing : SourceState::Ready;
	}

	/**
	 * Reads the enabled rules and the site-wide options.
	 *
	 * Database errors are kept out of the page and the log: a failed read gives QueryFailed, and
	 * the caller decides what to tell whom.
	 *
	 * @return RuleRows
	 */
	public function read(): RuleRows {
		$state = $this->state();
		if ( SourceState::Ready !== $state ) {
			return new RuleRows( $state );
		}

		$suppressed = $this->db->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Redirection's own table, read as its front end reads it. The rules endpoint answers repeat reads with 304.
		$results = $this->db->get_results(
			$this->db->prepare(
				'SELECT id, url, match_url, match_data, regex, position, action_type, action_code, action_data, match_type FROM %i WHERE status = %s ORDER BY position ASC, id ASC',
				$this->table(),
				'enabled'
			),
			ARRAY_A
		);
		$error   = $this->db->last_error;
		$this->db->suppress_errors( $suppressed );

		if ( '' !== $error || ! is_array( $results ) ) {
			return new RuleRows( SourceState::QueryFailed );
		}

		$rows = array();
		foreach ( $results as $result ) {
			$rows[] = self::row( (array) $result );
		}
		return new RuleRows( SourceState::Ready, $rows, get_option( self::OPTIONS, false ) );
	}

	/**
	 * One row with its columns typed: NULL as an empty string, as Red_Item reads it.
	 *
	 * @param array<mixed> $result The row as the database returned it.
	 * @return RuleRow
	 */
	private static function row( array $result ): array {
		return array(
			'id'          => self::integer( $result['id'] ?? null ),
			'url'         => self::text( $result['url'] ?? null ),
			'match_url'   => self::text( $result['match_url'] ?? null ),
			'match_data'  => self::text( $result['match_data'] ?? null ),
			'regex'       => 0 !== self::integer( $result['regex'] ?? null ),
			'position'    => self::integer( $result['position'] ?? null ),
			'action_type' => self::text( $result['action_type'] ?? null ),
			'action_code' => self::integer( $result['action_code'] ?? null ),
			'action_data' => self::text( $result['action_data'] ?? null ),
			'match_type'  => self::text( $result['match_type'] ?? null ),
		);
	}

	/**
	 * A column read as text.
	 *
	 * @param mixed $value The column's value.
	 * @return string
	 */
	private static function text( mixed $value ): string {
		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * A column read as a whole number.
	 *
	 * @param mixed $value The column's value.
	 * @return int
	 */
	private static function integer( mixed $value ): int {
		return is_numeric( $value ) ? (int) $value : 0;
	}
}

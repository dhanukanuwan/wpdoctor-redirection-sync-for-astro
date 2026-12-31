<?php
/**
 * Test helper: Redirection's rules table.
 *
 * @package WPDoctor\AstroHeadlessBridge
 */

namespace WPDoctor\AstroHeadlessBridge\Tests\Integration;

use Closure;
use RuntimeException;
use wpdb;
use WPDoctor\AstroHeadlessBridge\Redirects\RuleSource;

/**
 * Adds rows to Redirection's rules table, which the bootstrap creates, and gives the database
 * under another table prefix. Rows added inside a test are rolled back after it.
 */
final class RedirectionTable {

	/**
	 * The site's database.
	 *
	 * @return wpdb
	 * @throws RuntimeException When WordPress has no database, which the test library rules out.
	 */
	public static function database(): wpdb {
		$database = $GLOBALS['wpdb'] ?? null;
		if ( ! $database instanceof wpdb ) {
			throw new RuntimeException( 'WordPress has no database.' );
		}
		return $database;
	}

	/**
	 * Runs a callback with another table prefix, as on a site whose wp-config.php sets it. Only
	 * the prefix property changes, which is what RuleSource reads, so WordPress's own tables stay
	 * where they are. A copy of wpdb would share its open query result, and break it.
	 *
	 * @template T
	 * @param string  $prefix The table prefix.
	 * @param Closure $run    What to run with it.
	 * @phpstan-param Closure(): T $run
	 * @return mixed What the callback returns.
	 * @phpstan-return T
	 */
	public static function with_prefix( string $prefix, Closure $run ): mixed {
		$database         = self::database();
		$site_prefix      = $database->prefix;
		$database->prefix = $prefix;
		try {
			return $run();
		} finally {
			$database->prefix = $site_prefix;
		}
	}

	/**
	 * Runs a statement, with its values put in by wpdb::prepare().
	 *
	 * @param string           $query  The statement, with placeholders.
	 * @param int|float|string ...$args The values for the placeholders.
	 * @phpstan-param literal-string $query
	 * @return void
	 * @throws RuntimeException When the statement can't be prepared or fails.
	 */
	public static function query( string $query, int|float|string ...$args ): void {
		$database = self::database();
		$prepared = $database->prepare( $query, ...$args );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Test tables; the statement was prepared just above.
		if ( null === $prepared || false === $database->query( $prepared ) ) {
			throw new RuntimeException( esc_html( "Can't run {$query}: {$database->last_error}" ) );
		}
	}

	/**
	 * The rules table's full name under the site's prefix.
	 *
	 * @return string
	 */
	public static function name(): string {
		return self::database()->prefix . RuleSource::TABLE;
	}

	/**
	 * Adds a rule.
	 *
	 * @param array<string, mixed> $values Columns that differ from an enabled rule from /old to /new.
	 * @param string|null          $table  The table's full name. Default: the site's.
	 * @return void
	 * @throws RuntimeException When the row isn't added.
	 */
	public static function insert( array $values, ?string $table = null ): void {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Test rows, rolled back after each test.
		$added = self::database()->insert(
			$table ?? self::name(),
			array_merge(
				array(
					'url'         => '/old',
					'match_url'   => '/old',
					'match_data'  => null,
					'regex'       => 0,
					'position'    => 0,
					'group_id'    => 1,
					'status'      => 'enabled',
					'action_type' => 'url',
					'action_code' => 301,
					'action_data' => '/new',
					'match_type'  => 'url',
				),
				$values
			)
		);
		if ( 1 !== $added ) {
			throw new RuntimeException( esc_html( 'The rule was not added: ' . self::database()->last_error ) );
		}
	}
}

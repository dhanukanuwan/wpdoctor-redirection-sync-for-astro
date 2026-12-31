<?php
/**
 * Integration tests: reading Redirection's rules.
 *
 * @package WPDoctor\AstroHeadlessBridge
 */

namespace WPDoctor\AstroHeadlessBridge\Tests\Integration;

use WP_UnitTestCase;
use WPDoctor\AstroHeadlessBridge\Redirects\RuleSource;
use WPDoctor\AstroHeadlessBridge\Redirects\SourceState;

/**
 * RuleSource reads the enabled rules from Redirection's table, under the site's table prefix,
 * and gives an empty list when Redirection is inactive or its table is missing.
 */
final class RuleSourceTest extends WP_UnitTestCase {

	/**
	 * A prefix with its own copy of Redirection's table.
	 */
	private const OTHER_PREFIX = 'wpdoctorother_';

	/**
	 * A prefix with a table of that name, but not Redirection's columns.
	 */
	private const BROKEN_PREFIX = 'wpdoctorbroken_';

	/**
	 * A prefix with no table at all.
	 */
	private const MISSING_PREFIX = 'wpdoctormissing_';

	/**
	 * Creates the extra tables. Here, outside the tests' transactions, they are real tables: the
	 * test library turns a CREATE TABLE inside a test into a temporary table, which SHOW TABLES
	 * doesn't list.
	 */
	public static function set_up_before_class(): void {
		parent::set_up_before_class();
		RedirectionTable::query( 'CREATE TABLE IF NOT EXISTS %i LIKE %i', self::OTHER_PREFIX . RuleSource::TABLE, RedirectionTable::name() );
		RedirectionTable::query( 'CREATE TABLE IF NOT EXISTS %i (id INT)', self::BROKEN_PREFIX . RuleSource::TABLE );
	}

	/**
	 * Drops the extra tables.
	 */
	public static function tear_down_after_class(): void {
		RedirectionTable::query( 'DROP TABLE IF EXISTS %i, %i', self::OTHER_PREFIX . RuleSource::TABLE, self::BROKEN_PREFIX . RuleSource::TABLE );
		parent::tear_down_after_class();
	}

	/**
	 * The site's rule source, with Redirection active.
	 *
	 * @return RuleSource
	 */
	private static function source(): RuleSource {
		return new RuleSource( RedirectionTable::database(), true );
	}

	/**
	 * The enabled rules come back typed, by position and then by ID; disabled ones don't.
	 */
	public function test_reads_enabled_rules_in_redirections_order(): void {
		RedirectionTable::insert(
			array(
				'id'       => 30,
				'position' => 1,
			)
		);
		RedirectionTable::insert(
			array(
				'id'       => 20,
				'position' => 1,
			)
		);
		RedirectionTable::insert(
			array(
				'id'          => 40,
				'position'    => 0,
				'url'         => '^/shop/(.*)$',
				'match_url'   => 'regex',
				'match_data'  => '{"source":{"flag_regex":true}}',
				'regex'       => 1,
				'action_code' => 302,
				'action_data' => '/store/$1',
			)
		);
		RedirectionTable::insert(
			array(
				'id'     => 10,
				'status' => 'disabled',
			)
		);

		$read = self::source()->read();

		$this->assertSame( SourceState::Ready, $read->state );
		$this->assertSame( array( 40, 20, 30 ), array_column( $read->rows, 'id' ) );
		$this->assertSame(
			array(
				'id'          => 40,
				'url'         => '^/shop/(.*)$',
				'match_url'   => 'regex',
				'match_data'  => '{"source":{"flag_regex":true}}',
				'regex'       => true,
				'position'    => 0,
				'action_type' => 'url',
				'action_code' => 302,
				'action_data' => '/store/$1',
				'match_type'  => 'url',
			),
			$read->rows[0]
		);
	}

	/**
	 * NULL columns read as empty strings, as Red_Item reads them.
	 */
	public function test_reads_null_columns_as_empty_strings(): void {
		RedirectionTable::insert(
			array(
				'match_url'   => null,
				'action_data' => null,
			)
		);

		$row = self::source()->read()->rows[0];

		$this->assertSame( '', $row['match_url'] );
		$this->assertSame( '', $row['match_data'] );
		$this->assertSame( '', $row['action_data'] );
	}

	/**
	 * The site-wide options come with the rules, as stored, and false when they never were.
	 */
	public function test_reads_redirections_options(): void {
		update_option( RuleSource::OPTIONS, array( 'flag_case' => true ) );
		$this->assertSame( array( 'flag_case' => true ), self::source()->read()->options );

		delete_option( RuleSource::OPTIONS );
		$this->assertFalse( self::source()->read()->options );
	}

	/**
	 * With Redirection inactive there are no rules, even with rows in its table.
	 */
	public function test_gives_no_rules_while_redirection_is_inactive(): void {
		RedirectionTable::insert( array() );

		$source = new RuleSource( RedirectionTable::database(), false );

		$this->assertSame( SourceState::RedirectionInactive, $source->state() );
		$this->assertSame( SourceState::RedirectionInactive, $source->read()->state );
		$this->assertSame( array(), $source->read()->rows );
	}

	/**
	 * Without Redirection's table there are no rules.
	 */
	public function test_gives_no_rules_when_the_table_is_missing(): void {
		$source = self::source();

		$read  = RedirectionTable::with_prefix( self::MISSING_PREFIX, static fn() => $source->read() );
		$table = RedirectionTable::with_prefix( self::MISSING_PREFIX, static fn() => $source->table() );

		$this->assertSame( SourceState::TableMissing, $read->state );
		$this->assertSame( array(), $read->rows );
		$this->assertSame( self::MISSING_PREFIX . 'redirection_items', $table );
	}

	/**
	 * The table is the one under the database's prefix, not the default one.
	 */
	public function test_reads_the_table_under_a_custom_prefix(): void {
		RedirectionTable::insert( array( 'id' => 1 ) );
		RedirectionTable::insert( array( 'id' => 2 ), self::OTHER_PREFIX . RuleSource::TABLE );

		$source = self::source();
		$read   = RedirectionTable::with_prefix( self::OTHER_PREFIX, static fn() => $source->read() );

		$this->assertSame( SourceState::Ready, $read->state );
		$this->assertSame( array( 2 ), array_column( $read->rows, 'id' ) );
	}

	/**
	 * A table that can't be read gives QueryFailed, quietly: the database error isn't shown, even
	 * with errors shown.
	 */
	public function test_a_failed_read_is_reported_quietly(): void {
		$database = RedirectionTable::database();
		$shown    = $database->show_errors();
		$source   = self::source();

		ob_start();
		try {
			$read = RedirectionTable::with_prefix( self::BROKEN_PREFIX, static fn() => $source->read() );
		} finally {
			$output = (string) ob_get_clean();
			$database->show_errors( $shown );
		}

		$this->assertSame( SourceState::QueryFailed, $read->state );
		$this->assertSame( array(), $read->rows );
		$this->assertSame( '', $output );
	}
}

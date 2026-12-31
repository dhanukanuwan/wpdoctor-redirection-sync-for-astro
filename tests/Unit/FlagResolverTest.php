<?php
/**
 * Unit tests for flag resolution and skip reasons.
 *
 * @package WPDoctor\AstroHeadlessBridge
 */

namespace WPDoctor\AstroHeadlessBridge\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WPDoctor\AstroHeadlessBridge\Redirects\FlagResolver;

/**
 * FlagResolver resolves flags as Red_Item does (the integration suite checks that against
 * Redirection itself) and leaves out the rules the frontend can't serve, with the reason.
 *
 * @phpstan-import-type RuleRow from \WPDoctor\AstroHeadlessBridge\Redirects\RuleRows
 */
final class FlagResolverTest extends TestCase {

	/**
	 * Site options that set every flag the other way from Redirection's defaults.
	 */
	private const SITE = array(
		'flag_query'    => 'pass',
		'flag_case'     => true,
		'flag_trailing' => true,
		'flag_regex'    => false,
	);

	/**
	 * An enabled rule from /old to /new, with some columns changed.
	 *
	 * @param array $columns Columns that differ.
	 * @phpstan-param array{url?: string, match_url?: string, match_data?: string, regex?: bool, action_type?: string, action_code?: int, action_data?: string, match_type?: string} $columns
	 * @return array
	 * @phpstan-return RuleRow
	 */
	private static function row( array $columns = array() ): array {
		$plain = array(
			'id'          => 7,
			'url'         => '/old',
			'match_url'   => '/old',
			'match_data'  => '',
			'regex'       => false,
			'position'    => 0,
			'action_type' => 'url',
			'action_code' => 301,
			'action_data' => '/new',
			'match_type'  => 'url',
		);
		return array_merge( $plain, $columns );
	}

	/**
	 * Flags in the order Red_Source_Flags::get_json() gives them.
	 *
	 * @param string $query       The query mode.
	 * @param bool   $ignore_case Ignore case.
	 * @param bool   $trailing    Ignore a trailing slash.
	 * @param bool   $regex       Regular expression.
	 * @return array{flag_query: string, flag_case: bool, flag_trailing: bool, flag_regex: bool}
	 */
	private static function flags( string $query, bool $ignore_case, bool $trailing, bool $regex ): array {
		return array(
			'flag_query'    => $query,
			'flag_case'     => $ignore_case,
			'flag_trailing' => $trailing,
			'flag_regex'    => $regex,
		);
	}

	/**
	 * A site that never saved Redirection's settings ignores case and trailing slashes, as a new
	 * install of Redirection does; a site that saved them keeps what it saved.
	 */
	public function test_site_defaults_follow_red_options(): void {
		$this->assertSame(
			array(
				'flag_query'    => 'exact',
				'flag_case'     => true,
				'flag_trailing' => true,
				'flag_regex'    => false,
			),
			FlagResolver::site_flags( false )
		);
		$this->assertSame(
			array(
				'flag_query'    => 'exact',
				'flag_case'     => false,
				'flag_trailing' => false,
				'flag_regex'    => false,
			),
			FlagResolver::site_flags( array() )
		);
		$this->assertSame( self::SITE, FlagResolver::site_flags( self::SITE + array( 'monitor_post' => 0 ) ) );
	}

	/**
	 * A stored null counts as not stored, and a value of another type is kept as it is, to be
	 * ignored when it is applied.
	 */
	public function test_site_defaults_keep_odd_values(): void {
		$site = FlagResolver::site_flags(
			array(
				'flag_query' => null,
				'flag_case'  => '1',
			)
		);

		$this->assertSame( 'exact', $site['flag_query'] );
		$this->assertSame( '1', $site['flag_case'] );
	}

	/**
	 * Without match_data, a rule has the site's flags, and its regex column.
	 */
	public function test_without_match_data_a_rule_has_the_site_defaults(): void {
		$resolver = new FlagResolver( self::SITE );

		$this->assertSame( self::flags( 'pass', true, true, false ), $resolver->flags( false, '' ) );
	}

	/**
	 * A regex forces the exact query mode, whatever the site's default.
	 */
	public function test_a_regex_forces_an_exact_query(): void {
		$resolver = new FlagResolver( self::SITE );

		$this->assertSame( self::flags( 'exact', true, true, true ), $resolver->flags( true, '' ) );
		$this->assertSame( self::flags( 'exact', true, true, true ), $resolver->flags( true, '{"source":{"flag_regex":true,"flag_query":"pass"}}' ) );
	}

	/**
	 * Stored flags override the site's.
	 */
	public function test_stored_flags_override_the_site_defaults(): void {
		$resolver = new FlagResolver( self::SITE );

		$this->assertSame(
			self::flags( 'exactorder', false, false, false ),
			$resolver->flags( false, '{"source":{"flag_query":"exactorder","flag_case":false,"flag_trailing":false,"flag_regex":false}}' )
		);
		$this->assertSame( self::flags( 'ignore', true, true, false ), $resolver->flags( false, '{"source":{"flag_query":"ignore"}}' ) );
	}

	/**
	 * The flag_regex quirk: when match_data has a source without flag_regex, the site's default
	 * replaces the regex column. The rule isn't a regex, and its query mode isn't forced.
	 */
	public function test_match_data_without_flag_regex_takes_the_sites_default(): void {
		$resolver = new FlagResolver( self::SITE );

		$this->assertSame( self::flags( 'pass', true, true, false ), $resolver->flags( true, '{"source":{"flag_case":true}}' ) );
		$this->assertSame( self::flags( 'pass', true, true, false ), $resolver->flags( true, '{"source":{}}' ) );
	}

	/**
	 * When the site's flag_regex isn't a boolean, the quirk keeps the regex column instead, but
	 * the second pass still sets the query mode.
	 */
	public function test_the_quirk_with_an_odd_site_default_keeps_the_column(): void {
		$resolver = new FlagResolver( array( 'flag_regex' => 1 ) + self::SITE );

		$this->assertSame( self::flags( 'pass', true, true, true ), $resolver->flags( true, '{"source":{}}' ) );
	}

	/**
	 * Stored values of the wrong type, and nulls, are ignored: the flag keeps the site's value.
	 */
	public function test_stored_values_of_the_wrong_type_are_ignored(): void {
		$resolver = new FlagResolver( self::SITE );

		$this->assertSame(
			self::flags( 'pass', true, true, false ),
			$resolver->flags( false, '{"source":{"flag_query":"partial","flag_case":"no","flag_trailing":0,"flag_regex":null}}' )
		);
		// The column made it a regex in the first pass. The second keeps that, but takes the site's
		// query mode without forcing it back to exact.
		$this->assertSame( self::flags( 'pass', true, true, true ), $resolver->flags( true, '{"source":{"flag_regex":"no"}}' ) );
	}

	/**
	 * Site options of the wrong type leave Red_Source_Flags' own defaults.
	 */
	public function test_site_options_of_the_wrong_type_are_ignored(): void {
		$resolver = new FlagResolver(
			array(
				'flag_query'    => 'partial',
				'flag_case'     => 'yes',
				'flag_trailing' => 1,
			)
		);

		$this->assertSame( self::flags( 'exact', false, false, false ), $resolver->flags( false, '' ) );
	}

	/**
	 * Match data without a usable source object changes nothing.
	 *
	 * @return array<string, array{string}>
	 */
	public static function unusable_match_data(): array {
		return array(
			'not JSON'          => array( '{"source":' ),
			'JSON null'         => array( 'null' ),
			'no source'         => array( '{"options":{"log_exclude":true}}' ),
			'source not object' => array( '{"source":"/old"}' ),
			'source null'       => array( '{"source":null}' ),
		);
	}

	/**
	 * Match data without a usable source object changes nothing.
	 *
	 * @param string $match_data The match_data column.
	 */
	#[DataProvider( 'unusable_match_data' )]
	public function test_unusable_match_data_changes_nothing( string $match_data ): void {
		$resolver = new FlagResolver( self::SITE );

		$this->assertSame( self::flags( 'pass', true, true, false ), $resolver->flags( false, $match_data ) );
		$this->assertSame( self::flags( 'exact', true, true, true ), $resolver->flags( true, $match_data ) );
	}

	/**
	 * A rule has the contract's fields, in the contract's order, with its columns as stored.
	 */
	public function test_resolves_a_row_into_a_rule(): void {
		$resolver = new FlagResolver( self::SITE );

		$rule = $resolver->resolve(
			self::row(
				array(
					'url'         => '/Search?b=2&a=1',
					'match_url'   => '/search?a=1&b=2',
					'match_data'  => '{"source":{"flag_query":"exactorder"}}',
					'action_code' => 308,
					'action_data' => '/find',
				)
			)
		);

		$this->assertSame(
			array(
				'id'             => 7,
				'source'         => '/Search?b=2&a=1',
				'key'            => '/search?a=1&b=2',
				'target'         => '/find',
				'status'         => 308,
				'regex'          => false,
				'ignoreCase'     => true,
				'ignoreTrailing' => true,
				'query'          => 'exactorder',
			),
			$rule
		);
	}

	/**
	 * Rows the frontend can't serve, with the reason they are left out.
	 *
	 * @return array<string, array{string, array<string, mixed>}>
	 * @phpstan-return array<string, array{string, RuleRow}>
	 */
	public static function skipped_rows(): array {
		return array(
			'login condition'          => array( FlagResolver::SKIP_CONDITION, self::row( array( 'match_type' => 'login' ) ) ),
			'referrer condition'       => array( FlagResolver::SKIP_CONDITION, self::row( array( 'match_type' => 'referrer' ) ) ),
			'condition before action'  => array(
				FlagResolver::SKIP_CONDITION,
				self::row(
					array(
						'match_type'  => 'cookie',
						'action_type' => 'error',
					)
				),
			),
			'error action'             => array(
				FlagResolver::SKIP_ACTION,
				self::row(
					array(
						'action_type' => 'error',
						'action_code' => 404,
					)
				),
			),
			'pass action'              => array( FlagResolver::SKIP_ACTION, self::row( array( 'action_type' => 'pass' ) ) ),
			'random action'            => array( FlagResolver::SKIP_ACTION, self::row( array( 'action_type' => 'random' ) ) ),
			'empty action is nothing'  => array( FlagResolver::SKIP_ACTION, self::row( array( 'action_type' => '' ) ) ),
			'action type is exact'     => array( FlagResolver::SKIP_ACTION, self::row( array( 'action_type' => 'URL' ) ) ),
			'code 0'                   => array( FlagResolver::SKIP_CODE, self::row( array( 'action_code' => 0 ) ) ),
			'code 200'                 => array( FlagResolver::SKIP_CODE, self::row( array( 'action_code' => 200 ) ) ),
			'code 299'                 => array( FlagResolver::SKIP_CODE, self::row( array( 'action_code' => 299 ) ) ),
			'code 400'                 => array( FlagResolver::SKIP_CODE, self::row( array( 'action_code' => 400 ) ) ),
			'code before empty target' => array(
				FlagResolver::SKIP_CODE,
				self::row(
					array(
						'action_code' => 410,
						'action_data' => '',
					)
				),
			),
			'empty target'             => array( FlagResolver::SKIP_EMPTY_TARGET, self::row( array( 'action_data' => '' ) ) ),
			'empty target, quirk'      => array(
				FlagResolver::SKIP_EMPTY_TARGET,
				self::row(
					array(
						'action_data' => '',
						'regex'       => true,
						'match_data'  => '{"source":{}}',
					)
				),
			),
		);
	}

	/**
	 * Each skipped row gives the first reason that applies.
	 *
	 * @param string $reason The expected reason.
	 * @param array  $row    The row.
	 * @phpstan-param RuleRow $row
	 */
	#[DataProvider( 'skipped_rows' )]
	public function test_gives_the_skip_reason( string $reason, array $row ): void {
		$this->assertSame( $reason, ( new FlagResolver( self::SITE ) )->resolve( $row ) );
	}

	/**
	 * Rows that look odd but redirect in Redirection, so they are kept.
	 *
	 * @return array<string, array{array<string, mixed>}>
	 * @phpstan-return array<string, array{RuleRow}>
	 */
	public static function kept_rows(): array {
		return array(
			'empty match type is url' => array( self::row( array( 'match_type' => '' ) ) ),
			'match type in any case'  => array( self::row( array( 'match_type' => 'URL' ) ) ),
			'code 300'                => array( self::row( array( 'action_code' => 300 ) ) ),
			'code 304'                => array( self::row( array( 'action_code' => 304 ) ) ),
			'code 399'                => array( self::row( array( 'action_code' => 399 ) ) ),
			'target 0'                => array( self::row( array( 'action_data' => '0' ) ) ),
			'regex with empty target' => array(
				self::row(
					array(
						'action_data' => '',
						'regex'       => true,
					)
				),
			),
			'stored regex, no column' => array(
				self::row(
					array(
						'action_data' => '',
						'match_data'  => '{"source":{"flag_regex":true}}',
					)
				),
			),
			'empty url, as Red_Item'  => array( self::row( array( 'url' => '' ) ) ),
		);
	}

	/**
	 * Each kept row becomes a rule.
	 *
	 * @param array $row The row.
	 * @phpstan-param RuleRow $row
	 */
	#[DataProvider( 'kept_rows' )]
	public function test_keeps_rules_that_redirect( array $row ): void {
		$this->assertIsArray( ( new FlagResolver( self::SITE ) )->resolve( $row ) );
	}

	/**
	 * The skip reasons are the contract's four, in the order they are checked.
	 */
	public function test_skip_reasons_are_the_contracts(): void {
		$this->assertSame( array( 'condition', 'action', 'code', 'empty-target' ), FlagResolver::SKIP_REASONS );
	}
}

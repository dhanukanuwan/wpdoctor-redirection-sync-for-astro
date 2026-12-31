<?php
/**
 * Integration tests: the rules payload.
 *
 * @package WPDoctor\AstroHeadlessBridge
 */

namespace WPDoctor\AstroHeadlessBridge\Tests\Integration;

use WP_UnitTestCase;
use WPDoctor\AstroHeadlessBridge\Redirects\RuleRows;
use WPDoctor\AstroHeadlessBridge\Redirects\RulesPayload;
use WPDoctor\AstroHeadlessBridge\Redirects\SourceState;

/**
 * The payload's version is the SHA-256 of the rules' JSON as JavaScript writes it, so a
 * frontend could compute the same; skipped rules are counted by reason, every reason listed.
 */
final class RulesPayloadTest extends WP_UnitTestCase {

	/**
	 * A rule from /old to /new, with some fields changed.
	 *
	 * @param array<string, string> $fields Fields that differ.
	 * @return array{id: int, source: string, key: string, target: string, status: int, regex: bool, ignoreCase: bool, ignoreTrailing: bool, query: string}
	 */
	private static function rule( array $fields ): array {
		return array(
			'id'             => 1,
			'source'         => $fields['source'] ?? '/old',
			'key'            => $fields['key'] ?? '/old',
			'target'         => $fields['target'] ?? '/new',
			'status'         => 301,
			'regex'          => false,
			'ignoreCase'     => false,
			'ignoreTrailing' => false,
			'query'          => 'exact',
		);
	}

	/**
	 * The versions JavaScript computes, `createHash('sha256').update(JSON.stringify(rules))`:
	 * slashes, non-ASCII letters and U+2028 unescaped, quotes, backslashes and tabs escaped.
	 */
	public function test_version_is_the_hash_javascript_computes(): void {
		$this->assertSame( '4f53cda18c2baa0c0354bb5f9a3ecbe5ed12ab4d8e11ba873c2f11161202b945', RulesPayload::version( array() ) );
		$this->assertSame(
			'15e9f925f8a32097c9e6bb5703e20e5d0b854d9c1c93076d8da43e8867d68826',
			RulesPayload::version(
				array(
					self::rule(
						array(
							'source' => '/a/é',
							'key'    => '/a/é',
							'target' => '/b',
						)
					),
				)
			)
		);
		$this->assertSame(
			'2240318650867de1f17a42b5bb1483637b1792b19eaa8a430567f47dbbf24c1f',
			RulesPayload::version(
				array(
					self::rule(
						array(
							'source' => "/caf\u{e9}\u{2028}x",
							'key'    => "/caf\u{e9}\u{2028}x",
							'target' => "/\u{65e5}\u{672c}?q=\"a\\\\b\"&t=\t",
						)
					),
				)
			)
		);
	}

	/**
	 * Skipped rules are counted under their reason, and every reason is listed.
	 */
	public function test_counts_skipped_rules_by_reason(): void {
		$row  = static fn( int $id, array $columns ): array => array_merge(
			array(
				'id'          => $id,
				'url'         => '/old',
				'match_url'   => '/old',
				'match_data'  => '',
				'regex'       => false,
				'position'    => 0,
				'action_type' => 'url',
				'action_code' => 301,
				'action_data' => '/new',
				'match_type'  => 'url',
			),
			$columns
		);
		$read = new RuleRows(
			SourceState::Ready,
			array(
				$row( 1, array() ),
				$row( 2, array( 'action_type' => 'error' ) ),
				$row( 3, array( 'action_type' => 'pass' ) ),
				$row( 4, array( 'action_data' => '' ) ),
			),
			array()
		);

		$payload = RulesPayload::build( $read, 1798761600 );

		$this->assertSame( array( 1 ), array_column( $payload['rules'], 'id' ) );
		$this->assertSame(
			array(
				'total'    => 3,
				'byReason' => array(
					'condition'    => 0,
					'action'       => 2,
					'code'         => 0,
					'empty-target' => 1,
				),
			),
			$payload['skipped']
		);
		$this->assertSame( '2027-01-01T00:00:00Z', $payload['generatedAt'] );
	}
}

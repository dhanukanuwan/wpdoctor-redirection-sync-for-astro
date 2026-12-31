<?php
/**
 * Test helper: the shared contract data in tests/contract/.
 *
 * @package WPDoctor\AstroHeadlessBridge
 */

namespace WPDoctor\AstroHeadlessBridge\Tests\Integration;

use Red_Source_Flags;
use Red_Url_Match;
use RuntimeException;

/**
 * Reads the contract files, and turns corpus rules into rows as Redirection stores them.
 *
 * @phpstan-import-type RuleRow from \WPDoctor\AstroHeadlessBridge\Redirects\RuleRows
 * @phpstan-type CorpusRule array{id: int, source: string, target: string, code: int, flags: array<string, mixed>}
 */
final class ContractData {

	/**
	 * A file from tests/contract/, decoded.
	 *
	 * @param string $name The file's name.
	 * @return array<mixed>
	 * @throws RuntimeException When the file isn't valid JSON.
	 */
	public static function read( string $name ): array {
		$data = json_decode( (string) file_get_contents( dirname( __DIR__ ) . '/contract/' . $name ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local test file.
		if ( ! is_array( $data ) ) {
			throw new RuntimeException( esc_html( "tests/contract/{$name} is not valid JSON." ) );
		}
		return $data;
	}

	/**
	 * A corpus rule as Redirection stores it, the way the packages repository's parity harness
	 * builds its rows: the flags in match_data, the lookup key from Redirection's own classes.
	 *
	 * @param array $rule     The corpus rule.
	 * @param int   $position Its position in the set.
	 * @phpstan-param CorpusRule $rule
	 * @return array
	 * @phpstan-return RuleRow
	 */
	public static function corpus_row( array $rule, int $position ): array {
		$regex = true === ( $rule['flags']['flag_regex'] ?? null );
		if ( $regex ) {
			$key = 'regex';
		} else {
			$url = new Red_Url_Match( $rule['source'] );
			$key = ( new Red_Source_Flags( $rule['flags'] ) )->is_query_exact_order() ? $url->get_url_with_params() : $url->get_url();
		}

		return array(
			'id'          => $rule['id'],
			'url'         => $rule['source'],
			'match_url'   => $key,
			'match_data'  => (string) wp_json_encode( array( 'source' => $rule['flags'] ) ),
			'regex'       => $regex,
			'position'    => $position,
			'action_type' => 'url',
			'action_code' => $rule['code'],
			'action_data' => $rule['target'],
			'match_type'  => 'url',
		);
	}
}

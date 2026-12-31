<?php
/**
 * Integration tests: flag resolution, against Redirection itself.
 *
 * @package WPDoctor\AstroHeadlessBridge
 */

namespace WPDoctor\AstroHeadlessBridge\Tests\Integration;

use Red_Item;
use Red_Options;
use Red_Source_Flags;
use Red_Url_Match;
use RuntimeException;
use WP_UnitTestCase;
use WPDoctor\AstroHeadlessBridge\Redirects\FlagResolver;
use WPDoctor\AstroHeadlessBridge\Redirects\RuleSource;

/**
 * FlagResolver resolves every rule as Red_Item does: the rules of the shared corpus
 * (tests/contract/corpus.json), which must also give tests/contract/rules.json, and a matrix of
 * site options and stored match data that the corpus doesn't hold, odd values included.
 *
 * @phpstan-import-type RuleRow from \WPDoctor\AstroHeadlessBridge\Redirects\RuleRows
 * @phpstan-type CorpusRule array{id: int, source: string, target: string, code: int, flags: array<string, mixed>}
 */
final class FlagResolverParityTest extends WP_UnitTestCase {

	/**
	 * Site options to resolve under; false is a site that never saved Redirection's settings.
	 *
	 * @return array<string, mixed>
	 */
	private static function site_options(): array {
		return array(
			'never saved'      => false,
			'saved, no flags'  => array( 'support' => false ),
			'all off'          => array(
				'flag_query'    => 'exact',
				'flag_case'     => false,
				'flag_trailing' => false,
				'flag_regex'    => false,
			),
			'all on'           => array(
				'flag_query'    => 'pass',
				'flag_case'     => true,
				'flag_trailing' => true,
				'flag_regex'    => true,
			),
			'ignore query'     => array( 'flag_query' => 'ignore' ),
			'odd values'       => array(
				'flag_query'    => 'partial',
				'flag_case'     => '1',
				'flag_trailing' => 1,
				'flag_regex'    => 'true',
			),
			'nulls'            => array(
				'flag_query' => null,
				'flag_case'  => null,
				'flag_regex' => null,
			),
			'not an array'     => 'exact',
			'exactorder, case' => array(
				'flag_query' => 'exactorder',
				'flag_case'  => true,
			),
		);
	}

	/**
	 * Values of the match_data column the corpus doesn't hold.
	 *
	 * @var list<string>
	 */
	private const MATCH_DATA = array(
		'',
		'null',
		'[]',
		'{"source":',
		'{"source":"/old"}',
		'{"source":null}',
		'{"source":[]}',
		'{"source":{}}',
		'{"source":{"flag_regex":false}}',
		'{"source":{"flag_regex":true}}',
		'{"source":{"flag_regex":true,"flag_query":"pass"}}',
		'{"source":{"flag_query":"exactorder","flag_case":false}}',
		'{"source":{"flag_query":"ignore","flag_trailing":true}}',
		'{"source":{"flag_case":"yes","flag_trailing":1,"flag_regex":"1","flag_query":null}}',
		'{"source":{"flag_regex":0,"flag_query":"pass"}}',
		'{"source":["flag_regex"]}',
		'{"source":{"flag_case":true},"options":{"log_exclude":true}}',
		'{"options":{"log_exclude":true}}',
	);

	/**
	 * Resets Redirection's cache of its settings, which lasts a request.
	 */
	public function set_up(): void {
		parent::set_up();
		Red_Options::reset();
	}

	/**
	 * Resets Redirection's cache of its settings, which lasts a request.
	 */
	public function tear_down(): void {
		Red_Options::reset();
		parent::tear_down();
	}

	/**
	 * Stores Redirection's settings, or removes them for false, as both sides will read them.
	 *
	 * @param mixed $options The option's value, or false for none.
	 * @return void
	 */
	private static function store_options( mixed $options ): void {
		if ( false === $options ) {
			delete_option( RuleSource::OPTIONS );
		} else {
			update_option( RuleSource::OPTIONS, $options );
		}
		Red_Options::reset();
	}

	/**
	 * A file from tests/contract/, decoded.
	 *
	 * @param string $name The file's name.
	 * @return array<mixed>
	 * @throws RuntimeException When the file isn't valid JSON.
	 */
	private static function contract( string $name ): array {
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
	private static function corpus_row( array $rule, int $position ): array {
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

	/**
	 * Redirection's own reading of a row.
	 *
	 * @param array $row The row.
	 * @phpstan-param RuleRow $row
	 * @return Red_Item
	 */
	private static function red_item( array $row ): Red_Item {
		return new Red_Item(
			(object) array_merge(
				$row,
				array(
					'regex'    => $row['regex'] ? '1' : '0',
					'status'   => 'enabled',
					'group_id' => 1,
				)
			)
		);
	}

	/**
	 * The flags Redirection resolved for a row.
	 *
	 * @param array $row The row.
	 * @phpstan-param RuleRow $row
	 * @return array<string, mixed>
	 * @throws RuntimeException When Redirection resolved none.
	 */
	private static function red_flags( array $row ): array {
		$flags = self::red_item( $row )->source_flags;
		if ( null === $flags ) {
			throw new RuntimeException( esc_html( "Redirection resolved no flags for rule {$row['id']}." ) );
		}
		return $flags->get_json();
	}

	/**
	 * Every corpus rule resolves as Redirection resolves it, and as rules.json records it. The
	 * only rules left out are those with an empty target that aren't regexes.
	 */
	public function test_corpus_rules_resolve_as_redirection_and_rules_json_say(): void {
		self::store_options( false );
		$resolver = new FlagResolver( false );
		$corpus   = self::contract( 'corpus.json' );
		$expected = self::contract( 'rules.json' );

		$differences = array();
		$skipped     = array();
		$count       = 0;
		foreach ( $corpus['sets'] as $s => $set ) {
			foreach ( $set['rules'] as $r => $rule ) {
				$row  = self::corpus_row( $rule, $r );
				$item = self::red_item( $row );

				// Redirection's reading, in the contract's form. The target is the stored one:
				// get_action_data() turns a falsy target ("0") into "", but matching uses the
				// stored value, so "0" still redirects once a query string is passed on.
				$red  = array_merge(
					array(
						'id'     => $item->get_id(),
						'source' => $item->get_url(),
						'key'    => $item->get_match_url(),
						'target' => $row['action_data'],
						'status' => $item->get_action_code(),
					),
					self::contract_flags( self::red_flags( $row ) )
				);
				$ours = $resolver->resolve( $row );

				if ( is_string( $ours ) ) {
					$skipped[] = $rule['id'];
					if ( FlagResolver::SKIP_EMPTY_TARGET !== $ours || '' !== $red['target'] || $red['regex'] ) {
						$differences[] = "set {$s}, rule {$rule['id']}: skipped as {$ours}";
					}
					$ours = array_merge(
						array_slice( $red, 0, 5 ),
						self::contract_flags( $resolver->flags( $row['regex'], $row['match_data'] ) )
					);
				}
				if ( $red !== $ours ) {
					$differences[] = "set {$s}, rule {$rule['id']}: ours " . wp_json_encode( $ours ) . ', Redirection ' . wp_json_encode( $red );
				}
				$recorded = $expected['sets'][ $s ]['rules'][ $r ] ?? null;
				if ( $recorded !== $ours ) {
					$differences[] = "set {$s}, rule {$rule['id']}: differs from rules.json";
				}
				++$count;
			}
		}

		$this->assertSame( array(), $differences );
		$this->assertSame( 571, $count, 'every corpus rule was compared' );
		$this->assertCount( 16, $skipped, 'the corpus has 16 rules with an empty target that are not regexes' );
	}

	/**
	 * Under every site option, every stored match data and both regex columns, the flags are
	 * Redirection's.
	 */
	public function test_flags_match_redirection_across_options_and_match_data(): void {
		$differences = array();
		$count       = 0;
		foreach ( self::site_options() as $name => $options ) {
			self::store_options( $options );
			$resolver = new FlagResolver( get_option( RuleSource::OPTIONS, false ) );

			foreach ( self::MATCH_DATA as $match_data ) {
				foreach ( array( false, true ) as $regex ) {
					$row  = array(
						'id'          => 1,
						'url'         => '/old',
						'match_url'   => '/old',
						'match_data'  => $match_data,
						'regex'       => $regex,
						'position'    => 0,
						'action_type' => 'url',
						'action_code' => 301,
						'action_data' => '/new',
						'match_type'  => 'url',
					);
					$ours = $resolver->flags( $regex, $match_data );
					$red  = self::red_flags( $row );
					if ( $ours !== $red ) {
						$differences[] = "{$name}, regex column " . ( $regex ? 1 : 0 ) . ", match_data {$match_data}: ours " . wp_json_encode( $ours ) . ', Redirection ' . wp_json_encode( $red );
					}
					++$count;
				}
			}
		}

		$this->assertSame( array(), $differences );
		$this->assertSame( count( self::site_options() ) * count( self::MATCH_DATA ) * 2, $count );
	}

	/**
	 * Flags in the contract's names.
	 *
	 * @param array<string, mixed> $flags Flags by Redirection's names.
	 * @return array<string, mixed>
	 */
	private static function contract_flags( array $flags ): array {
		return array(
			'regex'          => $flags['flag_regex'],
			'ignoreCase'     => $flags['flag_case'],
			'ignoreTrailing' => $flags['flag_trailing'],
			'query'          => $flags['flag_query'],
		);
	}
}

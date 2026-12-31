<?php
/**
 * Unit tests for the copy of the contract in tests/contract/.
 *
 * @package WPDoctor\AstroHeadlessBridge
 */

namespace WPDoctor\AstroHeadlessBridge\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * The contract copy reads in PHP and has the shape the plugin's tests rely on: every rule set of
 * the corpus has its resolved rules, with every field of the payload's rules and no other. The CI
 * contract job keeps the copy equal to the packages repository's; this keeps it usable here.
 */
final class ContractFilesTest extends TestCase {

	/**
	 * The copy's directory.
	 */
	private const DIR = __DIR__ . '/../contract';

	/**
	 * The fields of a resolved rule, with the check for each value's type.
	 */
	private const RULE_FIELDS = array(
		'id'             => 'is_int',
		'source'         => 'is_string',
		'key'            => 'is_string',
		'target'         => 'is_string',
		'status'         => 'is_int',
		'regex'          => 'is_bool',
		'ignoreCase'     => 'is_bool',
		'ignoreTrailing' => 'is_bool',
		'query'          => 'is_string',
	);

	/**
	 * The query modes Redirection knows.
	 */
	private const QUERY_MODES = array( 'exact', 'exactorder', 'ignore', 'pass' );

	/**
	 * Every corpus rule has an ID, a source, a target, a status code and all four flags.
	 */
	public function test_corpus_rules_have_their_fields(): void {
		$sets = $this->sets( $this->read_json( 'corpus.json' ) );

		$this->assertNotEmpty( $sets );
		foreach ( $sets as $s => $rules ) {
			$this->assertNotEmpty( $rules, "set {$s}" );
			foreach ( $rules as $r => $rule ) {
				$where = "set {$s}, rule {$r}";
				$this->assertIsInt( $rule['id'] ?? null, $where );
				$this->assertIsString( $rule['source'] ?? null, $where );
				$this->assertIsString( $rule['target'] ?? null, $where );
				$this->assertIsInt( $rule['code'] ?? null, $where );

				$flags = $rule['flags'] ?? null;
				$this->assertIsArray( $flags, $where );
				$this->assertIsBool( $flags['flag_regex'] ?? null, $where );
				$this->assertIsBool( $flags['flag_case'] ?? null, $where );
				$this->assertIsBool( $flags['flag_trailing'] ?? null, $where );
				$this->assertContains( $flags['flag_query'] ?? null, self::QUERY_MODES, $where );
			}
		}
	}

	/**
	 * The resolved rules name the Redirection release they came from, and answer the corpus set by
	 * set, rule by rule, in the same order.
	 */
	public function test_resolved_rules_answer_the_corpus(): void {
		$rules_file = $this->read_json( 'rules.json' );
		$corpus     = $this->sets( $this->read_json( 'corpus.json' ) );
		$resolved   = $this->sets( $rules_file );

		$this->assertMatchesRegularExpression( '/^\d+\.\d+(?:\.\d+)?$/', (string) ( $rules_file['redirection'] ?? '' ) );
		$this->assertCount( count( $corpus ), $resolved );
		foreach ( $corpus as $s => $rules ) {
			$this->assertSame( array_column( $rules, 'id' ), array_column( $resolved[ $s ], 'id' ), "set {$s}" );
		}
	}

	/**
	 * Every resolved rule has exactly the payload's fields, in the contract's order, each of the
	 * right type.
	 */
	public function test_resolved_rules_have_exactly_the_payload_fields(): void {
		foreach ( $this->sets( $this->read_json( 'rules.json' ) ) as $s => $rules ) {
			foreach ( $rules as $r => $rule ) {
				$where = "set {$s}, rule {$r}";
				$this->assertSame( array_keys( self::RULE_FIELDS ), array_keys( $rule ), $where );
				foreach ( self::RULE_FIELDS as $field => $check ) {
					$this->assertTrue( $check( $rule[ $field ] ), "{$where}: {$field}" );
				}
				$this->assertContains( $rule['query'], self::QUERY_MODES, $where );
			}
		}
	}

	/**
	 * The payload example has Redirection's options and rows, and a payload with the contract's
	 * fields: the plugin's tests insert the rows and compare.
	 */
	public function test_payload_example_has_rows_and_a_payload(): void {
		$example = $this->read_json( 'payload.json' );

		$this->assertIsArray( $example['redirection']['options'] ?? null );
		$this->assertIsArray( $example['redirection']['items'] ?? null );
		$this->assertNotEmpty( $example['redirection']['items'] );
		$this->assertSame( array( 'schema', 'version', 'generatedAt', 'rules', 'skipped' ), array_keys( $example['payload'] ?? array() ) );
		foreach ( $example['payload']['rules'] as $r => $rule ) {
			$this->assertSame( array_keys( self::RULE_FIELDS ), array_keys( $rule ), "rule {$r}" );
		}
		$this->assertSame( array( 'condition', 'action', 'code', 'empty-target' ), array_keys( $example['payload']['skipped']['byReason'] ?? array() ) );
	}

	/**
	 * The copy says where it comes from and how to refresh it.
	 */
	public function test_copy_has_its_readme(): void {
		$this->assertFileExists( self::DIR . '/README.md' );
	}

	/**
	 * The rule sets of a contract file.
	 *
	 * @param array<mixed> $data A decoded contract file.
	 * @return list<list<array<string, mixed>>> Each set's rules.
	 */
	private function sets( array $data ): array {
		$this->assertIsArray( $data['sets'] ?? null, 'The file has no list of rule sets.' );

		$sets = array();
		foreach ( $data['sets'] as $s => $set ) {
			$this->assertIsArray( $set, "set {$s}" );
			$this->assertIsArray( $set['rules'] ?? null, "set {$s}" );

			$rules = array();
			foreach ( $set['rules'] as $r => $rule ) {
				$this->assertIsArray( $rule, "set {$s}, rule {$r}" );
				$rules[] = $rule;
			}
			$sets[] = $rules;
		}

		return $sets;
	}

	/**
	 * Reads a JSON file of the copy.
	 *
	 * @param string $name The file name.
	 * @return array<mixed> The decoded file.
	 */
	private function read_json( string $name ): array {
		$data = json_decode( (string) file_get_contents( self::DIR . '/' . $name ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file, and there is no WordPress in the unit suite.
		$this->assertIsArray( $data, "{$name} is not valid JSON." );

		return $data;
	}
}

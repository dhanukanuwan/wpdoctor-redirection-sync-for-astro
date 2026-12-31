<?php
/**
 * Unit tests for the sync path's check.
 *
 * @package WPDoctor\AstroHeadlessBridge
 */

namespace WPDoctor\AstroHeadlessBridge\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use WPDoctor\AstroHeadlessBridge\Redirects\SyncPath;

/**
 * The plugin accepts exactly the sync paths tests/contract/notify.json calls valid, as the
 * frontends' integration does, and has the same default and longest length.
 */
final class SyncPathTest extends TestCase {

	/**
	 * The contract's sync path rule.
	 *
	 * @return array<string, mixed>
	 * @throws RuntimeException When notify.json doesn't read.
	 */
	private static function contract(): array {
		$example = json_decode( (string) file_get_contents( __DIR__ . '/../contract/notify.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file, and there is no WordPress in the unit suite.
		if ( ! is_array( $example ) || ! is_array( $example['syncPath'] ?? null ) ) {
			throw new RuntimeException( 'tests/contract/notify.json has no syncPath.' );
		}
		return $example['syncPath'];
	}

	/**
	 * One list of the contract's examples, by why.
	 *
	 * @param string $kind `valid` or `invalid`.
	 * @return array<string, array{string}>
	 * @throws RuntimeException When the list doesn't read.
	 */
	private static function examples( string $kind ): array {
		$entries = self::contract()[ $kind ] ?? null;
		if ( ! is_array( $entries ) || array() === $entries ) {
			throw new RuntimeException( 'tests/contract/notify.json is missing a list of sync paths.' );
		}
		$examples = array();
		foreach ( $entries as $entry ) {
			if ( is_array( $entry ) && is_string( $entry['path'] ?? null ) && is_string( $entry['why'] ?? null ) ) {
				$examples[ $entry['why'] ] = array( $entry['path'] );
			}
		}
		return $examples;
	}

	/**
	 * The contract's valid sync paths.
	 *
	 * @return array<string, array{string}>
	 */
	public static function valid_paths(): array {
		return self::examples( 'valid' );
	}

	/**
	 * The contract's invalid sync paths.
	 *
	 * @return array<string, array{string}>
	 */
	public static function invalid_paths(): array {
		return self::examples( 'invalid' );
	}

	/**
	 * The default and the longest length are the contract's.
	 */
	public function test_the_default_and_the_longest_are_the_contracts(): void {
		$contract = self::contract();
		$this->assertSame( $contract['default'], SyncPath::DEFAULT );
		$this->assertSame( $contract['max'], SyncPath::MAX_LENGTH );
		$this->assertTrue( SyncPath::is_valid( SyncPath::DEFAULT ) );
	}

	/**
	 * Each valid example is valid, and parses to itself.
	 *
	 * @param string $path The path.
	 */
	#[DataProvider( 'valid_paths' )]
	public function test_a_valid_path_is_accepted( string $path ): void {
		$this->assertTrue( SyncPath::is_valid( $path ) );
		$this->assertSame( $path, SyncPath::parse( $path ) );
	}

	/**
	 * Each invalid example is invalid as given.
	 *
	 * @param string $path The path.
	 */
	#[DataProvider( 'invalid_paths' )]
	public function test_an_invalid_path_is_refused( string $path ): void {
		$this->assertFalse( SyncPath::is_valid( $path ) );
	}

	/**
	 * A trailing newline isn't let through, and only strings are paths.
	 */
	public function test_a_trailing_newline_or_another_type_is_refused(): void {
		$this->assertFalse( SyncPath::is_valid( "/sync\n" ) );
		$this->assertFalse( SyncPath::is_valid( null ) );
		$this->assertFalse( SyncPath::is_valid( array( '/sync' ) ) );
		$this->assertNull( SyncPath::parse( 7 ) );
	}

	/**
	 * A submitted path is trimmed, as a form field is, and an empty one is the default. What is
	 * still invalid after trimming isn't a path.
	 */
	public function test_a_submitted_path_is_trimmed_and_empty_is_the_default(): void {
		$this->assertSame( '/hooks/sync', SyncPath::parse( "  /hooks/sync\t" ) );
		$this->assertSame( SyncPath::DEFAULT, SyncPath::parse( '' ) );
		$this->assertSame( SyncPath::DEFAULT, SyncPath::parse( '   ' ) );
		$this->assertNull( SyncPath::parse( ' /hooks/sync/ ' ) );
	}
}

<?php
/**
 * Unit tests for reading a release's readme.
 *
 * @package WPDoctor\AstroHeadlessBridge
 */

namespace WPDoctor\AstroHeadlessBridge\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WPDoctor\AstroHeadlessBridge\Updater\Readme;

/**
 * The headers under the plugin's name and the sections of a readme.txt are read; what looks like
 * a header in the short description or a section isn't one.
 */
final class ReadmeTest extends TestCase {

	/**
	 * A readme in the wordpress.org format, with Windows line endings in places.
	 */
	private const README = "=== Example Plugin ===\r\nContributors: someone\nRequires at least: 6.7\nTested up to:   7.2  \nrequires php: 8.3\nStable tag: 1.2.3\nLicense:\n\nNote: the short description, not a header.\n\n== Description ==\n\nWhat it does.\n\nRequires PHP: not a header here.\n\n== Changelog ==\n\n= 1.2.3 =\n* Fixed something.\n";

	/**
	 * The headers are read by name in any case, with their values trimmed; empty or missing
	 * headers are null.
	 */
	public function test_headers(): void {
		$readme = Readme::parse( self::README );

		$this->assertSame( '6.7', $readme->header( 'Requires at least' ) );
		$this->assertSame( '7.2', $readme->header( 'Tested up to' ) );
		$this->assertSame( '8.3', $readme->header( 'Requires PHP' ) );
		$this->assertSame( '1.2.3', $readme->header( 'STABLE TAG' ) );
		$this->assertNull( $readme->header( 'License' ), 'Empty.' );
		$this->assertNull( $readme->header( 'Donate link' ), 'Missing.' );
		$this->assertNull( $readme->header( 'Note' ), 'The short description comes after the headers.' );
	}

	/**
	 * Sections are read by name in any case, trimmed, with `= Heading =` lines kept for the
	 * section's own formatting.
	 */
	public function test_sections(): void {
		$readme = Readme::parse( self::README );

		$this->assertSame( "What it does.\n\nRequires PHP: not a header here.", $readme->section( 'description' ) );
		$this->assertSame( "= 1.2.3 =\n* Fixed something.", $readme->section( 'Changelog' ) );
		$this->assertNull( $readme->section( 'FAQ' ) );
	}

	/**
	 * An empty section, or an empty readme, gives nothing.
	 */
	public function test_empty(): void {
		$this->assertNull( Readme::parse( "== Description ==\n\n" )->section( 'Description' ) );
		$this->assertNull( Readme::parse( '' )->header( 'Requires PHP' ) );
	}

	/**
	 * A readme with no title still has headers.
	 */
	public function test_headers_without_a_title(): void {
		$this->assertSame( '8.3', Readme::parse( "Requires PHP: 8.3\n" )->header( 'Requires PHP' ) );
	}
}

<?php
/**
 * Unit tests for the requirements check.
 *
 * @package WPDoctor\AstroHeadlessBridge
 */

namespace WPDoctor\AstroHeadlessBridge\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WPDoctor\AstroHeadlessBridge\Requirements;

/**
 * The plugin runs on PHP 8.3 and WordPress 6.7 or later, and says which is too old otherwise.
 */
final class RequirementsTest extends TestCase {

	/**
	 * Versions that meet both requirements.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function supported(): array {
		return array(
			'the oldest supported'          => array( '8.3.0', '6.7' ),
			'a patch release'               => array( '8.3.13', '6.7.2' ),
			'newer'                         => array( '8.6.1', '7.2' ),
			'a WordPress development build' => array( '8.4.0', '7.3-alpha-60000-src' ),
		);
	}

	/**
	 * Supported versions have no unmet requirement.
	 *
	 * @param string $php       The PHP version.
	 * @param string $wordpress The WordPress version.
	 */
	#[DataProvider( 'supported' )]
	public function test_supported_versions_meet_the_requirements( string $php, string $wordpress ): void {
		$this->assertSame( array(), Requirements::unmet( $php, $wordpress ) );
	}

	/**
	 * A PHP that is too old is named with the version needed and the version running.
	 */
	public function test_an_old_php_is_unmet(): void {
		$this->assertSame(
			array(
				array(
					'name'     => 'PHP',
					'required' => '8.3',
					'current'  => '8.2.27',
				),
			),
			Requirements::unmet( '8.2.27', '7.2' )
		);
	}

	/**
	 * A WordPress that is too old is named, including a release candidate of the oldest
	 * supported release, which WordPress itself counts as older.
	 */
	public function test_an_old_wordpress_is_unmet(): void {
		$this->assertSame( array( 'WordPress' ), array_column( Requirements::unmet( '8.3.0', '6.6.2' ), 'name' ) );
		$this->assertSame( array( 'WordPress' ), array_column( Requirements::unmet( '8.3.0', '6.7-RC1' ), 'name' ) );
	}

	/**
	 * Both can be unmet at once, PHP first.
	 */
	public function test_both_can_be_unmet(): void {
		$this->assertSame( array( 'PHP', 'WordPress' ), array_column( Requirements::unmet( '7.4.33', '6.4' ), 'name' ) );
	}

	/**
	 * The constants match the plugin header, which WordPress checks on activation.
	 */
	public function test_minimums_match_the_plugin_header(): void {
		$header = (string) file_get_contents( WPDOCTOR_AHB_FILE, false, null, 0, 8192 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file, and there is no WordPress in the unit suite.

		$this->assertMatchesRegularExpression( '/^ \* Requires PHP:\s+' . preg_quote( Requirements::PHP, '/' ) . '$/m', $header );
		$this->assertMatchesRegularExpression( '/^ \* Requires at least:\s+' . preg_quote( Requirements::WORDPRESS, '/' ) . '$/m', $header );
	}

	/**
	 * The class that runs on an unsupported PHP parses there: no arrow functions, match, enums,
	 * readonly, nullsafe calls, attributes, typed properties or declared return types.
	 */
	public function test_requirements_class_uses_no_syntax_newer_than_php_7_0(): void {
		$source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/Requirements.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file, and there is no WordPress in the unit suite.
		$tokens = array_values(
			array_filter(
				token_get_all( $source ),
				static fn ( $token ): bool => ! is_array( $token ) || ! in_array( $token[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true )
			)
		);

		$newer = array( T_FN, T_MATCH, T_ENUM, T_READONLY, T_NULLSAFE_OBJECT_OPERATOR, T_ATTRIBUTE );
		foreach ( $tokens as $i => $token ) {
			if ( is_array( $token ) ) {
				$this->assertNotContains( $token[0], $newer, token_name( $token[0] ) . ' on line ' . $token[2] );
				// A visibility keyword followed by a type, not by `function`, `static`, `const` or the variable.
				if ( in_array( $token[0], array( T_PUBLIC, T_PROTECTED, T_PRIVATE ), true ) ) {
					$next = $tokens[ $i + 1 ];
					$this->assertTrue( is_array( $next ) && in_array( $next[0], array( T_FUNCTION, T_STATIC, T_CONST, T_VARIABLE ), true ), 'typed property on line ' . $token[2] );
				}
			} elseif ( ')' === $token ) {
				// `function (...): type` declares a return type.
				$this->assertNotSame( ':', $tokens[ $i + 1 ] ?? null, 'a declared return type' );
			}
		}
	}
}

<?php
/**
 * Unit tests for the shared secret.
 *
 * @package WPDoctor\AstroHeadlessBridge
 */

namespace WPDoctor\AstroHeadlessBridge\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WPDoctor\AstroHeadlessBridge\Core\Secret;
use WPDoctor\AstroHeadlessBridge\Core\Signer;
use WPDoctor\AstroHeadlessBridge\Core\Verification;

/**
 * WPDOCTOR_SECRET overrides the option, even when empty; secrets shorter than 32 characters
 * aren't used; generated secrets are long and random.
 */
final class SecretTest extends TestCase {

	/**
	 * A secret long enough to use.
	 */
	private const LONG = 'a-secret-that-is-long-enough-0123456789';

	/**
	 * With no constant, the option is the secret.
	 */
	public function test_the_option_is_the_secret_without_the_constant(): void {
		$secret = Secret::resolve( null, self::LONG );

		$this->assertSame( Secret::SOURCE_OPTION, $secret->source() );
		$this->assertTrue( $secret->is_set() );
		$this->assertTrue( $secret->is_usable() );
		$this->assertNotNull( $secret->signer() );
	}

	/**
	 * The constant overrides the option.
	 */
	public function test_the_constant_overrides_the_option(): void {
		$from_constant = Secret::resolve( self::LONG, 'option-secret-that-is-also-long-enough' );

		$this->assertSame( Secret::SOURCE_CONSTANT, $from_constant->source() );
		$signer = $from_constant->signer();
		$this->assertNotNull( $signer );
		$this->assertSame( ( new Signer( self::LONG ) )->signature( '1', 'GET', '/', '' ), $signer->signature( '1', 'GET', '/', '' ) );
	}

	/**
	 * An empty constant switches signing off, and the option is ignored: a staging site with
	 * production's database doesn't sign with production's secret.
	 */
	public function test_an_empty_constant_switches_signing_off(): void {
		$secret = Secret::resolve( '', self::LONG );

		$this->assertSame( Secret::SOURCE_CONSTANT, $secret->source() );
		$this->assertFalse( $secret->is_set() );
		$this->assertFalse( $secret->is_usable() );
		$this->assertNull( $secret->signer() );
	}

	/**
	 * A constant that isn't a string is treated as empty.
	 */
	public function test_a_constant_that_is_not_a_string_is_empty(): void {
		$secret = Secret::resolve( 12345, self::LONG );

		$this->assertSame( Secret::SOURCE_CONSTANT, $secret->source() );
		$this->assertFalse( $secret->is_set() );
	}

	/**
	 * With neither, there is no secret.
	 */
	public function test_no_constant_and_no_option_is_no_secret(): void {
		foreach ( array( '', false, null, array( 'x' ) ) as $option ) {
			$secret = Secret::resolve( null, $option );

			$this->assertSame( Secret::SOURCE_NONE, $secret->source() );
			$this->assertFalse( $secret->is_set() );
			$this->assertNull( $secret->signer() );
		}
	}

	/**
	 * A secret shorter than 32 characters is set but not used, from either source.
	 */
	public function test_a_short_secret_is_not_used(): void {
		$short = str_repeat( 's', Secret::MIN_LENGTH - 1 );

		foreach ( array( Secret::resolve( $short, null ), Secret::resolve( null, $short ) ) as $secret ) {
			$this->assertTrue( $secret->is_set() );
			$this->assertFalse( $secret->is_usable() );
			$this->assertNull( $secret->signer() );
		}
		$this->assertTrue( Secret::resolve( null, str_repeat( 's', Secret::MIN_LENGTH ) )->is_usable() );
	}

	/**
	 * Generated secrets are 64 hex characters and differ each time.
	 */
	public function test_generated_secrets_are_long_and_random(): void {
		$first  = Secret::generate();
		$second = Secret::generate();

		$this->assertMatchesRegularExpression( '/^[0-9a-f]{64}$/', $first );
		$this->assertNotSame( $first, $second );
		$this->assertTrue( Secret::resolve( null, $first )->is_usable() );
	}

	/**
	 * A generated secret signs a request that it then verifies.
	 */
	public function test_a_generated_secret_signs_and_verifies(): void {
		$signer = Secret::resolve( null, Secret::generate() )->signer();
		$this->assertNotNull( $signer );

		$headers = $signer->headers( 'GET', '/wp-json/wpdoctor/v1/redirects', '', 1798761600 );
		$this->assertSame( Verification::Valid, $signer->verify( 'GET', '/wp-json/wpdoctor/v1/redirects', '', $headers['X-WPDoctor-Timestamp'], $headers['X-WPDoctor-Signature'], 1798761600 ) );
	}

	/**
	 * The secret stays out of debug output.
	 */
	public function test_hides_the_secret_from_debug_output(): void {
		$output = print_r( Secret::resolve( null, self::LONG ), true ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_print_r -- What the test checks.

		$this->assertStringNotContainsString( self::LONG, $output );
		$this->assertStringContainsString( 'option', $output );
	}
}

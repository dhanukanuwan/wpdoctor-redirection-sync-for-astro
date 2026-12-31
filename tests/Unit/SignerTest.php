<?php
/**
 * Unit tests for the request signature, against the shared test vectors.
 *
 * @package WPDoctor\AstroHeadlessBridge
 */

namespace WPDoctor\AstroHeadlessBridge\Tests\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WPDoctor\AstroHeadlessBridge\Core\Signer;
use WPDoctor\AstroHeadlessBridge\Core\Verification;

/**
 * The plugin signs and checks requests exactly as tests/contract/signing.json says, which the
 * Astro packages are tested against too.
 */
final class SignerTest extends TestCase {

	/**
	 * The contract's signing file, decoded.
	 *
	 * @return array<string, mixed>
	 * @throws \RuntimeException When the file isn't valid JSON.
	 */
	private static function contract(): array {
		$data = json_decode( (string) file_get_contents( __DIR__ . '/../contract/signing.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file, and there is no WordPress in the unit suite.
		if ( ! is_array( $data ) ) {
			throw new \RuntimeException( 'tests/contract/signing.json is not valid JSON.' );
		}
		return $data;
	}

	/**
	 * The vectors of one kind, by name.
	 *
	 * @param string $kind "sign" or "verify".
	 * @return array<string, array{array<string, mixed>}>
	 */
	private static function vectors( string $kind ): array {
		$vectors = array();
		foreach ( self::contract()[ $kind ] as $vector ) {
			$vectors[ $vector['name'] ] = array( $vector );
		}
		return $vectors;
	}

	/**
	 * The sign vectors.
	 *
	 * @return array<string, array{array<string, mixed>}>
	 */
	public static function sign_vectors(): array {
		return self::vectors( 'sign' );
	}

	/**
	 * The verify vectors.
	 *
	 * @return array<string, array{array<string, mixed>}>
	 */
	public static function verify_vectors(): array {
		return self::vectors( 'verify' );
	}

	/**
	 * The plugin uses the contract's headers, algorithm and window.
	 */
	public function test_constants_match_the_contract(): void {
		$contract = self::contract();

		$this->assertSame( 'HMAC-SHA256', $contract['algorithm'] );
		$this->assertSame( Signer::TIMESTAMP_HEADER, $contract['headers']['timestamp'] );
		$this->assertSame( Signer::SIGNATURE_HEADER, $contract['headers']['signature'] );
		$this->assertSame( Signer::WINDOW, $contract['window'] );
		$this->assertSame( array_map( static fn ( Verification $result ): string => $result->value, Verification::cases() ), $contract['results'] );
	}

	/**
	 * Each request is signed with the contract's message and signature.
	 *
	 * @param array<string, mixed> $vector The vector.
	 */
	#[DataProvider( 'sign_vectors' )]
	public function test_signs_as_the_contract_says( array $vector ): void {
		$signer = new Signer( $vector['secret'] );

		$this->assertSame( $vector['message'], Signer::message( $vector['timestamp'], $vector['method'], $vector['path'], $vector['body'] ) );
		$this->assertSame( $vector['signature'], $signer->signature( $vector['timestamp'], $vector['method'], $vector['path'], $vector['body'] ) );
	}

	/**
	 * Each received request gets the contract's result.
	 *
	 * @param array<string, mixed> $vector The vector.
	 */
	#[DataProvider( 'verify_vectors' )]
	public function test_verifies_as_the_contract_says( array $vector ): void {
		$signer = new Signer( $vector['secret'] );

		$result = $signer->verify( $vector['method'], $vector['path'], $vector['body'], $vector['timestamp'], $vector['signature'], $vector['now'] );

		$this->assertSame( $vector['result'], $result->value );
	}

	/**
	 * The vectors cover every result, so none of the cases above goes untested.
	 */
	public function test_vectors_cover_every_result(): void {
		$results = array_unique( array_column( array_column( self::verify_vectors(), 0 ), 'result' ) );
		sort( $results );
		$cases = array_map( static fn ( Verification $result ): string => $result->value, Verification::cases() );
		sort( $cases );

		$this->assertSame( $cases, $results );
	}

	/**
	 * Headers made at a given time verify; changing the method, the body or the secret fails.
	 */
	public function test_headers_round_trip(): void {
		$signer  = new Signer( str_repeat( 'k', 32 ) );
		$now     = 1798761600;
		$headers = $signer->headers( 'POST', '/_wpdoctor/redirect-sync', '{"event":"redirects.changed"}', $now );

		$this->assertSame( '1798761600', $headers[ Signer::TIMESTAMP_HEADER ] );
		$timestamp = $headers[ Signer::TIMESTAMP_HEADER ];
		$signature = $headers[ Signer::SIGNATURE_HEADER ];
		$this->assertSame( Verification::Valid, $signer->verify( 'POST', '/_wpdoctor/redirect-sync', '{"event":"redirects.changed"}', $timestamp, $signature, $now + 10 ) );
		$this->assertSame( Verification::BadSignature, $signer->verify( 'GET', '/_wpdoctor/redirect-sync', '{"event":"redirects.changed"}', $timestamp, $signature, $now ) );
		$this->assertSame( Verification::BadSignature, $signer->verify( 'POST', '/_wpdoctor/redirect-sync', '{}', $timestamp, $signature, $now ) );
		$this->assertSame( Verification::BadSignature, ( new Signer( str_repeat( 'j', 32 ) ) )->verify( 'POST', '/_wpdoctor/redirect-sync', '{"event":"redirects.changed"}', $timestamp, $signature, $now ) );
	}

	/**
	 * Without a time, headers() and verify() use the current time.
	 */
	public function test_uses_the_current_time_by_default(): void {
		$signer  = new Signer( str_repeat( 'k', 32 ) );
		$before  = time();
		$headers = $signer->headers( 'GET', '/wp-json/wpdoctor/v1/redirects' );

		$this->assertGreaterThanOrEqual( $before, (int) $headers[ Signer::TIMESTAMP_HEADER ] );
		$this->assertLessThanOrEqual( time(), (int) $headers[ Signer::TIMESTAMP_HEADER ] );
		$this->assertSame( Verification::Valid, $signer->verify( 'GET', '/wp-json/wpdoctor/v1/redirects', '', $headers[ Signer::TIMESTAMP_HEADER ], $headers[ Signer::SIGNATURE_HEADER ] ) );
	}

	/**
	 * Expired and future are clock skew; a bad or malformed signature is not, and only valid is
	 * valid.
	 */
	public function test_tells_clock_skew_apart_from_a_bad_signature(): void {
		$this->assertTrue( Verification::Expired->is_clock_skew() );
		$this->assertTrue( Verification::Future->is_clock_skew() );
		$this->assertFalse( Verification::BadSignature->is_clock_skew() );
		$this->assertFalse( Verification::Malformed->is_clock_skew() );
		$this->assertFalse( Verification::Valid->is_clock_skew() );

		$this->assertTrue( Verification::Valid->is_valid() );
		$this->assertFalse( Verification::Expired->is_valid() );
		$this->assertFalse( Verification::BadSignature->is_valid() );
	}

	/**
	 * A signer needs a secret.
	 */
	public function test_refuses_an_empty_secret(): void {
		$this->expectException( InvalidArgumentException::class );

		new Signer( '' );
	}

	/**
	 * The secret stays out of debug output.
	 */
	public function test_hides_the_secret_from_debug_output(): void {
		$secret = 'never-print-this-secret-0123456789';

		$this->assertStringNotContainsString( $secret, print_r( new Signer( $secret ), true ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_print_r -- What the test checks.
	}
}

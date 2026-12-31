<?php
/**
 * Signs requests and checks their signatures, with the shared secret.
 *
 * @package WPDoctor\AstroHeadlessBridge
 */

namespace WPDoctor\AstroHeadlessBridge\Core;

use InvalidArgumentException;

/**
 * The request signature both sides use: WordPress signs its notify to the frontend, and checks the
 * frontend's signed reads of the rules endpoint.
 *
 * The signature is HMAC-SHA256, keyed with the shared secret, over
 * `timestamp.METHOD.path.body`:
 *
 * - timestamp: the X-WPDoctor-Timestamp header as sent, in Unix seconds.
 * - METHOD: the HTTP method in uppercase.
 * - path: the request target as sent, not decoded: the path, with the query string if any.
 * - body: the raw body, empty for a GET.
 *
 * It goes in X-WPDoctor-Signature as `sha256=` and the lowercase hex digest. Signing the method
 * and path means a signed read can't be replayed as a notify, or the other way round. The rules
 * and their test vectors are in tests/contract/signing.json, shared with the Astro packages.
 */
final class Signer {

	/**
	 * The header with the time of signing.
	 */
	public const TIMESTAMP_HEADER = 'X-WPDoctor-Timestamp';

	/**
	 * The header with the signature.
	 */
	public const SIGNATURE_HEADER = 'X-WPDoctor-Signature';

	/**
	 * How far, in seconds, a timestamp may be from the receiver's clock, either way.
	 */
	public const WINDOW = 300;

	/**
	 * Sets up the signer.
	 *
	 * @param string $secret The shared secret.
	 * @throws InvalidArgumentException When the secret is empty.
	 */
	public function __construct( #[\SensitiveParameter] private readonly string $secret ) {
		if ( '' === $secret ) {
			throw new InvalidArgumentException( 'A signer needs a secret.' );
		}
	}

	/**
	 * The string that is signed.
	 *
	 * @param string $timestamp The timestamp header's value.
	 * @param string $method    The HTTP method.
	 * @param string $path      The request target: the path, and the query string if any.
	 * @param string $body      The raw body.
	 * @return string
	 */
	public static function message( string $timestamp, string $method, string $path, string $body ): string {
		return $timestamp . '.' . strtoupper( $method ) . '.' . $path . '.' . $body;
	}

	/**
	 * The signature header's value for a request.
	 *
	 * @param string $timestamp The timestamp header's value.
	 * @param string $method    The HTTP method.
	 * @param string $path      The request target: the path, and the query string if any.
	 * @param string $body      The raw body.
	 * @return string `sha256=` and the hex digest.
	 */
	public function signature( string $timestamp, string $method, string $path, string $body ): string {
		return 'sha256=' . hash_hmac( 'sha256', self::message( $timestamp, $method, $path, $body ), $this->secret );
	}

	/**
	 * The two headers for a request signed now.
	 *
	 * @param string   $method The HTTP method.
	 * @param string   $path   The request target: the path, and the query string if any.
	 * @param string   $body   The raw body.
	 * @param int|null $now    The time to sign at, in Unix seconds. Default: the current time.
	 * @return array<string, string> Header name to value.
	 */
	public function headers( string $method, string $path, string $body = '', ?int $now = null ): array {
		$timestamp = (string) ( $now ?? time() );
		return array(
			self::TIMESTAMP_HEADER => $timestamp,
			self::SIGNATURE_HEADER => $this->signature( $timestamp, $method, $path, $body ),
		);
	}

	/**
	 * Checks a request's signature headers. The format comes first, then the signature, then the
	 * time: a clock-skew result means the secret is right.
	 *
	 * @param string      $method    The HTTP method.
	 * @param string      $path      The request target as received: the path, and the query string if any.
	 * @param string      $body      The raw body.
	 * @param string|null $timestamp The timestamp header, or null when it is missing.
	 * @param string|null $signature The signature header, or null when it is missing.
	 * @param int|null    $now       The receiver's time, in Unix seconds. Default: the current time.
	 * @return Verification
	 */
	public function verify( string $method, string $path, string $body, ?string $timestamp, ?string $signature, ?int $now = null ): Verification {
		if ( null === $timestamp || 1 !== preg_match( '/^[0-9]{1,15}$/D', $timestamp ) ) {
			return Verification::Malformed;
		}
		if ( null === $signature || 1 !== preg_match( '/^sha256=[0-9a-f]{64}$/D', $signature ) ) {
			return Verification::Malformed;
		}
		if ( ! hash_equals( $this->signature( $timestamp, $method, $path, $body ), $signature ) ) {
			return Verification::BadSignature;
		}

		$age = ( $now ?? time() ) - (int) $timestamp;
		if ( $age > self::WINDOW ) {
			return Verification::Expired;
		}
		if ( -$age > self::WINDOW ) {
			return Verification::Future;
		}
		return Verification::Valid;
	}

	/**
	 * Keeps the secret out of var_dump() and print_r().
	 *
	 * @return array<string, string>
	 */
	public function __debugInfo(): array {
		return array( 'secret' => '(hidden)' );
	}
}

<?php
/**
 * What one notify to a frontend came to.
 *
 * @package WPDoctor\AstroHeadlessBridge
 */

namespace WPDoctor\AstroHeadlessBridge\Redirects;

/**
 * The outcome of a notify, read from the frontend's answer as tests/contract/notify.json
 * describes it, or from the reason no answer came.
 *
 * Only OK is a success. A 401 that names `expired` or `future` is CLOCK_SKEW, kept apart from
 * UNAUTHORIZED: the secret is right and only the clocks disagree. An answer the contract doesn't
 * describe is INVALID_RESPONSE for a 200 and HTTP_ERROR for any other status, with the status
 * kept, so a proxy's error page shows as what it is.
 *
 * A 200 answer also says the frontend's trailingSlash setting and the rules it keeps from ever
 * firing: the frontend redirects every path they match to add or take away a trailing slash, before
 * the rules are tried.
 *
 * @phpstan-type NotifyFields array{result: string, status: int|null, version: string|null, count: int|null, changed: bool|null, uncompilable: list<int>, signature: string|null, error: string|null, trailing_slash: string|null, unreachable: list<int>}
 */
final class NotifyResult {

	/**
	 * The frontend pulled and stored the rules.
	 */
	public const OK = 'ok';

	/**
	 * The frontend found the signature right but its time more than 300 seconds off.
	 */
	public const CLOCK_SKEW = 'clock-skew';

	/**
	 * The frontend refused the signature: another secret, or a request changed on the way.
	 */
	public const UNAUTHORIZED = 'unauthorized';

	/**
	 * The frontend has no secret to check the signature with.
	 */
	public const FRONTEND_NO_SECRET = 'frontend-no-secret';

	/**
	 * The frontend couldn't pull the rules from WordPress.
	 */
	public const WORDPRESS_FAILED = 'wordpress-failed';

	/**
	 * The frontend couldn't store the rules.
	 */
	public const STORAGE_FAILED = 'storage-failed';

	/**
	 * A 200 answer that isn't the contract's.
	 */
	public const INVALID_RESPONSE = 'invalid-response';

	/**
	 * Any other status, or an error the contract doesn't describe.
	 */
	public const HTTP_ERROR = 'http-error';

	/**
	 * No answer in time.
	 */
	public const TIMEOUT = 'timeout';

	/**
	 * No answer at all: DNS, a refused connection, TLS.
	 */
	public const UNREACHABLE = 'unreachable';

	/**
	 * WordPress has no usable secret, so nothing was sent.
	 */
	public const NO_SECRET = 'no-secret';

	/**
	 * Every result.
	 */
	public const RESULTS = array(
		self::OK,
		self::CLOCK_SKEW,
		self::UNAUTHORIZED,
		self::FRONTEND_NO_SECRET,
		self::WORDPRESS_FAILED,
		self::STORAGE_FAILED,
		self::INVALID_RESPONSE,
		self::HTTP_ERROR,
		self::TIMEOUT,
		self::UNREACHABLE,
		self::NO_SECRET,
	);

	/**
	 * The longest error text kept, in characters. The frontend's text is untrusted and shown on
	 * the status panel.
	 */
	public const MAX_ERROR = 500;

	/**
	 * The frontend's error codes, with the result each is and the status it comes with.
	 */
	private const ERRORS = array(
		'signature' => array( self::UNAUTHORIZED, 401 ),
		'no-secret' => array( self::FRONTEND_NO_SECRET, 503 ),
		'wordpress' => array( self::WORDPRESS_FAILED, 502 ),
		'storage'   => array( self::STORAGE_FAILED, 502 ),
	);

	/**
	 * The failed signature results the frontend can name, from signing.json.
	 */
	private const SIGNATURE_RESULTS = array( 'malformed', 'bad-signature', 'expired', 'future' );

	/**
	 * The values of the frontend's trailingSlash setting, from notify.json.
	 */
	public const TRAILING_SLASH_SETTINGS = array( 'always', 'never', 'ignore' );

	/**
	 * Sets up the result.
	 *
	 * @param string      $result       One of RESULTS.
	 * @param int|null    $status       The HTTP status, or null when there was no answer.
	 * @param string|null $version      The version the frontend holds, on success.
	 * @param int|null    $count        How many rules it holds, on success.
	 * @param bool|null   $changed      Whether it held another version before, on success.
	 * @param array       $uncompilable IDs of the rules it can't compile, on success.
	 * @param string|null $signature    The frontend's signature result, on a 401 that names one.
	 * @param string|null $error        What went wrong, in words, when something did.
	 * @param string|null $trailing_slash The frontend's trailingSlash setting, on success.
	 * @param array       $unreachable  IDs of the rules that setting keeps from firing, on success.
	 * @phpstan-param list<int> $uncompilable
	 * @phpstan-param list<int> $unreachable
	 */
	public function __construct(
		public readonly string $result,
		public readonly ?int $status = null,
		public readonly ?string $version = null,
		public readonly ?int $count = null,
		public readonly ?bool $changed = null,
		public readonly array $uncompilable = array(),
		public readonly ?string $signature = null,
		public readonly ?string $error = null,
		public readonly ?string $trailing_slash = null,
		public readonly array $unreachable = array(),
	) {
	}

	/**
	 * The result of the frontend's answer.
	 *
	 * @param int    $status The HTTP status.
	 * @param string $body   The body.
	 * @return NotifyResult
	 */
	public static function from_answer( int $status, string $body ): self {
		$data = json_decode( $body, true );
		if ( ! is_array( $data ) || array_is_list( $data ) ) {
			return new self( 200 === $status ? self::INVALID_RESPONSE : self::HTTP_ERROR, $status );
		}
		if ( 200 === $status ) {
			return self::success( $data );
		}

		$code = $data['error'] ?? null;
		if ( ! is_string( $code ) || ! isset( self::ERRORS[ $code ] ) || self::ERRORS[ $code ][1] !== $status ) {
			return new self( self::HTTP_ERROR, $status, error: self::text( $data['message'] ?? null ) );
		}

		$result    = self::ERRORS[ $code ][0];
		$signature = null;
		if ( 'signature' === $code ) {
			$named     = $data['signature'] ?? null;
			$signature = in_array( $named, self::SIGNATURE_RESULTS, true ) ? $named : null;
			if ( 'expired' === $signature || 'future' === $signature ) {
				$result = self::CLOCK_SKEW;
			}
		}
		return new self( $result, $status, signature: $signature, error: self::text( $data['message'] ?? null ) );
	}

	/**
	 * The result of a request that got no answer.
	 *
	 * @param string $message The transport's error message.
	 * @return NotifyResult
	 */
	public static function from_transport_error( string $message ): self {
		$timed_out = 1 === preg_match( '/timed out|cURL error 28:/i', $message );
		return new self( $timed_out ? self::TIMEOUT : self::UNREACHABLE, error: self::text( $message ) );
	}

	/**
	 * The result when WordPress has no secret to sign with.
	 *
	 * @return NotifyResult
	 */
	public static function no_secret(): self {
		return new self( self::NO_SECRET );
	}

	/**
	 * A result read back from storage. Fields of the wrong type are left out.
	 *
	 * @param array<mixed> $fields The stored fields.
	 * @return NotifyResult|null Null when the result itself isn't one of RESULTS.
	 */
	public static function from_array( array $fields ): ?self {
		$result = $fields['result'] ?? null;
		if ( ! in_array( $result, self::RESULTS, true ) ) {
			return null;
		}
		$ids         = $fields['uncompilable'] ?? array();
		$unreachable = $fields['unreachable'] ?? array();
		$setting     = $fields['trailing_slash'] ?? null;
		return new self(
			$result,
			is_int( $fields['status'] ?? null ) ? $fields['status'] : null,
			is_string( $fields['version'] ?? null ) ? $fields['version'] : null,
			is_int( $fields['count'] ?? null ) ? $fields['count'] : null,
			is_bool( $fields['changed'] ?? null ) ? $fields['changed'] : null,
			is_array( $ids ) ? array_values( array_filter( $ids, 'is_int' ) ) : array(),
			is_string( $fields['signature'] ?? null ) ? $fields['signature'] : null,
			is_string( $fields['error'] ?? null ) ? $fields['error'] : null,
			in_array( $setting, self::TRAILING_SLASH_SETTINGS, true ) ? $setting : null,
			is_array( $unreachable ) ? array_values( array_filter( $unreachable, 'is_int' ) ) : array(),
		);
	}

	/**
	 * Whether the frontend has the rules.
	 *
	 * @return bool
	 */
	public function succeeded(): bool {
		return self::OK === $this->result;
	}

	/**
	 * The fields, for storage.
	 *
	 * @return array
	 * @phpstan-return NotifyFields
	 */
	public function to_array(): array {
		return array(
			'result'         => $this->result,
			'status'         => $this->status,
			'version'        => $this->version,
			'count'          => $this->count,
			'changed'        => $this->changed,
			'uncompilable'   => $this->uncompilable,
			'signature'      => $this->signature,
			'error'          => $this->error,
			'trailing_slash' => $this->trailing_slash,
			'unreachable'    => $this->unreachable,
		);
	}

	/**
	 * A 200 answer: the contract's five fields, each of its type, or INVALID_RESPONSE.
	 *
	 * @param array<mixed> $data The decoded body.
	 * @return NotifyResult
	 */
	private static function success( array $data ): self {
		$fields = array_keys( $data );
		sort( $fields );
		$version = $data['version'] ?? null;
		$count   = $data['count'] ?? null;
		$changed = $data['changed'] ?? null;
		$ids     = $data['uncompilable'] ?? null;
		$slash   = $data['trailingSlash'] ?? null;
		$parts   = is_array( $slash ) ? array_keys( $slash ) : array();
		sort( $parts );
		if (
			array( 'changed', 'count', 'trailingSlash', 'uncompilable', 'version' ) !== $fields
			|| ! is_string( $version ) || 1 !== preg_match( '/^[0-9a-f]{64}$/D', $version )
			|| ! is_int( $count ) || $count < 0
			|| ! is_bool( $changed )
			|| ! self::is_id_list( $ids )
			|| ! is_array( $slash ) || array( 'setting', 'unreachable' ) !== $parts
			|| ! in_array( $slash['setting'], self::TRAILING_SLASH_SETTINGS, true )
			|| ! self::is_id_list( $slash['unreachable'] )
		) {
			return new self( self::INVALID_RESPONSE, 200 );
		}
		return new self(
			self::OK,
			200,
			$version,
			$count,
			$changed,
			$ids,
			trailing_slash: $slash['setting'],
			unreachable: $slash['unreachable'],
		);
	}

	/**
	 * Whether a value is a list of rule IDs in ascending order, without repeats.
	 *
	 * @param mixed $ids The value.
	 * @return bool
	 * @phpstan-assert-if-true list<int> $ids
	 */
	private static function is_id_list( mixed $ids ): bool {
		if ( ! is_array( $ids ) || ! array_is_list( $ids ) ) {
			return false;
		}
		$previous = 0;
		foreach ( $ids as $id ) {
			if ( ! is_int( $id ) || $id <= $previous ) {
				return false;
			}
			$previous = $id;
		}
		return true;
	}

	/**
	 * An error text, as kept: a string, at most MAX_ERROR characters.
	 *
	 * @param mixed $text The text.
	 * @return string|null Null when there is none.
	 */
	private static function text( mixed $text ): ?string {
		if ( ! is_string( $text ) || '' === trim( $text ) ) {
			return null;
		}
		return mb_substr( trim( $text ), 0, self::MAX_ERROR );
	}
}

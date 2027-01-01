<?php
/**
 * Unit tests for reading a frontend's answer to a notify.
 *
 * @package WPDoctor\AstroHeadlessBridge
 */

namespace WPDoctor\AstroHeadlessBridge\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use WPDoctor\AstroHeadlessBridge\Redirects\NotifyResult;

/**
 * Every answer in tests/contract/notify.json reads as its result, clock skew apart from a refused
 * signature, and anything else is an error that keeps its status.
 */
final class NotifyResultTest extends TestCase {

	/**
	 * The result each of the contract's answers must give.
	 */
	private const EXPECTED = array(
		'synced'        => NotifyResult::OK,
		'unchanged'     => NotifyResult::OK,
		'expired'       => NotifyResult::CLOCK_SKEW,
		'future'        => NotifyResult::CLOCK_SKEW,
		'bad-signature' => NotifyResult::UNAUTHORIZED,
		'malformed'     => NotifyResult::UNAUTHORIZED,
		'no-secret'     => NotifyResult::FRONTEND_NO_SECRET,
		'wordpress'     => NotifyResult::WORDPRESS_FAILED,
		'storage'       => NotifyResult::STORAGE_FAILED,
	);

	/**
	 * A value as JSON.
	 *
	 * @param mixed $value The value.
	 * @return string
	 */
	private static function json( mixed $value ): string {
		return (string) json_encode( $value ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- There is no WordPress, and so no wp_json_encode(), in the unit suite.
	}

	/**
	 * The contract's answers, by name.
	 *
	 * @return array<string, array{array<string, mixed>}>
	 * @throws RuntimeException When notify.json doesn't read.
	 */
	public static function answers(): array {
		$example = json_decode( (string) file_get_contents( __DIR__ . '/../contract/notify.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file, and there is no WordPress in the unit suite.
		if ( ! is_array( $example ) || ! is_array( $example['answers'] ?? null ) ) {
			throw new RuntimeException( 'tests/contract/notify.json has no answers.' );
		}
		$answers = array();
		foreach ( $example['answers'] as $answer ) {
			if ( is_array( $answer ) && is_string( $answer['name'] ?? null ) ) {
				$answers[ $answer['name'] ] = array( $answer );
			}
		}
		return $answers;
	}

	/**
	 * Each of the contract's answers gives its result, with the frontend's message.
	 *
	 * @param array<string, mixed> $answer The answer.
	 */
	#[DataProvider( 'answers' )]
	public function test_each_contract_answer_reads_as_its_result( array $answer ): void {
		$this->assertIsString( $answer['name'] );
		$this->assertIsInt( $answer['status'] );
		$this->assertIsArray( $answer['body'] );
		$this->assertArrayHasKey( $answer['name'], self::EXPECTED, 'Every answer in the contract has an expected result.' );

		$result = NotifyResult::from_answer( $answer['status'], self::json( $answer['body'] ) );

		$this->assertSame( self::EXPECTED[ $answer['name'] ], $result->result );
		$this->assertSame( $answer['status'], $result->status );
		$this->assertSame( NotifyResult::OK === $result->result, $result->succeeded() );
		if ( 200 === $answer['status'] ) {
			$this->assertSame( $answer['body']['version'], $result->version );
			$this->assertSame( $answer['body']['count'], $result->count );
			$this->assertSame( $answer['body']['changed'], $result->changed );
			$this->assertSame( $answer['body']['uncompilable'], $result->uncompilable );
			$this->assertSame( $answer['body']['trailingSlash']['setting'], $result->trailing_slash );
			$this->assertSame( $answer['body']['trailingSlash']['unreachable'], $result->unreachable );
			$this->assertNull( $result->error );
		} else {
			$this->assertSame( $answer['body']['message'], $result->error );
			$this->assertSame( $answer['body']['signature'] ?? null, $result->signature );
			$this->assertNull( $result->version );
		}
	}

	/**
	 * Every result the plugin expects is in the contract, so none is tested against an answer of
	 * its own making.
	 */
	public function test_the_contract_has_every_answer(): void {
		$this->assertSame( array_keys( self::EXPECTED ), array_keys( self::answers() ) );
	}

	/**
	 * A 200 answer that isn't exactly the contract's five fields, each of its type, is invalid.
	 *
	 * @param array<string, mixed> $changes Fields changed from a valid answer; null removes one.
	 */
	#[DataProvider( 'invalid_successes' )]
	public function test_a_200_answer_that_isnt_the_contracts_is_invalid( array $changes ): void {
		$body = array_filter(
			array_merge(
				array(
					'version'       => str_repeat( 'a', 64 ),
					'count'         => 2,
					'changed'       => true,
					'uncompilable'  => array(),
					'trailingSlash' => array(
						'setting'     => 'always',
						'unreachable' => array( 2 ),
					),
				),
				$changes
			),
			static fn( mixed $value ): bool => null !== $value
		);

		$result = NotifyResult::from_answer( 200, self::json( $body ) );

		$this->assertSame( NotifyResult::INVALID_RESPONSE, $result->result );
		$this->assertSame( 200, $result->status );
		$this->assertFalse( $result->succeeded() );
	}

	/**
	 * 200 answers that aren't the contract's.
	 *
	 * @return array<string, array{array<string, mixed>}>
	 */
	public static function invalid_successes(): array {
		return array(
			'an extra field'           => array( array( 'skipped' => 0 ) ),
			'no version'               => array( array( 'version' => null ) ),
			'a short version'          => array( array( 'version' => 'abc' ) ),
			'an uppercase version'     => array( array( 'version' => str_repeat( 'A', 64 ) ) ),
			'a negative count'         => array( array( 'count' => -1 ) ),
			'a count as text'          => array( array( 'count' => '2' ) ),
			'changed as a number'      => array( array( 'changed' => 1 ) ),
			'uncompilable not a list'  => array( array( 'uncompilable' => array( 'a' => 1 ) ) ),
			'uncompilable descending'  => array( array( 'uncompilable' => array( 4, 3 ) ) ),
			'uncompilable repeated'    => array( array( 'uncompilable' => array( 3, 3 ) ) ),
			'uncompilable with a zero' => array( array( 'uncompilable' => array( 0 ) ) ),
			'uncompilable as text'     => array( array( 'uncompilable' => array( '3' ) ) ),
			'no trailingSlash'         => array( array( 'trailingSlash' => null ) ),
			'trailingSlash as text'    => array( array( 'trailingSlash' => 'always' ) ),
			'trailingSlash a list'     => array( array( 'trailingSlash' => array( 'always', array() ) ) ),
			'no setting'               => array( array( 'trailingSlash' => array( 'unreachable' => array() ) ) ),
			'an extra part'            => array(
				array(
					'trailingSlash' => array(
						'setting'     => 'always',
						'unreachable' => array(),
						'rules'       => array(),
					),
				),
			),
			'an unknown setting'       => array(
				array(
					'trailingSlash' => array(
						'setting'     => 'Always',
						'unreachable' => array(),
					),
				),
			),
			'unreachable descending'   => array(
				array(
					'trailingSlash' => array(
						'setting'     => 'never',
						'unreachable' => array( 4, 3 ),
					),
				),
			),
			'unreachable as text'      => array(
				array(
					'trailingSlash' => array(
						'setting'     => 'never',
						'unreachable' => '3',
					),
				),
			),
		);
	}

	/**
	 * A body that isn't a JSON object is invalid for a 200, and an HTTP error with its status for
	 * anything else, such as a proxy's error page or a password-protected staging site.
	 */
	public function test_a_body_that_isnt_a_json_object(): void {
		foreach ( array( '', 'OK', '<html>Bad gateway</html>', '[]', '[1]', '"text"', '{' ) as $body ) {
			$this->assertSame( NotifyResult::INVALID_RESPONSE, NotifyResult::from_answer( 200, $body )->result, $body );
			$this->assertEquals( new NotifyResult( NotifyResult::HTTP_ERROR, 401 ), NotifyResult::from_answer( 401, $body ), $body );
		}
		$this->assertEquals( new NotifyResult( NotifyResult::HTTP_ERROR, 404 ), NotifyResult::from_answer( 404, '<h1>Not found</h1>' ) );
	}

	/**
	 * An error the contract doesn't describe, or with another status than the contract gives it,
	 * is an HTTP error; its message is kept.
	 */
	public function test_an_error_the_contract_doesnt_describe_is_an_http_error(): void {
		$cases = array(
			array(
				500,
				array(
					'error'   => 'crashed',
					'message' => 'Boom.',
				),
			),
			array(
				500,
				array(
					'error'   => 'wordpress',
					'message' => 'Boom.',
				),
			),
			array(
				401,
				array(
					'error'   => 'no-secret',
					'message' => 'Boom.',
				),
			),
			array( 403, array( 'message' => 'Boom.' ) ),
			array(
				429,
				array(
					'error'   => 7,
					'message' => 'Boom.',
				),
			),
		);
		foreach ( $cases as [ $status, $body ] ) {
			$this->assertEquals(
				new NotifyResult( NotifyResult::HTTP_ERROR, $status, error: 'Boom.' ),
				NotifyResult::from_answer( $status, self::json( $body ) )
			);
		}
	}

	/**
	 * A signature error that names no result, or one the contract doesn't have, is a refused
	 * signature, never clock skew.
	 */
	public function test_a_signature_error_without_a_known_result_is_unauthorized(): void {
		foreach ( array( null, 'valid', 'EXPIRED', 5 ) as $named ) {
			$body   = self::json(
				array(
					'error'     => 'signature',
					'signature' => $named,
				)
			);
			$result = NotifyResult::from_answer( 401, $body );
			$this->assertSame( NotifyResult::UNAUTHORIZED, $result->result );
			$this->assertNull( $result->signature );
			$this->assertNull( $result->error, 'No message, so none is kept.' );
		}
	}

	/**
	 * The frontend's message is trimmed, and cut to MAX_ERROR characters.
	 */
	public function test_the_message_is_trimmed_and_cut(): void {
		$long = str_repeat( 'é', NotifyResult::MAX_ERROR + 20 );
		$body = static fn( mixed $message ): string => self::json(
			array(
				'error'   => 'storage',
				'message' => $message,
			)
		);

		$this->assertSame( str_repeat( 'é', NotifyResult::MAX_ERROR ), NotifyResult::from_answer( 502, $body( $long ) )->error );
		$this->assertSame( 'Full.', NotifyResult::from_answer( 502, $body( "  Full.\n" ) )->error );
		$this->assertNull( NotifyResult::from_answer( 502, $body( '   ' ) )->error );
		$this->assertNull( NotifyResult::from_answer( 502, $body( array( 'Full.' ) ) )->error );
	}

	/**
	 * No answer is a timeout when the transport says it timed out, and unreachable otherwise.
	 */
	public function test_no_answer_is_a_timeout_or_unreachable(): void {
		$timeouts = array(
			'cURL error 28: Operation timed out after 15001 milliseconds with 0 bytes received',
			'cURL error 28: Resolving timed out after 5000 milliseconds',
			'fsocket timed out',
		);
		foreach ( $timeouts as $message ) {
			$this->assertEquals( new NotifyResult( NotifyResult::TIMEOUT, error: $message ), NotifyResult::from_transport_error( $message ) );
		}
		$refused = 'cURL error 7: Failed to connect to localhost port 9 after 0 ms: Connection refused';
		$this->assertEquals( new NotifyResult( NotifyResult::UNREACHABLE, error: $refused ), NotifyResult::from_transport_error( $refused ) );
		$this->assertEquals( new NotifyResult( NotifyResult::UNREACHABLE ), NotifyResult::from_transport_error( '' ) );
	}

	/**
	 * A result stores and reads back unchanged.
	 */
	public function test_a_result_reads_back_from_its_fields(): void {
		$results = array(
			new NotifyResult( NotifyResult::OK, 200, str_repeat( 'b', 64 ), 8, false, array( 13 ) ),
			new NotifyResult( NotifyResult::OK, 200, str_repeat( 'b', 64 ), 8, false, trailing_slash: 'always', unreachable: array( 2, 7 ) ),
			new NotifyResult( NotifyResult::CLOCK_SKEW, 401, signature: 'expired', error: 'Old.' ),
			NotifyResult::no_secret(),
		);
		foreach ( $results as $result ) {
			$this->assertEquals( $result, NotifyResult::from_array( $result->to_array() ) );
		}
		$this->assertSame(
			array( 'result', 'status', 'version', 'count', 'changed', 'uncompilable', 'signature', 'error', 'trailing_slash', 'unreachable' ),
			array_keys( NotifyResult::no_secret()->to_array() )
		);
	}

	/**
	 * Stored fields of the wrong type are left out, and an unknown result doesn't read at all.
	 */
	public function test_stored_fields_of_the_wrong_type_are_left_out(): void {
		$this->assertNull( NotifyResult::from_array( array() ) );
		$this->assertNull( NotifyResult::from_array( array( 'result' => 'great' ) ) );
		$this->assertEquals(
			new NotifyResult( NotifyResult::OK, uncompilable: array( 4 ), unreachable: array( 6 ) ),
			NotifyResult::from_array(
				array(
					'result'         => 'ok',
					'status'         => '200',
					'version'        => 5,
					'count'          => '8',
					'changed'        => 'yes',
					'uncompilable'   => array( 'a', 4 ),
					'signature'      => false,
					'error'          => array(),
					'trailing_slash' => 'sometimes',
					'unreachable'    => array( 'b', 6 ),
				)
			)
		);
		// A status stored before the plugin knew of trailingSlash reads without it.
		$this->assertEquals(
			new NotifyResult( NotifyResult::OK, 200, str_repeat( 'b', 64 ), 8, false ),
			NotifyResult::from_array(
				array(
					'result'  => 'ok',
					'status'  => 200,
					'version' => str_repeat( 'b', 64 ),
					'count'   => 8,
					'changed' => false,
				)
			)
		);
		$this->assertSame(
			array(),
			NotifyResult::from_array(
				array(
					'result'       => 'ok',
					'uncompilable' => 'x',
				)
			)?->uncompilable
		);
	}
}

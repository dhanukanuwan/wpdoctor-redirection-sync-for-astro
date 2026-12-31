<?php
/**
 * Integration tests: the rules endpoint.
 *
 * @package WPDoctor\AstroHeadlessBridge
 */

namespace WPDoctor\AstroHeadlessBridge\Tests\Integration;

use Red_Item;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;
use WPDoctor\AstroHeadlessBridge\Core\Secret;
use WPDoctor\AstroHeadlessBridge\Core\Signer;
use WPDoctor\AstroHeadlessBridge\Redirects\FlagResolver;
use WPDoctor\AstroHeadlessBridge\Redirects\RuleRows;
use WPDoctor\AstroHeadlessBridge\Redirects\RulesEndpoint;
use WPDoctor\AstroHeadlessBridge\Redirects\RulesPayload;
use WPDoctor\AstroHeadlessBridge\Redirects\RuleSource;
use WPDoctor\AstroHeadlessBridge\Redirects\SourceState;

/**
 * GET /wp-json/wpdoctor/v1/redirects answers the payload of tests/contract/payload.json to a
 * signed request or an administrator, 304 to a frontend that has it, 401 and 403 to others, and
 * 503 when Redirection's table can't be read. Its rules for the shared corpus are
 * tests/contract/rules.json, less the rules it skips.
 */
final class RulesEndpointTest extends WP_UnitTestCase {

	/**
	 * The route's path as a client requests it, with pretty permalinks.
	 */
	private const TARGET = '/wp-json/wpdoctor/v1/redirects';

	/**
	 * The secret of the shared signing vectors: long enough to sign with.
	 */
	private const SECRET = 'contract-test-secret-0123456789abcdef';

	/**
	 * The request URI before each test.
	 *
	 * @var mixed
	 */
	private mixed $request_uri;

	/**
	 * Remembers the request URI, which the tests set as a server would.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->request_uri = $_SERVER['REQUEST_URI'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Kept to be put back, unchanged.
	}

	/**
	 * Puts the request URI back.
	 */
	public function tear_down(): void {
		if ( null === $this->request_uri ) {
			unset( $_SERVER['REQUEST_URI'] );
		} else {
			$_SERVER['REQUEST_URI'] = $this->request_uri;
		}
		parent::tear_down();
	}

	/**
	 * Sends a GET to the route through the REST server, as WordPress would receive it.
	 *
	 * @param array<string, string> $headers Request headers.
	 * @param string                $target  The request target the server reports.
	 * @return WP_REST_Response
	 */
	private static function get( array $headers = array(), string $target = self::TARGET ): WP_REST_Response {
		$_SERVER['REQUEST_URI'] = wp_slash( $target );
		$request                = new WP_REST_Request( 'GET', '/' . RulesEndpoint::REST_NAMESPACE . RulesEndpoint::ROUTE );
		$request->set_headers( $headers );
		return rest_get_server()->dispatch( $request );
	}

	/**
	 * Signature headers for a GET of the route.
	 *
	 * @param int    $now    The time of signing.
	 * @param string $secret The secret to sign with.
	 * @param string $target The request target to sign.
	 * @return array<string, string>
	 */
	private static function signed( int $now, string $secret = self::SECRET, string $target = self::TARGET ): array {
		return ( new Signer( $secret ) )->headers( 'GET', $target, '', $now );
	}

	/**
	 * Logs in a new user with a role.
	 *
	 * @param string $role The role.
	 * @return void
	 */
	private function log_in_as( string $role ): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
	}

	/**
	 * The error code and status of a response.
	 *
	 * @param WP_REST_Response $response The response.
	 * @return array{int, mixed, mixed} Status, error code and data.signature.
	 */
	private static function refusal( WP_REST_Response $response ): array {
		$data = (array) $response->get_data();
		return array( $response->get_status(), $data['code'] ?? null, $data['data']['signature'] ?? null );
	}

	/**
	 * The route is there, for GET only.
	 */
	public function test_registers_the_route(): void {
		$routes = rest_get_server()->get_routes();

		$this->assertArrayHasKey( '/wpdoctor/v1/redirects', $routes );
		$this->assertSame( array( 'GET' => true ), $routes['/wpdoctor/v1/redirects'][0]['methods'] );
	}

	/**
	 * An administrator gets the payload, with its ETag, and no cache may keep it.
	 */
	public function test_answers_an_administrator_with_the_payload(): void {
		RedirectionTable::insert( array( 'id' => 5 ) );
		$this->log_in_as( 'administrator' );

		$response = self::get();
		$payload  = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertIsArray( $payload );
		$this->assertSame( array( 'schema', 'version', 'generatedAt', 'rules', 'skipped' ), array_keys( $payload ) );
		$this->assertSame( 1, $payload['schema'] );
		$this->assertSame( array( 5 ), array_column( $payload['rules'], 'id' ) );
		$this->assertSame( RulesPayload::version( $payload['rules'] ), $payload['version'] );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $payload['generatedAt'] );
		$this->assertSame( '"' . $payload['version'] . '"', $response->get_headers()['ETag'] );
		$this->assertSame( 'no-store', $response->get_headers()['Cache-Control'] );
	}

	/**
	 * A frontend that has the current version gets 304 and no body; one with an older version,
	 * the payload.
	 */
	public function test_answers_304_to_the_current_etag(): void {
		RedirectionTable::insert( array( 'id' => 5 ) );
		$this->log_in_as( 'administrator' );
		$etag = self::get()->get_headers()['ETag'];

		foreach ( array( $etag, 'W/' . $etag, '"old", ' . $etag, '*' ) as $if_none_match ) {
			$response = self::get( array( 'If-None-Match' => $if_none_match ) );
			$this->assertSame( 304, $response->get_status(), $if_none_match );
			$this->assertNull( $response->get_data(), $if_none_match );
			$this->assertSame( $etag, $response->get_headers()['ETag'], $if_none_match );
		}

		$this->assertSame( 200, self::get( array( 'If-None-Match' => '"' . RulesPayload::version( array() ) . '"' ) )->get_status() );

		// A changed rule changes the version, so the old ETag gets the payload again.
		RedirectionTable::insert( array( 'id' => 6 ) );
		$this->assertSame( 200, self::get( array( 'If-None-Match' => $etag ) )->get_status() );
	}

	/**
	 * A request signed with the site's secret gets the payload, signed for the target as sent:
	 * with plain permalinks, the query string.
	 */
	public function test_answers_a_signed_request(): void {
		update_option( Secret::OPTION, self::SECRET );

		$this->assertSame( 200, self::get( self::signed( time() ) )->get_status() );

		$plain = '/?rest_route=%2Fwpdoctor%2Fv1%2Fredirects';
		$this->assertSame( 200, self::get( self::signed( time(), self::SECRET, $plain ), $plain )->get_status() );
	}

	/**
	 * Without a signature or credentials: 401.
	 */
	public function test_refuses_an_anonymous_request_with_401(): void {
		$this->assertSame( array( 401, 'rest_forbidden', null ), self::refusal( self::get() ) );
	}

	/**
	 * A user who can't manage options: 403.
	 */
	public function test_refuses_other_users_with_403(): void {
		$this->log_in_as( 'editor' );

		$this->assertSame( array( 403, 'rest_forbidden', null ), self::refusal( self::get() ) );
	}

	/**
	 * A signature that fails says why, as the contract names it: a wrong secret or another target
	 * is bad-signature, a timestamp out of the window is clock skew, a lone header malformed.
	 */
	public function test_refuses_bad_signatures_with_the_reason(): void {
		update_option( Secret::OPTION, self::SECRET );
		$now     = time();
		$invalid = static fn( string $result ): array => array( 401, 'wpdoctor_signature_invalid', $result );

		$this->assertSame( $invalid( 'bad-signature' ), self::refusal( self::get( self::signed( $now, 'contract-other-secret-fedcba9876543210' ) ) ) );
		$this->assertSame( $invalid( 'bad-signature' ), self::refusal( self::get( self::signed( $now ), '/blog' . self::TARGET ) ) );
		$this->assertSame( $invalid( 'expired' ), self::refusal( self::get( self::signed( $now - Signer::WINDOW - 60 ) ) ) );
		$this->assertSame( $invalid( 'future' ), self::refusal( self::get( self::signed( $now + Signer::WINDOW + 60 ) ) ) );
		$this->assertSame( $invalid( 'malformed' ), self::refusal( self::get( array( Signer::TIMESTAMP_HEADER => (string) $now ) ) ) );
	}

	/**
	 * A signed request to a site without a usable secret: 401, saying so.
	 */
	public function test_refuses_signatures_without_a_secret(): void {
		update_option( Secret::OPTION, 'too-short' );

		$this->assertSame( array( 401, 'wpdoctor_no_secret', null ), self::refusal( self::get( self::signed( time() ) ) ) );
	}

	/**
	 * An administrator is let in whatever the signature headers say.
	 */
	public function test_an_administrator_needs_no_signature(): void {
		$this->log_in_as( 'administrator' );

		$this->assertSame( 200, self::get( array( Signer::SIGNATURE_HEADER => 'sha256=0' ) )->get_status() );
	}

	/**
	 * With Redirection inactive, the frontends get no rules, as WordPress applies none.
	 */
	public function test_answers_no_rules_while_redirection_is_inactive(): void {
		RedirectionTable::insert( array() );
		$endpoint = new RulesEndpoint( static fn(): RuleRows => ( new RuleSource( RedirectionTable::database(), false ) )->read() );

		$response = $endpoint->respond( new WP_REST_Request( 'GET', RulesEndpoint::ROUTE ) );

		$this->assertInstanceOf( WP_REST_Response::class, $response );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array(), $response->get_data()['rules'] ?? null );
		$this->assertSame( 0, $response->get_data()['skipped']['total'] ?? null );
	}

	/**
	 * When the table can't be read: 503, so the frontends keep the rules they have.
	 */
	public function test_answers_503_when_the_rules_cant_be_read(): void {
		$endpoint = new RulesEndpoint( static fn(): RuleRows => new RuleRows( SourceState::QueryFailed ) );

		$response = $endpoint->respond( new WP_REST_Request( 'GET', RulesEndpoint::ROUTE ) );

		$this->assertWPError( $response );
		$this->assertSame( 'wpdoctor_rules_unavailable', $response->get_error_code() );
		$this->assertSame( array( 'status' => 503 ), $response->get_error_data() );
	}

	/**
	 * The rows of tests/contract/payload.json give exactly its payload, at its time. Redirection
	 * itself resolves the served rows' flags as the payload says.
	 */
	public function test_answers_the_contracts_example_payload(): void {
		$example = ContractData::read( 'payload.json' );
		update_option( RuleSource::OPTIONS, $example['redirection']['options'] );
		foreach ( $example['redirection']['items'] as $item ) {
			RedirectionTable::insert( $item );
		}
		$endpoint = new RulesEndpoint( null, null, static fn(): int => 1798761600 );

		$response = $endpoint->respond( new WP_REST_Request( 'GET', RulesEndpoint::ROUTE ) );

		$this->assertInstanceOf( WP_REST_Response::class, $response );
		$this->assertSame( $example['payload'], $response->get_data() );

		\Red_Options::reset();
		$items = array_column( $example['redirection']['items'], null, 'id' );
		foreach ( $example['payload']['rules'] as $rule ) {
			$flags = ( new Red_Item( (object) $items[ $rule['id'] ] ) )->source_flags;
			$this->assertNotNull( $flags );
			$this->assertSame(
				array( $rule['query'], $rule['ignoreCase'], $rule['ignoreTrailing'], $rule['regex'] ),
				array_values( $flags->get_json() ),
				"rule {$rule['id']}"
			);
		}
		\Red_Options::reset();
	}

	/**
	 * The corpus's rules, stored in Redirection's table, come out as rules.json records them,
	 * less the rules with an empty target that aren't regexes, which are counted as skipped.
	 */
	public function test_serves_the_corpus_as_rules_json_records_it(): void {
		$corpus = ContractData::read( 'corpus.json' );
		foreach ( $corpus['sets'] as $set ) {
			foreach ( $set['rules'] as $r => $rule ) {
				$row          = ContractData::corpus_row( $rule, $r );
				$row['regex'] = $row['regex'] ? 1 : 0;
				RedirectionTable::insert( $row );
			}
		}
		$expected = array();
		foreach ( ContractData::read( 'rules.json' )['sets'] as $set ) {
			foreach ( $set['rules'] as $rule ) {
				if ( '' !== $rule['target'] || $rule['regex'] ) {
					$expected[ $rule['id'] ] = $rule;
				}
			}
		}
		ksort( $expected );

		$response = ( new RulesEndpoint() )->respond( new WP_REST_Request( 'GET', RulesEndpoint::ROUTE ) );
		$this->assertInstanceOf( WP_REST_Response::class, $response );
		$payload = $response->get_data();
		$served  = array_column( $payload['rules'], null, 'id' );
		ksort( $served );

		$differences = array();
		foreach ( $expected + $served as $id => $rule ) {
			if ( ( $served[ $id ] ?? null ) !== ( $expected[ $id ] ?? null ) ) {
				$differences[] = "rule {$id}: served " . wp_json_encode( $served[ $id ] ?? null ) . ', rules.json ' . wp_json_encode( $expected[ $id ] ?? null );
			}
		}
		$this->assertSame( array(), $differences );
		$this->assertCount( 555, $served );
		$this->assertSame(
			array(
				'total'    => 16,
				'byReason' => array_merge( array_fill_keys( FlagResolver::SKIP_REASONS, 0 ), array( 'empty-target' => 16 ) ),
			),
			$payload['skipped']
		);
	}
}

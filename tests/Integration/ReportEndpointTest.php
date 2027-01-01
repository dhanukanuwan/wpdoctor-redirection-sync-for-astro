<?php
/**
 * Integration tests: the report endpoint.
 *
 * @package WPDoctor\RedirectionSync
 */

namespace WPDoctor\RedirectionSync\Tests\Integration;

use WP;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;
use WPDoctor\RedirectionSync\Core\FrontendUrls;
use WPDoctor\RedirectionSync\Core\Secret;
use WPDoctor\RedirectionSync\Core\Signer;
use WPDoctor\RedirectionSync\Redirects\NotifyResult;
use WPDoctor\RedirectionSync\Redirects\ReportEndpoint;
use WPDoctor\RedirectionSync\Redirects\RetryQueue;
use WPDoctor\RedirectionSync\Redirects\StatusStore;

/**
 * POST /wp-json/wpdoctor/v1/redirects/report takes each report of tests/contract/notify.json for
 * the last notify sent to a frontend, once, and answers as the contract's report answers say: a
 * report of success cancels the retry, a stale report changes nothing, and only a signed request
 * is taken, whoever is logged in.
 */
final class ReportEndpointTest extends WP_UnitTestCase {

	/**
	 * The route, as WordPress's router gives it.
	 */
	private const ROUTE = '/wpdoctor/v1/redirects/report';

	/**
	 * A frontend.
	 */
	private const FRONTEND = 'https://www.example.com';

	/**
	 * The $_SERVER keys the tests set.
	 */
	private const SERVER_KEYS = array( 'REQUEST_METHOD', 'REQUEST_URI', 'HTTP_X_WPDOCTOR_TIMESTAMP', 'HTTP_X_WPDOCTOR_SIGNATURE' );

	/**
	 * The $_SERVER values before each test, null for a key that wasn't set.
	 *
	 * @var array<string, mixed>
	 */
	private array $server = array();

	/**
	 * The router's query variables before each test.
	 *
	 * @var array<string, mixed>
	 */
	private array $query_vars = array();

	/**
	 * The contract's notify example.
	 *
	 * @var array<string, mixed>
	 */
	private array $example = array();

	/**
	 * Keeps what the tests change, and sets the contract's secret and a frontend.
	 */
	public function set_up(): void {
		parent::set_up();
		foreach ( self::SERVER_KEYS as $key ) {
			$this->server[ $key ] = $_SERVER[ $key ] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Kept to be put back, unchanged.
		}
		$this->query_vars = $GLOBALS['wp'] instanceof WP ? $GLOBALS['wp']->query_vars : array();
		$this->example    = ContractData::read( 'notify.json' );
		update_option( Secret::OPTION, $this->example['secret'] );
		update_option( FrontendUrls::OPTION, array( self::FRONTEND ) );
		_set_cron_array( array() );
	}

	/**
	 * Puts back what the tests changed.
	 */
	public function tear_down(): void {
		remove_filter( 'rest_authentication_errors', array( self::class, 'lock' ) );
		foreach ( $this->server as $key => $value ) {
			if ( null === $value ) {
				unset( $_SERVER[ $key ] );
			} else {
				$_SERVER[ $key ] = $value; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Put back as it was.
			}
		}
		if ( $GLOBALS['wp'] instanceof WP ) {
			$GLOBALS['wp']->query_vars = $this->query_vars;
		}
		parent::tear_down();
	}

	/**
	 * An endpoint at the contract's time.
	 *
	 * @return ReportEndpoint
	 */
	private function endpoint(): ReportEndpoint {
		return new ReportEndpoint( new StatusStore(), clock: fn(): int => $this->example['now'] );
	}

	/**
	 * The frontend waiting for the report of a notify, with its retry scheduled as the notifier
	 * schedules it.
	 *
	 * @param string $id The notify's ID.
	 * @return void
	 */
	private function waiting( string $id ): void {
		( new StatusStore() )->put( self::FRONTEND, NotifyResult::pending(), $this->example['now'] - 1, 3, 0, $id );
		( new RetryQueue() )->schedule( self::FRONTEND, 1, $this->example['now'] - 1 );
	}

	/**
	 * One of the contract's reports, by name.
	 *
	 * @param string $name The report's name.
	 * @return array<string, mixed>
	 */
	private function contract_report( string $name ): array {
		foreach ( $this->example['report']['requests'] as $request ) {
			if ( $name === $request['name'] ) {
				return $request;
			}
		}
		$this->fail( "notify.json has no report named {$name}." );
	}

	/**
	 * One of the contract's answers to a report, by name.
	 *
	 * @param string $name The answer's name.
	 * @return array<string, mixed>
	 */
	private function contract_answer( string $name ): array {
		foreach ( $this->example['report']['answers'] as $answer ) {
			if ( $name === $answer['name'] ) {
				return $answer;
			}
		}
		$this->fail( "notify.json has no answer to a report named {$name}." );
	}

	/**
	 * Sends a request to the endpoint as the REST server would, after the router took it from a
	 * request at $path: the permission check, then the callback.
	 *
	 * @param string                $path    The request target, as the server reports it.
	 * @param array<string, string> $headers The headers.
	 * @param string                $body    The body.
	 * @return WP_REST_Response|WP_Error
	 */
	private function send( string $path, array $headers, string $body ): WP_REST_Response|WP_Error {
		$_SERVER['REQUEST_URI'] = wp_slash( $path );
		$request                = new WP_REST_Request( 'POST', self::ROUTE );
		$request->set_headers( $headers );
		$request->set_body( $body );
		$endpoint = $this->endpoint();
		$allowed  = $endpoint->permission( $request );
		return true === $allowed ? $endpoint->respond( $request ) : $allowed;
	}

	/**
	 * Sends one of the contract's reports as it is written.
	 *
	 * @param string $name The report's name.
	 * @return WP_REST_Response|WP_Error
	 */
	private function send_contract_report( string $name ): WP_REST_Response|WP_Error {
		$report = $this->contract_report( $name );
		return $this->send( $report['path'], $report['headers'], $report['body'] );
	}

	/**
	 * Sends a report body, signed with the contract's secret at its time.
	 *
	 * @param string      $body   The body.
	 * @param string|null $secret The secret to sign with. Default: the contract's.
	 * @return WP_REST_Response|WP_Error
	 */
	private function send_signed( string $body, ?string $secret = null ): WP_REST_Response|WP_Error {
		$path    = '/wp-json' . self::ROUTE;
		$headers = ( new Signer( $secret ?? $this->example['secret'] ) )->headers( 'POST', $path, $body, $this->example['now'] );
		return $this->send( $path, $headers, $body );
	}

	/**
	 * The status and the REST error code of an answer.
	 *
	 * @param WP_REST_Response|WP_Error $answer The answer.
	 * @return array{int, string|null}
	 */
	private static function answered( WP_REST_Response|WP_Error $answer ): array {
		if ( $answer instanceof WP_Error ) {
			$data = (array) $answer->get_error_data();
			return array( (int) ( $data['status'] ?? 0 ), (string) $answer->get_error_code() );
		}
		return array( $answer->get_status(), null );
	}

	/**
	 * The route is there, for POST only.
	 */
	public function test_registers_the_route(): void {
		$routes = rest_get_server()->get_routes();

		$this->assertArrayHasKey( self::ROUTE, $routes );
		$this->assertSame( array( 'POST' => true ), $routes[ self::ROUTE ][0]['methods'] );
	}

	/**
	 * Each of the contract's reports, for the notify the frontend waits on, is recorded as its
	 * result and answered as recorded; a report of success cancels the retry, one of a failure
	 * keeps it.
	 */
	public function test_each_contract_report_is_recorded(): void {
		$expected = array(
			'synced'    => NotifyResult::OK,
			'unchanged' => NotifyResult::OK,
			'wordpress' => NotifyResult::WORDPRESS_FAILED,
			'storage'   => NotifyResult::STORAGE_FAILED,
		);
		$recorded = $this->contract_answer( 'recorded' );
		foreach ( $expected as $name => $result ) {
			$this->waiting( $this->example['id'] );

			$answer = $this->send_contract_report( $name );

			$this->assertInstanceOf( WP_REST_Response::class, $answer, $name );
			$this->assertSame( $recorded['status'], $answer->get_status(), $name );
			$this->assertSame( $recorded['body'], $answer->get_data(), $name );
			$status = ( new StatusStore() )->get( self::FRONTEND );
			$this->assertNotNull( $status, $name );
			$this->assertSame( $result, $status['result']->result, $name );
			$this->assertSame( $this->example['now'], $status['time'], $name );
			$this->assertSame( 3, $status['skipped'], $name );
			$this->assertSame( $this->example['id'], $status['id'], $name );
			$body = json_decode( $this->contract_report( $name )['body'], true );
			if ( NotifyResult::OK === $result ) {
				$this->assertSame( $body['count'], $status['result']->count, $name );
				$this->assertSame( $body['trailingSlash']['unreachable'], $status['result']->unreachable, $name );
				$this->assertNull( ( new RetryQueue() )->next( self::FRONTEND ), $name );
			} else {
				$this->assertSame( $body['message'], $status['result']->error, $name );
				$this->assertNotNull( ( new RetryQueue() )->next( self::FRONTEND ), $name );
			}
		}
	}

	/**
	 * The same report again gets the same answer, and changes nothing.
	 */
	public function test_a_report_sent_again_changes_nothing(): void {
		$this->waiting( $this->example['id'] );
		$this->send_contract_report( 'storage' );
		$before = ( new StatusStore() )->get( self::FRONTEND );

		$again = $this->send_contract_report( 'synced' );

		$answer = $this->contract_answer( 'again' );
		$this->assertInstanceOf( WP_REST_Response::class, $again );
		$this->assertSame( array( $answer['status'], $answer['body'] ), array( $again->get_status(), $again->get_data() ) );
		$this->assertEquals( $before, ( new StatusStore() )->get( self::FRONTEND ) );
		$this->assertNotNull( ( new RetryQueue() )->next( self::FRONTEND ), 'The first report, a failure, still stands.' );
	}

	/**
	 * A report for a notify that a newer one replaced, or that was never sent, is stale, and
	 * changes nothing.
	 */
	public function test_a_report_for_another_notify_is_stale(): void {
		$this->waiting( str_repeat( 'b', 32 ) );
		$before = ( new StatusStore() )->get( self::FRONTEND );

		$answer = $this->send_contract_report( 'synced' );

		$stale = $this->contract_answer( 'stale' );
		$this->assertSame( array( $stale['status'], $stale['code'] ), self::answered( $answer ) );
		$this->assertEquals( $before, ( new StatusStore() )->get( self::FRONTEND ) );
		$this->assertNotNull( ( new RetryQueue() )->next( self::FRONTEND ) );
	}

	/**
	 * A body that isn't a report is refused, signed or not, and changes nothing.
	 */
	public function test_a_body_that_isnt_a_report_is_refused(): void {
		$this->waiting( $this->example['id'] );
		$id      = $this->example['id'];
		$invalid = $this->contract_answer( 'invalid' );
		$bodies  = array(
			'',
			'not json',
			'[]',
			'{"error":"storage","message":"Full."}',
			'{"id":"' . strtoupper( $id ) . '","error":"storage","message":"Full."}',
			'{"id":7,"error":"storage","message":"Full."}',
			'{"id":"' . $id . '","error":"signature","message":"No."}',
			'{"id":"' . $id . '","error":"storage","message":"Full.","status":502}',
			'{"id":"' . $id . '","error":"storage"}',
			'{"id":"' . $id . '","version":"' . str_repeat( 'a', 64 ) . '","count":1}',
			'{"id":"' . $id . '"}',
		);
		foreach ( $bodies as $body ) {
			$this->assertSame( array( $invalid['status'], $invalid['code'] ), self::answered( $this->send_signed( $body ) ), $body );
		}
		$this->assertSame( NotifyResult::PENDING, ( new StatusStore() )->get( self::FRONTEND )['result']->result ?? null );
	}

	/**
	 * Only a valid signature is taken: not a logged-in administrator without one, not another
	 * secret, and nothing at all when the site has no secret.
	 */
	public function test_only_a_signed_request_may_report(): void {
		$this->waiting( $this->example['id'] );
		$report = $this->contract_report( 'synced' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$unsigned = $this->contract_answer( 'unsigned' );
		$this->assertSame( array( $unsigned['status'], $unsigned['code'] ), self::answered( $this->send( $report['path'], array(), $report['body'] ) ) );

		$refused = $this->send_signed( $report['body'], 'another-secret-0123456789abcdef-0123456789' );
		$bad     = $this->contract_answer( 'signature' );
		$this->assertSame( array( $bad['status'], $bad['code'] ), self::answered( $refused ) );
		$this->assertInstanceOf( WP_Error::class, $refused );
		$this->assertSame( 'bad-signature', ( (array) $refused->get_error_data() )['signature'] ?? null );

		$changed = $this->send( $report['path'], $report['headers'], str_replace( '"changed":true', '"changed":false', $report['body'] ) );
		$this->assertSame( array( 401, 'wpdoctor_signature_invalid' ), self::answered( $changed ) );

		delete_option( Secret::OPTION );
		$none = $this->contract_answer( 'no-secret' );
		$this->assertSame( array( $none['status'], $none['code'] ), self::answered( $this->send_contract_report( 'synced' ) ) );

		$this->assertSame( NotifyResult::PENDING, ( new StatusStore() )->get( self::FRONTEND )['result']->result ?? null, 'Nothing was recorded.' );
	}

	/**
	 * Through the REST server, signed now, as a frontend sends it.
	 */
	public function test_a_report_through_the_rest_server(): void {
		$this->waiting( $this->example['id'] );
		$body    = json_decode( $this->contract_report( 'unchanged' )['body'], true );
		$json    = (string) wp_json_encode( $body );
		$path    = '/wp-json' . self::ROUTE;
		$headers = ( new Signer( $this->example['secret'] ) )->headers( 'POST', $path, $json, time() );

		$_SERVER['REQUEST_URI'] = $path;
		$request                = new WP_REST_Request( 'POST', self::ROUTE );
		$request->set_headers( $headers );
		$request->set_body( $json );
		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'recorded' => true ), $response->get_data() );
		$this->assertSame( NotifyResult::OK, ( new StatusStore() )->get( self::FRONTEND )['result']->result ?? null );
	}

	/**
	 * The REST API handbook's lock: anyone not logged in is refused, unless something before has
	 * decided.
	 *
	 * @param mixed $result What came before.
	 * @return mixed
	 */
	public static function lock( mixed $result ): mixed {
		if ( true === $result || is_wp_error( $result ) ) {
			return $result;
		}
		return is_user_logged_in() ? $result : new WP_Error( 'rest_not_logged_in', 'You are not currently logged in.', array( 'status' => 401 ) );
	}

	/**
	 * On a site that lets only logged-in users into its REST API, a signed report gets past the
	 * lock; a report with a signature that fails is refused with why, even for an administrator.
	 */
	public function test_a_signed_report_gets_past_a_rest_lock(): void {
		add_filter( 'rest_authentication_errors', array( self::class, 'lock' ) );
		$path = '/wp-json' . self::ROUTE;
		$auth = static function ( array $headers ) use ( $path ): mixed {
			$_SERVER['REQUEST_METHOD'] = 'POST';
			$_SERVER['REQUEST_URI']    = wp_slash( $path );
			unset( $_SERVER['HTTP_X_WPDOCTOR_TIMESTAMP'], $_SERVER['HTTP_X_WPDOCTOR_SIGNATURE'] );
			foreach ( $headers as $name => $value ) {
				$_SERVER[ 'HTTP_' . strtoupper( str_replace( '-', '_', $name ) ) ] = wp_slash( $value );
			}
			$GLOBALS['wp']->query_vars['rest_route'] = self::ROUTE;
			return rest_get_server()->check_authentication();
		};

		// The check reads the raw body from php://input, which is empty in the test suite, so the
		// requests here sign an empty body.
		$signer = new Signer( $this->example['secret'] );
		$this->assertTrue( $auth( $signer->headers( 'POST', $path, '', time() ) ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$refused = $auth( ( new Signer( 'another-secret-0123456789abcdef-0123456789' ) )->headers( 'POST', $path, '', time() ) );
		$this->assertInstanceOf( WP_Error::class, $refused );
		$this->assertSame( 'wpdoctor_signature_invalid', $refused->get_error_code() );

		wp_set_current_user( 0 );
		$locked = $auth( array() );
		$this->assertInstanceOf( WP_Error::class, $locked );
		$this->assertSame( 'rest_not_logged_in', $locked->get_error_code() );
	}
}

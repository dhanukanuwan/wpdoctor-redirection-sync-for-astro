<?php
/**
 * Integration tests: the rules endpoint on a site that lets only logged-in users into its REST API.
 *
 * @package WPDoctor\AstroHeadlessBridge
 */

namespace WPDoctor\AstroHeadlessBridge\Tests\Integration;

use WP;
use WP_Error;
use WP_REST_Request;
use WP_UnitTestCase;
use WPDoctor\AstroHeadlessBridge\Core\Secret;
use WPDoctor\AstroHeadlessBridge\Core\Signer;
use WPDoctor\AstroHeadlessBridge\Redirects\RulesEndpoint;

/**
 * A signed request to the rules route authenticates on rest_authentication_errors, so it gets past
 * a lock like the REST API handbook's, which refuses anyone not logged in unless something before
 * it has authenticated the request. Nothing else gets past the lock.
 *
 * The tests set up the request as a web server and WordPress's router would ($_SERVER and the
 * `rest_route` query variable), then run the REST server's authentication check, which is what
 * WP_REST_Server::serve_request() does before it dispatches.
 */
final class RestLockTest extends WP_UnitTestCase {

	/**
	 * The route, as WordPress's router gives it.
	 */
	private const ROUTE = '/wpdoctor/v1/redirects';

	/**
	 * The route's path as a client requests it, with pretty permalinks.
	 */
	private const TARGET = '/wp-json/wpdoctor/v1/redirects';

	/**
	 * A secret long enough to sign with.
	 */
	private const SECRET = 'contract-test-secret-0123456789abcdef';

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
	 * The endpoint under test, its hooks added.
	 *
	 * @var RulesEndpoint
	 */
	private RulesEndpoint $endpoint;

	/**
	 * Keeps what the tests change, sets the secret and adds the endpoint's hooks.
	 */
	public function set_up(): void {
		parent::set_up();
		foreach ( self::SERVER_KEYS as $key ) {
			$this->server[ $key ] = $_SERVER[ $key ] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Kept to be put back, unchanged.
		}
		$this->query_vars = $GLOBALS['wp'] instanceof WP ? $GLOBALS['wp']->query_vars : array();
		update_option( Secret::OPTION, self::SECRET );
		$this->endpoint = new RulesEndpoint();
		$this->endpoint->register();
	}

	/**
	 * Puts back what the tests changed and removes the hooks.
	 */
	public function tear_down(): void {
		remove_filter( 'rest_authentication_errors', array( $this->endpoint, 'authenticate' ), RulesEndpoint::AUTHENTICATION_PRIORITY );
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
	 * The REST API handbook's example: anyone not logged in is refused, unless something before
	 * has decided.
	 *
	 * @param mixed $result What came before.
	 * @return mixed
	 */
	public static function lock( mixed $result ): mixed {
		if ( true === $result || is_wp_error( $result ) ) {
			return $result;
		}
		if ( ! is_user_logged_in() ) {
			return new WP_Error( 'rest_not_logged_in', 'You are not currently logged in.', array( 'status' => 401 ) );
		}
		return $result;
	}

	/**
	 * Locks the site's REST API to logged-in users.
	 */
	private static function lock_the_site(): void {
		add_filter( 'rest_authentication_errors', array( self::class, 'lock' ) );
	}

	/**
	 * Sets up a GET as the web server and router would give it, then runs the REST server's
	 * authentication check.
	 *
	 * @param array<string, string> $headers The signature headers, by name.
	 * @param string                $route   The route the router took from the URL.
	 * @param string                $target  The request target the server reports.
	 * @return mixed What the check decided: null, true or a WP_Error.
	 */
	private static function authenticate( array $headers = array(), string $route = self::ROUTE, string $target = self::TARGET ): mixed {
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_SERVER['REQUEST_URI']    = wp_slash( $target );
		unset( $_SERVER['HTTP_X_WPDOCTOR_TIMESTAMP'], $_SERVER['HTTP_X_WPDOCTOR_SIGNATURE'] );
		foreach ( $headers as $name => $value ) {
			$_SERVER[ 'HTTP_' . strtoupper( str_replace( '-', '_', $name ) ) ] = wp_slash( $value );
		}
		$GLOBALS['wp']->query_vars['rest_route'] = $route;
		return rest_get_server()->check_authentication();
	}

	/**
	 * Signature headers for a GET of a target.
	 *
	 * @param string   $target The request target to sign.
	 * @param string   $secret The secret to sign with.
	 * @param int|null $now    The time of signing; now by default.
	 * @return array<string, string>
	 */
	private static function signed( string $target = self::TARGET, string $secret = self::SECRET, ?int $now = null ): array {
		return ( new Signer( $secret ) )->headers( 'GET', $target, '', $now ?? time() );
	}

	/**
	 * The error code, status and data.signature of a refusal.
	 *
	 * @param mixed $result What the check decided.
	 * @return array{mixed, mixed, mixed}
	 */
	private static function refusal( mixed $result ): array {
		if ( ! $result instanceof WP_Error ) {
			return array( $result, null, null );
		}
		$data = (array) $result->get_error_data();
		return array( $result->get_error_code(), $data['status'] ?? null, $data['signature'] ?? null );
	}

	/**
	 * The check is added first on rest_authentication_errors, by register().
	 */
	public function test_registers_the_check_first(): void {
		$this->assertSame( RulesEndpoint::AUTHENTICATION_PRIORITY, has_filter( 'rest_authentication_errors', array( $this->endpoint, 'authenticate' ) ) );
		$this->assertSame( PHP_INT_MIN, RulesEndpoint::AUTHENTICATION_PRIORITY );
	}

	/**
	 * A signed request gets past the lock, and the route then answers it with the rules.
	 */
	public function test_a_signed_request_gets_past_the_lock(): void {
		self::lock_the_site();

		$this->assertTrue( self::authenticate( self::signed() ) );

		$request = new WP_REST_Request( 'GET', self::ROUTE );
		$request->set_headers( self::signed() );
		$this->assertSame( 200, rest_get_server()->dispatch( $request )->get_status() );
		$this->assertFalse( is_user_logged_in() );
	}

	/**
	 * With plain permalinks (`?rest_route=`), a trailing slash or other letter case, the route is
	 * still the one WordPress serves, and the signature covers the target as sent.
	 */
	public function test_knows_the_route_however_it_is_written(): void {
		self::lock_the_site();

		$plain = '/?rest_route=%2Fwpdoctor%2Fv1%2Fredirects';
		$this->assertTrue( self::authenticate( self::signed( $plain ), self::ROUTE, $plain ) );
		$this->assertTrue( self::authenticate( self::signed( self::TARGET . '/' ), self::ROUTE . '/', self::TARGET . '/' ) );
		$this->assertTrue( self::authenticate( self::signed( '/wp-json/WPDoctor/v1/Redirects' ), '/WPDoctor/v1/Redirects', '/wp-json/WPDoctor/v1/Redirects' ) );
	}

	/**
	 * The lock still refuses everything else: no signature, and a signed request to any other
	 * route.
	 */
	public function test_the_lock_refuses_everything_else(): void {
		self::lock_the_site();
		$not_logged_in = array( 'rest_not_logged_in', 401, null );

		$this->assertSame( $not_logged_in, self::refusal( self::authenticate() ) );
		$this->assertSame( $not_logged_in, self::refusal( self::authenticate( self::signed( '/wp-json/wp/v2/users' ), '/wp/v2/users', '/wp-json/wp/v2/users' ) ) );
		$this->assertSame( $not_logged_in, self::refusal( self::authenticate( self::signed( '/wp-json/wpdoctor/v1/redirects/x' ), self::ROUTE . '/x', '/wp-json/wpdoctor/v1/redirects/x' ) ) );
	}

	/**
	 * A signature that fails says why, past the lock, as the route itself would.
	 */
	public function test_a_failed_signature_says_why(): void {
		self::lock_the_site();
		$invalid = static fn( string $why ): array => array( 'wpdoctor_signature_invalid', 401, $why );

		$this->assertSame( $invalid( 'bad-signature' ), self::refusal( self::authenticate( self::signed( self::TARGET, 'contract-other-secret-fedcba9876543210' ) ) ) );
		$this->assertSame( $invalid( 'expired' ), self::refusal( self::authenticate( self::signed( self::TARGET, self::SECRET, time() - Signer::WINDOW - 60 ) ) ) );
		$this->assertSame( $invalid( 'malformed' ), self::refusal( self::authenticate( array( Signer::TIMESTAMP_HEADER => (string) time() ) ) ) );

		update_option( Secret::OPTION, 'too-short' );
		$this->assertSame( array( 'wpdoctor_no_secret', 401, null ), self::refusal( self::authenticate( self::signed() ) ) );
	}

	/**
	 * A user who can manage options is left to the permission check, which lets them in whatever
	 * the signature headers say.
	 */
	public function test_leaves_an_administrator_to_the_permission_check(): void {
		self::lock_the_site();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->assertNull( self::authenticate( array( Signer::SIGNATURE_HEADER => 'sha256=0' ) ) );
	}

	/**
	 * What an earlier check decided stays: a refusal, or another method's authentication.
	 */
	public function test_keeps_an_earlier_decision(): void {
		self::authenticate( self::signed() );
		$earlier = new WP_Error( 'blocked', 'Blocked.', array( 'status' => 403 ) );

		$this->assertSame( $earlier, $this->endpoint->authenticate( $earlier ) );
		$this->assertTrue( $this->endpoint->authenticate( true ) );
	}

	/**
	 * On a site without a lock, the check leaves an unsigned request and a request to another
	 * route undecided, for WordPress's own checks after it, and authenticates a signed one.
	 */
	public function test_changes_nothing_else_on_an_open_site(): void {
		self::authenticate();
		$this->assertNull( $this->endpoint->authenticate( null ) );

		self::authenticate( self::signed( '/wp-json/wp/v2/posts' ), '/wp/v2/posts', '/wp-json/wp/v2/posts' );
		$this->assertNull( $this->endpoint->authenticate( null ) );

		$this->assertTrue( self::authenticate( self::signed() ) );
	}
}

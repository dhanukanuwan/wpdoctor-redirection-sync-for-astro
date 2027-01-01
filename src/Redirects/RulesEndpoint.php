<?php
/**
 * The REST route the frontends pull the rules from.
 *
 * @package WPDoctor\RedirectionSync
 */

namespace WPDoctor\RedirectionSync\Redirects;

use Closure;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use WPDoctor\RedirectionSync\Core\Secret;

/**
 * `GET /wp-json/wpdoctor/v1/redirects`: the rules payload (RulesPayload), for a request signed
 * with the shared secret or a user who can manage options (with an Application Password, say).
 *
 * - 200 with the payload, `ETag: "<version>"` and `Cache-Control: no-store`, so no cache between
 *   here and the frontend keeps a copy.
 * - 304 when If-None-Match holds the current ETag, without a body.
 * - 401 without a valid signature or credentials. A signature that was checked gives
 *   wpdoctor_signature_invalid, with the contract's result in `data.signature`, so the frontend
 *   can tell clock skew from a wrong secret.
 * - 403 for a logged-in user who can't manage options.
 * - 503 when Redirection's table can't be read: the frontend keeps the rules it has, rather than
 *   being handed none.
 *
 * While Redirection is inactive or its table is missing, the answer is 200 with no rules: the
 * WordPress site applies none either.
 *
 * A site that lets only logged-in users into its REST API still answers a signed request: see
 * authenticate().
 */
final class RulesEndpoint {

	/**
	 * The REST namespace.
	 */
	public const REST_NAMESPACE = 'wpdoctor/v1';

	/**
	 * The route, under the namespace.
	 */
	public const ROUTE = '/redirects';

	/**
	 * The priority of authenticate() on rest_authentication_errors: first, so the signature is
	 * checked before any rule that lets only authenticated requests into the REST API looks at
	 * the request.
	 */
	public const AUTHENTICATION_PRIORITY = PHP_INT_MIN;

	/**
	 * Gives what RuleSource read.
	 *
	 * @var Closure(): RuleRows
	 */
	private readonly Closure $rules;

	/**
	 * Gives the site's secret.
	 *
	 * @var Closure(): Secret
	 */
	private readonly Closure $secret;

	/**
	 * Gives the time, in Unix seconds.
	 *
	 * @var Closure(): int
	 */
	private readonly Closure $clock;

	/**
	 * Sets up the endpoint.
	 *
	 * @param Closure|null $rules  Gives what RuleSource read. Default: the site's rules.
	 * @param Closure|null $secret Gives the shared secret. Default: the site's.
	 * @param Closure|null $clock  Gives the time, in Unix seconds. Default: time().
	 * @phpstan-param (Closure(): RuleRows)|null $rules
	 * @phpstan-param (Closure(): Secret)|null $secret
	 * @phpstan-param (Closure(): int)|null $clock
	 */
	public function __construct( ?Closure $rules = null, ?Closure $secret = null, ?Closure $clock = null ) {
		$this->rules  = $rules ?? static fn(): RuleRows => RuleSource::from_wordpress()->read();
		$this->secret = $secret ?? Secret::from_wordpress( ... );
		$this->clock  = $clock ?? time( ... );
	}

	/**
	 * Adds the hooks that register the route and authenticate its signed requests.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'register_route' ) );
		add_filter( 'rest_authentication_errors', array( $this, 'authenticate' ), self::AUTHENTICATION_PRIORITY );
	}

	/**
	 * Authenticates a signed request to the route. Runs on rest_authentication_errors, the filter
	 * that WordPress's own Application Passwords and cookies report their result through.
	 *
	 * Sites that let only logged-in users into the REST API usually do it on this filter, and let
	 * through a request that something before them has authenticated (`true`), as the REST API
	 * handbook's example does. A valid signature counts as that, so the frontend's request gets
	 * past such a rule, with no user logged in and nothing for the site to configure. A signature
	 * that fails gives the route's own refusal, which says why (clock skew or a wrong secret),
	 * rather than the rule's "not logged in"; for a user who can manage options it is left to the
	 * permission check, which lets them in. Requests to other routes, requests without signature
	 * headers, and requests an earlier check has decided are left as they are.
	 *
	 * A rule that ignores what came before it, or that blocks the REST API outside WordPress (in
	 * the web server, say), still refuses the request: the frontend then reports its 401.
	 *
	 * @param mixed $result Null while nothing has decided, else what an earlier check decided.
	 * @return mixed True for a valid signature, a WP_Error for one that fails, else $result.
	 */
	public function authenticate( mixed $result ): mixed {
		$route = '/' . self::REST_NAMESPACE . self::ROUTE;
		if ( null !== $result || ! SignedRequest::is_requested( $route ) ) {
			return $result;
		}

		$request = SignedRequest::current( $route );
		if ( ! SignedRequest::is_signed( $request ) ) {
			return $result;
		}

		$checked = $this->check_signature( $request );
		if ( is_wp_error( $checked ) && current_user_can( 'manage_options' ) ) {
			return $result;
		}
		return $checked;
	}

	/**
	 * Registers the route. Runs on rest_api_init.
	 *
	 * @return void
	 */
	public function register_route(): void {
		register_rest_route(
			self::REST_NAMESPACE,
			self::ROUTE,
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'respond' ),
				'permission_callback' => array( $this, 'permission' ),
				'args'                => array(),
			)
		);
	}

	/**
	 * Whether the request may read the rules: a user who can manage options, or a valid
	 * signature.
	 *
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function permission( WP_REST_Request $request ): true|WP_Error {
		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}

		if ( SignedRequest::is_signed( $request ) ) {
			return $this->check_signature( $request );
		}

		return new WP_Error(
			'rest_forbidden',
			is_user_logged_in()
				? __( 'Only users who can manage options can read the redirect rules.', 'wpdoctor-redirection-sync-for-astro' )
				: __( 'Sign the request with the shared secret, or authenticate as a user who can manage options.', 'wpdoctor-redirection-sync-for-astro' ),
			array( 'status' => rest_authorization_required_code() )
		);
	}

	/**
	 * The payload, or 304 when the frontend has it already.
	 *
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function respond( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$read = ( $this->rules )();
		if ( SourceState::QueryFailed === $read->state ) {
			return new WP_Error(
				'wpdoctor_rules_unavailable',
				__( 'Redirection\'s rules couldn\'t be read from the database. Keep the rules you have, and try again later.', 'wpdoctor-redirection-sync-for-astro' ),
				array( 'status' => 503 )
			);
		}

		$payload = RulesPayload::build( $read, ( $this->clock )() );
		$headers = array(
			'ETag'          => '"' . $payload['version'] . '"',
			'Cache-Control' => 'no-store',
		);
		if ( self::matches( $request->get_header( 'If-None-Match' ), $headers['ETag'] ) ) {
			return new WP_REST_Response( null, 304, $headers );
		}
		return new WP_REST_Response( $payload, 200, $headers );
	}

	/**
	 * Whether an If-None-Match header holds an ETag: as itself, as a weak tag, or as `*`.
	 *
	 * @param string|null $if_none_match The header, or null when there is none.
	 * @param string      $etag          The current ETag, quoted.
	 * @return bool
	 */
	public static function matches( ?string $if_none_match, string $etag ): bool {
		if ( null === $if_none_match ) {
			return false;
		}
		foreach ( explode( ',', $if_none_match ) as $tag ) {
			$tag = trim( $tag );
			if ( '*' === $tag || $etag === $tag || 'W/' . $etag === $tag ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Checks a request's signature headers with the site's secret.
	 *
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	private function check_signature( WP_REST_Request $request ): true|WP_Error {
		return SignedRequest::check( ( $this->secret )()->signer(), $request, ( $this->clock )() );
	}
}

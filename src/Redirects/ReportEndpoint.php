<?php
/**
 * The REST route a frontend reports a sync to.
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
 * `POST /wp-json/wpdoctor/v1/redirects/report`: after a frontend accepted a notify, it pulls the
 * rules and reports how that went here, as tests/contract/notify.json describes. The body is the
 * notify's `id`, then the result of the sync or its failure. Only a request signed with the
 * shared secret is taken, whoever is logged in.
 *
 * - 200 `{ "recorded": true }` when the ID is the last notify sent to a frontend: its status
 *   becomes what the report says, and a report of success cancels the retry the notify scheduled.
 *   The same report again gets the same answer, and changes nothing.
 * - 409 wpdoctor_report_stale when no frontend's last notify has the ID: a newer one replaced it.
 * - 400 wpdoctor_report_invalid when the body isn't a report.
 * - 401 wpdoctor_signature_invalid, wpdoctor_no_secret or rest_forbidden, as for the rules.
 *
 * A site that lets only logged-in users into its REST API still takes a signed report: see
 * authenticate().
 */
final class ReportEndpoint {

	/**
	 * The route, under RulesEndpoint::REST_NAMESPACE.
	 */
	public const ROUTE = '/redirects/report';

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
	 * @param StatusStore  $status  Each frontend's last result.
	 * @param RetryQueue   $retries The pending retries.
	 * @param Closure|null $secret  Gives the shared secret. Default: the site's.
	 * @param Closure|null $clock   Gives the time, in Unix seconds. Default: time().
	 * @phpstan-param (Closure(): Secret)|null $secret
	 * @phpstan-param (Closure(): int)|null $clock
	 */
	public function __construct(
		private readonly StatusStore $status,
		private readonly RetryQueue $retries = new RetryQueue(),
		?Closure $secret = null,
		?Closure $clock = null,
	) {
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
		add_filter( 'rest_authentication_errors', array( $this, 'authenticate' ), RulesEndpoint::AUTHENTICATION_PRIORITY );
	}

	/**
	 * Authenticates a signed request to the route, as RulesEndpoint::authenticate() does for the
	 * rules: a valid signature counts as authenticated, so a rule that lets only authenticated
	 * requests into the REST API lets it through. A signature that fails gives the route's own
	 * refusal, whoever is logged in, since only a signature is taken here.
	 *
	 * @param mixed $result Null while nothing has decided, else what an earlier check decided.
	 * @return mixed True for a valid signature, a WP_Error for one that fails, else $result.
	 */
	public function authenticate( mixed $result ): mixed {
		$route = '/' . RulesEndpoint::REST_NAMESPACE . self::ROUTE;
		if ( null !== $result || ! SignedRequest::is_requested( $route ) ) {
			return $result;
		}
		$request = SignedRequest::current( $route );
		if ( ! SignedRequest::is_signed( $request ) ) {
			return $result;
		}
		return $this->check_signature( $request );
	}

	/**
	 * Registers the route. Runs on rest_api_init.
	 *
	 * @return void
	 */
	public function register_route(): void {
		register_rest_route(
			RulesEndpoint::REST_NAMESPACE,
			self::ROUTE,
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'respond' ),
				'permission_callback' => array( $this, 'permission' ),
				'args'                => array(),
			)
		);
	}

	/**
	 * Whether the request may report: a valid signature, nothing else.
	 *
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error
	 */
	public function permission( WP_REST_Request $request ): true|WP_Error {
		if ( SignedRequest::is_signed( $request ) ) {
			return $this->check_signature( $request );
		}
		return new WP_Error(
			'rest_forbidden',
			__( 'Only a frontend can report a sync, with a request signed with the shared secret.', 'wpdoctor-redirection-sync-for-astro' ),
			array( 'status' => 401 )
		);
	}

	/**
	 * Records the report.
	 *
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	public function respond( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$report = json_decode( $request->get_body() ?? '', true );
		$id     = is_array( $report ) ? ( $report['id'] ?? null ) : null;
		if ( ! is_array( $report ) || array_is_list( $report ) || ! is_string( $id ) || 1 !== preg_match( NotifyResult::ID_PATTERN, $id ) ) {
			return self::invalid();
		}
		unset( $report['id'] );
		$result = NotifyResult::from_report( $report );
		if ( null === $result ) {
			return self::invalid();
		}

		[ $done, $frontend ] = $this->status->record_report( $id, $result, ( $this->clock )() );
		if ( StatusStore::STALE === $done || null === $frontend ) {
			return new WP_Error(
				'wpdoctor_report_stale',
				__( 'That notify is not the last one sent to any frontend: a newer notify replaced it, and its report is the one that counts.', 'wpdoctor-redirection-sync-for-astro' ),
				array( 'status' => 409 )
			);
		}
		if ( StatusStore::RECORDED === $done && $result->succeeded() ) {
			$this->retries->cancel( $frontend );
		}
		return new WP_REST_Response( array( 'recorded' => true ), 200 );
	}

	/**
	 * The refusal of a body that isn't a report.
	 *
	 * @return WP_Error
	 */
	private static function invalid(): WP_Error {
		return new WP_Error(
			'wpdoctor_report_invalid',
			__( 'The body isn\'t a report: the notify\'s id, then the result of the sync or its error and message.', 'wpdoctor-redirection-sync-for-astro' ),
			array( 'status' => 400 )
		);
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

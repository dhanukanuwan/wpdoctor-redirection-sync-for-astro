<?php
/**
 * Checks the signature of a frontend's request to one of the plugin's REST routes.
 *
 * @package WPDoctor\RedirectionSync
 */

namespace WPDoctor\RedirectionSync\Redirects;

use WP;
use WP_Error;
use WP_REST_Request;
use WP_REST_Server;
use WPDoctor\RedirectionSync\Core\Signer;
use WPDoctor\RedirectionSync\Core\Verification;

/**
 * What the rules endpoint and the report endpoint share: checking a request's signature headers
 * with the site's secret, over the request target as the client sent it, and the refusal that
 * says why one failed (clock skew or a wrong secret), so the frontend can tell them apart.
 */
final class SignedRequest {

	/**
	 * Whether a request carries either signature header.
	 *
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return bool
	 */
	public static function is_signed( WP_REST_Request $request ): bool {
		return null !== $request->get_header( Signer::TIMESTAMP_HEADER ) || null !== $request->get_header( Signer::SIGNATURE_HEADER );
	}

	/**
	 * Checks a request's signature headers.
	 *
	 * @param Signer|null     $signer  The site's signer, or null when it has no usable secret.
	 * @param WP_REST_Request $request The request.
	 * @param int             $now     The time, in Unix seconds.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return true|WP_Error wpdoctor_no_secret or wpdoctor_signature_invalid, both 401, when it fails.
	 */
	public static function check( ?Signer $signer, WP_REST_Request $request, int $now ): true|WP_Error {
		if ( null === $signer ) {
			return new WP_Error(
				'wpdoctor_no_secret',
				__( 'This site has no shared secret to check the signature with. Generate one under Settings → Redirection Sync for Astro, or define WPDOCTOR_SECRET.', 'wpdoctor-redirection-sync-for-astro' ),
				array( 'status' => 401 )
			);
		}

		$result = $signer->verify(
			$request->get_method(),
			self::request_target(),
			$request->get_body() ?? '',
			$request->get_header( Signer::TIMESTAMP_HEADER ),
			$request->get_header( Signer::SIGNATURE_HEADER ),
			$now
		);
		if ( $result->is_valid() ) {
			return true;
		}
		return new WP_Error(
			'wpdoctor_signature_invalid',
			self::refusal( $result ),
			array(
				'status'    => 401,
				'signature' => $result->value,
			)
		);
	}

	/**
	 * Whether the REST API is serving a route: the route WordPress takes from the URL, with
	 * pretty permalinks or `?rest_route=`, matched as WordPress matches routes (without a trailing
	 * slash, ignoring case).
	 *
	 * @param string $route The route, such as `/wpdoctor/v1/redirects`.
	 * @return bool
	 */
	public static function is_requested( string $route ): bool {
		global $wp;
		$requested = $wp instanceof WP ? ( $wp->query_vars['rest_route'] ?? null ) : null;
		return is_string( $requested ) && 0 === strcasecmp( untrailingslashit( $requested ), $route );
	}

	/**
	 * The request being served, as the REST API will dispatch it, for a check that runs before
	 * it does (on rest_authentication_errors).
	 *
	 * @param string $route The route.
	 * @return WP_REST_Request
	 * @phpstan-return WP_REST_Request<array<string, mixed>>
	 */
	public static function current( string $route ): WP_REST_Request {
		// WordPress reads the request from these to build the one it dispatches (WP_REST_Server::serve_request()).
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only compared, never output: the method is part of what is signed.
		$method  = isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] ) ? wp_unslash( $_SERVER['REQUEST_METHOD'] ) : 'GET';
		$request = new WP_REST_Request( $method, $route );
		$request->set_headers( rest_get_server()->get_headers( wp_unslash( $_SERVER ) ) );
		$request->set_body( WP_REST_Server::get_raw_data() );
		return $request;
	}

	/**
	 * The request target as the client sent it: the path, with the query string if any, not
	 * decoded. A WordPress in a subfolder has the subfolder in it.
	 *
	 * @return string An empty string when the server doesn't say.
	 */
	private static function request_target(): string {
		if ( ! isset( $_SERVER['REQUEST_URI'] ) || ! is_string( $_SERVER['REQUEST_URI'] ) ) {
			return '';
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The signature covers the bytes as sent, so they are compared unchanged and never output. wp_unslash() only undoes WordPress's own slashing.
		return wp_unslash( $_SERVER['REQUEST_URI'] );
	}

	/**
	 * Why a signature was refused, in words.
	 *
	 * @param Verification $result The check's result.
	 * @return string
	 */
	private static function refusal( Verification $result ): string {
		return match ( $result ) {
			Verification::Expired, Verification::Future => __( 'The signature is right, but its timestamp is more than 300 seconds from this site\'s clock. Check the clocks of both servers.', 'wpdoctor-redirection-sync-for-astro' ),
			Verification::BadSignature => __( 'The signature doesn\'t match: the frontend and this site have different secrets, or the request changed on the way.', 'wpdoctor-redirection-sync-for-astro' ),
			default                    => __( 'The signature headers are missing or malformed.', 'wpdoctor-redirection-sync-for-astro' ),
		};
	}
}

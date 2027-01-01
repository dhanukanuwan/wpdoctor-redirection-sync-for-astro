<?php
/**
 * Reads a repository's releases from GitHub's API.
 *
 * @package WPDoctor\RedirectionSync
 */

namespace WPDoctor\RedirectionSync\Updater;

use Closure;
use WP_Error;

/**
 * GitHub's REST API, for the two reads the updater makes: a repository's releases, and a file at
 * a tag (the release's readme.txt). Each read either gives its answer or fails with a message
 * for the site's administrators (UpdateCheckFailed).
 *
 * Without a token GitHub allows 60 requests an hour per IP address, which a shared host's sites
 * share. The WPDOCTOR_GITHUB_TOKEN constant, when set, is sent as the token, which raises the
 * limit.
 */
final class GitHub {

	/**
	 * The API's address.
	 */
	public const API = 'https://api.github.com';

	/**
	 * The constant with a token to send.
	 */
	public const TOKEN_CONSTANT = 'WPDOCTOR_GITHUB_TOKEN';

	/**
	 * How long GitHub has to answer, in seconds.
	 */
	public const TIMEOUT = 10;

	/**
	 * How many releases one read lists: GitHub's newest first.
	 */
	public const PER_PAGE = 30;

	/**
	 * The API version the reads are written for.
	 */
	public const API_VERSION = '2022-11-28';

	/**
	 * Gives the token, or '' for none.
	 *
	 * @var Closure(): string
	 */
	private readonly Closure $token;

	/**
	 * Sets up the client.
	 *
	 * @param Closure|null $token Gives the token, or '' for none. Default: the
	 *                            WPDOCTOR_GITHUB_TOKEN constant's value, when it is a string.
	 * @phpstan-param (Closure(): string)|null $token
	 */
	public function __construct( ?Closure $token = null ) {
		$this->token = $token ?? static function (): string {
			$token = defined( self::TOKEN_CONSTANT ) ? constant( self::TOKEN_CONSTANT ) : '';
			return is_string( $token ) ? trim( $token ) : '';
		};
	}

	/**
	 * A repository's releases, as GitHub lists them.
	 *
	 * @param string $repository The repository, `owner/name`.
	 * @return mixed The decoded list.
	 * @throws UpdateCheckFailed When GitHub can't be read.
	 */
	public function releases( string $repository ): mixed {
		$body = $this->get( '/repos/' . $repository . '/releases?per_page=' . self::PER_PAGE, 'application/vnd.github+json', $repository );
		$list = json_decode( $body, true );
		if ( ! is_array( $list ) ) {
			throw new UpdateCheckFailed( esc_html__( 'GitHub answered with something other than a list of releases.', 'wpdoctor-redirection-sync-for-astro' ) );
		}
		return $list;
	}

	/**
	 * A file of a repository at a tag.
	 *
	 * @param string $repository The repository, `owner/name`.
	 * @param string $tag        The tag.
	 * @param string $path       The file's path in the repository.
	 * @return string The file.
	 * @throws UpdateCheckFailed When GitHub can't be read, or the file isn't there.
	 */
	public function file( string $repository, string $tag, string $path ): string {
		return $this->get( '/repos/' . $repository . '/contents/' . $path . '?ref=' . rawurlencode( $tag ), 'application/vnd.github.raw+json', $repository, $path . ' @ ' . $tag );
	}

	/**
	 * Reads one of the API's paths.
	 *
	 * @param string      $path       The path, with its query.
	 * @param string      $accept     The media type wanted.
	 * @param string      $repository The repository, for the messages.
	 * @param string|null $file       The file read, for the messages, or null for the releases.
	 * @return string The answer's body.
	 * @throws UpdateCheckFailed When the read fails.
	 */
	private function get( string $path, string $accept, string $repository, ?string $file = null ): string {
		$headers = array(
			'Accept'               => $accept,
			'X-GitHub-Api-Version' => self::API_VERSION,
			'User-Agent'           => 'WPDoctor-Redirection-Sync-for-Astro/' . ( defined( 'WPDOCTOR_RSA_VERSION' ) ? constant( 'WPDOCTOR_RSA_VERSION' ) : '0' ),
		);
		$token   = ( $this->token )();
		if ( '' !== $token ) {
			$headers['Authorization'] = 'Bearer ' . $token;
		}

		$response = wp_remote_get(
			self::API . $path,
			array(
				'headers'     => $headers,
				'timeout'     => self::TIMEOUT,
				'redirection' => 3,
			)
		);
		if ( $response instanceof WP_Error ) {
			/* translators: %s: the error. */
			throw new UpdateCheckFailed( esc_html( sprintf( __( 'GitHub could not be reached: %s', 'wpdoctor-redirection-sync-for-astro' ), $response->get_error_message() ) ) );
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 === $status ) {
			return wp_remote_retrieve_body( $response );
		}
		if ( in_array( $status, array( 403, 429 ), true ) && '0' === wp_remote_retrieve_header( $response, 'x-ratelimit-remaining' ) ) {
			$reset = (int) wp_remote_retrieve_header( $response, 'x-ratelimit-reset' );
			throw new UpdateCheckFailed(
				esc_html(
					$reset > 0
						/* translators: 1: a time, 2: the constant's name. */
						? sprintf( __( 'GitHub\'s rate limit for this server is used up until %1$s. Setting %2$s raises it.', 'wpdoctor-redirection-sync-for-astro' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $reset ), self::TOKEN_CONSTANT )
						/* translators: %s: the constant's name. */
						: sprintf( __( 'GitHub\'s rate limit for this server is used up. Setting %s raises it.', 'wpdoctor-redirection-sync-for-astro' ), self::TOKEN_CONSTANT )
				)
			);
		}
		if ( 404 === $status ) {
			throw new UpdateCheckFailed(
				esc_html(
					null === $file
						/* translators: %s: the repository. */
						? sprintf( __( 'GitHub has no repository %s, or it is private.', 'wpdoctor-redirection-sync-for-astro' ), $repository )
						/* translators: 1: a file and tag, 2: the repository. */
						: sprintf( __( 'GitHub has no %1$s in %2$s.', 'wpdoctor-redirection-sync-for-astro' ), $file, $repository )
				)
			);
		}
		/* translators: %d: an HTTP status. */
		throw new UpdateCheckFailed( esc_html( sprintf( __( 'GitHub answered with HTTP %d.', 'wpdoctor-redirection-sync-for-astro' ), $status ) ) );
	}
}

<?php
/**
 * For the integration tests: GitHub's API and wordpress.org's update check, answered without the
 * network.
 *
 * @package WPDoctor\RedirectionSync
 */

namespace WPDoctor\RedirectionSync\Tests\Integration;

use WP_Error;
use WPDoctor\RedirectionSync\Updater\GitHub;
use WPDoctor\RedirectionSync\Updater\Release;

/**
 * Answers HTTP through pre_http_request: wordpress.org's update check with no updates, and
 * GitHub's API from $answers, recording each request to GitHub in $sent. A URL with no answer
 * fails as a refused connection would.
 */
trait FakeGitHub {

	/**
	 * The repository the plugin's Update URI names.
	 */
	protected const REPOSITORY = 'dhanukanuwan/wpdoctor-redirection-sync-for-astro';

	/**
	 * The plugin's file, relative to the plugins folder.
	 */
	protected const PLUGIN = 'wpdoctor-redirection-sync-for-astro/wpdoctor-redirection-sync-for-astro.php';

	/**
	 * The release list's address.
	 */
	protected const RELEASES_URL = GitHub::API . '/repos/' . self::REPOSITORY . '/releases?per_page=' . GitHub::PER_PAGE;

	/**
	 * A release's readme.txt.
	 */
	protected const README = "=== WPDoctor Redirection Sync for Astro ===\nRequires at least: 6.8\nTested up to: 7.3\nRequires PHP: 8.4\nStable tag: 0.1.0\n\nSyncs the Redirection plugin's redirects to Astro.\n\n== Description ==\n\nKeeps the frontend's redirects in sync.\n";

	/**
	 * The requests sent to GitHub, in order.
	 *
	 * @var list<array{url: string, args: array<string, mixed>}>
	 */
	private array $sent = array();

	/**
	 * What GitHub answers, by URL: a response as pre_http_request returns it, or an error.
	 *
	 * @var array<string, array<string, mixed>|WP_Error>
	 */
	private array $answers = array();

	/**
	 * Starts answering HTTP, with no answers yet.
	 *
	 * @return void
	 */
	private function fake_github(): void {
		$this->sent    = array();
		$this->answers = array();
		add_filter( 'pre_http_request', array( $this, 'answer_request' ), 10, 3 );
	}

	/**
	 * Answers wordpress.org's update check with no updates, and GitHub from $answers. Records
	 * GitHub's requests. Runs on pre_http_request.
	 *
	 * @param mixed $preempt What another filter returned.
	 * @param mixed $args    The request's arguments.
	 * @param mixed $url     The request's URL.
	 * @return array<string, mixed>|WP_Error
	 */
	public function answer_request( mixed $preempt, mixed $args, mixed $url ): array|WP_Error {
		$url = is_string( $url ) ? $url : '';
		if ( 'api.wordpress.org' === wp_parse_url( $url, PHP_URL_HOST ) && str_starts_with( (string) wp_parse_url( $url, PHP_URL_PATH ), '/plugins/update-check/' ) ) {
			return self::response(
				200,
				array(
					'plugins'      => array(),
					'translations' => array(),
					'no_update'    => array(),
				)
			);
		}
		$this->sent[] = array(
			'url'  => $url,
			'args' => is_array( $args ) ? $args : array(),
		);
		return $this->answers[ $url ] ?? new WP_Error( 'http_request_failed', 'No answer set for ' . $url );
	}

	/**
	 * A response as pre_http_request returns it.
	 *
	 * @param int                   $status  The HTTP status.
	 * @param mixed                 $body    The body: a string as is, anything else as JSON.
	 * @param array<string, string> $headers The headers.
	 * @return array<string, mixed>
	 */
	private static function response( int $status, mixed $body, array $headers = array() ): array {
		return array(
			'headers'  => $headers,
			'body'     => is_string( $body ) ? $body : (string) wp_json_encode( $body ),
			'response' => array(
				'code'    => $status,
				'message' => '',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/**
	 * A release as GitHub's API lists it.
	 *
	 * @param string               $tag   The tag.
	 * @param array<string, mixed> $extra Fields to change.
	 * @return array<string, mixed>
	 */
	private static function release( string $tag, array $extra = array() ): array {
		return $extra + array(
			'tag_name'     => $tag,
			'draft'        => false,
			'prerelease'   => false,
			'html_url'     => 'https://github.com/' . self::REPOSITORY . '/releases/tag/' . $tag,
			'published_at' => '2027-01-15T10:00:00Z',
			'body'         => '- Changes in ' . $tag,
			'zipball_url'  => GitHub::API . '/repos/' . self::REPOSITORY . '/zipball/' . $tag,
			'assets'       => array(
				array(
					'name'                 => Release::ZIP,
					'browser_download_url' => Release::package_url( self::REPOSITORY, $tag ),
				),
			),
		);
	}

	/**
	 * The readme's address at a tag.
	 *
	 * @param string $tag The tag.
	 * @return string
	 */
	private static function readme_url( string $tag ): string {
		return GitHub::API . '/repos/' . self::REPOSITORY . '/contents/readme.txt?ref=' . $tag;
	}

	/**
	 * GitHub lists v0.1.0 as the newest release it may offer, among others it may not, and has
	 * its readme.
	 *
	 * @return void
	 */
	private function github_has_v010(): void {
		$this->answers[ self::RELEASES_URL ]           = self::response(
			200,
			array(
				self::release( 'v0.3.0', array( 'draft' => true ) ),
				self::release( 'v0.2.0', array( 'prerelease' => true ) ),
				self::release( 'v0.1.0' ),
				self::release( 'v0.0.9' ),
			)
		);
		$this->answers[ self::readme_url( 'v0.1.0' ) ] = self::response( 200, self::README );
	}
}

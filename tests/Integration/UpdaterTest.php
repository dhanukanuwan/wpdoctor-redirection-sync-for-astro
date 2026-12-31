<?php
/**
 * Integration tests: the update check against a mocked GitHub API.
 *
 * @package WPDoctor\AstroHeadlessBridge
 */

namespace WPDoctor\AstroHeadlessBridge\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;
use WP_Error;
use WP_UnitTestCase;
use WPDoctor\AstroHeadlessBridge\Updater\GitHub;
use WPDoctor\AstroHeadlessBridge\Updater\Release;
use WPDoctor\AstroHeadlessBridge\Updater\Updater;

/**
 * WordPress's own update check (wp_update_plugins()) finds the plugin's newest GitHub release
 * through the Update URI header: an update when it is newer than the installed version, none
 * when it is the same or older. Checks are cached for 12 hours, failures for 1 hour. GitHub and
 * wordpress.org are answered through pre_http_request, so nothing leaves the test.
 */
final class UpdaterTest extends WP_UnitTestCase {

	/**
	 * The repository the plugin's Update URI names.
	 */
	private const REPOSITORY = 'dhanukanuwan/wpdoctor-astro-headless-bridge';

	/**
	 * The plugin's file, relative to the plugins folder.
	 */
	private const PLUGIN = 'wpdoctor-astro-headless-bridge/wpdoctor-astro-headless-bridge.php';

	/**
	 * The release list's address.
	 */
	private const RELEASES_URL = GitHub::API . '/repos/' . self::REPOSITORY . '/releases?per_page=' . GitHub::PER_PAGE;

	/**
	 * A release's readme.txt.
	 */
	private const README = "=== WPDoctor Astro Headless Bridge ===\nRequires at least: 6.8\nTested up to: 7.3\nRequires PHP: 8.4\nStable tag: 0.1.0\n\nConnects WordPress to a headless Astro frontend.\n\n== Description ==\n\nKeeps the frontend's redirects in sync.\n";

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
	 * No cached check, and HTTP answered from $answers.
	 */
	public function set_up(): void {
		parent::set_up();
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		delete_site_transient( Updater::CACHE );
		delete_site_transient( 'update_plugins' );
		wp_clean_plugins_cache();

		$this->sent    = array();
		$this->answers = array();
		add_filter( 'pre_http_request', array( $this, 'answer_request' ), 10, 3 );
	}

	/**
	 * WordPress's plugin list is read again in the next test.
	 */
	public function tear_down(): void {
		wp_clean_plugins_cache();
		parent::tear_down();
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

	/**
	 * Makes the installed plugin a version, in WordPress's list of plugins.
	 *
	 * @param string $version The version.
	 * @return void
	 */
	private static function install_version( string $version ): void {
		$plugins                            = get_plugins();
		$plugins[ self::PLUGIN ]['Version'] = $version;
		wp_cache_set( 'plugins', array( '' => $plugins ), 'plugins' );
	}

	/**
	 * Runs WordPress's update check, as if none had run before.
	 *
	 * @return stdClass The update_plugins site transient.
	 */
	private function check_for_updates(): stdClass {
		delete_site_transient( 'update_plugins' );
		wp_update_plugins();
		$updates = get_site_transient( 'update_plugins' );
		$this->assertInstanceOf( stdClass::class, $updates );
		return $updates;
	}

	/**
	 * When the cached check expires, in seconds from now.
	 *
	 * @return int
	 */
	private static function cache_lifetime(): int {
		return (int) get_option( '_site_transient_timeout_' . Updater::CACHE ) - time();
	}

	/**
	 * The plugin's header names its repository, and the plugin registers its updater.
	 */
	public function test_the_plugin_is_updated_from_its_repository(): void {
		$this->assertSame( 'https://github.com/' . self::REPOSITORY, get_plugins()[ self::PLUGIN ]['UpdateURI'] ?? null );
		$this->assertSame( self::REPOSITORY, Updater::repository( get_plugins()[ self::PLUGIN ]['UpdateURI'] ) );
		$this->assertTrue( false !== has_filter( 'update_plugins_github.com' ) );
	}

	/**
	 * A newer release is an update, with its zip as the package and its readme's requirements.
	 * Drafts and pre-releases are passed over, and GitHub's source zip is never the package.
	 */
	public function test_a_newer_release_is_an_update(): void {
		$this->github_has_v010();
		self::install_version( '0.0.9' );

		$updates = $this->check_for_updates();

		$this->assertArrayHasKey( self::PLUGIN, $updates->response );
		$this->assertArrayNotHasKey( self::PLUGIN, $updates->no_update );
		$update = $updates->response[ self::PLUGIN ];
		$this->assertSame( '0.1.0', $update->new_version );
		$this->assertSame( 'https://github.com/' . self::REPOSITORY . '/releases/download/v0.1.0/' . Release::ZIP, $update->package );
		$this->assertSame( Updater::SLUG, $update->slug );
		$this->assertSame( 'https://github.com/' . self::REPOSITORY, $update->id );
		$this->assertSame( 'https://github.com/' . self::REPOSITORY . '/releases/tag/v0.1.0', $update->url );
		$this->assertSame( '6.8', $update->requires );
		$this->assertSame( '8.4', $update->requires_php );
		$this->assertSame( '7.3', $update->tested );

		$this->assertSame( array( self::RELEASES_URL, self::readme_url( 'v0.1.0' ) ), array_column( $this->sent, 'url' ) );
		$headers = $this->sent[0]['args']['headers'] ?? array();
		$this->assertIsArray( $headers );
		$this->assertSame( 'application/vnd.github+json', $headers['Accept'] ?? null );
		$this->assertSame( GitHub::API_VERSION, $headers['X-GitHub-Api-Version'] ?? null );
		$this->assertSame( 'WPDoctor-Astro-Headless-Bridge/' . WPDOCTOR_AHB_VERSION, $headers['User-Agent'] ?? null );
		$this->assertArrayNotHasKey( 'Authorization', $headers, 'No token is set.' );
		$readme_headers = $this->sent[1]['args']['headers'] ?? array();
		$this->assertIsArray( $readme_headers );
		$this->assertSame( 'application/vnd.github.raw+json', $readme_headers['Accept'] ?? null );
	}

	/**
	 * Installed versions the newest release, v0.1.0, is no update for.
	 *
	 * @return array<string, array{string}>
	 */
	public static function not_older(): array {
		return array(
			'the same'   => array( '0.1.0' ),
			'newer'      => array( '0.2.0' ),
			'much newer' => array( '0.10.0' ),
		);
	}

	/**
	 * The same or an older release is no update, but WordPress still knows the plugin updates
	 * itself, so its auto-update switch shows.
	 *
	 * @param string $installed The installed version.
	 */
	#[DataProvider( 'not_older' )]
	public function test_the_same_or_an_older_release_is_no_update( string $installed ): void {
		$this->github_has_v010();
		self::install_version( $installed );

		$updates = $this->check_for_updates();

		$this->assertArrayNotHasKey( self::PLUGIN, $updates->response );
		$this->assertArrayHasKey( self::PLUGIN, $updates->no_update );
		$this->assertSame( '0.1.0', $updates->no_update[ self::PLUGIN ]->new_version );
	}

	/**
	 * A check is kept for 12 hours: WordPress's next checks don't ask GitHub again.
	 */
	public function test_a_check_is_cached_for_12_hours(): void {
		$this->github_has_v010();
		self::install_version( '0.0.9' );

		$this->check_for_updates();
		$this->check_for_updates();
		$updates = $this->check_for_updates();

		$this->assertCount( 2, $this->sent, 'The releases and the readme, once.' );
		$this->assertSame( '0.1.0', $updates->response[ self::PLUGIN ]->new_version );
		$this->assertEqualsWithDelta( Updater::CACHE_TIME, self::cache_lifetime(), 5 );
	}

	/**
	 * GitHub's answers that fail a check, and the reason each gives.
	 *
	 * @return array<string, array{array<string, mixed>|WP_Error, array<string, mixed>|WP_Error|null, string}>
	 */
	public static function failures(): array {
		$list = self::response( 200, array( self::release( 'v0.1.0' ) ) );
		return array(
			'no connection'       => array( new WP_Error( 'http_request_failed', 'cURL error 28: timed out' ), null, 'GitHub could not be reached: cURL error 28: timed out' ),
			'a server error'      => array( self::response( 500, '' ), null, 'GitHub answered with HTTP 500.' ),
			'no repository'       => array( self::response( 404, '{"message":"Not Found"}' ), null, 'GitHub has no repository ' . self::REPOSITORY . ', or it is private.' ),
			'something else'      => array( self::response( 200, '<html>' ), null, 'GitHub answered with something other than a list of releases.' ),
			'a forbidden request' => array( self::response( 403, '{}', array( 'x-ratelimit-remaining' => '12' ) ), null, 'GitHub answered with HTTP 403.' ),
			'no readme'           => array( $list, self::response( 404, '{"message":"Not Found"}' ), 'GitHub has no readme.txt @ v0.1.0 in ' . self::REPOSITORY . '.' ),
			'the readme fails'    => array( $list, self::response( 502, '' ), 'GitHub answered with HTTP 502.' ),
		);
	}

	/**
	 * A failed check offers no update, is kept for an hour with its reason, and isn't retried
	 * before then.
	 *
	 * @param array<string, mixed>|WP_Error      $releases What the release list answers.
	 * @param array<string, mixed>|WP_Error|null $readme   What the readme answers, if it is read.
	 * @param string                             $reason   The reason kept.
	 */
	#[DataProvider( 'failures' )]
	public function test_a_failed_check_is_cached_for_an_hour( array|WP_Error $releases, array|WP_Error|null $readme, string $reason ): void {
		$this->answers[ self::RELEASES_URL ] = $releases;
		if ( null !== $readme ) {
			$this->answers[ self::readme_url( 'v0.1.0' ) ] = $readme;
		}
		self::install_version( '0.0.9' );

		$updates = $this->check_for_updates();
		$sent    = count( $this->sent );
		$this->check_for_updates();

		$this->assertArrayNotHasKey( self::PLUGIN, $updates->response );
		$this->assertArrayNotHasKey( self::PLUGIN, $updates->no_update );
		$this->assertCount( $sent, $this->sent, 'The failure is not retried within the hour.' );
		$this->assertEqualsWithDelta( Updater::FAILURE_CACHE_TIME, self::cache_lifetime(), 5 );
		$this->assertSame( esc_html( $reason ), ( new Updater( WPDOCTOR_AHB_FILE ) )->check( self::REPOSITORY )->error );
	}

	/**
	 * When GitHub's rate limit is used up, the check fails for an hour, and says until when and
	 * how to raise it.
	 */
	public function test_the_rate_limit(): void {
		$headers                             = array(
			'x-ratelimit-remaining' => '0',
			'x-ratelimit-reset'     => '1798765200',
		);
		$this->answers[ self::RELEASES_URL ] = self::response( 403, '{"message":"API rate limit exceeded"}', $headers );

		$check = ( new Updater( WPDOCTOR_AHB_FILE ) )->check( self::REPOSITORY );

		$this->assertTrue( $check->has_failed() );
		$until = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), 1798765200 );
		$this->assertSame( 'January 1, 2027 1:00 am', $until, 'In the site\'s own formats.' );
		$this->assertSame( esc_html( 'GitHub\'s rate limit for this server is used up until ' . $until . '. Setting WPDOCTOR_GITHUB_TOKEN raises it.' ), $check->error );
		$this->assertEqualsWithDelta( Updater::FAILURE_CACHE_TIME, self::cache_lifetime(), 5 );

		delete_site_transient( Updater::CACHE );
		unset( $headers['x-ratelimit-reset'] );
		$this->answers[ self::RELEASES_URL ] = self::response( 429, '{}', $headers );
		$this->assertSame( esc_html( 'GitHub\'s rate limit for this server is used up. Setting WPDOCTOR_GITHUB_TOKEN raises it.' ), ( new Updater( WPDOCTOR_AHB_FILE ) )->check( self::REPOSITORY )->error );
	}

	/**
	 * A repository with no release to offer has no update, and that is kept for 12 hours like
	 * any other check. No readme is read.
	 */
	public function test_no_release_to_offer(): void {
		$this->answers[ self::RELEASES_URL ] = self::response( 200, array( self::release( 'v0.1.0', array( 'draft' => true ) ) ) );

		$updates = $this->check_for_updates();

		$this->assertArrayNotHasKey( self::PLUGIN, $updates->response );
		$this->assertArrayNotHasKey( self::PLUGIN, $updates->no_update );
		$this->assertSame( array( self::RELEASES_URL ), array_column( $this->sent, 'url' ) );
		$this->assertEqualsWithDelta( Updater::CACHE_TIME, self::cache_lifetime(), 5 );
	}

	/**
	 * A token, when set, is sent with every request.
	 */
	public function test_a_token_is_sent_when_set(): void {
		$this->github_has_v010();
		$updater = new Updater( WPDOCTOR_AHB_FILE, new GitHub( static fn(): string => 'github_pat_example' ) );

		$updater->check( self::REPOSITORY );

		$this->assertCount( 2, $this->sent );
		foreach ( $this->sent as $request ) {
			$headers = $request['args']['headers'] ?? array();
			$this->assertIsArray( $headers );
			$this->assertSame( 'Bearer github_pat_example', $headers['Authorization'] ?? null, $request['url'] );
		}
	}

	/**
	 * Forgetting the check makes the next one ask GitHub.
	 */
	public function test_forgetting_the_check(): void {
		$this->github_has_v010();
		$updater = new Updater( WPDOCTOR_AHB_FILE );
		$updater->check( self::REPOSITORY );

		$updater->forget();
		$updater->check( self::REPOSITORY );

		$this->assertCount( 4, $this->sent );
	}

	/**
	 * A cached check of another repository isn't used: the plugin's own repository is checked.
	 */
	public function test_a_check_of_another_repository_is_not_used(): void {
		$this->github_has_v010();
		$other = 'example/other';
		set_site_transient(
			Updater::CACHE,
			array(
				'repository' => $other,
				'checked'    => time(),
				'error'      => null,
				'releases'   => array(),
				'readme'     => null,
			),
			Updater::CACHE_TIME
		);
		self::install_version( '0.0.9' );

		$updates = $this->check_for_updates();

		$this->assertSame( '0.1.0', $updates->response[ self::PLUGIN ]->new_version );
		$this->assertCount( 2, $this->sent );
	}

	/**
	 * Another plugin updated from GitHub, or an Update URI that names no repository, is left as
	 * it is, without asking GitHub.
	 */
	public function test_what_is_not_the_plugin_is_left_alone(): void {
		$updater = new Updater( WPDOCTOR_AHB_FILE );
		$other   = array( 'version' => '9.9.9' );

		$this->assertSame( $other, $updater->update( $other, array( 'UpdateURI' => 'https://github.com/' . self::REPOSITORY ), 'other/other.php' ) );
		$this->assertFalse( $updater->update( false, array( 'UpdateURI' => 'https://github.com/example' ), self::PLUGIN ) );
		$this->assertFalse( $updater->update( false, array(), self::PLUGIN ) );
		$this->assertFalse( $updater->update( false, 'not headers', self::PLUGIN ) );
		$this->assertSame( array(), $this->sent );
	}
}

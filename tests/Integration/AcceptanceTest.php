<?php
/**
 * Integration tests: Phase 2's acceptance suite.
 *
 * @package WPDoctor\RedirectionSync
 */

namespace WPDoctor\RedirectionSync\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use Red_Group;
use Red_Item;
use Redirection\ImportExport\ImportService;
use Redirection\Plugin\Admin;
use RuntimeException;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;
use WPDoctor\RedirectionSync\Core\FrontendUrls;
use WPDoctor\RedirectionSync\Core\Secret;
use WPDoctor\RedirectionSync\Core\Signer;
use WPDoctor\RedirectionSync\Redirects\ChangeWatcher;
use WPDoctor\RedirectionSync\Redirects\FlagResolver;
use WPDoctor\RedirectionSync\Redirects\Notifier;
use WPDoctor\RedirectionSync\Redirects\NotifyResult;
use WPDoctor\RedirectionSync\Redirects\RetryQueue;
use WPDoctor\RedirectionSync\Redirects\StatusStore;
use WPDoctor\RedirectionSync\Redirects\SyncPath;

/**
 * Each change in the plan's Phase 2 "Done when", made the way an editor or a script makes it,
 * through Redirection's own REST routes and classes, produces exactly one signed notify per
 * frontend. The plugin runs as the site runs it: its own watcher and notifier, with
 * the site's frontends, secret and sync path. Shutdown is the watcher's announce(), which the
 * tests call once the change is made; HTTP is answered through pre_http_request.
 *
 * A WP-CLI import runs Redirection's import the way its `wp redirection import` command does.
 * The smoke script runs the command itself, in wp-env.
 */
final class AcceptanceTest extends WP_UnitTestCase {

	/**
	 * The frontends: one at a host's root, one under a path, with a sync path of the site's own.
	 */
	private const FRONTENDS = array( 'https://www.example.com', 'https://example.com/shop' );

	/**
	 * The site's sync path.
	 */
	private const SYNC_PATH = '/hooks/redirect-sync';

	/**
	 * The requests sent, in order.
	 *
	 * @var list<array{url: string, args: array<string, mixed>}>
	 */
	private array $sent = array();

	/**
	 * The group the tests' rules are in.
	 *
	 * @var int
	 */
	private int $group;

	/**
	 * The site's secret.
	 *
	 * @var string
	 */
	private string $secret;

	/**
	 * An administrator, Redirection's REST routes, a group, and the site's frontends, secret and
	 * sync path. Every frontend accepts its notify.
	 *
	 * @throws RuntimeException When Redirection doesn't create the group.
	 */
	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->set_permalink_structure( '/%postname%/' );
		rest_get_server();

		$group = Red_Group::create( 'Accepted', 1 );
		if ( false === $group ) {
			throw new RuntimeException( 'The group was not created.' );
		}
		$this->group = $group->get_id();

		$this->secret = Secret::generate();
		update_option( Secret::OPTION, $this->secret );
		update_option( FrontendUrls::OPTION, self::FRONTENDS );
		update_option( SyncPath::OPTION, self::SYNC_PATH );

		$this->sent = array();
		add_filter( 'pre_http_request', array( $this, 'answer_request' ), 10, 3 );
	}

	/**
	 * Redirection's admin, which a test may have started with the post monitor on, starts again
	 * on the next REST request with the settings of that time.
	 */
	public function tear_down(): void {
		Admin::reset();
		parent::tear_down();
	}

	/**
	 * Records an HTTP request and answers as a frontend that accepts the notify: 202 with its ID.
	 * Runs on pre_http_request.
	 *
	 * @param mixed $preempt What another filter returned.
	 * @param mixed $args    The request's arguments.
	 * @param mixed $url     The request's URL.
	 * @return array<string, mixed>
	 */
	public function answer_request( mixed $preempt, mixed $args, mixed $url ): array {
		$args         = is_array( $args ) ? $args : array();
		$this->sent[] = array(
			'url'  => is_string( $url ) ? $url : '',
			'args' => $args,
		);
		$body         = json_decode( is_string( $args['body'] ?? null ) ? $args['body'] : '', true );
		return array(
			'headers'  => array(),
			'body'     => (string) wp_json_encode( array( 'id' => is_array( $body ) ? ( $body['id'] ?? null ) : null ) ),
			'response' => array(
				'code'    => 202,
				'message' => 'Accepted',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/**
	 * The change watcher the plugin registered.
	 *
	 * @return ChangeWatcher
	 */
	private static function watcher(): ChangeWatcher {
		foreach ( $GLOBALS['wp_filter']['redirection_redirect_updated']->callbacks ?? array() as $callbacks ) {
			foreach ( $callbacks as $callback ) {
				if ( is_array( $callback['function'] ) && $callback['function'][0] instanceof ChangeWatcher ) {
					return $callback['function'][0];
				}
			}
		}
		self::fail( 'The plugin registered no change watcher.' );
	}

	/**
	 * Starts the scenario, once its setup is done: what the setup changed is announced and its
	 * notifies forgotten, so only the scenario's own change is counted.
	 *
	 * @return void
	 */
	private function begin(): void {
		self::watcher()->announce();
		$this->sent = array();
	}

	/**
	 * Ends the request the way shutdown does, and checks that the change produced exactly one
	 * signed notify per frontend, to its sync path, each with its own ID, and nothing else: each
	 * frontend took its notify, and waits for its report.
	 *
	 * @param string $change What the watcher must have seen, among what it saw.
	 * @return void
	 */
	private function assert_one_signed_notify_per_frontend( string $change ): void {
		$watcher = self::watcher();
		$this->assertContains( $change, $watcher->pending(), 'The watcher saw the change.' );
		$this->assertSame( ChangeWatcher::PRIORITY, has_action( 'shutdown', array( $watcher, 'announce' ) ), 'The announcement waits for shutdown.' );
		$this->assertCount( 0, $this->sent, 'Nothing is sent before shutdown.' );

		$watcher->announce();
		$watcher->announce();

		$signer = new Signer( $this->secret );
		$urls   = array();
		$ids    = array();
		foreach ( $this->sent as $request ) {
			$urls[] = $request['url'];
			$body   = $request['args']['body'] ?? null;
			$this->assertIsString( $body );
			$this->assertSame( 'POST', $request['args']['method'] ?? null );
			$id    = json_decode( $body, true )['id'] ?? '';
			$ids[] = $id;
			$this->assertSame( Notifier::body( $id ), $body );

			$headers = $request['args']['headers'] ?? array();
			$this->assertIsArray( $headers );
			$path         = (string) wp_parse_url( $request['url'], PHP_URL_PATH );
			$verification = $signer->verify( 'POST', $path, $body, $headers[ Signer::TIMESTAMP_HEADER ] ?? null, $headers[ Signer::SIGNATURE_HEADER ] ?? null );
			$this->assertTrue( $verification->is_valid(), 'The notify to ' . $request['url'] . ' is signed for its path.' );
		}
		$expected = array_map( static fn( string $frontend ): string => $frontend . self::SYNC_PATH, self::FRONTENDS );
		$this->assertSame( $expected, $urls, 'One notify per frontend, in the order of the settings.' );
		$this->assertCount( 2, array_unique( $ids ), 'Each notify has its own ID.' );
		foreach ( self::FRONTENDS as $i => $frontend ) {
			$status = ( new StatusStore() )->get( $frontend );
			$this->assertNotNull( $status );
			$this->assertSame( NotifyResult::PENDING, $status['result']->result, "{$frontend} took its notify." );
			$this->assertSame( $ids[ $i ], $status['id'] );
			$this->assertNotFalse( wp_next_scheduled( RetryQueue::HOOK, array( $frontend ) ), "{$frontend} is notified again if its report never comes." );
		}
	}

	/**
	 * Sends a request to one of Redirection's routes, through the REST server, and checks that it
	 * succeeded.
	 *
	 * @param string               $method The HTTP method.
	 * @param string               $route  The route, under Redirection's namespace.
	 * @param array<string, mixed> $params The body parameters.
	 * @return WP_REST_Response
	 */
	private function redirection( string $method, string $route, array $params = array() ): WP_REST_Response {
		return $this->rest( $method, '/redirection/v1' . $route, $params );
	}

	/**
	 * Sends a REST request through the REST server, and checks that it succeeded.
	 *
	 * @param string               $method The HTTP method.
	 * @param string               $route  The route.
	 * @param array<string, mixed> $params The body parameters.
	 * @return WP_REST_Response
	 */
	private function rest( string $method, string $route, array $params = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, $route );
		$request->set_body_params( $params );
		$response = rest_do_request( $request );
		$this->assertSame( 200, $response->get_status(), $method . ' ' . $route . ': ' . wp_json_encode( $response->get_data() ) );
		return $response;
	}

	/**
	 * A rule's details, as Redirection's REST route takes them.
	 *
	 * @param string $url The rule's source.
	 * @return array<string, mixed>
	 */
	private function details( string $url ): array {
		return array(
			'url'         => $url,
			'action_type' => 'url',
			'action_code' => 301,
			'action_data' => array( 'url' => '/new' ),
			'match_type'  => 'url',
			'group_id'    => $this->group,
		);
	}

	/**
	 * Adds a rule through Redirection.
	 *
	 * @param string $url     The rule's source.
	 * @param bool   $enabled Whether it is enabled.
	 * @return int The rule's ID.
	 * @throws RuntimeException When Redirection refuses it.
	 */
	private function rule( string $url, bool $enabled = true ): int {
		$rule = Red_Item::create( $this->details( $url ) );
		if ( ! $rule instanceof Red_Item ) {
			throw new RuntimeException( esc_html( 'The rule was not created: ' . $rule->get_error_message() ) );
		}
		if ( ! $enabled ) {
			$rule->disable();
		}
		return $rule->get_id();
	}

	/**
	 * A published post, at a slug.
	 *
	 * @param string $slug The post's slug.
	 * @return int The post's ID.
	 */
	private static function post( string $slug ): int {
		return self::factory()->post->create(
			array(
				'post_name'   => $slug,
				'post_title'  => 'Accepted',
				'post_status' => 'publish',
			)
		);
	}

	/**
	 * A single edit: one rule's source changed in Redirection's editor.
	 */
	public function test_a_single_edit(): void {
		$id = $this->rule( '/before' );
		$this->begin();

		$this->redirection( 'POST', '/redirect/' . $id, $this->details( '/after' ) );

		$rule = Red_Item::get_by_id( $id );
		$this->assertInstanceOf( Red_Item::class, $rule );
		$this->assertSame( '/after', $rule->get_url() );
		$this->assert_one_signed_notify_per_frontend( 'POST /redirection/v1/redirect/' . $id );
	}

	/**
	 * The bulk actions on the redirects list, each in a request of its own.
	 *
	 * @return array<string, array{string, bool}> The action, and whether its rules start enabled.
	 */
	public static function bulk_actions(): array {
		return array(
			'enable'  => array( 'enable', false ),
			'disable' => array( 'disable', true ),
			'delete'  => array( 'delete', true ),
		);
	}

	/**
	 * A bulk enable, disable or delete of several rules.
	 *
	 * @param string $action  The bulk action.
	 * @param bool   $enabled Whether the rules start enabled.
	 */
	#[DataProvider( 'bulk_actions' )]
	public function test_a_bulk_action( string $action, bool $enabled ): void {
		$ids = array( $this->rule( '/a', $enabled ), $this->rule( '/b', $enabled ), $this->rule( '/c', $enabled ) );
		$this->begin();

		$this->redirection( 'POST', '/bulk/redirect/' . $action, array( 'items' => $ids ) );

		$this->assert_one_signed_notify_per_frontend( 'POST /redirection/v1/bulk/redirect/' . $action );
	}

	/**
	 * The group toggles, each in a request of its own.
	 *
	 * @return array<string, array{string}> The action.
	 */
	public static function group_toggles(): array {
		return array(
			'disable' => array( 'disable' ),
			'enable'  => array( 'enable' ),
		);
	}

	/**
	 * A group switched off or on, with the rules in it.
	 *
	 * @param string $action The group action.
	 */
	#[DataProvider( 'group_toggles' )]
	public function test_a_group_toggle( string $action ): void {
		$this->rule( '/a' );
		$this->rule( '/b' );
		if ( 'enable' === $action ) {
			$this->redirection( 'POST', '/bulk/group/disable', array( 'items' => array( $this->group ) ) );
		}
		$this->begin();

		$this->redirection( 'POST', '/bulk/group/' . $action, array( 'items' => array( $this->group ) ) );

		$this->assert_one_signed_notify_per_frontend( 'POST /redirection/v1/bulk/group/' . $action );
	}

	/**
	 * An import from Redirection's import screen: WordPress's own old slugs, which Redirection
	 * turns into a redirect for each.
	 */
	public function test_an_import(): void {
		$post = self::post( 'first-slug' );
		wp_update_post(
			array(
				'ID'        => $post,
				'post_name' => 'second-slug',
			)
		);
		$this->assertSame( array( 'first-slug' ), get_post_meta( $post, '_wp_old_slug', false ) );
		$this->begin();

		$result = $this->redirection(
			'POST',
			'/import/plugin',
			array(
				'plugin'   => 'wordpress-old-slugs',
				'group_id' => $this->group,
			)
		)->get_data();

		$this->assertIsArray( $result );
		$this->assertSame( 1, $result['created'] ?? null, 'The old slug became a redirect.' );
		$this->assert_one_signed_notify_per_frontend( 'POST /redirection/v1/import/plugin' );
	}

	/**
	 * A settings change on Redirection's options screen: case-insensitive matching switched.
	 */
	public function test_a_settings_change(): void {
		$case = FlagResolver::site_flags( get_option( 'redirection_options', false ) )['flag_case'];
		$this->begin();

		$this->redirection( 'POST', '/setting', array( 'flag_case' => ! $case ) );

		$this->assertSame( ! $case, FlagResolver::site_flags( get_option( 'redirection_options', false ) )['flag_case'] );
		$this->assert_one_signed_notify_per_frontend( 'redirection_options' );
	}

	/**
	 * A post's slug changed in the block editor, with Redirection's post monitor on: the monitor
	 * adds a redirect from the old URL.
	 */
	public function test_a_slug_change_that_creates_a_redirect(): void {
		$post = self::post( 'old-slug' );
		red_set_options(
			array(
				'monitor_post'  => $this->group,
				'monitor_types' => array( 'post' ),
			)
		);
		// Redirection's admin starts its post monitor with the settings of the time.
		Admin::reset();
		Admin::init();
		$this->begin();

		$this->rest( 'POST', '/wp/v2/posts/' . $post, array( 'slug' => 'new-slug' ) );

		$this->assertSame( 1, self::rules_from( '/old-slug/' ), 'The monitor added a redirect from the old URL.' );
		$this->assert_one_signed_notify_per_frontend( 'redirection_redirect_updated' );
	}

	/**
	 * An import with WP-CLI: `wp redirection import <file> --format=csv` hands the file to
	 * Redirection's ImportService, as below. No REST request is made, so Redirection's per-rule
	 * hooks are the only sign of the change.
	 */
	public function test_a_wp_cli_import(): void {
		$file = wp_tempnam( 'redirects.csv' );
		file_put_contents( $file, "/cli-a,/new\n/cli-b,/new\n/cli-c,/new\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- A temporary file for the import.
		$this->begin();

		$result = ( new ImportService() )->import(
			$this->group,
			array(
				'name'     => 'redirects.csv',
				'tmp_name' => $file,
				'type'     => '',
				'error'    => 0,
				'size'     => (int) filesize( $file ),
			),
			array(
				'format'         => 'csv',
				'duplicate_mode' => 'import',
			)
		);
		wp_delete_file( $file );

		$this->assertSame( 3, $result['created'] );
		$this->assertSame( array( 'redirection_redirect_updated' ), self::watcher()->pending(), 'Only the per-rule hook, however many rules.' );
		$this->assert_one_signed_notify_per_frontend( 'redirection_redirect_updated' );
	}

	/**
	 * How many enabled rules have a source.
	 *
	 * @param string $url The source.
	 * @return int
	 */
	private static function rules_from( string $url ): int {
		global $wpdb;
		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Redirection's own table, read in a test.
			$wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}redirection_items WHERE url = %s AND status = 'enabled'", $url )
		);
	}
}

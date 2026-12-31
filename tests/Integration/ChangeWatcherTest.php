<?php
/**
 * Integration tests: the change watcher.
 *
 * @package WPDoctor\AstroHeadlessBridge
 */

namespace WPDoctor\AstroHeadlessBridge\Tests\Integration;

use Red_Group;
use Red_Item;
use RuntimeException;
use WP_HTTP_Response;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;
use WPDoctor\AstroHeadlessBridge\Redirects\ChangeWatcher;
use WPDoctor\AstroHeadlessBridge\Redirects\FlagResolver;

/**
 * Changes made through Redirection itself, in one request, are announced once at shutdown, and
 * requests that read, fail or change nothing the frontend serves announce none.
 */
final class ChangeWatcherTest extends WP_UnitTestCase {

	/**
	 * The watcher under test.
	 *
	 * @var ChangeWatcher
	 */
	private ChangeWatcher $watcher;

	/**
	 * How often the watcher finished the response.
	 *
	 * @var int
	 */
	private int $finished = 0;

	/**
	 * What each announcement listed.
	 *
	 * @var list<mixed>
	 */
	private array $announced = array();

	/**
	 * The group the tests' rules are in.
	 *
	 * @var int
	 */
	private int $group;

	/**
	 * An administrator, Redirection's REST routes and a group.
	 *
	 * @throws RuntimeException When Redirection doesn't create the group.
	 */
	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		rest_get_server();

		$group = Red_Group::create( 'Watched', 1 );
		if ( false === $group ) {
			throw new RuntimeException( 'The group was not created.' );
		}
		$this->group = $group->get_id();
	}

	/**
	 * Starts the watcher under test, once a test's own setup is done, so the setup isn't a
	 * change.
	 *
	 * @return void
	 */
	private function watch(): void {
		$this->finished  = 0;
		$this->announced = array();
		$this->watcher   = new ChangeWatcher(
			function (): void {
				++$this->finished;
			}
		);
		$this->watcher->register();
		add_action(
			ChangeWatcher::CHANGED,
			function ( mixed $changes ): void {
				$this->announced[] = $changes;
			}
		);
	}

	/**
	 * Adds a disabled rule.
	 *
	 * @param string $url The rule's source.
	 * @return int The rule's ID.
	 */
	private function disabled_rule( string $url ): int {
		$rule = $this->rule( $url );
		$rule->disable();
		return $rule->get_id();
	}

	/**
	 * Adds an enabled rule through Redirection.
	 *
	 * @param string $url The rule's source.
	 * @return Red_Item
	 * @throws RuntimeException When Redirection refuses it.
	 */
	private function rule( string $url ): Red_Item {
		$rule = Red_Item::create(
			array(
				'url'         => $url,
				'action_type' => 'url',
				'action_code' => 301,
				'action_data' => array( 'url' => '/new' ),
				'match_type'  => 'url',
				'group_id'    => $this->group,
			)
		);
		if ( ! $rule instanceof Red_Item ) {
			throw new RuntimeException( esc_html( 'The rule was not created: ' . $rule->get_error_message() ) );
		}
		return $rule;
	}

	/**
	 * Sends a request to one of Redirection's routes, through the REST server.
	 *
	 * @param string               $method The HTTP method.
	 * @param string               $route  The route, under Redirection's namespace.
	 * @param array<string, mixed> $params The body parameters.
	 * @return WP_REST_Response
	 */
	private static function redirection( string $method, string $route, array $params = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/redirection/v1' . $route );
		$request->set_body_params( $params );
		return rest_do_request( $request );
	}

	/**
	 * Several changes in one request are one announcement, at shutdown, with each change once.
	 */
	public function test_several_changes_in_one_request_are_announced_once(): void {
		$ids = array( $this->disabled_rule( '/a' ), $this->disabled_rule( '/b' ), $this->disabled_rule( '/c' ) );
		$this->watch();

		$this->assertSame( 200, self::redirection( 'POST', '/bulk/redirect/enable', array( 'items' => $ids ) )->get_status() );
		$this->rule( '/d' );
		$this->assertSame( 200, self::redirection( 'POST', '/bulk/redirect/disable', array( 'items' => $ids ) )->get_status() );

		$expected = array(
			'redirection_redirect_enabled',
			'POST /redirection/v1/bulk/redirect/enable',
			'redirection_redirect_updated',
			'redirection_redirect_disabled',
			'POST /redirection/v1/bulk/redirect/disable',
		);
		$this->assertSame( $expected, $this->watcher->pending() );
		$this->assertSame( ChangeWatcher::PRIORITY, has_action( 'shutdown', array( $this->watcher, 'announce' ) ) );
		$this->assertSame( array(), $this->announced, 'Nothing is announced before shutdown.' );

		$this->watcher->announce();
		$this->watcher->announce();

		$this->assertSame( array( $expected ), $this->announced );
		$this->assertSame( 1, $this->finished, 'The response is finished once, before the announcement.' );
		$this->assertSame( array(), $this->watcher->pending() );
	}

	/**
	 * Group toggles and deletes write to the rules table without per-rule hooks: the route is the
	 * change.
	 */
	public function test_group_toggles_and_deletes_are_changes(): void {
		$this->watch();
		foreach ( array( 'disable', 'enable', 'delete' ) as $action ) {
			$response = self::redirection( 'POST', '/bulk/group/' . $action, array( 'items' => array( $this->group ) ) );
			$this->assertSame( 200, $response->get_status(), $action );
		}
		$this->assertSame(
			array(
				'POST /redirection/v1/bulk/group/disable',
				'POST /redirection/v1/bulk/group/enable',
				'POST /redirection/v1/bulk/group/delete',
			),
			$this->watcher->pending()
		);
	}

	/**
	 * A bulk action on every rule matching a filter is a change, though no per-rule hook runs.
	 */
	public function test_a_bulk_action_on_every_rule_is_a_change(): void {
		$this->rule( '/a' );
		$this->watch();

		$response = self::redirection( 'POST', '/bulk/redirect/disable', array( 'global' => true ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'POST /redirection/v1/bulk/redirect/disable' ), $this->watcher->pending() );
	}

	/**
	 * Creating and updating a rule or a group through the REST routes are changes.
	 */
	public function test_creating_and_updating_through_rest_are_changes(): void {
		$this->watch();
		$rule    = array(
			'url'         => '/old',
			'action_type' => 'url',
			'action_code' => 301,
			'action_data' => array( 'url' => '/new' ),
			'match_type'  => 'url',
			'group_id'    => $this->group,
		);
		$created = self::redirection( 'POST', '/redirect', $rule );
		$this->assertSame( 200, $created->get_status() );
		$renamed = array(
			'name'     => 'Renamed',
			'moduleId' => 1,
		);
		$this->assertSame( 200, self::redirection( 'POST', '/group/' . $this->group, $renamed )->get_status() );

		$this->assertSame(
			array(
				'redirection_redirect_updated',
				'POST /redirection/v1/redirect',
				'POST /redirection/v1/group/' . $this->group,
			),
			$this->watcher->pending()
		);
	}

	/**
	 * Reading changes nothing.
	 */
	public function test_reads_are_not_changes(): void {
		$this->watch();
		foreach ( array( '/redirect', '/group', '/setting' ) as $route ) {
			$this->assertSame( 200, self::redirection( 'GET', $route )->get_status(), $route );
		}
		$this->assertSame( array(), $this->watcher->pending() );
		$this->assertFalse( has_action( 'shutdown', array( $this->watcher, 'announce' ) ) );

		$this->watcher->announce();
		$this->assertSame( array(), $this->announced );
		$this->assertSame( 0, $this->finished, 'With nothing to announce, the response is left alone.' );
	}

	/**
	 * A request that fails, or that the user may not make, changes nothing.
	 */
	public function test_failed_requests_are_not_changes(): void {
		$this->watch();
		$this->assertSame( 400, self::redirection( 'POST', '/redirect/999999', array( 'url' => '/x' ) )->get_status() );
		$this->assertSame( 400, self::redirection( 'POST', '/bulk/redirect/enable', array( 'items' => array( 999999 ) ) )->get_status() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 403, self::redirection( 'POST', '/bulk/group/disable', array( 'items' => array( $this->group ) ) )->get_status() );

		$this->assertSame( array(), $this->watcher->pending() );
	}

	/**
	 * Resetting hit counts, or writing to routes that don't hold rules, changes nothing the
	 * frontend serves.
	 */
	public function test_writes_that_leave_the_rules_alone_are_not_changes(): void {
		$id = $this->rule( '/a' )->get_id();
		$this->watch();

		$this->assertSame( 200, self::redirection( 'POST', '/bulk/redirect/reset', array( 'items' => array( $id ) ) )->get_status() );

		$other = new WP_REST_Request( 'POST', '/wp/v2/posts' );
		$this->watcher->rest_request( new WP_REST_Response( array(), 201 ), null, $other );
		$this->watcher->rest_request( new WP_REST_Response( array(), 200 ), null, new WP_REST_Request( 'POST', '/redirection/v1/plugin' ) );
		$this->watcher->rest_request( new WP_REST_Response( array(), 200 ), null, new WP_REST_Request( 'POST', '/redirection/v1/redirection' ) );
		$this->watcher->rest_request( new WP_REST_Response( array(), 200 ), null, new WP_REST_Request( 'POST', '/redirection/v1/redirect/post' ) );
		$this->watcher->rest_request( array(), null, 'not a request' );
		$this->assertSame( array(), $this->watcher->pending() );
	}

	/**
	 * An import is a change, but a dry run isn't, and neither is an answer with an error status.
	 */
	public function test_an_import_is_a_change_unless_it_is_a_dry_run(): void {
		$this->watch();
		$import = static function ( mixed $dry_run ): WP_REST_Request {
			$request = new WP_REST_Request( 'POST', '/redirection/v1/import/file/1' );
			if ( null !== $dry_run ) {
				$request->set_param( 'dry_run', $dry_run );
			}
			return $request;
		};
		$result = array( 'created' => 2 );

		foreach ( array( true, 1, '1', 'TRUE' ) as $dry_run ) {
			$this->assertSame( $result, $this->watcher->rest_request( $result, null, $import( $dry_run ) ) );
		}
		$this->watcher->rest_request( new WP_HTTP_Response( $result, 500 ), null, $import( null ) );
		$this->assertSame( array(), $this->watcher->pending() );

		foreach ( array( null, false, 0, 'false', 'yes', array( 'true' ) ) as $dry_run ) {
			$this->watcher->rest_request( $result, null, $import( $dry_run ) );
		}
		$this->watcher->rest_request( $result, null, new WP_REST_Request( 'POST', '/redirection/v1/import/plugin' ) );
		$this->assertSame(
			array( 'POST /redirection/v1/import/file/1', 'POST /redirection/v1/import/plugin' ),
			$this->watcher->pending()
		);
	}

	/**
	 * Rules changed outside the REST API: WP-CLI, an import, or Redirection's own code, such as
	 * the post monitor.
	 */
	public function test_rule_hooks_are_changes_however_the_rule_changed(): void {
		$this->watch();
		$rule = $this->rule( '/a' );
		$rule->disable();
		$rule->enable();
		$rule->delete();
		do_action( 'redirection_remove_existing', '/new-slug/', 1 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Redirection's own action, which its post monitor fires.

		$this->assertSame(
			array(
				'redirection_redirect_updated',
				'redirection_redirect_disabled',
				'redirection_redirect_enabled',
				'redirection_redirect_deleted',
				'redirection_remove_existing',
			),
			$this->watcher->pending()
		);
	}

	/**
	 * A change to the site-wide flags is a change; other settings aren't.
	 */
	public function test_only_flag_settings_are_changes(): void {
		red_set_options();
		$this->watch();

		red_set_options( array( 'last_group_id' => $this->group ) );
		red_set_options( array( 'support' => true ) );
		$this->assertSame( array(), $this->watcher->pending() );

		red_set_options( array( 'flag_case' => ! FlagResolver::site_flags( get_option( 'redirection_options', false ) )['flag_case'] ) );
		$this->assertSame( array( 'redirection_options' ), $this->watcher->pending() );
	}

	/**
	 * Settings stored for the first time are a change when their flags differ from those of a
	 * site that never stored any.
	 */
	public function test_first_settings_are_a_change_when_their_flags_differ(): void {
		$this->watch();
		delete_option( 'redirection_options' );
		add_option(
			'redirection_options',
			array(
				'flag_case'     => true,
				'flag_trailing' => true,
			)
		);
		$this->assertSame( array(), $this->watcher->pending(), 'The same flags as a site with no settings.' );

		delete_option( 'redirection_options' );
		add_option( 'redirection_options', array( 'support' => true ) );
		$this->assertSame( array( 'redirection_options' ), $this->watcher->pending(), 'No flags stored: case and trailing slashes now count.' );
	}

	/**
	 * Redirection activated or deactivated is a change; another plugin isn't.
	 */
	public function test_redirection_activated_or_deactivated_is_a_change(): void {
		$this->watch();
		do_action( 'deactivated_plugin', 'hello-dolly/hello.php' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own action, which deactivate_plugins() fires.
		$this->assertSame( array(), $this->watcher->pending() );

		$redirection = plugin_basename( REDIRECTION_FILE );
		do_action( 'deactivated_plugin', $redirection ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own action, which deactivate_plugins() fires.
		do_action( 'activated_plugin', $redirection ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own action, which activate_plugin() fires.
		$this->assertSame(
			array( 'deactivated_plugin ' . $redirection, 'activated_plugin ' . $redirection ),
			$this->watcher->pending()
		);
	}

	/**
	 * The module watches for changes: its own watcher sees a change with no test watcher
	 * registered.
	 */
	public function test_the_module_registers_a_watcher(): void {
		$watchers = array();
		foreach ( $GLOBALS['wp_filter']['redirection_redirect_updated']->callbacks ?? array() as $callbacks ) {
			foreach ( $callbacks as $callback ) {
				if ( is_array( $callback['function'] ) && $callback['function'][0] instanceof ChangeWatcher ) {
					$watchers[] = $callback['function'][0];
				}
			}
		}
		$this->assertCount( 1, $watchers );
		$this->assertTrue( has_filter( 'rest_request_after_callbacks', array( $watchers[0], 'rest_request' ) ) !== false );
	}
}

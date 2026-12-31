<?php
/**
 * Notices when Redirection's rules change.
 *
 * @package WPDoctor\AstroHeadlessBridge
 */

namespace WPDoctor\AstroHeadlessBridge\Redirects;

use Closure;
use WP_Error;
use WP_HTTP_Response;
use WP_REST_Request;

/**
 * Watches for changes to what the rules endpoint serves, and announces them once per request, at
 * shutdown: the CHANGED action, with the list of what changed.
 *
 * A change is any of:
 *
 * - A successful write to one of Redirection's REST routes for redirects, groups and imports
 *   (ROUTES). Group toggles, group deletes and bulk actions on every rule write to the table
 *   directly, without Redirection's per-rule hooks, so the route is the only sign of them. A
 *   request that fails, reads, or imports as a dry run changes nothing and is ignored.
 * - Redirection's per-rule hooks (RULE_HOOKS), however the change was made: wp-admin, WP-CLI, an
 *   import, or the post monitor that adds a redirect when a slug changes.
 * - A change to the site-wide flags in redirection_options, from the settings screen, WP-CLI or an
 *   import. Other settings don't change any rule, so they are ignored.
 * - Redirection activated or deactivated: the endpoint serves no rules while it is inactive.
 *
 * At shutdown the response is finished first (fastcgi_finish_request() where PHP-FPM offers it),
 * so whoever made the change doesn't wait for the frontends.
 */
final class ChangeWatcher {

	/**
	 * The action announced at shutdown when the rules changed. Its one argument is the list of
	 * what changed: hook names, `redirection_options`, a plugin event, or a REST method and route.
	 * announce() fires it by name, as the coding standards want hook names written out.
	 */
	public const CHANGED = 'wpdoctor_redirects_changed';

	/**
	 * The shutdown priority: after WordPress flushes its output buffers, at 1.
	 */
	public const PRIORITY = 100;

	/**
	 * Redirection's hooks for a rule that was created, updated, deleted, enabled or disabled, and
	 * the post monitor's, which disables the rules for a post's new URL without a per-rule hook.
	 */
	public const RULE_HOOKS = array(
		'redirection_redirect_updated',
		'redirection_redirect_deleted',
		'redirection_redirect_enabled',
		'redirection_redirect_disabled',
		'redirection_remove_existing',
	);

	/**
	 * Redirection's REST routes that change rules, under its namespace: create and update a
	 * redirect or group, bulk delete, enable and disable (not `reset`, which only zeroes hit
	 * counts), and import from a file or from another plugin.
	 */
	public const ROUTES = '#^/(?:redirect(?:/\d+)?|bulk/redirect/(?:delete|enable|disable)|group(?:/\d+)?|bulk/group/(?:delete|enable|disable)|import/file/\d+|import/plugin)$#D';

	/**
	 * Redirection's REST namespace when it doesn't say otherwise.
	 */
	public const REDIRECTION_NAMESPACE = 'redirection/v1';

	/**
	 * Redirection's option with its site-wide settings.
	 */
	private const OPTIONS = 'redirection_options';

	/**
	 * Finishes the response to the client.
	 *
	 * @var Closure(): void
	 */
	private readonly Closure $finish;

	/**
	 * What changed in this request, each once, in order.
	 *
	 * @var list<string>
	 */
	private array $changes = array();

	/**
	 * Sets up the watcher.
	 *
	 * @param Closure|null $finish Finishes the response to the client. Default: fastcgi_finish_request(),
	 *                             where it exists.
	 * @phpstan-param (Closure(): void)|null $finish
	 */
	public function __construct( ?Closure $finish = null ) {
		$this->finish = $finish ?? static function (): void {
			if ( function_exists( 'fastcgi_finish_request' ) ) {
				fastcgi_finish_request();
			}
		};
	}

	/**
	 * Adds the hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'rest_request_after_callbacks', array( $this, 'rest_request' ), 10, 3 );
		foreach ( self::RULE_HOOKS as $hook ) {
			add_action( $hook, array( $this, 'rule_changed' ), 10, 0 );
		}
		add_action( 'add_option_' . self::OPTIONS, array( $this, 'options_added' ), 10, 2 );
		add_action( 'update_option_' . self::OPTIONS, array( $this, 'options_updated' ), 10, 2 );
		add_action( 'activated_plugin', array( $this, 'plugin_toggled' ), 10, 1 );
		add_action( 'deactivated_plugin', array( $this, 'plugin_toggled' ), 10, 1 );
	}

	/**
	 * After a REST request's callback: a successful write to one of Redirection's rule routes is a
	 * change. Runs on rest_request_after_callbacks, and returns the response unchanged.
	 *
	 * @param mixed $response The response, or a WP_Error.
	 * @param mixed $handler  The route's handler.
	 * @param mixed $request  The request.
	 * @return mixed
	 */
	public function rest_request( mixed $response, mixed $handler, mixed $request ): mixed {
		if ( $request instanceof WP_REST_Request && self::is_rule_write( $request, $response ) ) {
			$this->queue( $request->get_method() . ' ' . $request->get_route() );
		}
		return $response;
	}

	/**
	 * One of Redirection's per-rule hooks ran.
	 *
	 * @return void
	 */
	public function rule_changed(): void {
		$this->queue( (string) current_action() );
	}

	/**
	 * Redirection stored its settings for the first time.
	 *
	 * @param string $option The option's name.
	 * @param mixed  $value  Its value.
	 * @return void
	 */
	public function options_added( string $option, mixed $value ): void {
		$this->options_updated( false, $value );
	}

	/**
	 * Redirection's settings changed: a change if the site-wide flags did.
	 *
	 * @param mixed $old_value The value before, or false when there was none.
	 * @param mixed $new_value The value after.
	 * @return void
	 */
	public function options_updated( mixed $old_value, mixed $new_value ): void {
		$before = FlagResolver::site_flags( $old_value );
		$after  = FlagResolver::site_flags( $new_value );
		// The same flags may be stored in another order.
		ksort( $before );
		ksort( $after );
		if ( $before !== $after ) {
			$this->queue( self::OPTIONS );
		}
	}

	/**
	 * A plugin was activated or deactivated: a change if it was Redirection.
	 *
	 * @param string $plugin The plugin's basename.
	 * @return void
	 */
	public function plugin_toggled( string $plugin ): void {
		if ( defined( 'REDIRECTION_FILE' ) && plugin_basename( constant( 'REDIRECTION_FILE' ) ) === $plugin ) {
			$this->queue( current_action() . ' ' . $plugin );
		}
	}

	/**
	 * What changed so far in this request, and isn't announced yet.
	 *
	 * @return list<string>
	 */
	public function pending(): array {
		return $this->changes;
	}

	/**
	 * Finishes the response and announces the changes, if there are any. Runs on shutdown.
	 *
	 * @return void
	 */
	public function announce(): void {
		$changes = $this->changes;
		if ( array() === $changes ) {
			return;
		}
		$this->changes = array();
		( $this->finish )();

		/**
		 * The rules the redirects endpoint serves have changed. Fires once per request, at
		 * shutdown, after the response is finished.
		 *
		 * @param list<string> $changes What changed, each once, in order.
		 */
		do_action( 'wpdoctor_redirects_changed', $changes );
	}

	/**
	 * Records a change. The first one of the request adds the shutdown hook.
	 *
	 * @param string $change What changed.
	 * @return void
	 */
	private function queue( string $change ): void {
		if ( array() === $this->changes ) {
			add_action( 'shutdown', array( $this, 'announce' ), self::PRIORITY );
		}
		if ( ! in_array( $change, $this->changes, true ) ) {
			$this->changes[] = $change;
		}
	}

	/**
	 * Whether a REST request was a successful write to one of Redirection's rule routes.
	 *
	 * @param WP_REST_Request $request  The request.
	 * @param mixed           $response Its response.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return bool
	 */
	private static function is_rule_write( WP_REST_Request $request, mixed $response ): bool {
		if ( in_array( $request->get_method(), array( 'GET', 'HEAD', 'OPTIONS' ), true ) ) {
			return false;
		}
		if ( $response instanceof WP_Error || ( $response instanceof WP_HTTP_Response && $response->get_status() >= 400 ) ) {
			return false;
		}

		$namespace = '/' . ( defined( 'REDIRECTION_API_NAMESPACE' ) ? constant( 'REDIRECTION_API_NAMESPACE' ) : self::REDIRECTION_NAMESPACE ) . '/';
		$route     = $request->get_route();
		if ( ! str_starts_with( $route, $namespace ) ) {
			return false;
		}
		$route = substr( $route, strlen( $namespace ) - 1 );
		if ( 1 !== preg_match( self::ROUTES, $route ) ) {
			return false;
		}
		return ! ( str_starts_with( $route, '/import/file/' ) && self::is_true( $request->get_param( 'dry_run' ) ) );
	}

	/**
	 * A boolean parameter, read as Redirection reads it: true, 1, or "1" or "true" in any case.
	 *
	 * @param mixed $value The parameter.
	 * @return bool
	 */
	private static function is_true( mixed $value ): bool {
		if ( is_bool( $value ) ) {
			return $value;
		}
		return ( is_int( $value ) || is_string( $value ) ) && in_array( strtolower( (string) $value ), array( '1', 'true' ), true );
	}
}

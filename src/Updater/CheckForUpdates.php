<?php
/**
 * The "Check for updates" link in the plugin's row.
 *
 * @package WPDoctor\RedirectionSync
 */

namespace WPDoctor\RedirectionSync\Updater;

/**
 * A "Check for updates" link in the plugin's row on the Plugins screen, for users who may update
 * plugins. It forgets the updater's last check and WordPress's own, checks again at once, and
 * comes back to the Plugins screen with a notice: a newer version, none, or why the check failed.
 *
 * The link goes to `admin-post.php`, with a nonce.
 */
final class CheckForUpdates {

	/**
	 * The admin-post action, which is also the nonce's.
	 */
	public const ACTION = 'wpdoctor_check_for_updates';

	/**
	 * The query argument that says how the check went, back on the Plugins screen.
	 */
	public const RESULT_ARG = 'wpdoctor-update-check';

	/**
	 * A newer version is available.
	 */
	public const AVAILABLE = 'available';

	/**
	 * The installed version is the newest.
	 */
	public const UP_TO_DATE = 'up-to-date';

	/**
	 * The check failed.
	 */
	public const FAILED = 'failed';

	/**
	 * Sets up the link.
	 *
	 * @param Updater $updater The updater.
	 */
	public function __construct( private readonly Updater $updater ) {
	}

	/**
	 * Adds the hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'plugin_row_meta', array( $this, 'row_meta' ), 10, 2 );
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle_check' ) );
		add_action( 'admin_notices', array( $this, 'notice' ) );
		add_action( 'network_admin_notices', array( $this, 'notice' ) );
	}

	/**
	 * The link's address, with its nonce. Not escaped for HTML.
	 *
	 * @return string
	 */
	public static function url(): string {
		return add_query_arg(
			array(
				'action'   => self::ACTION,
				'_wpnonce' => wp_create_nonce( self::ACTION ),
			),
			admin_url( 'admin-post.php' )
		);
	}

	/**
	 * Adds the link to the plugin's row, for users who may update plugins. Runs on
	 * plugin_row_meta.
	 *
	 * @param mixed $links The row's links.
	 * @param mixed $file  The row's plugin, relative to the plugins folder.
	 * @return mixed
	 */
	public function row_meta( mixed $links, mixed $file ): mixed {
		if ( ! is_array( $links ) || plugin_basename( $this->updater->file() ) !== $file || ! current_user_can( 'update_plugins' ) ) {
			return $links;
		}
		$links[] = '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Check for updates', 'wpdoctor-redirection-sync-for-astro' ) . '</a>';
		return $links;
	}

	/**
	 * Checks, and goes back to the Plugins screen. Runs on admin_post_wpdoctor_check_for_updates.
	 *
	 * @return never
	 */
	public function handle_check(): never {
		wp_safe_redirect( $this->check_now() );
		exit;
	}

	/**
	 * Checks for updates again, now, and gives where to go next: the screen the link was on, or
	 * the Plugins screen, with how the check went. Stops with wp_die() when the nonce or the
	 * capability check fails.
	 *
	 * @return string
	 */
	public function check_now(): string {
		check_admin_referer( self::ACTION );
		if ( ! current_user_can( 'update_plugins' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to update plugins for this site.', 'wpdoctor-redirection-sync-for-astro' ), '', array( 'response' => 403 ) );
		}

		$this->updater->forget();
		delete_site_transient( 'update_plugins' );
		wp_update_plugins();

		$back = wp_get_referer();
		$back = false === $back ? admin_url( 'plugins.php' ) : remove_query_arg( self::RESULT_ARG, $back );
		return add_query_arg( self::RESULT_ARG, $this->result(), $back );
	}

	/**
	 * How the last check went.
	 *
	 * @return string One of AVAILABLE, UP_TO_DATE and FAILED.
	 */
	private function result(): string {
		$repository = $this->updater->own_repository();
		$check      = null === $repository ? null : $this->updater->check( $repository );
		if ( null === $check || $check->has_failed() ) {
			return self::FAILED;
		}
		$newest = $check->newest();
		return null !== $newest && $newest->is_newer_than( WPDOCTOR_RSA_VERSION ) ? self::AVAILABLE : self::UP_TO_DATE;
	}

	/**
	 * After a check: says how it went, on the Plugins screen. Runs on admin_notices and
	 * network_admin_notices.
	 *
	 * @return void
	 */
	public function notice(): void {
		// Only chooses which notice to show; the check itself had its nonce checked.
		$result = isset( $_GET[ self::RESULT_ARG ] ) ? sanitize_key( wp_unslash( $_GET[ self::RESULT_ARG ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! in_array( $result, array( self::AVAILABLE, self::UP_TO_DATE, self::FAILED ), true ) || null === $screen || ! in_array( $screen->id, array( 'plugins', 'plugins-network' ), true ) || ! current_user_can( 'update_plugins' ) ) {
			return;
		}

		$repository = $this->updater->own_repository();
		$check      = null === $repository ? null : $this->updater->check( $repository );
		$name       = esc_html__( 'WPDoctor Redirection Sync for Astro', 'wpdoctor-redirection-sync-for-astro' );
		if ( self::AVAILABLE === $result && null !== $check && null !== $check->newest() ) {
			/* translators: 1: the plugin's name, 2: a version. */
			$text  = sprintf( esc_html__( '%1$s %2$s is available.', 'wpdoctor-redirection-sync-for-astro' ), $name, esc_html( $check->newest()->version ) );
			$class = 'notice-warning';
		} elseif ( self::UP_TO_DATE === $result ) {
			/* translators: %s: the plugin's name. */
			$text  = sprintf( esc_html__( '%s is up to date.', 'wpdoctor-redirection-sync-for-astro' ), $name );
			$class = 'notice-success';
		} else {
			$reason = null === $check || null === $check->error
				? esc_html__( 'The plugin\'s Update URI names no GitHub repository.', 'wpdoctor-redirection-sync-for-astro' )
				: $check->error; // Escaped when the check failed.
			/* translators: 1: the plugin's name, 2: why the check failed. */
			$text  = sprintf( esc_html__( 'Could not check for updates to %1$s: %2$s', 'wpdoctor-redirection-sync-for-astro' ), $name, $reason );
			$class = 'notice-error';
		}
		echo '<div class="notice ' . esc_attr( $class ) . ' is-dismissible"><p>' . wp_kses( $text, array() ) . '</p></div>';
	}
}

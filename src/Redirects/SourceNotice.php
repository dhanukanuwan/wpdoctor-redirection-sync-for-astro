<?php
/**
 * The admin notice when Redirection's rules can't be read.
 *
 * @package WPDoctor\RedirectionSync
 */

namespace WPDoctor\RedirectionSync\Redirects;

use Closure;
use WPDoctor\RedirectionSync\Admin\SettingsPage;

/**
 * Tells administrators when redirect sync is on but has nothing to sync: Redirection isn't
 * active, or its table is missing. The frontends then get an empty list of rules.
 *
 * Shown on the Dashboard, the Plugins screen and the plugin's settings screen, to users who can
 * manage options.
 */
final class SourceNotice {

	/**
	 * The screens the notice appears on.
	 */
	public const SCREENS = array( 'dashboard', 'plugins', 'settings_page_' . SettingsPage::SLUG );

	/**
	 * Sets up the notice.
	 *
	 * @param Closure $source Gives the rule source to check, when the notice is about to show.
	 * @phpstan-param Closure(): RuleSource $source
	 */
	public function __construct( private readonly Closure $source ) {
	}

	/**
	 * Adds the hook.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'admin_notices', array( $this, 'render' ) );
	}

	/**
	 * Prints the notice, when there is something to say, on the screens it belongs on.
	 *
	 * @return void
	 */
	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$screen = get_current_screen();
		if ( null === $screen || ! in_array( $screen->id, self::SCREENS, true ) ) {
			return;
		}

		$source  = ( $this->source )();
		$message = self::message( $source->state(), $source->table() );
		if ( null !== $message ) {
			printf( '<div class="notice notice-warning"><p>%s</p></div>', esc_html( $message ) );
		}
	}

	/**
	 * The notice's text for a state.
	 *
	 * @param SourceState $state The rule source's state.
	 * @param string      $table The rules table's full name.
	 * @return string|null Null when the rules can be read.
	 */
	public static function message( SourceState $state, string $table ): ?string {
		return match ( $state ) {
			SourceState::RedirectionInactive => __( 'Redirect sync needs the Redirection plugin, and it isn\'t active: the frontends get no redirects. Activate Redirection, or switch the Redirect sync module off.', 'wpdoctor-redirection-sync-for-astro' ),
			/* translators: %s: a database table's name, such as wp_redirection_items. */
			SourceState::TableMissing        => sprintf( __( 'Redirect sync can\'t find Redirection\'s table, %s, so the frontends get no redirects. Open Tools → Redirection to finish its setup.', 'wpdoctor-redirection-sync-for-astro' ), $table ),
			SourceState::QueryFailed         => __( 'Redirect sync couldn\'t read Redirection\'s rules from the database. The frontends keep the rules they have.', 'wpdoctor-redirection-sync-for-astro' ),
			SourceState::Ready               => null,
		};
	}
}

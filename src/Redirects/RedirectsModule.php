<?php
/**
 * The redirect sync module.
 *
 * @package WPDoctor\AstroHeadlessBridge
 */

namespace WPDoctor\AstroHeadlessBridge\Redirects;

use WPDoctor\AstroHeadlessBridge\Module;

/**
 * Redirect sync: serves the Redirection plugin's enabled rules to the Astro frontend, and tells
 * the frontend when they change. On by default, since it is the plugin's first feature.
 */
final class RedirectsModule implements Module {

	/**
	 * The module's ID.
	 */
	public const ID = 'redirects';

	/**
	 * {@inheritDoc}
	 */
	public function id(): string {
		return self::ID;
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return __( 'Redirect sync', 'wpdoctor-astro-headless-bridge' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function description(): string {
		return __( 'Applies the Redirection plugin\'s redirects on the Astro frontend, and updates them there within about a minute of every change.', 'wpdoctor-astro-headless-bridge' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function enabled_by_default(): bool {
		return true;
	}

	/**
	 * {@inheritDoc}
	 */
	public function register(): void {
		( new SourceNotice( RuleSource::from_wordpress( ... ) ) )->register();
		( new RedirectSettings() )->register();
		( new RulesEndpoint() )->register();
		( new ChangeWatcher() )->register();
		$status   = new StatusStore();
		$notifier = new Notifier( $status );
		$notifier->register();
		( new StatusPanel( $notifier, $status ) )->register();
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			RedirectsCommand::add( $notifier, $status );
		}
	}

	/**
	 * {@inheritDoc}
	 *
	 * Cancels every pending retry.
	 */
	public function deactivate(): void {
		( new RetryQueue() )->cancel_all();
	}
}

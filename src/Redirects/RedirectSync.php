<?php
/**
 * Redirect sync, the plugin's one feature.
 *
 * @package WPDoctor\RedirectionSync
 */

namespace WPDoctor\RedirectionSync\Redirects;

/**
 * Redirect sync: serves the Redirection plugin's enabled rules to the Astro frontends, and tells
 * the frontends when they change. The plugin registers it on every request.
 */
final class RedirectSync {

	/**
	 * Adds the hooks: the notice, the settings, the rules endpoint, the change watcher, the
	 * report endpoint, the notifier, the status panel and, under WP-CLI, the commands.
	 *
	 * @return void
	 */
	public function register(): void {
		( new SourceNotice( RuleSource::from_wordpress( ... ) ) )->register();
		( new RedirectSettings() )->register();
		( new RulesEndpoint() )->register();
		( new ChangeWatcher() )->register();
		$status = new StatusStore();
		( new ReportEndpoint( $status ) )->register();
		$notifier = new Notifier( $status );
		$notifier->register();
		( new StatusPanel( $notifier, $status ) )->register();
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			RedirectsCommand::add( $notifier, $status );
		}
	}

	/**
	 * Cleans up what keeps running between requests, when the plugin is deactivated: cancels
	 * every pending retry. The settings stay.
	 *
	 * @return void
	 */
	public function deactivate(): void {
		( new RetryQueue() )->cancel_all();
	}
}

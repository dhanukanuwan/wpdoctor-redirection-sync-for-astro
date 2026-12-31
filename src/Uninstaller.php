<?php
/**
 * What uninstalling the plugin removes.
 *
 * @package WPDoctor\AstroHeadlessBridge
 */

namespace WPDoctor\AstroHeadlessBridge;

/**
 * Removes everything the plugin keeps in the database, on every site of a network: its options,
 * its transients and its scheduled events, and the network's site transients. Redirection's data,
 * and anything another plugin keeps, stays.
 *
 * The plugin's uninstall.php runs this without the rest of the plugin, which may never have
 * loaded (on a PHP or WordPress too old for it, or without its Composer autoloader). So, like Requirements, it uses
 * no syntax newer than PHP 7.0 and no other class of the plugin. Each name below must be kept
 * equal to the constant that stores it; the uninstall test fails on anything left behind.
 */
final class Uninstaller {

	/**
	 * The options: FrontendUrls::OPTION, ModuleRegistry::OPTION, Secret::OPTION,
	 * StatusStore::OPTION and SyncPath::OPTION.
	 */
	const OPTIONS = array(
		'wpdoctor_frontends',
		'wpdoctor_modules',
		'wpdoctor_secret',
		'wpdoctor_redirects_status',
		'wpdoctor_redirects_sync_path',
	);

	/**
	 * The start of the transients' names: SettingsPage's new secret, by user ID.
	 */
	const TRANSIENT_PREFIXES = array( 'wpdoctor_new_secret_' );

	/**
	 * The scheduled events' hooks: RetryQueue::HOOK.
	 */
	const CRON_HOOKS = array( 'wpdoctor_redirects_retry' );

	/**
	 * The site transients, one for a whole network: Updater::CACHE.
	 */
	const SITE_TRANSIENTS = array( 'wpdoctor_update_check' );

	/**
	 * Removes the plugin's data from the network and every site.
	 *
	 * @return void
	 */
	public static function run() {
		foreach ( self::SITE_TRANSIENTS as $transient ) {
			delete_site_transient( $transient );
		}
		if ( ! is_multisite() ) {
			self::clean_site();
			return;
		}
		$site_ids = get_sites(
			array(
				'fields'                 => 'ids',
				'number'                 => 0,
				'update_site_meta_cache' => false,
			)
		);
		foreach ( $site_ids as $site_id ) {
			switch_to_blog( (int) $site_id );
			self::clean_site();
			restore_current_blog();
		}
	}

	/**
	 * Removes the plugin's data from the current site.
	 *
	 * @return void
	 */
	public static function clean_site() {
		global $wpdb;

		foreach ( self::OPTIONS as $option ) {
			delete_option( $option );
		}
		foreach ( self::CRON_HOOKS as $hook ) {
			wp_unschedule_hook( $hook );
		}

		// Transients are named by user, so they are found in the options table. With a persistent
		// object cache they live in the cache instead, and expire there within 10 minutes.
		foreach ( self::TRANSIENT_PREFIXES as $prefix ) {
			$names = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- No API lists transients by prefix, and uninstalling runs once.
				$wpdb->prepare(
					"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
					$wpdb->esc_like( '_transient_' . $prefix ) . '%'
				)
			);
			foreach ( $names as $name ) {
				delete_transient( substr( $name, strlen( '_transient_' ) ) );
			}
		}
	}
}

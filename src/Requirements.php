<?php
/**
 * The PHP and WordPress versions the plugin needs.
 *
 * @package WPDoctor\RedirectionSync
 */

namespace WPDoctor\RedirectionSync;

/**
 * Checks the PHP and WordPress versions before anything else of the plugin is loaded. When either
 * is too old, the plugin shows an admin notice and loads nothing else.
 *
 * WordPress refuses to activate a plugin whose "Requires PHP" or "Requires at least" header isn't
 * met, but a plugin that is already active keeps loading after the host moves to an older PHP or
 * WordPress. This class runs on such a site, so it uses no syntax newer than PHP 7.0: the rest of
 * the plugin needs 8.3 and is never loaded there.
 */
final class Requirements {

	/**
	 * The oldest PHP release the plugin runs on. Keep it equal to the "Requires PHP" header.
	 */
	const PHP = '8.3';

	/**
	 * The oldest WordPress release the plugin runs on. Keep it equal to the "Requires at least"
	 * header.
	 */
	const WORDPRESS = '6.7';

	/**
	 * The requirements that aren't met.
	 *
	 * @param string $php_version       The running PHP version, such as PHP_VERSION.
	 * @param string $wordpress_version The running WordPress version.
	 * @return array<int, array{name: string, required: string, current: string}> Empty when both
	 *         are met.
	 */
	public static function unmet( $php_version, $wordpress_version ) {
		$unmet = array();
		if ( version_compare( $php_version, self::PHP, '<' ) ) {
			$unmet[] = array(
				'name'     => 'PHP',
				'required' => self::PHP,
				'current'  => $php_version,
			);
		}
		if ( version_compare( $wordpress_version, self::WORDPRESS, '<' ) ) {
			$unmet[] = array(
				'name'     => 'WordPress',
				'required' => self::WORDPRESS,
				'current'  => $wordpress_version,
			);
		}
		return $unmet;
	}

	/**
	 * Shows an admin notice for unmet requirements, to users who manage plugins.
	 *
	 * @param array<int, array{name: string, required: string, current: string}> $unmet What
	 *        unmet() returned.
	 * @return void
	 */
	public static function show_notice( array $unmet ) {
		add_action(
			'admin_notices',
			static function () use ( $unmet ) {
				if ( ! current_user_can( 'activate_plugins' ) ) {
					return;
				}
				echo '<div class="notice notice-error"><p>';
				echo esc_html__( 'WPDoctor Redirection Sync for Astro is not running.', 'wpdoctor-redirection-sync-for-astro' );
				foreach ( $unmet as $requirement ) {
					echo ' ';
					echo esc_html(
						sprintf(
							/* translators: 1: PHP or WordPress, 2: the version the plugin needs, 3: the version the site runs. */
							__( 'It needs %1$s %2$s or later; this site runs %1$s %3$s.', 'wpdoctor-redirection-sync-for-astro' ),
							$requirement['name'],
							$requirement['required'],
							$requirement['current']
						)
					);
				}
				echo '</p></div>';
			}
		);
	}

	/**
	 * Shows an admin notice when the Composer autoloader is missing: a copy from git that
	 * `composer install` hasn't been run in. Release zips always include it.
	 *
	 * @return void
	 */
	public static function show_missing_autoloader_notice() {
		add_action(
			'admin_notices',
			static function () {
				if ( ! current_user_can( 'activate_plugins' ) ) {
					return;
				}
				echo '<div class="notice notice-error"><p>';
				echo esc_html__( 'WPDoctor Redirection Sync for Astro is not running: its vendor folder is missing. Run composer install in the plugin\'s folder, or install the plugin from a release zip.', 'wpdoctor-redirection-sync-for-astro' );
				echo '</p></div>';
			}
		);
	}
}

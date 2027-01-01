<?php
/**
 * Plugin Name:       WPDoctor Redirection Sync for Astro
 * Plugin URI:        https://wpdoctor.se/en/docs/redirect-sync/
 * Description:       Syncs the redirects managed in the Redirection plugin to a headless Astro site.
 * Version:           0.1.0
 * Requires at least: 6.7
 * Requires PHP:      8.3
 * Requires Plugins:  redirection
 * Author:            Dhanuka Gunarathna
 * Author URI:        https://wpdoctor.se/
 * License:           GPL-3.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-3.0.html
 * Text Domain:       wpdoctor-redirection-sync-for-astro
 * Update URI:        https://github.com/dhanukanuwan/wpdoctor-redirection-sync-for-astro
 *
 * @package WPDoctor\RedirectionSync
 */

defined( 'ABSPATH' ) || exit;

define( 'WPDOCTOR_RSA_VERSION', '0.1.0' );
define( 'WPDOCTOR_RSA_FILE', __FILE__ );

// Checked first, with a class that parses on PHP 7.0 and later: the rest of the plugin needs 8.3.
require_once __DIR__ . '/src/Requirements.php';

$wpdoctor_rsa_unmet = WPDoctor\RedirectionSync\Requirements::unmet( PHP_VERSION, (string) get_bloginfo( 'version' ) );
if ( array() !== $wpdoctor_rsa_unmet ) {
	WPDoctor\RedirectionSync\Requirements::show_notice( $wpdoctor_rsa_unmet );
	return;
}
unset( $wpdoctor_rsa_unmet );

if ( ! is_readable( __DIR__ . '/vendor/autoload.php' ) ) {
	WPDoctor\RedirectionSync\Requirements::show_missing_autoloader_notice();
	return;
}
require_once __DIR__ . '/vendor/autoload.php';

WPDoctor\RedirectionSync\Plugin::start( __FILE__ );

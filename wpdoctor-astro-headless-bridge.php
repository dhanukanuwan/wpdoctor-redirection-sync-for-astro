<?php
/**
 * Plugin Name:       WPDoctor Astro Headless Bridge
 * Plugin URI:        https://wpdoctor.se/
 * Description:       Connects WordPress to a headless Astro frontend. Keeps the frontend's redirects in sync with the Redirection plugin.
 * Version:           0.0.0
 * Requires at least: 6.7
 * Requires PHP:      8.3
 * Author:            Dhanuka Gunarathna
 * Author URI:        https://wpdoctor.se/
 * License:           GPL-3.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-3.0.html
 * Text Domain:       wpdoctor-astro-headless-bridge
 * Update URI:        https://github.com/dhanukanuwan/wpdoctor-astro-headless-bridge
 *
 * @package WPDoctor\AstroHeadlessBridge
 */

defined( 'ABSPATH' ) || exit;

define( 'WPDOCTOR_AHB_VERSION', '0.0.0' );
define( 'WPDOCTOR_AHB_FILE', __FILE__ );

// Checked first, with a class that parses on PHP 7.0 and later: the rest of the plugin needs 8.3.
require_once __DIR__ . '/src/Requirements.php';

$wpdoctor_ahb_unmet = WPDoctor\AstroHeadlessBridge\Requirements::unmet( PHP_VERSION, (string) get_bloginfo( 'version' ) );
if ( array() !== $wpdoctor_ahb_unmet ) {
	WPDoctor\AstroHeadlessBridge\Requirements::show_notice( $wpdoctor_ahb_unmet );
	return;
}
unset( $wpdoctor_ahb_unmet );

if ( ! is_readable( __DIR__ . '/vendor/autoload.php' ) ) {
	WPDoctor\AstroHeadlessBridge\Requirements::show_missing_autoloader_notice();
	return;
}
require_once __DIR__ . '/vendor/autoload.php';

WPDoctor\AstroHeadlessBridge\Plugin::start( __FILE__ );

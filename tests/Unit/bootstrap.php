<?php
/**
 * Bootstrap for the unit suite: loads the plugin without WordPress.
 *
 * @package WPDoctor\RedirectionSync
 */

// The main file stops unless WordPress is loading it. These tests stand in for WordPress.
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress's own constant, which the main file checks for.
}

require_once dirname( __DIR__, 2 ) . '/vendor/autoload.php';
require_once __DIR__ . '/wordpress-stubs.php';
require_once dirname( __DIR__, 2 ) . '/wpdoctor-redirection-sync-for-astro.php';

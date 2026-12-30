<?php
/**
 * Bootstrap for the integration suite: the WordPress test library, as wp-env provides it.
 *
 * @package WPDoctor\AstroHeadlessBridge
 */

$wpdoctor_tests_dir = getenv( 'WP_TESTS_DIR' );

if ( false === $wpdoctor_tests_dir || ! is_file( $wpdoctor_tests_dir . '/includes/functions.php' ) ) {
	fwrite( STDERR, "The WordPress test library was not found. Run this suite inside wp-env: pnpm test:php:integration\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- No WordPress yet, and PHPUnit's own output must stay clean.
	exit( 1 );
}

// Our settings, with a table prefix of their own, in place of the file wp-env provides.
define( 'WP_TESTS_CONFIG_FILE_PATH', __DIR__ . '/wp-tests-config.php' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- The test library reads this name.

// PHPUnit Polyfills, which the test library requires, and our own classes.
require_once dirname( __DIR__, 2 ) . '/vendor/autoload.php';
require_once $wpdoctor_tests_dir . '/includes/functions.php';

tests_add_filter(
	'muplugins_loaded',
	static function (): void {
		require dirname( __DIR__, 2 ) . '/wpdoctor-astro-headless-bridge.php';
	}
);

require $wpdoctor_tests_dir . '/includes/bootstrap.php';

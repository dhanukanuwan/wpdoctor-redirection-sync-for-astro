<?php
/**
 * Bootstrap for the integration suite: the WordPress test library, as wp-env provides it.
 *
 * @package WPDoctor\RedirectionSync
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

// Redirection, as wp-env installs it (.wp-env.json pins the release). The plugin reads its table
// and options, and the tests compare the plugin's results with Redirection's own classes.
$wpdoctor_redirection = '/var/www/html/wp-content/plugins/redirection/redirection.php';
if ( ! is_file( $wpdoctor_redirection ) ) {
	fwrite( STDERR, "Redirection was not found at {$wpdoctor_redirection}. Run this suite inside wp-env: pnpm test:php:integration\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- No WordPress yet, and PHPUnit's own output must stay clean.
	exit( 1 );
}

tests_add_filter(
	'muplugins_loaded',
	static function () use ( $wpdoctor_redirection ): void {
		require $wpdoctor_redirection;
		require dirname( __DIR__, 2 ) . '/wpdoctor-redirection-sync-for-astro.php';
	}
);

require $wpdoctor_tests_dir . '/includes/bootstrap.php';

// Redirection's tables, from its own schema, as its activation creates them. The test library
// drops every table under its prefix when the suite starts, so each run begins with them empty.
// Created here, outside the tests' transactions, so they are real tables and not temporary ones.
foreach ( ( new Redirection\Database\Schema\Latest() )->get_all_tables() as $wpdoctor_sql ) {
	$GLOBALS['wpdb']->query( $wpdoctor_sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Redirection's own CREATE TABLE statements, with no input.
}

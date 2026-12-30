<?php
/**
 * WordPress test library settings for wp-env.
 *
 * Replaces the file wp-env provides, which uses the local site's own table prefix: the test
 * library drops and reinstalls every table under its prefix, so the tests get their own.
 *
 * @package WPDoctor\AstroHeadlessBridge
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- The test library reads these names.

define( 'ABSPATH', '/var/www/html/' );

define( 'DB_NAME', getenv( 'WORDPRESS_DB_NAME' ) ? getenv( 'WORDPRESS_DB_NAME' ) : 'wordpress' );
define( 'DB_USER', getenv( 'WORDPRESS_DB_USER' ) ? getenv( 'WORDPRESS_DB_USER' ) : 'root' );
define( 'DB_PASSWORD', getenv( 'WORDPRESS_DB_PASSWORD' ) ? getenv( 'WORDPRESS_DB_PASSWORD' ) : 'password' );
define( 'DB_HOST', getenv( 'WORDPRESS_DB_HOST' ) ? getenv( 'WORDPRESS_DB_HOST' ) : 'mysql' );
define( 'DB_CHARSET', 'utf8mb4' );
define( 'DB_COLLATE', '' );

// The local site uses wp_. Never point the tests at a prefix that holds real content.
$table_prefix = 'wpdoctortests_'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- wp-config.php sets this global; this file stands in for it.

define( 'WP_TESTS_DOMAIN', 'example.org' );
define( 'WP_TESTS_EMAIL', 'admin@example.org' );
define( 'WP_TESTS_TITLE', 'Test Blog' );
define( 'WP_PHP_BINARY', 'php' );
define( 'WPLANG', '' );

define( 'WP_DEBUG', true );

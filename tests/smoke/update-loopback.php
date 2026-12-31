<?php
/**
 * For the dashboard update test (scripts/update-test.sh) only: a must-use plugin that the test
 * copies into the zip's wp-env while it runs, and deletes afterwards.
 *
 * After an automatic update, WordPress requests the site's home page to check for a fatal error
 * (with a wp_scrape_key in the query), and rolls the update back if that request fails. In wp-env
 * the site's address, http://localhost:8891, is the host computer's, which the containers don't
 * reach; both reach the web server as http://wordpress/. So that one request goes there instead,
 * with the site's host name, as a real site's request to itself would. Other requests to the site,
 * such as WP-Cron starting itself, still fail as before, so the test alone decides when WP-Cron
 * runs. WordPress's email about the update isn't sent: the containers can't send mail.
 *
 * @package WPDoctor\AstroHeadlessBridge
 */

add_filter(
	'pre_http_request',
	static function ( $preempt, $args, $url ) {
		$home = home_url( '/' );
		if ( false !== $preempt || ! is_string( $url ) || ! str_starts_with( $url, $home ) || ! str_contains( $url, 'wp_scrape_key=' ) ) {
			return $preempt;
		}

		$args            = is_array( $args ) ? $args : array();
		$headers         = isset( $args['headers'] ) && is_array( $args['headers'] ) ? $args['headers'] : array();
		$host            = wp_parse_url( $home, PHP_URL_HOST );
		$port            = wp_parse_url( $home, PHP_URL_PORT );
		$headers['Host'] = ( is_string( $host ) ? $host : 'localhost' ) . ( is_int( $port ) ? ':' . $port : '' );
		$args['headers'] = $headers;

		return wp_remote_request( 'http://wordpress/' . substr( $url, strlen( $home ) ), $args );
	},
	10,
	3
);

add_filter( 'auto_plugin_update_send_email', '__return_false' );

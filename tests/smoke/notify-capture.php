<?php
/**
 * For the smoke script, loaded into a WP-CLI run with `wp --require=<this file>`: answers every
 * HTTP request of the run as a frontend that accepts the notify (202 with its ID), and appends a
 * line for each to wp-content/wpdoctor-smoke-notifies.txt: its URL, and `signed` when its
 * signature verifies with the site's secret for its path and body, else `unsigned`.
 *
 * @package WPDoctor\RedirectionSync
 */

use WPDoctor\RedirectionSync\Core\Secret;
use WPDoctor\RedirectionSync\Core\Signer;

WP_CLI::add_wp_hook(
	'pre_http_request',
	static function ( $preempt, $args, $url ) {
		$args    = is_array( $args ) ? $args : array();
		$url     = is_string( $url ) ? $url : '';
		$headers = isset( $args['headers'] ) && is_array( $args['headers'] ) ? $args['headers'] : array();
		$body    = isset( $args['body'] ) && is_string( $args['body'] ) ? $args['body'] : '';
		$path    = wp_parse_url( $url, PHP_URL_PATH );
		$signer  = Secret::from_wordpress()->signer();
		$signed  = null !== $signer && $signer->verify(
			isset( $args['method'] ) && is_string( $args['method'] ) ? $args['method'] : 'GET',
			is_string( $path ) ? $path : '/',
			$body,
			isset( $headers[ Signer::TIMESTAMP_HEADER ] ) && is_string( $headers[ Signer::TIMESTAMP_HEADER ] ) ? $headers[ Signer::TIMESTAMP_HEADER ] : null,
			isset( $headers[ Signer::SIGNATURE_HEADER ] ) && is_string( $headers[ Signer::SIGNATURE_HEADER ] ) ? $headers[ Signer::SIGNATURE_HEADER ] : null
		)->is_valid();

		file_put_contents( WP_CONTENT_DIR . '/wpdoctor-smoke-notifies.txt', $url . ' ' . ( $signed ? 'signed' : 'unsigned' ) . "\n", FILE_APPEND ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- A record for the smoke script, outside any request.

		$notify = json_decode( $body, true );
		return array(
			'headers'  => array(),
			'body'     => (string) wp_json_encode( array( 'id' => is_array( $notify ) ? ( $notify['id'] ?? null ) : null ) ),
			'response' => array(
				'code'    => 202,
				'message' => 'Accepted',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	},
	10,
	3
);

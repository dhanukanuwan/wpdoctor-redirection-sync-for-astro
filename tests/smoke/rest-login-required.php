<?php
/**
 * Plugin Name: WPDoctor smoke: REST API for logged-in users only
 * Description: Refuses every REST API request from someone not logged in, unless something before has decided, as the REST API handbook's example does. scripts/smoke-plugin.sh copies it into mu-plugins for one step and deletes it afterwards.
 *
 * @package WPDoctor\AstroHeadlessBridge
 */

add_filter(
	'rest_authentication_errors',
	static function ( $result ) {
		if ( true === $result || is_wp_error( $result ) ) {
			return $result;
		}
		if ( ! is_user_logged_in() ) {
			return new WP_Error( 'rest_not_logged_in', 'You are not currently logged in.', array( 'status' => 401 ) );
		}
		return $result;
	}
);

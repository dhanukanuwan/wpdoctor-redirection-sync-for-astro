<?php
/**
 * The few WordPress functions the main plugin file calls while it loads, for the unit suite,
 * which has no WordPress. They record what the plugin asked for and do nothing else.
 *
 * @package WPDoctor\AstroHeadlessBridge
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Stand-ins for WordPress's own functions.

/**
 * The hooks the plugin added, as `[hook, callback]`, in order.
 *
 * @var list<array{0: string, 1: mixed}> $GLOBALS['wpdoctor_unit_hooks']
 */
$GLOBALS['wpdoctor_unit_hooks'] = array();

if ( ! function_exists( 'get_bloginfo' ) ) {
	/**
	 * The WordPress version the unit suite pretends to be.
	 *
	 * @param string $show What to return; only "version" is used.
	 * @return string
	 */
	function get_bloginfo( $show = '' ) {
		return 'version' === $show ? '7.2' : '';
	}
}

if ( ! function_exists( 'add_action' ) ) {
	/**
	 * Records an action.
	 *
	 * @param string $hook     The action.
	 * @param mixed  $callback The callback.
	 * @return true
	 */
	function add_action( $hook, $callback ) {
		$GLOBALS['wpdoctor_unit_hooks'][] = array( $hook, $callback );
		return true;
	}
}

if ( ! function_exists( 'register_activation_hook' ) ) {
	/**
	 * Records the activation hook.
	 *
	 * @param string $file     The plugin file.
	 * @param mixed  $callback The callback.
	 * @return void
	 */
	function register_activation_hook( $file, $callback ) {
		$GLOBALS['wpdoctor_unit_hooks'][] = array( 'activate_' . basename( $file ), $callback );
	}
}

if ( ! function_exists( 'register_deactivation_hook' ) ) {
	/**
	 * Records the deactivation hook.
	 *
	 * @param string $file     The plugin file.
	 * @param mixed  $callback The callback.
	 * @return void
	 */
	function register_deactivation_hook( $file, $callback ) {
		$GLOBALS['wpdoctor_unit_hooks'][] = array( 'deactivate_' . basename( $file ), $callback );
	}
}

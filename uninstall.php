<?php
/**
 * Runs when the plugin is deleted from the Plugins screen, or with `wp plugin uninstall`: removes
 * its options, transients and scheduled events, on every site of a network.
 *
 * @package WPDoctor\AstroHeadlessBridge
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// Only this class, which parses on PHP 7.0 and later: the rest of the plugin may never have loaded.
require_once __DIR__ . '/src/Uninstaller.php';

WPDoctor\AstroHeadlessBridge\Uninstaller::run();

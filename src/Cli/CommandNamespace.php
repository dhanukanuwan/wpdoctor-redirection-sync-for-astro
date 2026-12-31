<?php
/**
 * The `wp wpdoctor` namespace. Its class comment is the namespace's help in WP-CLI.
 *
 * WP-CLI adds a namespace only while no command of that name exists, so another WPDoctor plugin
 * can add the same one. Only loaded while WP-CLI is running.
 *
 * @package WPDoctor\AstroHeadlessBridge
 */

namespace WPDoctor\AstroHeadlessBridge\Cli;

/**
 * Manages WPDoctor Astro Headless Bridge, which connects this site to its Astro frontends.
 */
final class CommandNamespace extends \WP_CLI\Dispatcher\CommandNamespace {
}

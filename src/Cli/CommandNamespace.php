<?php
/**
 * The `wp wpdoctor` namespace. Its class comment is the namespace's help in WP-CLI.
 *
 * WP-CLI adds a namespace only while no command of that name exists, so another WPDoctor plugin
 * can add the same one. Only loaded while WP-CLI is running.
 *
 * @package WPDoctor\RedirectionSync
 */

namespace WPDoctor\RedirectionSync\Cli;

/**
 * Manages WPDoctor Redirection Sync for Astro, which syncs the Redirection plugin's redirects to this
 * site's Astro frontends.
 */
final class CommandNamespace extends \WP_CLI\Dispatcher\CommandNamespace {
}

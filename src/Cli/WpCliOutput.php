<?php
/**
 * Output through WP-CLI.
 *
 * @package WPDoctor\AstroHeadlessBridge
 */

namespace WPDoctor\AstroHeadlessBridge\Cli;

use WP_CLI;
use WP_CLI\Utils;

/**
 * Writes through WP_CLI, as a command run by `wp` does. Only made while WP-CLI is running.
 */
final class WpCliOutput implements Output {

	/**
	 * Writes a line to standard output.
	 *
	 * @param string $text The line.
	 * @return void
	 */
	public function line( string $text ): void {
		WP_CLI::line( $text );
	}

	/**
	 * Writes a success message.
	 *
	 * @param string $text The message.
	 * @return void
	 */
	public function success( string $text ): void {
		WP_CLI::success( $text );
	}

	/**
	 * Writes a warning to standard error.
	 *
	 * @param string $text The warning.
	 * @return void
	 */
	public function warning( string $text ): void {
		WP_CLI::warning( $text );
	}

	/**
	 * Writes an error to standard error and stops with exit status 1.
	 *
	 * @param string $text The error.
	 * @return never
	 */
	public function error( string $text ): never {
		WP_CLI::error( $text );
	}

	/**
	 * Writes a list of items in a format, with WP-CLI's formatter.
	 *
	 * @param string $format The format.
	 * @param array  $items  The items, each with every field.
	 * @param array  $fields The fields, in order.
	 * @phpstan-param list<array<string, mixed>> $items
	 * @phpstan-param list<string> $fields
	 * @return void
	 */
	public function items( string $format, array $items, array $fields ): void {
		Utils\format_items( $format, $items, $fields );
	}
}

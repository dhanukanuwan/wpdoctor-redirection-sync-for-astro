<?php
/**
 * Where a WP-CLI command writes.
 *
 * @package WPDoctor\AstroHeadlessBridge
 */

namespace WPDoctor\AstroHeadlessBridge\Cli;

/**
 * What the plugin's commands write, and how they stop with an error. WpCliOutput writes through
 * WP-CLI; the tests record it instead, since WP-CLI isn't loaded there.
 */
interface Output {

	/**
	 * Writes a line to standard output.
	 *
	 * @param string $text The line.
	 * @return void
	 */
	public function line( string $text ): void;

	/**
	 * Writes a success message.
	 *
	 * @param string $text The message.
	 * @return void
	 */
	public function success( string $text ): void;

	/**
	 * Writes a warning to standard error.
	 *
	 * @param string $text The warning.
	 * @return void
	 */
	public function warning( string $text ): void;

	/**
	 * Writes an error to standard error and stops with exit status 1.
	 *
	 * @param string $text The error.
	 * @return never
	 */
	public function error( string $text ): never;

	/**
	 * Writes a list of items in a format: table, json, csv, yaml, ids or count.
	 *
	 * @param string $format The format.
	 * @param array  $items  The items, each with every field.
	 * @param array  $fields The fields, in order.
	 * @phpstan-param list<array<string, mixed>> $items
	 * @phpstan-param list<string> $fields
	 * @return void
	 */
	public function items( string $format, array $items, array $fields ): void;
}

<?php
/**
 * A command's output, recorded.
 *
 * @package WPDoctor\AstroHeadlessBridge
 */

namespace WPDoctor\AstroHeadlessBridge\Tests\Integration;

use RuntimeException;
use WPDoctor\AstroHeadlessBridge\Cli\Output;

/**
 * Records what a command writes, in place of WP-CLI, which isn't loaded in the test suite. An
 * error is recorded and thrown, as WP_CLI::error() stops the command.
 */
final class RecordingOutput implements Output {

	/**
	 * What was written, in order: each a kind (line, success, warning, error) and its text.
	 *
	 * @var list<array{string, string}>
	 */
	public array $written = array();

	/**
	 * The lists of items written, each with its format and fields.
	 *
	 * @var list<array{format: string, items: list<array<string, mixed>>, fields: list<string>}>
	 */
	public array $lists = array();

	/**
	 * Records a line.
	 *
	 * @param string $text The line.
	 * @return void
	 */
	public function line( string $text ): void {
		$this->written[] = array( 'line', $text );
	}

	/**
	 * Records a success message.
	 *
	 * @param string $text The message.
	 * @return void
	 */
	public function success( string $text ): void {
		$this->written[] = array( 'success', $text );
	}

	/**
	 * Records a warning.
	 *
	 * @param string $text The warning.
	 * @return void
	 */
	public function warning( string $text ): void {
		$this->written[] = array( 'warning', $text );
	}

	/**
	 * Records an error, and stops the command.
	 *
	 * @param string $text The error.
	 * @return never
	 * @throws RuntimeException Always, with the error.
	 */
	public function error( string $text ): never {
		$this->written[] = array( 'error', $text );
		throw new RuntimeException( $text ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A test's exception, never printed as HTML.
	}

	/**
	 * Records a list of items.
	 *
	 * @param string $format The format.
	 * @param array  $items  The items.
	 * @param array  $fields The fields.
	 * @phpstan-param list<array<string, mixed>> $items
	 * @phpstan-param list<string> $fields
	 * @return void
	 */
	public function items( string $format, array $items, array $fields ): void {
		$this->lists[] = array(
			'format' => $format,
			'items'  => $items,
			'fields' => $fields,
		);
	}
}

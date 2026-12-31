<?php
/**
 * A plugin readme, in the wordpress.org format.
 *
 * @package WPDoctor\AstroHeadlessBridge
 */

namespace WPDoctor\AstroHeadlessBridge\Updater;

/**
 * The parts of a release's readme.txt the updater uses: the headers below the plugin's name
 * (`Requires at least`, `Tested up to`, `Requires PHP`), up to the first blank line after them,
 * and the sections (`== Description ==`).
 *
 * No WordPress function is used here, so the unit suite tests it.
 */
final class Readme {

	/**
	 * Sets up the readme.
	 *
	 * @param array<string, string> $headers  The headers, by lowercase name.
	 * @param array<string, string> $sections Each section's text, trimmed, by lowercase name.
	 */
	private function __construct( private readonly array $headers, private readonly array $sections ) {
	}

	/**
	 * Reads a readme.
	 *
	 * @param string $text The readme.
	 * @return Readme
	 */
	public static function parse( string $text ): self {
		$headers    = array();
		$sections   = array();
		$section    = null;
		$in_headers = true;
		$lines      = preg_split( '/\r\n|\r|\n/', $text );
		foreach ( false === $lines ? array() : $lines as $line ) {
			if ( 1 === preg_match( '/^==\s*([^=].*?)\s*==\s*$/', $line, $matches ) ) {
				$section              = strtolower( $matches[1] );
				$sections[ $section ] = '';
				continue;
			}
			if ( null !== $section ) {
				$sections[ $section ] .= $line . "\n";
				continue;
			}
			// The headers end at the first blank line after them; the short description follows.
			if ( '' === trim( $line ) ) {
				$in_headers = array() === $headers;
				continue;
			}
			if ( $in_headers && 1 === preg_match( '/^([A-Za-z][A-Za-z ]*):\s*(.*?)\s*$/', $line, $matches ) ) {
				$headers[ strtolower( $matches[1] ) ] = $matches[2];
			}
		}
		return new self( $headers, array_map( 'trim', $sections ) );
	}

	/**
	 * A header's value, or null when it is missing or empty.
	 *
	 * @param string $name The header's name, in any case: `Requires PHP`.
	 * @return string|null
	 */
	public function header( string $name ): ?string {
		$value = $this->headers[ strtolower( $name ) ] ?? '';
		return '' === $value ? null : $value;
	}

	/**
	 * A section's text, or null when it is missing or empty.
	 *
	 * @param string $name The section's name, in any case: `Description`.
	 * @return string|null
	 */
	public function section( string $name ): ?string {
		$text = $this->sections[ strtolower( $name ) ] ?? '';
		return '' === $text ? null : $text;
	}
}

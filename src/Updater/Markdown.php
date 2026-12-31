<?php
/**
 * Turns release notes and readme sections into HTML.
 *
 * @package WPDoctor\AstroHeadlessBridge
 */

namespace WPDoctor\AstroHeadlessBridge\Updater;

/**
 * The little Markdown that release notes (as changesets writes them) and readme.txt sections use,
 * as HTML for the "View details" window:
 *
 * - `# Heading` to `###### Heading`, two levels down (`#` is an h3), and the readme's
 *   `= Heading =` as an h4
 * - lists, `-`, `*` or `+` items and `1.` items; an indented line goes on with the item above
 * - fenced code blocks
 * - paragraphs, of the lines up to a blank one
 * - inline `code`, **bold**, *emphasis* and [links](https://example.com), http and https only
 *
 * Everything else is text: all of it is escaped, so the result holds no HTML but what this
 * class writes. WordPress filters the window's sections with wp_kses() as well.
 *
 * No WordPress function is used here, so the unit suite tests it.
 */
final class Markdown {

	/**
	 * A list item: its marker, and its text.
	 */
	private const ITEM = '/^\s{0,3}(?:([-*+])|(\d{1,9})[.)])\s+(.*)$/';

	/**
	 * Markdown as HTML.
	 *
	 * @param string $markdown The Markdown.
	 * @return string
	 */
	public static function to_html( string $markdown ): string {
		$lines = preg_split( '/\r\n|\r|\n/', $markdown );
		$lines = false === $lines ? array() : $lines;
		$html  = array();
		$count = count( $lines );
		$i     = 0;
		while ( $i < $count ) {
			$line = $lines[ $i ];

			if ( '' === trim( $line ) ) {
				++$i;
				continue;
			}

			if ( 1 === preg_match( '/^\s{0,3}(```|~~~)/', $line, $fence ) ) {
				$code = array();
				++$i;
				while ( $i < $count && 1 !== preg_match( '/^\s{0,3}' . preg_quote( $fence[1], '/' ) . '\s*$/', $lines[ $i ] ) ) {
					$code[] = $lines[ $i ];
					++$i;
				}
				++$i;
				$html[] = '<pre><code>' . self::escape( implode( "\n", $code ) ) . '</code></pre>';
				continue;
			}

			if ( 1 === preg_match( '/^\s{0,3}(#{1,6})\s+(.*?)\s*#*\s*$/', $line, $heading ) ) {
				$level  = min( 6, strlen( $heading[1] ) + 2 );
				$html[] = "<h{$level}>" . self::inline( $heading[2] ) . "</h{$level}>";
				++$i;
				continue;
			}

			if ( 1 === preg_match( '/^\s{0,3}=\s*([^=].*?)\s*=\s*$/', $line, $heading ) ) {
				$html[] = '<h4>' . self::inline( $heading[1] ) . '</h4>';
				++$i;
				continue;
			}

			if ( 1 === preg_match( self::ITEM, $line, $item ) ) {
				$ordered = '' === $item[1];
				$items   = array();
				while ( $i < $count ) {
					if ( 1 === preg_match( self::ITEM, $lines[ $i ], $item ) && ( '' === $item[1] ) === $ordered ) {
						$items[] = $item[3];
					} elseif ( array() !== $items && '' !== trim( $lines[ $i ] ) && 1 === preg_match( '/^\s+\S/', $lines[ $i ] ) && 1 !== preg_match( self::ITEM, $lines[ $i ] ) ) {
						$items[ count( $items ) - 1 ] .= ' ' . trim( $lines[ $i ] );
					} else {
						break;
					}
					++$i;
				}
				$tag    = $ordered ? 'ol' : 'ul';
				$html[] = "<{$tag}>" . implode( '', array_map( static fn( string $text ): string => '<li>' . self::inline( trim( $text ) ) . '</li>', $items ) ) . "</{$tag}>";
				continue;
			}

			$paragraph = array();
			while ( $i < $count && '' !== trim( $lines[ $i ] ) && ! self::starts_block( $lines[ $i ] ) ) {
				$paragraph[] = trim( $lines[ $i ] );
				++$i;
			}
			$html[] = '<p>' . self::inline( implode( ' ', $paragraph ) ) . '</p>';
		}
		return implode( "\n", $html );
	}

	/**
	 * Whether a line starts a block other than a paragraph.
	 *
	 * @param string $line The line.
	 * @return bool
	 */
	private static function starts_block( string $line ): bool {
		return 1 === preg_match( '/^\s{0,3}(?:#{1,6}\s|```|~~~|=\s*[^=].*=\s*$)/', $line ) || 1 === preg_match( self::ITEM, $line );
	}

	/**
	 * A line's text as HTML: escaped, with code spans, bold, emphasis and links.
	 *
	 * @param string $text The text.
	 * @return string
	 */
	private static function inline( string $text ): string {
		// Code spans first, kept aside so nothing inside them is read as Markdown. A NUL byte
		// marks where each goes back, so the text's own are dropped.
		$text = str_replace( "\x00", '', $text );
		$code = array();
		$text = (string) preg_replace_callback(
			'/(`+)(.+?)\1/',
			static function ( array $matches ) use ( &$code ): string {
				$code[] = '<code>' . self::escape( trim( $matches[2] ) ) . '</code>';
				return "\x00" . ( count( $code ) - 1 ) . "\x00";
			},
			$text
		);

		$text = self::escape( $text );
		$text = (string) preg_replace_callback(
			'/\[([^\]]+)\]\((https?:\/\/[^\s)]+)\)/',
			static fn( array $matches ): string => '<a href="' . $matches[2] . '">' . $matches[1] . '</a>',
			$text
		);
		$text = (string) preg_replace( '/\*\*(?=\S)(.+?)(?<=\S)\*\*/', '<strong>$1</strong>', $text );
		$text = (string) preg_replace( '/(?<![*\w])\*(?=\S)(.+?)(?<=\S)\*(?![*\w])/', '<em>$1</em>', $text );

		return (string) preg_replace_callback( '/\x00(\d+)\x00/', static fn( array $matches ): string => $code[ (int) $matches[1] ] ?? '', $text );
	}

	/**
	 * Text escaped for HTML.
	 *
	 * @param string $text The text.
	 * @return string
	 */
	private static function escape( string $text ): string {
		return htmlspecialchars( $text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8' );
	}
}

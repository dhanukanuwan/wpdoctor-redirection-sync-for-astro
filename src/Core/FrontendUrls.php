<?php
/**
 * The frontend URLs: where the Astro sites that use this WordPress are.
 *
 * @package WPDoctor\AstroHeadlessBridge
 */

namespace WPDoctor\AstroHeadlessBridge\Core;

/**
 * Reads, checks and normalizes the frontend URLs, which the wpdoctor_frontends option stores as a
 * list. Each must be an absolute https URL, or http on a local host (localhost, *.localhost,
 * 127.0.0.0/8 and [::1]), with no credentials, query string or fragment. A path is allowed, for a
 * frontend that lives below one.
 *
 * Normalized means: scheme and host in lowercase, the scheme's default port left out, and no
 * trailing slash, so `https://WWW.Example.com:443/` and `https://www.example.com` are the same
 * frontend.
 */
final class FrontendUrls {

	/**
	 * The option that stores the list.
	 */
	public const OPTION = 'wpdoctor_frontends';

	/**
	 * The longest URL accepted.
	 */
	public const MAX_LENGTH = 2048;

	/**
	 * Reads a list of URLs: a string with one URL per line, as the settings form sends it, or an
	 * array of strings. Blank lines are skipped and repeats are dropped.
	 *
	 * @param mixed $input The submitted value.
	 * @return array{urls: list<string>, invalid: list<string>} The normalized URLs, and the lines
	 *         that aren't valid URLs, as given.
	 */
	public static function parse( mixed $input ): array {
		if ( is_string( $input ) ) {
			$lines = preg_split( '/\R/', $input );
			$lines = false === $lines ? array() : $lines;
		} elseif ( is_array( $input ) ) {
			$lines = array_values( $input );
		} else {
			$lines = array();
		}

		$urls    = array();
		$invalid = array();
		foreach ( $lines as $line ) {
			if ( ! is_string( $line ) ) {
				$invalid[] = is_scalar( $line ) ? (string) $line : gettype( $line );
				continue;
			}
			$line = trim( $line );
			if ( '' === $line ) {
				continue;
			}
			$url = self::normalize( $line );
			if ( null === $url ) {
				$invalid[] = $line;
			} elseif ( ! in_array( $url, $urls, true ) ) {
				$urls[] = $url;
			}
		}

		return array(
			'urls'    => $urls,
			'invalid' => $invalid,
		);
	}

	/**
	 * One frontend URL, normalized.
	 *
	 * @param string $url The URL.
	 * @return string|null Null when it isn't a valid frontend URL.
	 */
	public static function normalize( string $url ): ?string {
		if ( '' === $url || strlen( $url ) > self::MAX_LENGTH || 1 === preg_match( '/[\s\x00-\x1f\x7f]/', $url ) ) {
			return null;
		}
		// A "?" or "#" with nothing after it isn't reported by parse_url(), so look for them here.
		if ( false !== strpbrk( $url, '?#' ) ) {
			return null;
		}

		$parts = parse_url( $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Runs without WordPress in the unit suite. wp_parse_url() only works around bugs in PHP before 5.4.7.
		if ( false === $parts || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return null;
		}

		$scheme = strtolower( $parts['scheme'] ?? '' );
		$host   = strtolower( $parts['host'] ?? '' );
		if ( ! in_array( $scheme, array( 'https', 'http' ), true ) || ! self::is_valid_host( $host ) ) {
			return null;
		}
		if ( 'http' === $scheme && ! self::is_local_host( $host ) ) {
			return null;
		}

		$path = $parts['path'] ?? '';
		if ( 1 !== preg_match( '~^(/[A-Za-z0-9\-._\~%!$&\'()*+,;=:@/]*)?$~', $path ) ) {
			return null;
		}

		$port = $parts['port'] ?? null;
		if ( ( 'https' === $scheme && 443 === $port ) || ( 'http' === $scheme && 80 === $port ) ) {
			$port = null;
		}

		return $scheme . '://' . $host . ( null === $port ? '' : ':' . $port ) . rtrim( $path, '/' );
	}

	/**
	 * Whether a host is this machine, where plain http is allowed.
	 *
	 * @param string $host The host, in lowercase, with brackets around an IPv6 address.
	 * @return bool
	 */
	public static function is_local_host( string $host ): bool {
		return 'localhost' === $host
			|| str_ends_with( $host, '.localhost' )
			|| '[::1]' === $host
			|| 1 === preg_match( '/^127(\.(25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d)){3}$/', $host );
	}

	/**
	 * Whether a host is a DNS name, an IPv4 address or a bracketed IPv6 address. Internationalized
	 * names must be in their ASCII (punycode) form.
	 *
	 * @param string $host The host, in lowercase.
	 * @return bool
	 */
	private static function is_valid_host( string $host ): bool {
		if ( str_starts_with( $host, '[' ) ) {
			return str_ends_with( $host, ']' ) && false !== filter_var( substr( $host, 1, -1 ), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 );
		}
		return strlen( $host ) <= 253
			&& 1 === preg_match( '/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)*$/', $host );
	}

	/**
	 * The stored frontend URLs. Entries that aren't valid, as after a direct edit of the database,
	 * are left out.
	 *
	 * @return list<string>
	 */
	public static function stored(): array {
		$stored = get_option( self::OPTION, array() );
		return self::parse( is_array( $stored ) ? $stored : array() )['urls'];
	}
}

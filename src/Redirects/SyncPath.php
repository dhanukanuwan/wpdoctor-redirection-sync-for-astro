<?php
/**
 * The frontends' sync path: where they receive the notify.
 *
 * @package WPDoctor\AstroHeadlessBridge
 */

namespace WPDoctor\AstroHeadlessBridge\Redirects;

/**
 * The path, after each frontend URL's own path, that the notify goes to. It must equal the
 * `syncPath` option of the frontends' integration; both default to DEFAULT. The
 * wpdoctor_redirects_sync_path option stores it.
 *
 * A sync path is "/" followed by one or more segments separated by "/", each made of A-Z, a-z,
 * 0-9, ".", "_", "~" and "-" and neither "." nor "..", with no trailing slash, at most MAX_LENGTH
 * characters, as tests/contract/notify.json describes. It is the same encoded and decoded, so the
 * path signed is the path sent, and it is compared as given: nothing is trimmed and case matters.
 */
final class SyncPath {

	/**
	 * The option that stores it.
	 */
	public const OPTION = 'wpdoctor_redirects_sync_path';

	/**
	 * The sync path when the site sets none.
	 */
	public const DEFAULT = '/_wpdoctor/redirect-sync';

	/**
	 * The longest sync path, in characters.
	 */
	public const MAX_LENGTH = 200;

	/**
	 * Whether a value is a valid sync path, exactly as given.
	 *
	 * @param mixed $path The value.
	 * @return bool
	 * @phpstan-assert-if-true =string $path
	 */
	public static function is_valid( mixed $path ): bool {
		if ( ! is_string( $path ) || strlen( $path ) > self::MAX_LENGTH ) {
			return false;
		}
		// Segments of unreserved characters, none of them "." or "..". "$" would let a trailing
		// newline through, so the end is \z.
		return 1 === preg_match( '~^(?:/(?!\.\.?(?:/|\z))[A-Za-z0-9._\~-]+)+\z~', $path );
	}

	/**
	 * A submitted sync path: trimmed, and empty for the default.
	 *
	 * @param mixed $input The submitted value.
	 * @return string|null The sync path, or null when it isn't valid.
	 */
	public static function parse( mixed $input ): ?string {
		if ( ! is_string( $input ) ) {
			return null;
		}
		$path = trim( $input );
		if ( '' === $path ) {
			return self::DEFAULT;
		}
		return self::is_valid( $path ) ? $path : null;
	}

	/**
	 * The stored sync path. The default when none is stored, or when the stored one isn't valid,
	 * as after a direct edit of the database.
	 *
	 * @return string
	 */
	public static function stored(): string {
		$stored = get_option( self::OPTION, self::DEFAULT );
		return self::is_valid( $stored ) ? $stored : self::DEFAULT;
	}
}

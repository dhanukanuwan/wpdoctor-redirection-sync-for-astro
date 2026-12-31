<?php
/**
 * The shared secret that signs requests between WordPress and the frontends.
 *
 * @package WPDoctor\AstroHeadlessBridge
 */

namespace WPDoctor\AstroHeadlessBridge\Core;

/**
 * Where the shared secret comes from, and whether it can be used.
 *
 * The WPDOCTOR_SECRET constant, when defined, overrides the option, even when it is empty: a
 * database copied from production to staging then doesn't bring production's secret along, and an
 * empty constant switches signing off. Otherwise the secret is the wpdoctor_secret option, which
 * the settings screen generates. A secret shorter than MIN_LENGTH characters isn't used.
 */
final class Secret {

	/**
	 * The constant that overrides the option.
	 */
	public const CONSTANT = 'WPDOCTOR_SECRET';

	/**
	 * The option the settings screen stores a generated secret in. Not autoloaded.
	 */
	public const OPTION = 'wpdoctor_secret';

	/**
	 * The shortest secret that is used.
	 */
	public const MIN_LENGTH = 32;

	/**
	 * The secret comes from the constant.
	 */
	public const SOURCE_CONSTANT = 'constant';

	/**
	 * The secret comes from the option.
	 */
	public const SOURCE_OPTION = 'option';

	/**
	 * There is no secret.
	 */
	public const SOURCE_NONE = 'none';

	/**
	 * Sets up the secret.
	 *
	 * @param string $source One of the SOURCE_ constants.
	 * @param string $value  The secret, or an empty string.
	 */
	private function __construct( private readonly string $source, #[\SensitiveParameter] private readonly string $value ) {
	}

	/**
	 * The secret from a constant's and an option's values.
	 *
	 * @param mixed $constant The constant's value, or null when it isn't defined.
	 * @param mixed $option   The option's value, as get_option() returns it.
	 * @return Secret
	 */
	public static function resolve( #[\SensitiveParameter] mixed $constant, #[\SensitiveParameter] mixed $option ): self {
		if ( null !== $constant ) {
			return new self( self::SOURCE_CONSTANT, is_string( $constant ) ? $constant : '' );
		}
		if ( is_string( $option ) && '' !== $option ) {
			return new self( self::SOURCE_OPTION, $option );
		}
		return new self( self::SOURCE_NONE, '' );
	}

	/**
	 * The site's secret.
	 *
	 * @return Secret
	 */
	public static function from_wordpress(): self {
		return self::resolve(
			defined( self::CONSTANT ) ? constant( self::CONSTANT ) : null,
			get_option( self::OPTION, '' )
		);
	}

	/**
	 * A new random secret: 32 bytes from the system's secure source, as 64 hex characters.
	 *
	 * @return string
	 */
	public static function generate(): string {
		return bin2hex( random_bytes( 32 ) );
	}

	/**
	 * Where the secret comes from: one of the SOURCE_ constants. A constant that is defined is the
	 * source even when it is empty.
	 *
	 * @return string
	 */
	public function source(): string {
		return $this->source;
	}

	/**
	 * Whether the source holds anything at all.
	 *
	 * @return bool
	 */
	public function is_set(): bool {
		return '' !== $this->value;
	}

	/**
	 * Whether the secret is long enough to sign with.
	 *
	 * @return bool
	 */
	public function is_usable(): bool {
		return strlen( $this->value ) >= self::MIN_LENGTH;
	}

	/**
	 * A signer with this secret.
	 *
	 * @return Signer|null Null when the secret isn't usable.
	 */
	public function signer(): ?Signer {
		return $this->is_usable() ? new Signer( $this->value ) : null;
	}

	/**
	 * Keeps the secret out of var_dump() and print_r().
	 *
	 * @return array<string, string>
	 */
	public function __debugInfo(): array {
		return array(
			'source' => $this->source,
			'value'  => '(hidden)',
		);
	}
}

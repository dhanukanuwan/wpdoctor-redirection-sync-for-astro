<?php
/**
 * The result of checking a request's signature.
 *
 * @package WPDoctor\AstroHeadlessBridge
 */

namespace WPDoctor\AstroHeadlessBridge\Core;

/**
 * What Signer::verify() found. The values are the contract's names for them, which the Astro side
 * uses too.
 */
enum Verification: string {

	/**
	 * The signature is right and the timestamp is within the window.
	 */
	case Valid = 'valid';

	/**
	 * The signature is right, but the timestamp is more than the window before the receiver's
	 * clock.
	 */
	case Expired = 'expired';

	/**
	 * The signature is right, but the timestamp is more than the window after the receiver's
	 * clock.
	 */
	case Future = 'future';

	/**
	 * The signature isn't the one the secret gives.
	 */
	case BadSignature = 'bad-signature';

	/**
	 * A signature header is missing or isn't in the expected format.
	 */
	case Malformed = 'malformed';

	/**
	 * Whether the request is accepted.
	 *
	 * @return bool
	 */
	public function is_valid(): bool {
		return self::Valid === $this;
	}

	/**
	 * Whether the only problem is the time: the secret is right, but one of the two clocks is off
	 * by more than the window. Shown as "clock skew", not "bad signature".
	 *
	 * @return bool
	 */
	public function is_clock_skew(): bool {
		return self::Expired === $this || self::Future === $this;
	}
}

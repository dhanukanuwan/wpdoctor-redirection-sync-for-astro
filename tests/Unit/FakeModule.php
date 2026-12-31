<?php
/**
 * A module for the unit tests.
 *
 * @package WPDoctor\AstroHeadlessBridge
 */

namespace WPDoctor\AstroHeadlessBridge\Tests\Unit;

use WPDoctor\AstroHeadlessBridge\Module;

/**
 * A module that counts how often it is registered and deactivated.
 */
final class FakeModule implements Module {

	/**
	 * How often register() ran.
	 *
	 * @var int
	 */
	public int $registered = 0;

	/**
	 * How often deactivate() ran.
	 *
	 * @var int
	 */
	public int $deactivated = 0;

	/**
	 * Sets up the module.
	 *
	 * @param string $id            The module's ID.
	 * @param bool   $on_by_default Whether it is on by default.
	 */
	public function __construct( private readonly string $id, private readonly bool $on_by_default ) {
	}

	/**
	 * {@inheritDoc}
	 */
	public function id(): string {
		return $this->id;
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return ucfirst( $this->id );
	}

	/**
	 * {@inheritDoc}
	 */
	public function description(): string {
		return 'A module for tests.';
	}

	/**
	 * {@inheritDoc}
	 */
	public function enabled_by_default(): bool {
		return $this->on_by_default;
	}

	/**
	 * {@inheritDoc}
	 */
	public function register(): void {
		++$this->registered;
	}

	/**
	 * {@inheritDoc}
	 */
	public function deactivate(): void {
		++$this->deactivated;
	}
}

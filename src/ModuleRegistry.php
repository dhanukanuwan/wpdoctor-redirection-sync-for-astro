<?php
/**
 * The plugin's modules, and which of them are on.
 *
 * @package WPDoctor\AstroHeadlessBridge
 */

namespace WPDoctor\AstroHeadlessBridge;

use InvalidArgumentException;

/**
 * Knows every module and which are on. The wpdoctor_modules option stores one boolean per module
 * ID; a module the option doesn't mention is on or off by its own default, and IDs the plugin no
 * longer knows are ignored.
 *
 * The registry doesn't read the option itself: the caller passes in what is stored, so the
 * registry has no WordPress dependency and the unit suite covers it.
 */
final class ModuleRegistry {

	/**
	 * The option that stores which modules are on.
	 */
	public const OPTION = 'wpdoctor_modules';

	/**
	 * The modules, by ID, in the order they were given.
	 *
	 * @var array<string, Module>
	 */
	private array $modules = array();

	/**
	 * Whether each module is on, by ID.
	 *
	 * @var array<string, bool>
	 */
	private array $states;

	/**
	 * The IDs of the modules register() has been called on.
	 *
	 * @var array<string, true>
	 */
	private array $registered = array();

	/**
	 * Sets up the registry.
	 *
	 * @param array<int, Module> $modules Every module the plugin has.
	 * @param mixed              $stored  The wpdoctor_modules option's value, as get_option() returns it.
	 * @throws InvalidArgumentException When a module ID is invalid or used twice.
	 */
	public function __construct( array $modules, mixed $stored ) {
		foreach ( $modules as $module ) {
			$id = $module->id();
			if ( 1 !== preg_match( '/^[a-z][a-z0-9-]*$/', $id ) ) {
				throw new InvalidArgumentException( sprintf( 'Module ID "%s" must be lowercase letters, digits and hyphens.', $id ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A developer error, never shown as HTML.
			}
			if ( isset( $this->modules[ $id ] ) ) {
				throw new InvalidArgumentException( sprintf( 'Module ID "%s" is used twice.', $id ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A developer error, never shown as HTML.
			}
			$this->modules[ $id ] = $module;
		}
		$this->states = $this->states_from( $stored );
	}

	/**
	 * Every module, by ID.
	 *
	 * @return array<string, Module>
	 */
	public function all(): array {
		return $this->modules;
	}

	/**
	 * A module by its ID.
	 *
	 * @param string $id The module's ID.
	 * @return Module|null Null when there is no such module.
	 */
	public function get( string $id ): ?Module {
		return $this->modules[ $id ] ?? null;
	}

	/**
	 * Whether a module is on. False for an ID the registry doesn't know.
	 *
	 * @param string $id The module's ID.
	 * @return bool
	 */
	public function is_enabled( string $id ): bool {
		return $this->states[ $id ] ?? false;
	}

	/**
	 * The modules that are on, by ID.
	 *
	 * @return array<string, Module>
	 */
	public function enabled(): array {
		return array_filter( $this->modules, fn ( Module $module ): bool => $this->is_enabled( $module->id() ) );
	}

	/**
	 * Whether each module is on, by ID: the value to store in the option.
	 *
	 * @return array<string, bool>
	 */
	public function states(): array {
		return $this->states;
	}

	/**
	 * Whether each module is on by default, by ID.
	 *
	 * @return array<string, bool>
	 */
	public function defaults(): array {
		return array_map( static fn ( Module $module ): bool => $module->enabled_by_default(), $this->modules );
	}

	/**
	 * Calls register() on each module that is on. Calling it again registers nothing twice.
	 *
	 * @return void
	 */
	public function register(): void {
		foreach ( $this->enabled() as $id => $module ) {
			if ( ! isset( $this->registered[ $id ] ) ) {
				$this->registered[ $id ] = true;
				$module->register();
			}
		}
	}

	/**
	 * The option value for what a form or a caller asks for. The settings form sends a checked
	 * module as `id => "1"` and leaves an unchecked one out, so a module the input doesn't mention
	 * is off. A stored value (`id => true|false`) passes through unchanged.
	 *
	 * @param mixed $input The submitted value.
	 * @return array<string, bool>
	 */
	public function sanitize( mixed $input ): array {
		$input  = is_array( $input ) ? $input : array();
		$states = array();
		foreach ( array_keys( $this->modules ) as $id ) {
			$states[ $id ] = self::is_on( $input[ $id ] ?? false );
		}
		return $states;
	}

	/**
	 * The modules that a change of the option switches off: on in the old value, off in the new.
	 *
	 * @param mixed $old_value The option's value before the change.
	 * @param mixed $new_value The option's value after it.
	 * @return array<string, Module>
	 */
	public function switched_off( mixed $old_value, mixed $new_value ): array {
		$before = $this->states_from( $old_value );
		$after  = $this->states_from( $new_value );
		return array_filter(
			$this->modules,
			static fn ( Module $module ): bool => $before[ $module->id() ] && ! $after[ $module->id() ]
		);
	}

	/**
	 * Each module's state from a stored value: the stored boolean where there is one, the
	 * module's default where there isn't.
	 *
	 * @param mixed $stored The option's value.
	 * @return array<string, bool>
	 */
	private function states_from( mixed $stored ): array {
		$stored = is_array( $stored ) ? $stored : array();
		$states = array();
		foreach ( $this->modules as $id => $module ) {
			$states[ $id ] = array_key_exists( $id, $stored ) ? self::is_on( $stored[ $id ] ) : $module->enabled_by_default();
		}
		return $states;
	}

	/**
	 * Whether a stored or submitted value means "on": true, 1 and "1" do.
	 *
	 * @param mixed $value The value.
	 * @return bool
	 */
	private static function is_on( mixed $value ): bool {
		return true === $value || 1 === $value || '1' === $value;
	}
}

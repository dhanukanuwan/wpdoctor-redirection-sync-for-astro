<?php
/**
 * Unit tests for the module registry.
 *
 * @package WPDoctor\AstroHeadlessBridge
 */

namespace WPDoctor\AstroHeadlessBridge\Tests\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WPDoctor\AstroHeadlessBridge\Module;
use WPDoctor\AstroHeadlessBridge\ModuleRegistry;
use WPDoctor\AstroHeadlessBridge\Plugin;
use WPDoctor\AstroHeadlessBridge\Redirects\RedirectsModule;

/**
 * Modules are on or off by the wpdoctor_modules option, else by their own default.
 */
final class ModuleRegistryTest extends TestCase {

	/**
	 * A registry with two modules: "alpha", on by default, and "beta", off by default.
	 *
	 * @param mixed $stored The option's value.
	 * @return ModuleRegistry
	 */
	private function registry( mixed $stored = array() ): ModuleRegistry {
		return new ModuleRegistry( array( new FakeModule( 'alpha', true ), new FakeModule( 'beta', false ) ), $stored );
	}

	/**
	 * With nothing stored, each module follows its default.
	 */
	public function test_modules_follow_their_default_when_nothing_is_stored(): void {
		$registry = $this->registry( false );

		$this->assertSame(
			array(
				'alpha' => true,
				'beta'  => false,
			),
			$registry->states()
		);
		$this->assertSame( $registry->defaults(), $registry->states() );
		$this->assertSame( array( 'alpha' ), array_keys( $registry->enabled() ) );
	}

	/**
	 * A stored value overrides the default, either way, and IDs the plugin doesn't know are
	 * ignored.
	 */
	public function test_stored_states_override_the_defaults(): void {
		$registry = $this->registry(
			array(
				'alpha'   => false,
				'beta'    => true,
				'retired' => true,
			)
		);

		$this->assertFalse( $registry->is_enabled( 'alpha' ) );
		$this->assertTrue( $registry->is_enabled( 'beta' ) );
		$this->assertFalse( $registry->is_enabled( 'retired' ) );
		$this->assertNull( $registry->get( 'retired' ) );
		$this->assertSame( array( 'alpha', 'beta' ), array_keys( $registry->states() ) );
	}

	/**
	 * Stored values that aren't a list of states fall back to the defaults.
	 *
	 * @return array<string, array{mixed}>
	 */
	public static function unusable_values(): array {
		return array(
			'a string' => array( 'redirects' ),
			'null'     => array( null ),
			'a number' => array( 1 ),
		);
	}

	/**
	 * A stored value that isn't an array is ignored.
	 *
	 * @param mixed $stored The option's value.
	 */
	#[DataProvider( 'unusable_values' )]
	public function test_an_unusable_stored_value_means_the_defaults( mixed $stored ): void {
		$registry = $this->registry( $stored );

		$this->assertSame( $registry->defaults(), $registry->states() );
	}

	/**
	 * The settings form sends checked modules as "1" and leaves unchecked ones out; stored
	 * booleans pass through; anything else is off.
	 */
	public function test_sanitize_reads_the_form_and_stored_values(): void {
		$registry = $this->registry();

		$this->assertSame(
			array(
				'alpha' => false,
				'beta'  => true,
			),
			$registry->sanitize( array( 'beta' => '1' ) )
		);
		$this->assertSame(
			array(
				'alpha' => true,
				'beta'  => false,
			),
			$registry->sanitize(
				array(
					'alpha' => true,
					'beta'  => false,
				)
			)
		);
		$this->assertSame(
			array(
				'alpha' => false,
				'beta'  => false,
			),
			$registry->sanitize( null ),
			'every box unchecked'
		);
		$this->assertSame(
			array(
				'alpha' => false,
				'beta'  => false,
			),
			$registry->sanitize(
				array(
					'alpha' => 'yes',
					'beta'  => array( '1' ),
					'gamma' => '1',
				)
			)
		);
	}

	/**
	 * Only the modules that are on are registered, each once however often register() runs.
	 */
	public function test_register_calls_each_enabled_module_once(): void {
		$alpha    = new FakeModule( 'alpha', true );
		$beta     = new FakeModule( 'beta', false );
		$registry = new ModuleRegistry( array( $alpha, $beta ), array() );

		$registry->register();
		$registry->register();

		$this->assertSame( 1, $alpha->registered );
		$this->assertSame( 0, $beta->registered );
	}

	/**
	 * A change of the option names the modules it switches off, and only those.
	 */
	public function test_switched_off_names_the_modules_a_change_turns_off(): void {
		$registry = $this->registry();

		$this->assertSame( array( 'alpha' ), array_keys( $registry->switched_off( array(), array( 'alpha' => false ) ) ) );
		$this->assertSame(
			array(),
			array_keys(
				$registry->switched_off(
					array( 'alpha' => false ),
					array(
						'alpha' => true,
						'beta'  => true,
					)
				)
			)
		);
		$this->assertSame(
			array( 'alpha', 'beta' ),
			array_keys(
				$registry->switched_off(
					array( 'beta' => true ),
					array(
						'alpha' => false,
						'beta'  => false,
					)
				)
			)
		);
	}

	/**
	 * Module IDs are option keys, so they must be valid and unique.
	 *
	 * @return array<string, array{array<int, Module>}>
	 */
	public static function invalid_module_lists(): array {
		return array(
			'uppercase'      => array( array( new FakeModule( 'Alpha', true ) ) ),
			'empty'          => array( array( new FakeModule( '', true ) ) ),
			'leading digit'  => array( array( new FakeModule( '1alpha', true ) ) ),
			'an underscore'  => array( array( new FakeModule( 'alpha_beta', true ) ) ),
			'the same twice' => array( array( new FakeModule( 'alpha', true ), new FakeModule( 'alpha', false ) ) ),
		);
	}

	/**
	 * An invalid or repeated module ID is refused.
	 *
	 * @param array<int, Module> $modules The modules.
	 */
	#[DataProvider( 'invalid_module_lists' )]
	public function test_invalid_or_repeated_ids_are_refused( array $modules ): void {
		$this->expectException( InvalidArgumentException::class );

		new ModuleRegistry( $modules, array() );
	}

	/**
	 * The plugin ships with the redirect module only, and it is on by default.
	 */
	public function test_the_plugin_has_the_redirect_module_on_by_default(): void {
		$registry = new ModuleRegistry( Plugin::all_modules(), false );

		$this->assertSame( array( RedirectsModule::ID ), array_keys( $registry->all() ) );
		$this->assertTrue( $registry->is_enabled( 'redirects' ) );
	}
}

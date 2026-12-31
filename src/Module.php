<?php
/**
 * A feature of the plugin that can be switched on and off.
 *
 * @package WPDoctor\AstroHeadlessBridge
 */

namespace WPDoctor\AstroHeadlessBridge;

/**
 * A module: one feature, such as redirect sync, that the settings screen can switch on and off.
 * The registry calls register() on each module that is on, once per request.
 */
interface Module {

	/**
	 * The module's ID: lowercase letters, digits and hyphens, starting with a letter. It is the
	 * module's key in the wpdoctor_modules option, so it never changes.
	 *
	 * @return string
	 */
	public function id(): string;

	/**
	 * The module's name on the settings screen, translated.
	 *
	 * @return string
	 */
	public function label(): string;

	/**
	 * One sentence on what the module does, translated.
	 *
	 * @return string
	 */
	public function description(): string;

	/**
	 * Whether the module is on when the settings say nothing about it, as on a new site.
	 *
	 * @return bool
	 */
	public function enabled_by_default(): bool;

	/**
	 * Adds the module's hooks. Called on plugins_loaded, only when the module is on.
	 *
	 * @return void
	 */
	public function register(): void;

	/**
	 * Cleans up what the module keeps running between requests, such as scheduled events, when
	 * the plugin is deactivated or the module is switched off. Its settings stay.
	 *
	 * @return void
	 */
	public function deactivate(): void;
}

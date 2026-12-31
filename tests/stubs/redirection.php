<?php
/**
 * Stubs for PHPStan: the parts of Redirection that the integration suite calls, with the types
 * from Redirection's own PHPDoc. Checked against Redirection 5.10.1. Never loaded: the suite
 * loads Redirection itself.
 *
 * @package WPDoctor\AstroHeadlessBridge
 */

namespace Redirection\Database\Schema {

	/**
	 * Redirection's current database schema.
	 */
	class Latest {
		/**
		 * Each table's CREATE TABLE statement, by the table's full name.
		 *
		 * @return array<string, string>
		 */
		public function get_all_tables() {}
	}
}

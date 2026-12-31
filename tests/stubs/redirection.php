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

namespace {

	/**
	 * A redirect rule, built from a row of the rules table.
	 */
	class Red_Item {
		/**
		 * The rule's resolved flags.
		 *
		 * @var Red_Source_Flags|null
		 */
		public $source_flags = null;

		/**
		 * Builds the rule.
		 *
		 * @param array<string, mixed>|stdClass|null $values A row.
		 */
		public function __construct( $values = null ) {}

		/**
		 * @return int
		 */
		public function get_id() {}

		/**
		 * @return string
		 */
		public function get_url() {}

		/**
		 * @return string
		 */
		public function get_match_url() {}

		/**
		 * @return string
		 */
		public function get_match_type() {}

		/**
		 * @return string
		 */
		public function get_action_type() {}

		/**
		 * @return int
		 */
		public function get_action_code() {}

		/**
		 * @return string
		 */
		public function get_action_data() {}
	}

	/**
	 * A rule's source flags.
	 */
	class Red_Source_Flags {
		/**
		 * Builds the flags.
		 *
		 * @param array<string, mixed>|null $json Flag data.
		 */
		public function __construct( $json = null ) {}

		/**
		 * @return bool
		 */
		public function is_query_exact_order() {}

		/**
		 * @return array{flag_query: 'ignore'|'exact'|'pass'|'exactorder', flag_case: bool, flag_trailing: bool, flag_regex: bool}
		 */
		public function get_json() {}
	}

	/**
	 * A URL as Redirection keys it.
	 */
	class Red_Url_Match {
		/**
		 * Builds the URL.
		 *
		 * @param string $url URL.
		 */
		public function __construct( $url ) {}

		/**
		 * @return string
		 */
		public function get_url() {}

		/**
		 * @return string
		 */
		public function get_url_with_params() {}
	}

	/**
	 * Redirection's settings.
	 */
	class Red_Options {
		/**
		 * Forgets the settings read in this request.
		 *
		 * @return void
		 */
		public static function reset() {}
	}
}

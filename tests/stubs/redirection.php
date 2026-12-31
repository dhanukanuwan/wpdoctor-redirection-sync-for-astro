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

namespace Redirection\Plugin {

	/**
	 * Redirection's admin: its screens, its REST routes and its post monitor, which reads the
	 * settings when the admin starts.
	 */
	class Admin {
		/**
		 * Starts the admin, once a request.
		 *
		 * @return Admin|null
		 */
		public static function init() {}

		/**
		 * Forgets the admin, so the next init() starts it again.
		 *
		 * @return void
		 */
		public static function reset() {}
	}
}

namespace Redirection\ImportExport {

	/**
	 * Imports redirects from a file, as the REST import route and `wp redirection import` do.
	 */
	class ImportService {
		/**
		 * Imports a file.
		 *
		 * @param int                                                                    $group_id The group to import into.
		 * @param array{name: string, tmp_name: string, type: string, error: int, size: int} $file     The file.
		 * @param array<string, bool|string|array<int, string>>                          $options  The import's options.
		 * @return array{created: int, updated: int, ignored: int, groups_created: int, groups_updated: int, groups_ignored: int, logs_imported: int, errors_imported: int, settings_imported: int, preview: array<int, array<string, mixed>>}
		 */
		public function import( $group_id, array $file, array $options = array() ) {}
	}
}

namespace {

	/**
	 * Redirection's main plugin file.
	 */
	const REDIRECTION_FILE = '';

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

		/**
		 * Adds a rule.
		 *
		 * @param array<string, mixed> $details The rule's fields.
		 * @return Red_Item|WP_Error
		 */
		public static function create( array $details ) {}

		/**
		 * A stored rule.
		 *
		 * @param int $id The rule's ID.
		 * @return Red_Item|false
		 */
		public static function get_by_id( $id ) {}

		/**
		 * @return void
		 */
		public function enable() {}

		/**
		 * @return void
		 */
		public function disable() {}

		/**
		 * @return void
		 */
		public function delete() {}
	}

	/**
	 * A group of rules.
	 */
	class Red_Group {
		/**
		 * Adds a group.
		 *
		 * @param string $name      Group name.
		 * @param int    $module_id Module ID: 1 for WordPress.
		 * @param bool   $enabled   Whether the group is enabled.
		 * @return Red_Group|false
		 */
		public static function create( $name, $module_id, $enabled = true ) {}

		/**
		 * @return int
		 */
		public function get_id() {}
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

	/**
	 * Stores Redirection's settings, merged with the ones already stored.
	 *
	 * @param array<string, mixed> $settings The settings to change.
	 * @return array<string, mixed> All the settings.
	 */
	function red_set_options( array $settings = array() ) {}
}

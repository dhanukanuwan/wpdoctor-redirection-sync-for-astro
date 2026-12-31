<?php
/**
 * Resolves each rule's flags as Redirection does, and turns rows into rules for the frontend.
 *
 * @package WPDoctor\AstroHeadlessBridge
 */

namespace WPDoctor\AstroHeadlessBridge\Redirects;

/**
 * Turns Redirection's rows into the frontend's rules, with each rule's flags resolved as
 * Red_Item resolves them, or gives the reason a rule is left out.
 *
 * A rule's flags start from Red_Source_Flags' own defaults, then take, in two passes:
 *
 * 1. The site-wide defaults from redirection_options, with flag_regex from the rule's `regex`
 *    column.
 * 2. When the rule's match_data holds a `source` object: the site-wide defaults again, overlaid
 *    with that object. Here flag_regex comes from match_data, or else from the site-wide default,
 *    not from the column: a rule whose match_data lacks flag_regex is not a regex, even when its
 *    `regex` column is 1. Redirection matches it that way, so the frontend must too.
 *
 * In each pass a value only counts if it has the right type (a boolean, or one of the four query
 * modes); otherwise the flag keeps what it had. A regex forces the exact query mode.
 *
 * The site-wide defaults are what Red_Options::get() fills in: the stored value of each flag, and
 * Red_Source_Flags' default for a flag that isn't stored. A site that has never saved the option
 * ignores case and trailing slashes, as Redirection does for a new install. Redirection lets the
 * red_default_options filter change those defaults; it is left out here, since its callbacks
 * receive and return all of Redirection's settings, not just the four flags.
 *
 * @phpstan-import-type RuleRow from RuleRows
 * @phpstan-type Flags array{flag_query: string, flag_case: bool, flag_trailing: bool, flag_regex: bool}
 * @phpstan-type RedirectRule array{
 *     id: int,
 *     source: string,
 *     key: string,
 *     target: string,
 *     status: int,
 *     regex: bool,
 *     ignoreCase: bool,
 *     ignoreTrailing: bool,
 *     query: string
 * }
 */
final class FlagResolver {

	/**
	 * Skipped: the rule matches on something besides the URL (a login state, a referrer, a
	 * cookie and so on), which only WordPress can check.
	 */
	public const SKIP_CONDITION = 'condition';

	/**
	 * Skipped: the rule doesn't redirect to a URL (it returns an error, passes the request
	 * through, picks a random post, or does nothing).
	 */
	public const SKIP_ACTION = 'action';

	/**
	 * Skipped: the rule's status isn't one WordPress redirects with (300 to 399); wp_redirect()
	 * refuses it.
	 */
	public const SKIP_CODE = 'code';

	/**
	 * Skipped: the rule has no target and isn't a regex, so Redirection never redirects with it.
	 * A regex with an empty target can still redirect: the replacement keeps what the pattern
	 * didn't match.
	 */
	public const SKIP_EMPTY_TARGET = 'empty-target';

	/**
	 * Every skip reason, in the order they are checked: a rule counts under the first that
	 * applies.
	 */
	public const SKIP_REASONS = array( self::SKIP_CONDITION, self::SKIP_ACTION, self::SKIP_CODE, self::SKIP_EMPTY_TARGET );

	/**
	 * Redirection's query modes (Red_Source_Flags::QUERY_*).
	 */
	public const QUERY_MODES = array( 'ignore', 'exact', 'pass', 'exactorder' );

	/**
	 * Red_Source_Flags' own defaults, before any settings.
	 */
	private const DEFAULT_FLAGS = array(
		'flag_query'    => 'exact',
		'flag_case'     => false,
		'flag_trailing' => false,
		'flag_regex'    => false,
	);

	/**
	 * The site-wide defaults, as Red_Options::get() gives them. Values may have any type: one
	 * with the wrong type is ignored when it is applied, as Redirection ignores it.
	 *
	 * @var array<string, mixed>
	 */
	private readonly array $site;

	/**
	 * Sets up the resolver.
	 *
	 * @param mixed $options The redirection_options option as get_option() returns it: false when
	 *                       the site has never stored it.
	 */
	public function __construct( mixed $options ) {
		$this->site = self::site_flags( $options );
	}

	/**
	 * The site-wide default flags, as Red_Options::get() builds them from the stored option.
	 *
	 * @param mixed $options The redirection_options option, or false when it isn't stored.
	 * @return array<string, mixed> The four flags, by name.
	 */
	public static function site_flags( mixed $options ): array {
		$site = is_array( $options ) ? $options : array();
		foreach ( self::DEFAULT_FLAGS as $name => $value ) {
			if ( ! isset( $site[ $name ] ) ) {
				$site[ $name ] = $value;
			}
		}
		if ( false === $options ) {
			$site['flag_case']     = true;
			$site['flag_trailing'] = true;
		}
		return array_intersect_key( $site, self::DEFAULT_FLAGS );
	}

	/**
	 * A rule's resolved flags.
	 *
	 * @param bool   $regex      The rule's `regex` column.
	 * @param string $match_data The rule's match_data column: JSON, or an empty string.
	 * @return array Flag name to value.
	 * @phpstan-return Flags
	 */
	public function flags( bool $regex, string $match_data ): array {
		$flags = self::apply( self::DEFAULT_FLAGS, array_merge( $this->site, array( 'flag_regex' => $regex ) ) );

		if ( '' !== $match_data ) {
			$data = json_decode( $match_data, true );
			if ( is_array( $data ) && isset( $data['source'] ) && is_array( $data['source'] ) ) {
				$flags = self::apply( $flags, array_merge( $this->site, $data['source'] ) );
			}
		}

		return $flags;
	}

	/**
	 * A row as a rule for the frontend, or the reason it is left out.
	 *
	 * @param array $row One of Redirection's enabled rules, as RuleSource read it.
	 * @phpstan-param RuleRow $row
	 * @return array|string The rule, or one of SKIP_REASONS.
	 * @phpstan-return RedirectRule|string
	 */
	public function resolve( array $row ): array|string {
		// Red_Item reads an empty match type as "url" and an empty action as "nothing".
		// Red_Match::create() finds a match type in any case; Red_Action::create() is exact.
		$match_type = '' === $row['match_type'] ? 'url' : strtolower( $row['match_type'] );
		if ( 'url' !== $match_type ) {
			return self::SKIP_CONDITION;
		}
		if ( 'url' !== $row['action_type'] ) {
			return self::SKIP_ACTION;
		}
		if ( $row['action_code'] < 300 || $row['action_code'] > 399 ) {
			return self::SKIP_CODE;
		}

		$flags = $this->flags( $row['regex'], $row['match_data'] );
		if ( '' === $row['action_data'] && ! $flags['flag_regex'] ) {
			return self::SKIP_EMPTY_TARGET;
		}

		return array(
			'id'             => $row['id'],
			'source'         => $row['url'],
			'key'            => $row['match_url'],
			'target'         => $row['action_data'],
			'status'         => $row['action_code'],
			'regex'          => $flags['flag_regex'],
			'ignoreCase'     => $flags['flag_case'],
			'ignoreTrailing' => $flags['flag_trailing'],
			'query'          => $flags['flag_query'],
		);
	}

	/**
	 * One pass of Red_Source_Flags::set_flags(): each value of the right type replaces the flag's,
	 * and a regex forces the exact query mode.
	 *
	 * @param array                   $flags  The flags so far.
	 * @param array<array-key, mixed> $values The values to apply.
	 * @phpstan-param Flags $flags
	 * @return array
	 * @phpstan-return Flags
	 */
	private static function apply( array $flags, array $values ): array {
		if ( isset( $values['flag_query'] ) && in_array( $values['flag_query'], self::QUERY_MODES, true ) ) {
			$flags['flag_query'] = $values['flag_query'];
		}
		if ( isset( $values['flag_case'] ) && is_bool( $values['flag_case'] ) ) {
			$flags['flag_case'] = $values['flag_case'];
		}
		if ( isset( $values['flag_trailing'] ) && is_bool( $values['flag_trailing'] ) ) {
			$flags['flag_trailing'] = $values['flag_trailing'];
		}
		if ( isset( $values['flag_regex'] ) && is_bool( $values['flag_regex'] ) ) {
			$flags['flag_regex'] = $values['flag_regex'];
			if ( $values['flag_regex'] ) {
				$flags['flag_query'] = 'exact';
			}
		}
		return $flags;
	}
}

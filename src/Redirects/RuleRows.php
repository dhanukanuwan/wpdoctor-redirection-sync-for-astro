<?php
/**
 * What RuleSource read from Redirection.
 *
 * @package WPDoctor\AstroHeadlessBridge
 */

namespace WPDoctor\AstroHeadlessBridge\Redirects;

/**
 * Redirection's enabled rules, as its table stores them, and its site-wide options, read
 * together; or, when they couldn't be read, why.
 *
 * Each row has the columns that decide how a rule matches and where it goes, with NULL read as
 * an empty string, as Redirection's own Red_Item reads them.
 *
 * @phpstan-type RuleRow array{
 *     id: int,
 *     url: string,
 *     match_url: string,
 *     match_data: string,
 *     regex: bool,
 *     position: int,
 *     action_type: string,
 *     action_code: int,
 *     action_data: string,
 *     match_type: string
 * }
 */
final class RuleRows {

	/**
	 * Sets up the result.
	 *
	 * @param SourceState $state   Whether the rules were read.
	 * @param array       $rows    The enabled rules, in Redirection's order: by position, then ID.
	 * @param mixed       $options The redirection_options option as get_option() returns it: false
	 *                             when the site has never stored it.
	 * @phpstan-param list<RuleRow> $rows
	 */
	public function __construct(
		public readonly SourceState $state,
		public readonly array $rows = array(),
		public readonly mixed $options = false,
	) {
	}
}

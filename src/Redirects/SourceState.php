<?php
/**
 * Whether Redirection's rules can be read.
 *
 * @package WPDoctor\AstroHeadlessBridge
 */

namespace WPDoctor\AstroHeadlessBridge\Redirects;

/**
 * What RuleSource found when it went to read Redirection's rules.
 */
enum SourceState: string {

	/**
	 * Redirection is active and its table was read.
	 */
	case Ready = 'ready';

	/**
	 * Redirection isn't active, so WordPress applies none of its rules, and neither do the
	 * frontends.
	 */
	case RedirectionInactive = 'redirection-inactive';

	/**
	 * Redirection is active, but its table doesn't exist: its setup hasn't run, or has failed.
	 */
	case TableMissing = 'table-missing';

	/**
	 * The table exists, but reading it failed. The frontends keep the rules they have.
	 */
	case QueryFailed = 'query-failed';
}

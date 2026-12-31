<?php
/**
 * The rules payload the frontends pull.
 *
 * @package WPDoctor\AstroHeadlessBridge
 */

namespace WPDoctor\AstroHeadlessBridge\Redirects;

/**
 * Builds the rules endpoint's answer from what RuleSource read:
 *
 *     { schema: 1, version, generatedAt, rules, skipped: { total, byReason } }
 *
 * `version` is the SHA-256, in lowercase hex, of the JSON of `rules` as JavaScript's
 * JSON.stringify writes it, so the same rules always give the same version. The shape and an
 * example are in tests/contract/payload.json, shared with the Astro packages.
 *
 * @phpstan-import-type RedirectRule from FlagResolver
 * @phpstan-type Payload array{
 *     schema: int,
 *     version: string,
 *     generatedAt: string,
 *     rules: list<RedirectRule>,
 *     skipped: array{total: int, byReason: array<string, int>}
 * }
 */
final class RulesPayload {

	/**
	 * The payload's schema. A frontend refuses any other.
	 */
	public const SCHEMA = 1;

	/**
	 * JSON as JSON.stringify writes it: no escaped slashes, Unicode or line separators. A byte
	 * that isn't UTF-8 becomes U+FFFD, so the encoding can't fail; Redirection's table is
	 * utf8mb4, which holds none.
	 */
	private const VERSION_JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS | JSON_INVALID_UTF8_SUBSTITUTE;

	/**
	 * The payload for the rules read.
	 *
	 * @param RuleRows $read What RuleSource read. Rows are only there when it is Ready.
	 * @param int      $now  The time to put in generatedAt, in Unix seconds.
	 * @return array
	 * @phpstan-return Payload
	 */
	public static function build( RuleRows $read, int $now ): array {
		$resolver  = new FlagResolver( $read->options );
		$rules     = array();
		$by_reason = array_fill_keys( FlagResolver::SKIP_REASONS, 0 );
		foreach ( $read->rows as $row ) {
			$resolved = $resolver->resolve( $row );
			if ( is_string( $resolved ) ) {
				++$by_reason[ $resolved ];
			} else {
				$rules[] = $resolved;
			}
		}

		return array(
			'schema'      => self::SCHEMA,
			'version'     => self::version( $rules ),
			'generatedAt' => gmdate( 'Y-m-d\TH:i:s\Z', $now ),
			'rules'       => $rules,
			'skipped'     => array(
				'total'    => array_sum( $by_reason ),
				'byReason' => $by_reason,
			),
		);
	}

	/**
	 * The version of a list of rules.
	 *
	 * @param array $rules The rules.
	 * @phpstan-param list<RedirectRule> $rules
	 * @return string 64 lowercase hex digits.
	 */
	public static function version( array $rules ): string {
		return hash( 'sha256', (string) wp_json_encode( $rules, self::VERSION_JSON ) );
	}
}

<?php
/**
 * What one check of GitHub found.
 *
 * @package WPDoctor\AstroHeadlessBridge
 */

namespace WPDoctor\AstroHeadlessBridge\Updater;

/**
 * The result of one update check, as the updater caches it: the repository's releases the
 * updater may offer, newest first, and the newest one's readme; or why the check failed.
 *
 * Kept as plain arrays (to_cache()), so a cached check stays readable whatever version of the
 * plugin wrote it: a cache it can't read is checked again.
 *
 * No WordPress function is used here, so the unit suite tests it.
 *
 * @phpstan-type CachedCheck array{repository: string, checked: int, error: string|null, releases: list<mixed>, readme: string|null}
 */
final class UpdateCheck {

	/**
	 * The most releases kept, for the changelog.
	 */
	public const MAX_RELEASES = 10;

	/**
	 * Sets up the result.
	 *
	 * @param string      $repository The repository checked, `owner/name`.
	 * @param int         $checked    When, in Unix seconds.
	 * @param string|null $error      Why the check failed, or null when it didn't.
	 * @param Release[]   $releases   The releases the updater may offer, newest first.
	 * @param string|null $readme     The newest release's readme.txt, or null when there is no
	 *                                release.
	 * @phpstan-param list<Release> $releases
	 */
	public function __construct(
		public readonly string $repository,
		public readonly int $checked,
		public readonly ?string $error = null,
		public readonly array $releases = array(),
		public readonly ?string $readme = null,
	) {
	}

	/**
	 * A check that failed.
	 *
	 * @param string $repository The repository, `owner/name`.
	 * @param int    $checked    When, in Unix seconds.
	 * @param string $error      Why.
	 * @return UpdateCheck
	 */
	public static function failed( string $repository, int $checked, string $error ): self {
		return new self( $repository, $checked, $error );
	}

	/**
	 * Whether the check failed.
	 *
	 * @return bool
	 */
	public function has_failed(): bool {
		return null !== $this->error;
	}

	/**
	 * The newest release, or null when the repository has none to offer.
	 *
	 * @return Release|null
	 */
	public function newest(): ?Release {
		return $this->releases[0] ?? null;
	}

	/**
	 * The newest release's readme, or null when there is no release.
	 *
	 * @return Readme|null
	 */
	public function readme(): ?Readme {
		return null === $this->readme ? null : Readme::parse( $this->readme );
	}

	/**
	 * The check as the cache keeps it.
	 *
	 * @return array
	 * @phpstan-return CachedCheck
	 */
	public function to_cache(): array {
		return array(
			'repository' => $this->repository,
			'checked'    => $this->checked,
			'error'      => $this->error,
			'releases'   => array_map( static fn( Release $release ): array => $release->to_api(), array_slice( $this->releases, 0, self::MAX_RELEASES ) ),
			'readme'     => $this->readme,
		);
	}

	/**
	 * A cached check of a repository, or null when the cache holds none: nothing, a check of
	 * another repository, or something this version can't read.
	 *
	 * @param mixed  $cached     What the cache holds.
	 * @param string $repository The repository, `owner/name`.
	 * @return UpdateCheck|null
	 */
	public static function from_cache( mixed $cached, string $repository ): ?self {
		if (
			! is_array( $cached )
			|| ( $cached['repository'] ?? null ) !== $repository
			|| ! is_int( $cached['checked'] ?? null )
			|| ! array_key_exists( 'error', $cached ) || ! ( null === $cached['error'] || is_string( $cached['error'] ) )
			|| ! array_key_exists( 'readme', $cached ) || ! ( null === $cached['readme'] || is_string( $cached['readme'] ) )
			|| ! is_array( $cached['releases'] ?? null )
		) {
			return null;
		}
		return new self( $repository, $cached['checked'], $cached['error'], Release::list_from_api( $cached['releases'], $repository ), $cached['readme'] );
	}
}

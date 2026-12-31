<?php
/**
 * A release of the plugin on GitHub.
 *
 * @package WPDoctor\AstroHeadlessBridge
 */

namespace WPDoctor\AstroHeadlessBridge\Updater;

/**
 * A release the updater may offer: published (not a draft), not a pre-release, tagged `v` and a
 * version of three numbers (`v1.2.3`), with the release zip attached. Built from GitHub's
 * releases API, and kept in the update check's cache in the same shape (to_api()).
 *
 * The package is always the attached zip, at the URL GitHub serves the repository's release
 * assets from, never GitHub's source zip: the source zip's folder holds the commit hash, so
 * WordPress would install it as a second plugin.
 *
 * No WordPress function is used here, so the unit suite tests it.
 */
final class Release {

	/**
	 * The name of the zip the release workflow attaches to each release.
	 */
	public const ZIP = 'wpdoctor-astro-headless-bridge.zip';

	/**
	 * A release tag: `v` and three numbers, without leading zeros.
	 */
	public const TAG = '/^v((?:0|[1-9]\d*)\.(?:0|[1-9]\d*)\.(?:0|[1-9]\d*))$/D';

	/**
	 * Sets up the release.
	 *
	 * @param string $version   The version, from the tag: `1.2.3`.
	 * @param string $tag       The tag: `v1.2.3`.
	 * @param string $package   The attached zip's URL.
	 * @param string $url       The release's page on GitHub.
	 * @param string $published When it was published, as GitHub gives it (ISO 8601), or ''.
	 * @param string $notes     The release notes, in Markdown.
	 */
	public function __construct(
		public readonly string $version,
		public readonly string $tag,
		public readonly string $package,
		public readonly string $url,
		public readonly string $published,
		public readonly string $notes,
	) {
	}

	/**
	 * The releases the updater may offer, from GitHub's list of a repository's releases, newest
	 * version first. The rest are left out. Of two releases with the same version, the first
	 * listed is kept.
	 *
	 * @param mixed  $releases   The decoded list.
	 * @param string $repository The repository, `owner/name`.
	 * @return list<Release>
	 */
	public static function list_from_api( mixed $releases, string $repository ): array {
		if ( ! is_array( $releases ) ) {
			return array();
		}
		$usable = array();
		foreach ( $releases as $release ) {
			$release = self::from_api( $release, $repository );
			if ( null !== $release && ! isset( $usable[ $release->version ] ) ) {
				$usable[ $release->version ] = $release;
			}
		}
		$usable = array_values( $usable );
		usort( $usable, static fn( Release $a, Release $b ): int => version_compare( $b->version, $a->version ) );
		return $usable;
	}

	/**
	 * A release from GitHub's releases API, or null when the updater may not offer it.
	 *
	 * @param mixed  $release    One decoded release.
	 * @param string $repository The repository, `owner/name`.
	 * @return Release|null
	 */
	public static function from_api( mixed $release, string $repository ): ?self {
		if ( ! is_array( $release ) || false !== ( $release['draft'] ?? true ) || false !== ( $release['prerelease'] ?? true ) ) {
			return null;
		}
		$tag     = is_string( $release['tag_name'] ?? null ) ? $release['tag_name'] : '';
		$version = self::version_of_tag( $tag );
		if ( null === $version ) {
			return null;
		}

		$package = self::package_url( $repository, $tag );
		$found   = false;
		foreach ( is_array( $release['assets'] ?? null ) ? $release['assets'] : array() as $asset ) {
			if ( is_array( $asset ) && self::ZIP === ( $asset['name'] ?? null ) && ( $asset['browser_download_url'] ?? null ) === $package ) {
				$found = true;
				break;
			}
		}
		if ( ! $found ) {
			return null;
		}

		$url = is_string( $release['html_url'] ?? null ) && str_starts_with( $release['html_url'], 'https://github.com/' . $repository . '/' )
			? $release['html_url']
			: 'https://github.com/' . $repository . '/releases/tag/' . rawurlencode( $tag );
		return new self(
			$version,
			$tag,
			$package,
			$url,
			is_string( $release['published_at'] ?? null ) ? $release['published_at'] : '',
			is_string( $release['body'] ?? null ) ? $release['body'] : ''
		);
	}

	/**
	 * The version a release tag names, or null when it isn't a release tag.
	 *
	 * @param string $tag The tag.
	 * @return string|null
	 */
	public static function version_of_tag( string $tag ): ?string {
		return 1 === preg_match( self::TAG, $tag, $matches ) ? $matches[1] : null;
	}

	/**
	 * Where GitHub serves a release's zip from.
	 *
	 * @param string $repository The repository, `owner/name`.
	 * @param string $tag        The release's tag.
	 * @return string
	 */
	public static function package_url( string $repository, string $tag ): string {
		return 'https://github.com/' . $repository . '/releases/download/' . rawurlencode( $tag ) . '/' . self::ZIP;
	}

	/**
	 * Whether this release is newer than a version.
	 *
	 * @param string $installed The installed version.
	 * @return bool
	 */
	public function is_newer_than( string $installed ): bool {
		return version_compare( $this->version, $installed, '>' );
	}

	/**
	 * The release in the shape of GitHub's releases API, with only what from_api() reads.
	 *
	 * @return array{tag_name: string, draft: false, prerelease: false, html_url: string, published_at: string, body: string, assets: list<array{name: string, browser_download_url: string}>}
	 */
	public function to_api(): array {
		return array(
			'tag_name'     => $this->tag,
			'draft'        => false,
			'prerelease'   => false,
			'html_url'     => $this->url,
			'published_at' => $this->published,
			'body'         => $this->notes,
			'assets'       => array(
				array(
					'name'                 => self::ZIP,
					'browser_download_url' => $this->package,
				),
			),
		);
	}
}

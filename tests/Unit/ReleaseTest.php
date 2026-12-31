<?php
/**
 * Unit tests for the releases the updater may offer.
 *
 * @package WPDoctor\AstroHeadlessBridge
 */

namespace WPDoctor\AstroHeadlessBridge\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WPDoctor\AstroHeadlessBridge\Updater\Release;

/**
 * Only published, stable releases tagged `v1.2.3`, with the release zip attached at GitHub's own
 * address for the repository's assets, are offered, newest version first.
 */
final class ReleaseTest extends TestCase {

	/**
	 * The repository the releases are read from.
	 */
	private const REPOSITORY = 'example/plugin';

	/**
	 * A release as GitHub's API lists it.
	 *
	 * @param string               $tag   The tag.
	 * @param array<string, mixed> $extra Fields to change.
	 * @return array<string, mixed>
	 */
	private static function api( string $tag, array $extra = array() ): array {
		return $extra + array(
			'tag_name'     => $tag,
			'name'         => $tag,
			'draft'        => false,
			'prerelease'   => false,
			'html_url'     => 'https://github.com/' . self::REPOSITORY . '/releases/tag/' . $tag,
			'published_at' => '2027-01-15T10:00:00Z',
			'body'         => '### Patch Changes' . "\n\n- Fixed something.",
			'zipball_url'  => 'https://api.github.com/repos/' . self::REPOSITORY . '/zipball/' . $tag,
			'assets'       => array(
				array(
					'name'                 => Release::ZIP,
					'browser_download_url' => 'https://github.com/' . self::REPOSITORY . '/releases/download/' . $tag . '/' . Release::ZIP,
				),
			),
		);
	}

	/**
	 * The versions of the releases offered from a list, in order.
	 *
	 * @param mixed[] $releases The API's list.
	 * @return list<string>
	 */
	private static function versions( array $releases ): array {
		return array_map( static fn( Release $release ): string => $release->version, Release::list_from_api( $releases, self::REPOSITORY ) );
	}

	/**
	 * Release tags, and the versions they name.
	 *
	 * @return array<string, array{string, string|null}>
	 */
	public static function tags(): array {
		return array(
			'a release'               => array( 'v1.2.3', '1.2.3' ),
			'zeros'                   => array( 'v0.0.0', '0.0.0' ),
			'large numbers'           => array( 'v10.200.3000', '10.200.3000' ),
			'no v'                    => array( '1.2.3', null ),
			'a capital V'             => array( 'V1.2.3', null ),
			'two numbers'             => array( 'v1.2', null ),
			'four numbers'            => array( 'v1.2.3.4', null ),
			'a pre-release suffix'    => array( 'v1.2.3-rc.1', null ),
			'build metadata'          => array( 'v1.2.3+build', null ),
			'a leading zero'          => array( 'v1.02.3', null ),
			'a package tag'           => array( '@wpdoctor/astro-redirect-sync@1.2.3', null ),
			'a trailing newline'      => array( "v1.2.3\n", null ),
			'something else entirely' => array( 'latest', null ),
		);
	}

	/**
	 * Only a `v` and three numbers is a release tag.
	 *
	 * @param string      $tag     The tag.
	 * @param string|null $version The version it names, or null.
	 */
	#[DataProvider( 'tags' )]
	public function test_release_tags( string $tag, ?string $version ): void {
		$this->assertSame( $version, Release::version_of_tag( $tag ) );
	}

	/**
	 * A release reads from the API with its zip as the package, never the source zip.
	 */
	public function test_a_release_reads_from_the_api(): void {
		$release = Release::from_api( self::api( 'v1.2.3' ), self::REPOSITORY );

		$this->assertNotNull( $release );
		$this->assertSame( '1.2.3', $release->version );
		$this->assertSame( 'v1.2.3', $release->tag );
		$this->assertSame( 'https://github.com/example/plugin/releases/download/v1.2.3/wpdoctor-astro-headless-bridge.zip', $release->package );
		$this->assertSame( 'https://github.com/example/plugin/releases/tag/v1.2.3', $release->url );
		$this->assertSame( '2027-01-15T10:00:00Z', $release->published );
		$this->assertSame( "### Patch Changes\n\n- Fixed something.", $release->notes );
	}

	/**
	 * Releases that may not be offered, and why.
	 *
	 * @return array<string, array{array<string, mixed>}>
	 */
	public static function unusable(): array {
		$zip = static fn( string $name, string $url ): array => array(
			'assets' => array(
				array(
					'name'                 => $name,
					'browser_download_url' => $url,
				),
			),
		);
		return array(
			'a draft'                       => array( self::api( 'v1.2.3', array( 'draft' => true ) ) ),
			'a pre-release'                 => array( self::api( 'v1.2.3', array( 'prerelease' => true ) ) ),
			'no draft field'                => array( array_diff_key( self::api( 'v1.2.3' ), array( 'draft' => true ) ) ),
			'no pre-release field'          => array( array_diff_key( self::api( 'v1.2.3' ), array( 'prerelease' => true ) ) ),
			'not a release tag'             => array( self::api( 'v1.2.3-beta.1' ) ),
			'no assets'                     => array( self::api( 'v1.2.3', array( 'assets' => array() ) ) ),
			'only the source zip'           => array( self::api( 'v1.2.3', $zip( 'plugin-1.2.3.zip', 'https://github.com/example/plugin/archive/refs/tags/v1.2.3.zip' ) ) ),
			'another zip name'              => array( self::api( 'v1.2.3', $zip( 'other.zip', 'https://github.com/example/plugin/releases/download/v1.2.3/other.zip' ) ) ),
			'the zip on another host'       => array( self::api( 'v1.2.3', $zip( Release::ZIP, 'https://example.com/example/plugin/releases/download/v1.2.3/' . Release::ZIP ) ) ),
			'the zip of another repository' => array( self::api( 'v1.2.3', $zip( Release::ZIP, 'https://github.com/example/other/releases/download/v1.2.3/' . Release::ZIP ) ) ),
			'the zip of another tag'        => array( self::api( 'v1.2.3', $zip( Release::ZIP, 'https://github.com/example/plugin/releases/download/v1.2.4/' . Release::ZIP ) ) ),
			'the zip over HTTP'             => array( self::api( 'v1.2.3', $zip( Release::ZIP, 'http://github.com/example/plugin/releases/download/v1.2.3/' . Release::ZIP ) ) ),
			'a tag that is no string'       => array( self::api( 'v1.2.3', array( 'tag_name' => 123 ) ) ),
		);
	}

	/**
	 * Drafts, pre-releases, other tags and releases without the zip at GitHub's address for this
	 * repository's assets are not offered.
	 *
	 * @param array<string, mixed> $release The release.
	 */
	#[DataProvider( 'unusable' )]
	public function test_releases_that_may_not_be_offered( array $release ): void {
		$this->assertNull( Release::from_api( $release, self::REPOSITORY ) );
	}

	/**
	 * Anything that isn't a release is left out.
	 */
	public function test_what_is_not_a_release_is_left_out(): void {
		$this->assertNull( Release::from_api( 'v1.2.3', self::REPOSITORY ) );
		$this->assertSame( array(), Release::list_from_api( 'not a list', self::REPOSITORY ) );
		$this->assertSame( array( '1.0.0' ), self::versions( array( null, 'v2.0.0', array(), self::api( 'v1.0.0' ) ) ) );
	}

	/**
	 * A release page elsewhere is replaced with the tag's page on GitHub; missing notes and dates
	 * are empty.
	 */
	public function test_missing_or_foreign_details(): void {
		$release = Release::from_api(
			self::api(
				'v1.2.3',
				array(
					'html_url'     => 'https://example.com/elsewhere',
					'published_at' => null,
					'body'         => null,
				)
			),
			self::REPOSITORY
		);

		$this->assertNotNull( $release );
		$this->assertSame( 'https://github.com/example/plugin/releases/tag/v1.2.3', $release->url );
		$this->assertSame( '', $release->published );
		$this->assertSame( '', $release->notes );
	}

	/**
	 * The list is sorted by version, not by date or by GitHub's order, numbers compared as
	 * numbers, with what may not be offered left out.
	 */
	public function test_the_newest_version_comes_first(): void {
		$list = array(
			self::api( 'v0.9.0' ),
			self::api( 'v0.10.0' ),
			self::api( 'v2.0.0', array( 'prerelease' => true ) ),
			self::api( 'v1.10.0', array( 'draft' => true ) ),
			self::api( 'v0.10.1' ),
			self::api( 'v1.0.0-rc.1' ),
			self::api( 'v0.2.0' ),
		);
		$this->assertSame( array( '0.10.1', '0.10.0', '0.9.0', '0.2.0' ), self::versions( $list ) );
	}

	/**
	 * Of two releases of a version, the one GitHub lists first is kept.
	 */
	public function test_a_version_is_offered_once(): void {
		$releases = Release::list_from_api( array( self::api( 'v1.0.0', array( 'body' => 'first' ) ), self::api( 'v1.0.0', array( 'body' => 'second' ) ) ), self::REPOSITORY );

		$this->assertCount( 1, $releases );
		$this->assertSame( 'first', $releases[0]->notes );
	}

	/**
	 * Versions compared with the installed one.
	 *
	 * @return array<string, array{string, string, bool}>
	 */
	public static function comparisons(): array {
		return array(
			'a newer patch'              => array( '1.2.4', '1.2.3', true ),
			'a newer minor'              => array( '1.3.0', '1.2.9', true ),
			'a newer major'              => array( '2.0.0', '1.99.99', true ),
			'numbers, not text'          => array( '0.10.0', '0.9.0', true ),
			'the same'                   => array( '1.2.3', '1.2.3', false ),
			'older'                      => array( '1.2.2', '1.2.3', false ),
			'older, numbers not text'    => array( '0.9.0', '0.10.0', false ),
			'a release of an RC'         => array( '1.0.0', '1.0.0-rc.1', true ),
			'from the unreleased 0.0.0'  => array( '0.1.0', '0.0.0', true ),
			'older than a newer install' => array( '0.1.0', '0.2.0-dev', false ),
		);
	}

	/**
	 * A release is newer than the installed version by its numbers.
	 *
	 * @param string $version   The release's version.
	 * @param string $installed The installed version.
	 * @param bool   $newer     Whether the release is newer.
	 */
	#[DataProvider( 'comparisons' )]
	public function test_version_comparison( string $version, string $installed, bool $newer ): void {
		$release = Release::from_api( self::api( 'v' . $version ), self::REPOSITORY );

		$this->assertNotNull( $release );
		$this->assertSame( $newer, $release->is_newer_than( $installed ) );
	}

	/**
	 * A release reads back from the shape it is cached in.
	 */
	public function test_a_release_reads_back_from_its_cached_shape(): void {
		$release = Release::from_api( self::api( 'v1.2.3' ), self::REPOSITORY );
		$this->assertNotNull( $release );

		$this->assertEquals( $release, Release::from_api( $release->to_api(), self::REPOSITORY ) );
		$this->assertSame( 'https://github.com/example/plugin/releases/download/v1.2.3/' . Release::ZIP, Release::package_url( self::REPOSITORY, 'v1.2.3' ) );
	}
}

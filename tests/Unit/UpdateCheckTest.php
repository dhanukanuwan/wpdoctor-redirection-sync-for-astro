<?php
/**
 * Unit tests for the update check's cache, and the repository an Update URI names.
 *
 * @package WPDoctor\AstroHeadlessBridge
 */

namespace WPDoctor\AstroHeadlessBridge\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WPDoctor\AstroHeadlessBridge\Updater\Release;
use WPDoctor\AstroHeadlessBridge\Updater\UpdateCheck;
use WPDoctor\AstroHeadlessBridge\Updater\Updater;

/**
 * A check reads back from the cache as it was, for the repository it was made for only, and the
 * updater serves exactly the Update URIs of GitHub repositories.
 */
final class UpdateCheckTest extends TestCase {

	/**
	 * A release of example/plugin.
	 *
	 * @param string $version Its version.
	 * @return Release
	 */
	private static function release( string $version ): Release {
		return new Release( $version, 'v' . $version, Release::package_url( 'example/plugin', 'v' . $version ), 'https://github.com/example/plugin/releases/tag/v' . $version, '', 'Notes for ' . $version );
	}

	/**
	 * A check reads back from the cache, newest release first, with its readme.
	 */
	public function test_a_check_reads_back_from_the_cache(): void {
		$check = new UpdateCheck( 'example/plugin', 1798761600, null, array( self::release( '1.1.0' ), self::release( '1.0.0' ) ), "Requires PHP: 8.3\n" );

		$cached = UpdateCheck::from_cache( $check->to_cache(), 'example/plugin' );

		$this->assertEquals( $check, $cached );
		$this->assertNotNull( $cached );
		$this->assertFalse( $cached->has_failed() );
		$this->assertSame( '1.1.0', $cached->newest()?->version );
		$this->assertSame( '8.3', $cached->readme()?->header( 'Requires PHP' ) );
	}

	/**
	 * A failed check reads back with its reason, and offers nothing.
	 */
	public function test_a_failed_check_reads_back(): void {
		$cached = UpdateCheck::from_cache( UpdateCheck::failed( 'example/plugin', 1798761600, 'GitHub answered with HTTP 500.' )->to_cache(), 'example/plugin' );

		$this->assertNotNull( $cached );
		$this->assertTrue( $cached->has_failed() );
		$this->assertSame( 'GitHub answered with HTTP 500.', $cached->error );
		$this->assertNull( $cached->newest() );
		$this->assertNull( $cached->readme() );
	}

	/**
	 * At most MAX_RELEASES releases are cached, the newest.
	 */
	public function test_the_cache_keeps_the_newest_releases(): void {
		$releases = array();
		for ( $minor = UpdateCheck::MAX_RELEASES + 2; $minor > 0; --$minor ) {
			$releases[] = self::release( '1.' . $minor . '.0' );
		}

		$cached = UpdateCheck::from_cache( ( new UpdateCheck( 'example/plugin', 0, null, $releases, '' ) )->to_cache(), 'example/plugin' );

		$this->assertNotNull( $cached );
		$this->assertCount( UpdateCheck::MAX_RELEASES, $cached->releases );
		$this->assertSame( '1.12.0', $cached->releases[0]->version );
	}

	/**
	 * What the cache may hold that isn't a check of the repository.
	 *
	 * @return array<string, array{mixed}>
	 */
	public static function not_a_check(): array {
		$check = ( new UpdateCheck( 'example/plugin', 0 ) )->to_cache();
		return array(
			'nothing'                 => array( false ),
			'not an array'            => array( 'a check' ),
			'another repository'      => array( array( 'repository' => 'example/other' ) + $check ),
			'no time'                 => array( array_diff_key( $check, array( 'checked' => true ) ) ),
			'a time that is no int'   => array( array( 'checked' => '0' ) + $check ),
			'no error field'          => array( array_diff_key( $check, array( 'error' => true ) ) ),
			'an error that is no str' => array( array( 'error' => 1 ) + $check ),
			'no readme field'         => array( array_diff_key( $check, array( 'readme' => true ) ) ),
			'a readme that is no str' => array( array( 'readme' => array() ) + $check ),
			'no releases'             => array( array_diff_key( $check, array( 'releases' => true ) ) ),
		);
	}

	/**
	 * A cache that holds no check of the repository is no check, so the repository is checked
	 * again.
	 *
	 * @param mixed $cached What the cache holds.
	 */
	#[DataProvider( 'not_a_check' )]
	public function test_what_is_not_a_check_of_the_repository( mixed $cached ): void {
		$this->assertNull( UpdateCheck::from_cache( $cached, 'example/plugin' ) );
	}

	/**
	 * Update URIs, and the repository each names.
	 *
	 * @return array<string, array{string, string|null}>
	 */
	public static function update_uris(): array {
		return array(
			'the plugin\'s'              => array( 'https://github.com/dhanukanuwan/wpdoctor-astro-headless-bridge', 'dhanukanuwan/wpdoctor-astro-headless-bridge' ),
			'a trailing slash'           => array( 'https://github.com/example/plugin/', 'example/plugin' ),
			'dots and underscores'       => array( 'https://github.com/example/my_plugin.v2', 'example/my_plugin.v2' ),
			'HTTP'                       => array( 'http://github.com/example/plugin', null ),
			'another host'               => array( 'https://example.com/example/plugin', null ),
			'a subdomain'                => array( 'https://www.github.com/example/plugin', null ),
			'only an owner'              => array( 'https://github.com/example', null ),
			'a deeper path'              => array( 'https://github.com/example/plugin/releases', null ),
			'a query'                    => array( 'https://github.com/example/plugin?tab=readme', null ),
			'a .git ending'              => array( 'https://github.com/example/plugin.git', null ),
			'an owner starting with a -' => array( 'https://github.com/-example/plugin', null ),
			'a slug'                     => array( 'wpdoctor-astro-headless-bridge', null ),
			'empty'                      => array( '', null ),
		);
	}

	/**
	 * The updater serves an Update URI that is a GitHub repository's address, and nothing else.
	 *
	 * @param string      $update_uri The Update URI.
	 * @param string|null $repository The repository it names, or null.
	 */
	#[DataProvider( 'update_uris' )]
	public function test_the_repository_an_update_uri_names( string $update_uri, ?string $repository ): void {
		$this->assertSame( $repository, Updater::repository( $update_uri ) );
	}
}

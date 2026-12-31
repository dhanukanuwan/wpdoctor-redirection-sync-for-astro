<?php
/**
 * Updates the plugin from its GitHub releases.
 *
 * @package WPDoctor\AstroHeadlessBridge
 */

namespace WPDoctor\AstroHeadlessBridge\Updater;

use Closure;
use WPDoctor\AstroHeadlessBridge\Plugin;

/**
 * Offers the plugin's GitHub releases as updates in Dashboard → Updates and on the Plugins screen.
 *
 * The plugin's `Update URI` header names its repository, `https://github.com/owner/name`. Since
 * WordPress 5.8 that header does two things: WordPress never offers a wordpress.org plugin of the
 * same slug as an update, and it asks the `update_plugins_github.com` filter instead. The filter
 * gives the newest release the updater may offer (Release), with its zip as the package and the
 * `Requires at least`, `Requires PHP` and `Tested up to` of the release's readme.txt. WordPress
 * compares the versions: a newer release is an update, an older or equal one lets the plugin's
 * auto-update switch show.
 *
 * Each check reads the releases, and the newest one's readme.txt, from GitHub's API. Its result
 * is cached in a site transient for CACHE_TIME, or FAILURE_CACHE_TIME after a failure, so a site
 * asks GitHub at most twice in 12 hours.
 */
final class Updater {

	/**
	 * The site transient with the last check.
	 */
	public const CACHE = 'wpdoctor_update_check';

	/**
	 * How long a check is kept, in seconds.
	 */
	public const CACHE_TIME = 12 * 3600;

	/**
	 * How long a failed check is kept, in seconds.
	 */
	public const FAILURE_CACHE_TIME = 3600;

	/**
	 * The plugin's slug.
	 */
	public const SLUG = Plugin::TEXT_DOMAIN;

	/**
	 * An `Update URI` this updater serves: a GitHub repository's address.
	 */
	public const UPDATE_URI = '#^https://github\.com/([A-Za-z0-9](?:[A-Za-z0-9-]{0,38})/[A-Za-z0-9._-]{1,100})/?$#D';

	/**
	 * Gives the time, in Unix seconds.
	 *
	 * @var Closure(): int
	 */
	private readonly Closure $clock;

	/**
	 * Sets up the updater.
	 *
	 * @param string       $file   The main plugin file.
	 * @param GitHub       $github Reads GitHub.
	 * @param Closure|null $clock  Gives the time, in Unix seconds. Default: time().
	 * @phpstan-param (Closure(): int)|null $clock
	 */
	public function __construct( private readonly string $file, private readonly GitHub $github = new GitHub(), ?Closure $clock = null ) {
		$this->clock = $clock ?? time( ... );
	}

	/**
	 * Adds the hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'update_plugins_github.com', array( $this, 'update' ), 10, 3 );
	}

	/**
	 * The plugin's update, for WordPress's update check. Runs on update_plugins_github.com, for
	 * every plugin whose Update URI is on github.com; another plugin's update is left as it is.
	 *
	 * @param mixed $update      The update so far: false, or another filter's.
	 * @param mixed $plugin_data The plugin's headers.
	 * @param mixed $plugin_file The plugin's file, relative to the plugins folder.
	 * @return mixed The update, or $update when there is none to offer.
	 */
	public function update( mixed $update, mixed $plugin_data, mixed $plugin_file ): mixed {
		if ( plugin_basename( $this->file ) !== $plugin_file || ! is_array( $plugin_data ) || ! is_string( $plugin_data['UpdateURI'] ?? null ) ) {
			return $update;
		}
		$repository = self::repository( $plugin_data['UpdateURI'] );
		if ( null === $repository ) {
			return $update;
		}
		$check   = $this->check( $repository );
		$release = $check->newest();
		if ( null === $release ) {
			return $update;
		}

		$readme = $check->readme();
		return array(
			'id'           => $plugin_data['UpdateURI'],
			'slug'         => self::SLUG,
			'plugin'       => $plugin_file,
			'version'      => $release->version,
			'new_version'  => $release->version,
			'url'          => $release->url,
			'package'      => $release->package,
			'requires'     => $readme?->header( 'Requires at least' ) ?? '',
			'requires_php' => $readme?->header( 'Requires PHP' ) ?? '',
			'tested'       => $readme?->header( 'Tested up to' ) ?? '',
			'icons'        => array(),
			'banners'      => array(),
			'banners_rtl'  => array(),
			'translations' => array(),
		);
	}

	/**
	 * The last check of a repository: the cached one, or a new one, which is cached.
	 *
	 * @param string $repository The repository, `owner/name`.
	 * @return UpdateCheck
	 */
	public function check( string $repository ): UpdateCheck {
		$cached = UpdateCheck::from_cache( get_site_transient( self::CACHE ), $repository );
		if ( null !== $cached ) {
			return $cached;
		}

		$check = $this->check_now( $repository );
		set_site_transient( self::CACHE, $check->to_cache(), $check->has_failed() ? self::FAILURE_CACHE_TIME : self::CACHE_TIME );
		return $check;
	}

	/**
	 * Forgets the last check, so the next one asks GitHub.
	 *
	 * @return void
	 */
	public function forget(): void {
		delete_site_transient( self::CACHE );
	}

	/**
	 * The repository the installed plugin's Update URI header names, or null when it names none
	 * on GitHub.
	 *
	 * @return string|null `owner/name`.
	 */
	public function own_repository(): ?string {
		return self::repository( get_file_data( $this->file, array( 'UpdateURI' => 'Update URI' ) )['UpdateURI'] );
	}

	/**
	 * The main plugin file.
	 *
	 * @return string
	 */
	public function file(): string {
		return $this->file;
	}

	/**
	 * The repository the plugin's Update URI names, or null when it names none on GitHub.
	 *
	 * @param string $update_uri The `Update URI` header.
	 * @return string|null `owner/name`.
	 */
	public static function repository( string $update_uri ): ?string {
		return 1 === preg_match( self::UPDATE_URI, $update_uri, $matches ) && ! str_ends_with( $matches[1], '.git' ) ? $matches[1] : null;
	}

	/**
	 * Checks a repository on GitHub.
	 *
	 * @param string $repository The repository, `owner/name`.
	 * @return UpdateCheck
	 */
	private function check_now( string $repository ): UpdateCheck {
		$now = ( $this->clock )();
		try {
			$releases = Release::list_from_api( $this->github->releases( $repository ), $repository );
			$newest   = $releases[0] ?? null;
			$readme   = null === $newest ? null : $this->github->file( $repository, $newest->tag, 'readme.txt' );
		} catch ( UpdateCheckFailed $failure ) {
			return UpdateCheck::failed( $repository, $now, $failure->getMessage() );
		}
		return new UpdateCheck( $repository, $now, null, $releases, $readme );
	}
}

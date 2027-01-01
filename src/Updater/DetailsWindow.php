<?php
/**
 * The plugin's "View details" window.
 *
 * @package WPDoctor\RedirectionSync
 */

namespace WPDoctor\RedirectionSync\Updater;

use stdClass;
use WP_Error;

/**
 * Fills the "View details" window of the Plugins screen and Dashboard → Updates, which WordPress
 * would otherwise ask wordpress.org for, from the updater's last check: the newest release's
 * version, requirements and date, the Description section of its readme.txt, and the notes of
 * the releases checked (up to UpdateCheck::MAX_RELEASES), newest first.
 */
final class DetailsWindow {

	/**
	 * Sets up the window.
	 *
	 * @param Updater $updater The updater, whose last check the window shows.
	 */
	public function __construct( private readonly Updater $updater ) {
	}

	/**
	 * Adds the hook.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'plugins_api', array( $this, 'information' ), 10, 3 );
	}

	/**
	 * The plugin's information, for its details window. Runs on plugins_api; any other request
	 * is left as it is.
	 *
	 * @param mixed $result What plugins_api() answers so far: false, or another filter's.
	 * @param mixed $action What is asked for.
	 * @param mixed $args   The request: its slug names the plugin.
	 * @return mixed The information, a WP_Error when there is none to show, or $result.
	 */
	public function information( mixed $result, mixed $action, mixed $args ): mixed {
		if ( 'plugin_information' !== $action || ! is_object( $args ) || ! isset( $args->slug ) || Updater::SLUG !== $args->slug ) {
			return $result;
		}
		$repository = $this->updater->own_repository();
		if ( null === $repository ) {
			return $result;
		}

		$check = $this->updater->check( $repository );
		if ( null !== $check->error ) {
			// Escaped when the check failed.
			return new WP_Error( 'plugins_api_failed', $check->error );
		}
		$release = $check->newest();
		if ( null === $release ) {
			return new WP_Error( 'plugins_api_failed', esc_html__( 'No release of the plugin is published on GitHub yet.', 'wpdoctor-redirection-sync-for-astro' ) );
		}

		$plugin = get_file_data(
			$this->updater->file(),
			array(
				'name'        => 'Plugin Name',
				'description' => 'Description',
				'homepage'    => 'Plugin URI',
				'author'      => 'Author',
				'author_uri'  => 'Author URI',
			)
		);
		$readme = $check->readme();

		$information                = new stdClass();
		$information->name          = $plugin['name'];
		$information->slug          = Updater::SLUG;
		$information->version       = $release->version;
		$information->author        = '' === $plugin['author_uri'] ? esc_html( $plugin['author'] ) : '<a href="' . esc_url( $plugin['author_uri'] ) . '">' . esc_html( $plugin['author'] ) . '</a>';
		$information->homepage      = $plugin['homepage'];
		$information->requires      = $readme?->header( 'Requires at least' ) ?? '';
		$information->requires_php  = $readme?->header( 'Requires PHP' ) ?? '';
		$information->tested        = $readme?->header( 'Tested up to' ) ?? '';
		$information->last_updated  = $release->published;
		$information->download_link = $release->package;
		$information->external      = true;
		$information->banners       = array();
		$information->sections      = array(
			'description' => self::description( $readme?->section( 'Description' ), $plugin['description'] ),
			'changelog'   => self::changelog( $check ),
		);
		return $information;
	}

	/**
	 * The Description section, as HTML: the readme's, or else the plugin header's.
	 *
	 * @param string|null $section The readme's Description section, or null.
	 * @param string      $header  The plugin's Description header.
	 * @return string
	 */
	private static function description( ?string $section, string $header ): string {
		return null === $section ? '<p>' . esc_html( $header ) . '</p>' : Markdown::to_html( $section );
	}

	/**
	 * The Changelog section, as HTML: each release checked, newest first, with its date and
	 * notes, and a link to every release on GitHub.
	 *
	 * @param UpdateCheck $check The check.
	 * @return string
	 */
	private static function changelog( UpdateCheck $check ): string {
		$html = '';
		foreach ( $check->releases as $release ) {
			$html .= '<h4>' . esc_html( $release->version ) . '</h4>';
			$time  = '' === $release->published ? false : strtotime( $release->published );
			$date  = false === $time ? false : wp_date( (string) get_option( 'date_format' ), $time );
			if ( false !== $date ) {
				$html .= '<p><em>' . esc_html( $date ) . '</em></p>';
			}
			$html .= '' === trim( $release->notes )
				? '<p>' . esc_html__( 'No release notes.', 'wpdoctor-redirection-sync-for-astro' ) . '</p>'
				: Markdown::to_html( $release->notes );
		}
		$all = 'https://github.com/' . $check->repository . '/releases';
		return $html . '<p><a href="' . esc_url( $all ) . '">' . esc_html__( 'Every release on GitHub', 'wpdoctor-redirection-sync-for-astro' ) . '</a></p>';
	}
}

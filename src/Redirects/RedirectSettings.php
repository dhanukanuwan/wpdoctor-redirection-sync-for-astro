<?php
/**
 * The redirect sync module's settings.
 *
 * @package WPDoctor\RedirectionSync
 */

namespace WPDoctor\RedirectionSync\Redirects;

use WPDoctor\RedirectionSync\Admin\SettingsPage;

/**
 * The Redirect sync section of the settings screen, shown while the module is on: the sync path,
 * saved with the rest of the screen's form.
 */
final class RedirectSettings {

	/**
	 * The section's ID.
	 */
	public const SECTION = 'wpdoctor_redirects';

	/**
	 * The ID of the sync path field.
	 */
	private const SYNC_PATH_FIELD_ID = 'wpdoctor-redirects-sync-path';

	/**
	 * Adds the hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		// On init, not only in wp-admin, so the option is checked however it is saved.
		add_action( 'init', array( $this, 'register_settings' ) );
		add_action( 'admin_init', array( $this, 'register_fields' ) );
	}

	/**
	 * Registers the sync path option with its sanitizing, in the screen's group.
	 *
	 * @return void
	 */
	public function register_settings(): void {
		register_setting(
			SettingsPage::GROUP,
			SyncPath::OPTION,
			array(
				'type'              => 'string',
				'description'       => 'Where each frontend receives the notify, after its URL.',
				'sanitize_callback' => array( $this, 'sanitize_sync_path' ),
				'show_in_rest'      => false,
				'default'           => SyncPath::DEFAULT,
			)
		);
	}

	/**
	 * Adds the section and its field to the settings screen.
	 *
	 * @return void
	 */
	public function register_fields(): void {
		add_settings_section(
			self::SECTION,
			__( 'Redirect sync', 'wpdoctor-redirection-sync-for-astro' ),
			'__return_null',
			SettingsPage::SLUG
		);
		add_settings_field(
			SyncPath::OPTION,
			__( 'Sync path', 'wpdoctor-redirection-sync-for-astro' ),
			array( $this, 'render_sync_path_field' ),
			SettingsPage::SLUG,
			self::SECTION,
			array( 'label_for' => self::SYNC_PATH_FIELD_ID )
		);
	}

	/**
	 * The option value for a submitted sync path: trimmed, and the default when empty. When it
	 * isn't valid, nothing changes and the screen says why.
	 *
	 * @param mixed $input The submitted value.
	 * @return string
	 */
	public function sanitize_sync_path( mixed $input ): string {
		$path = SyncPath::parse( $input );
		if ( null !== $path ) {
			return $path;
		}

		SettingsPage::add_error(
			SyncPath::OPTION,
			'invalid-sync-path',
			sprintf(
				/* translators: 1: the submitted path, 2: the longest path allowed, in characters. */
				__( 'The sync path was not changed, because %1$s is not a valid path. It must start with a slash, and between the slashes use only the letters A to Z (either case), digits, ".", "_", "~" and "-". No trailing slash, no "." or ".." on its own, at most %2$d characters.', 'wpdoctor-redirection-sync-for-astro' ),
				is_string( $input ) ? mb_strimwidth( trim( $input ), 0, 200, '…' ) : gettype( $input ),
				SyncPath::MAX_LENGTH
			)
		);
		return SyncPath::stored();
	}

	/**
	 * Prints the sync path field.
	 *
	 * @return void
	 */
	public function render_sync_path_field(): void {
		printf(
			'<input type="text" id="%1$s" name="%2$s" class="regular-text code" value="%3$s" placeholder="%4$s" maxlength="%5$d" aria-describedby="%1$s-description" spellcheck="false">',
			esc_attr( self::SYNC_PATH_FIELD_ID ),
			esc_attr( SyncPath::OPTION ),
			esc_attr( SyncPath::stored() ),
			esc_attr( SyncPath::DEFAULT ),
			absint( SyncPath::MAX_LENGTH )
		);
		printf(
			'<p class="description" id="%1$s-description">%2$s</p>',
			esc_attr( self::SYNC_PATH_FIELD_ID ),
			sprintf(
				/* translators: 1: an example frontend URL with the sync path after it, 2: the integration's option, 3: the default path. */
				esc_html__( 'Where each frontend receives the notify, after its URL, such as %1$s. It must be the same as the %2$s option of the frontends\' redirect sync integration. Leave it empty for %3$s.', 'wpdoctor-redirection-sync-for-astro' ),
				'<code>' . esc_html( 'https://www.example.com' . SyncPath::stored() ) . '</code>',
				'<code>syncPath</code>',
				'<code>' . esc_html( SyncPath::DEFAULT ) . '</code>'
			)
		);
	}
}

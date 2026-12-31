<?php
/**
 * Settings → WPDoctor Astro Headless Bridge.
 *
 * @package WPDoctor\AstroHeadlessBridge
 */

namespace WPDoctor\AstroHeadlessBridge\Admin;

use WPDoctor\AstroHeadlessBridge\Core\FrontendUrls;
use WPDoctor\AstroHeadlessBridge\ModuleRegistry;
use WPDoctor\AstroHeadlessBridge\Plugin;

/**
 * The settings screen, through the Settings API: the frontend URLs, the module switches and a
 * link to the documentation. Only users who can manage options see or change it.
 */
final class SettingsPage {

	/**
	 * The screen's slug: options-general.php?page=wpdoctor-astro-headless-bridge.
	 */
	public const SLUG = 'wpdoctor-astro-headless-bridge';

	/**
	 * The Settings API option group the form saves.
	 */
	public const GROUP = 'wpdoctor_settings';

	/**
	 * Who may see and change the settings.
	 */
	public const CAPABILITY = 'manage_options';

	/**
	 * The documentation.
	 */
	public const DOCS_URL = 'https://wpdoctor.se/docs/redirect-sync/';

	/**
	 * The ID of the frontend URLs field.
	 */
	private const FRONTENDS_FIELD_ID = 'wpdoctor-frontends';

	/**
	 * Sets up the screen.
	 *
	 * @param Plugin $plugin The running plugin.
	 */
	public function __construct( private readonly Plugin $plugin ) {
	}

	/**
	 * Adds the hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		// On init, not only in wp-admin, so the options are checked however they are saved.
		add_action( 'init', array( $this, 'register_settings' ) );
		add_action( 'admin_init', array( $this, 'register_fields' ) );
		add_action( 'admin_menu', array( $this, 'add_page' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( $this->plugin->file() ), array( $this, 'action_links' ) );
	}

	/**
	 * The URL of the screen.
	 *
	 * @return string
	 */
	public static function url(): string {
		return admin_url( 'options-general.php?page=' . self::SLUG );
	}

	/**
	 * Registers the options with their sanitizing.
	 *
	 * @return void
	 */
	public function register_settings(): void {
		register_setting(
			self::GROUP,
			FrontendUrls::OPTION,
			array(
				'type'              => 'array',
				'description'       => 'The Astro frontends that use this site, as normalized URLs.',
				'sanitize_callback' => array( $this, 'sanitize_frontends' ),
				'show_in_rest'      => false,
				'default'           => array(),
			)
		);
		register_setting(
			self::GROUP,
			ModuleRegistry::OPTION,
			array(
				'type'              => 'object',
				'description'       => 'Whether each module is on, by module ID.',
				'sanitize_callback' => array( $this, 'sanitize_modules' ),
				'show_in_rest'      => false,
			)
		);
	}

	/**
	 * Adds the screen's sections and fields.
	 *
	 * @return void
	 */
	public function register_fields(): void {
		add_settings_section(
			'wpdoctor_frontends',
			__( 'Frontends', 'wpdoctor-astro-headless-bridge' ),
			array( $this, 'render_frontends_section' ),
			self::SLUG
		);
		add_settings_field(
			FrontendUrls::OPTION,
			__( 'Frontend URLs', 'wpdoctor-astro-headless-bridge' ),
			array( $this, 'render_frontends_field' ),
			self::SLUG,
			'wpdoctor_frontends',
			array( 'label_for' => self::FRONTENDS_FIELD_ID )
		);

		add_settings_section(
			'wpdoctor_modules',
			__( 'Modules', 'wpdoctor-astro-headless-bridge' ),
			'__return_null',
			self::SLUG
		);
		foreach ( $this->plugin->modules()->all() as $id => $module ) {
			add_settings_field(
				ModuleRegistry::OPTION . '_' . $id,
				esc_html( $module->label() ),
				array( $this, 'render_module_field' ),
				self::SLUG,
				'wpdoctor_modules',
				array(
					'label_for' => 'wpdoctor-module-' . $id,
					'module'    => $id,
				)
			);
		}
	}

	/**
	 * Adds the screen under Settings.
	 *
	 * @return void
	 */
	public function add_page(): void {
		add_options_page(
			__( 'WPDoctor Astro Headless Bridge', 'wpdoctor-astro-headless-bridge' ),
			__( 'WPDoctor Astro Headless Bridge', 'wpdoctor-astro-headless-bridge' ),
			self::CAPABILITY,
			self::SLUG,
			array( $this, 'render' )
		);
	}

	/**
	 * Adds a Settings link to the plugin's row on the Plugins screen.
	 *
	 * @param array<int|string, string> $links The row's links.
	 * @return array<int|string, string>
	 */
	public function action_links( array $links ): array {
		if ( current_user_can( self::CAPABILITY ) ) {
			array_unshift( $links, sprintf( '<a href="%s">%s</a>', esc_url( self::url() ), esc_html__( 'Settings', 'wpdoctor-astro-headless-bridge' ) ) );
		}
		return $links;
	}

	/**
	 * The option value for the submitted frontend URLs. When any line isn't a valid URL, nothing
	 * changes and the screen says which lines are wrong: saving only the valid ones would quietly
	 * drop a frontend that had a typo.
	 *
	 * @param mixed $input The submitted value.
	 * @return list<string>
	 */
	public function sanitize_frontends( mixed $input ): array {
		$parsed = FrontendUrls::parse( $input );
		if ( array() === $parsed['invalid'] ) {
			return $parsed['urls'];
		}

		$this->add_error(
			FrontendUrls::OPTION,
			'invalid-url',
			sprintf(
				/* translators: %s: the URLs that aren't valid, separated by commas. */
				_n(
					'The frontend URLs were not changed, because this URL is not valid: %s. Each must be a full URL that starts with https:// (or http:// for localhost), without a query string or fragment.',
					'The frontend URLs were not changed, because these URLs are not valid: %s. Each must be a full URL that starts with https:// (or http:// for localhost), without a query string or fragment.',
					count( $parsed['invalid'] ),
					'wpdoctor-astro-headless-bridge'
				),
				implode( ', ', array_map( static fn ( string $line ): string => mb_strimwidth( $line, 0, 200, '…' ), $parsed['invalid'] ) )
			)
		);
		return FrontendUrls::stored();
	}

	/**
	 * The option value for the submitted module switches.
	 *
	 * @param mixed $input The submitted value.
	 * @return array<string, bool>
	 */
	public function sanitize_modules( mixed $input ): array {
		return $this->plugin->modules()->sanitize( $input );
	}

	/**
	 * Prints the screen.
	 *
	 * @return void
	 */
	public function render(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to manage these settings.', 'wpdoctor-astro-headless-bridge' ), '', array( 'response' => 403 ) );
		}

		echo '<div class="wrap">';
		echo '<h1>' . esc_html__( 'WPDoctor Astro Headless Bridge', 'wpdoctor-astro-headless-bridge' ) . '</h1>';
		echo '<p>';
		echo esc_html__( 'Connects this site to its headless Astro frontends.', 'wpdoctor-astro-headless-bridge' ) . ' ';
		printf(
			'<a href="%s" target="_blank" rel="noopener">%s<span class="screen-reader-text"> %s</span></a>',
			esc_url( self::DOCS_URL ),
			esc_html__( 'Read the documentation', 'wpdoctor-astro-headless-bridge' ),
			/* translators: Accessibility text for a link. */
			esc_html__( '(opens in a new tab)', 'wpdoctor-astro-headless-bridge' )
		);
		echo '</p>';

		echo '<form action="' . esc_url( admin_url( 'options.php' ) ) . '" method="post">';
		settings_fields( self::GROUP );
		do_settings_sections( self::SLUG );
		submit_button();
		echo '</form>';
		echo '</div>';
	}

	/**
	 * Prints the frontends section's introduction.
	 *
	 * @return void
	 */
	public function render_frontends_section(): void {
		echo '<p>' . esc_html__( 'The Astro sites that use this WordPress. Each one is told when the redirects change.', 'wpdoctor-astro-headless-bridge' ) . '</p>';
	}

	/**
	 * Prints the frontend URLs field.
	 *
	 * @return void
	 */
	public function render_frontends_field(): void {
		printf(
			'<textarea id="%1$s" name="%2$s" class="large-text code" rows="4" aria-describedby="%1$s-description" spellcheck="false">%3$s</textarea>',
			esc_attr( self::FRONTENDS_FIELD_ID ),
			esc_attr( FrontendUrls::OPTION ),
			esc_textarea( implode( "\n", FrontendUrls::stored() ) )
		);
		printf(
			'<p class="description" id="%s-description">%s</p>',
			esc_attr( self::FRONTENDS_FIELD_ID ),
			esc_html__( 'One URL per line, such as https://www.example.com. https is required, except for localhost.', 'wpdoctor-astro-headless-bridge' )
		);
	}

	/**
	 * Prints one module's switch.
	 *
	 * @param array{module: string} $args The field's arguments.
	 * @return void
	 */
	public function render_module_field( array $args ): void {
		$modules = $this->plugin->modules();
		$module  = $modules->get( $args['module'] );
		if ( null === $module ) {
			return;
		}
		printf(
			'<label for="wpdoctor-module-%1$s"><input type="checkbox" id="wpdoctor-module-%1$s" name="%2$s[%1$s]" value="1"%3$s> %4$s</label>',
			esc_attr( $module->id() ),
			esc_attr( ModuleRegistry::OPTION ),
			checked( $modules->is_enabled( $module->id() ), true, false ),
			esc_html( $module->description() )
		);
	}

	/**
	 * Adds a settings error once: WordPress can run a sanitize callback twice in one save.
	 *
	 * @param string $setting The option.
	 * @param string $code    The error's code.
	 * @param string $message The message, as plain text.
	 * @return void
	 */
	private function add_error( string $setting, string $code, string $message ): void {
		foreach ( get_settings_errors( $setting ) as $error ) {
			if ( $error['code'] === $code ) {
				return;
			}
		}
		// settings_errors() prints the message as HTML, so it is escaped here.
		add_settings_error( $setting, $code, esc_html( $message ) );
	}
}

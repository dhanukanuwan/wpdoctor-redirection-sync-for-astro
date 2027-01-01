<?php
/**
 * Settings → Redirection Sync for Astro.
 *
 * @package WPDoctor\RedirectionSync
 */

namespace WPDoctor\RedirectionSync\Admin;

use Closure;
use WPDoctor\RedirectionSync\Core\FrontendUrls;
use WPDoctor\RedirectionSync\Core\Secret;
use WPDoctor\RedirectionSync\ModuleRegistry;
use WPDoctor\RedirectionSync\Plugin;

/**
 * The settings screen, through the Settings API: the frontend URLs, the module switches, the
 * shared secret and a link to the documentation. Only users who can manage options see or change
 * it.
 *
 * The screen never shows the secret, only whether one is set and where it comes from. A newly
 * generated secret is shown once, to the user who generated it, so it can be copied to the
 * frontends.
 */
final class SettingsPage {

	/**
	 * The screen's slug: options-general.php?page=wpdoctor-redirection-sync-for-astro.
	 */
	public const SLUG = 'wpdoctor-redirection-sync-for-astro';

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
	 * The action modules print their status with, at the top of the screen, before the form.
	 */
	public const BEFORE_FORM = 'wpdoctor_settings_before_form';

	/**
	 * The ID of the frontend URLs field.
	 */
	private const FRONTENDS_FIELD_ID = 'wpdoctor-frontends';

	/**
	 * The admin-post.php action and nonce action that generate a secret.
	 */
	public const GENERATE_SECRET_ACTION = 'wpdoctor_generate_secret';

	/**
	 * The transient that holds a new secret until its user has seen it once, followed by the
	 * user's ID.
	 */
	private const NEW_SECRET_TRANSIENT = 'wpdoctor_new_secret_';

	/**
	 * Gives the site's secret.
	 *
	 * @var Closure(): Secret
	 */
	private Closure $secret;

	/**
	 * Sets up the screen.
	 *
	 * @param Plugin                   $plugin The running plugin.
	 * @param (Closure(): Secret)|null $secret Gives the site's secret. Default: Secret::from_wordpress().
	 */
	public function __construct( private readonly Plugin $plugin, ?Closure $secret = null ) {
		$this->secret = $secret ?? static fn (): Secret => Secret::from_wordpress();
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
		add_action( 'admin_post_' . self::GENERATE_SECRET_ACTION, array( $this, 'handle_generate_secret' ) );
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
			__( 'Frontends', 'wpdoctor-redirection-sync-for-astro' ),
			array( $this, 'render_frontends_section' ),
			self::SLUG
		);
		add_settings_field(
			FrontendUrls::OPTION,
			__( 'Frontend URLs', 'wpdoctor-redirection-sync-for-astro' ),
			array( $this, 'render_frontends_field' ),
			self::SLUG,
			'wpdoctor_frontends',
			array( 'label_for' => self::FRONTENDS_FIELD_ID )
		);

		add_settings_section(
			'wpdoctor_modules',
			__( 'Modules', 'wpdoctor-redirection-sync-for-astro' ),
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
			__( 'WPDoctor Redirection Sync for Astro', 'wpdoctor-redirection-sync-for-astro' ),
			__( 'Redirection Sync for Astro', 'wpdoctor-redirection-sync-for-astro' ),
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
			array_unshift( $links, sprintf( '<a href="%s">%s</a>', esc_url( self::url() ), esc_html__( 'Settings', 'wpdoctor-redirection-sync-for-astro' ) ) );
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

		self::add_error(
			FrontendUrls::OPTION,
			'invalid-url',
			sprintf(
				/* translators: %s: the URLs that aren't valid, separated by commas. */
				_n(
					'The frontend URLs were not changed, because this URL is not valid: %s. Each must be a full URL that starts with https:// (or http:// for localhost), without a query string or fragment.',
					'The frontend URLs were not changed, because these URLs are not valid: %s. Each must be a full URL that starts with https:// (or http:// for localhost), without a query string or fragment.',
					count( $parsed['invalid'] ),
					'wpdoctor-redirection-sync-for-astro'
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
			wp_die( esc_html__( 'Sorry, you are not allowed to manage these settings.', 'wpdoctor-redirection-sync-for-astro' ), '', array( 'response' => 403 ) );
		}

		echo '<div class="wrap">';
		echo '<h1>' . esc_html__( 'WPDoctor Redirection Sync for Astro', 'wpdoctor-redirection-sync-for-astro' ) . '</h1>';
		echo '<p>';
		echo esc_html__( 'Connects this site to its headless Astro frontends.', 'wpdoctor-redirection-sync-for-astro' ) . ' ';
		printf(
			'<a href="%s" target="_blank" rel="noopener">%s<span class="screen-reader-text"> %s</span></a>',
			esc_url( self::DOCS_URL ),
			esc_html__( 'Read the documentation', 'wpdoctor-redirection-sync-for-astro' ),
			/* translators: Accessibility text for a link. */
			esc_html__( '(opens in a new tab)', 'wpdoctor-redirection-sync-for-astro' )
		);
		echo '</p>';

		/**
		 * Prints a module's status at the top of the settings screen, outside the settings form, so
		 * it may have forms of its own.
		 */
		do_action( 'wpdoctor_settings_before_form' );

		echo '<form action="' . esc_url( admin_url( 'options.php' ) ) . '" method="post">';
		settings_fields( self::GROUP );
		do_settings_sections( self::SLUG );
		submit_button();
		echo '</form>';

		$this->render_secret_section();
		echo '</div>';
	}

	/**
	 * Prints the shared secret's section: where the secret comes from, a new secret once, and the
	 * button that generates one.
	 *
	 * @return void
	 */
	private function render_secret_section(): void {
		$secret = ( $this->secret )();

		echo '<h2>' . esc_html__( 'Shared secret', 'wpdoctor-redirection-sync-for-astro' ) . '</h2>';
		echo '<p>' . esc_html__( 'Signs the requests between this site and its frontends. Each frontend needs the same secret, as its WPDOCTOR_SECRET environment variable.', 'wpdoctor-redirection-sync-for-astro' ) . '</p>';
		printf(
			'<p><span class="dashicons %s" aria-hidden="true"></span> %s</p>',
			esc_attr( $secret->is_usable() ? 'dashicons-yes-alt' : 'dashicons-warning' ),
			esc_html( self::secret_status( $secret ) )
		);

		$transient = self::NEW_SECRET_TRANSIENT . get_current_user_id();
		$new       = get_transient( $transient );
		if ( is_string( $new ) && '' !== $new ) {
			delete_transient( $transient );
			echo '<div class="notice notice-success inline"><p>';
			echo esc_html__( 'A new secret was generated. Copy it now and set it on each frontend: it is not shown again.', 'wpdoctor-redirection-sync-for-astro' );
			echo '</p><p>';
			printf(
				'<label class="screen-reader-text" for="wpdoctor-new-secret">%s</label><input type="text" id="wpdoctor-new-secret" class="large-text code" readonly value="%s" onfocus="this.select()">',
				esc_html__( 'New secret', 'wpdoctor-redirection-sync-for-astro' ),
				esc_attr( $new )
			);
			echo '</p></div>';
		}

		if ( Secret::SOURCE_CONSTANT === $secret->source() ) {
			echo '<p class="description">' . esc_html__( 'To generate a secret here instead, remove WPDOCTOR_SECRET from wp-config.php.', 'wpdoctor-redirection-sync-for-astro' ) . '</p>';
			return;
		}

		echo '<form action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" method="post">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::GENERATE_SECRET_ACTION ) . '">';
		wp_nonce_field( self::GENERATE_SECRET_ACTION );
		if ( $secret->is_set() ) {
			submit_button(
				__( 'Replace the secret', 'wpdoctor-redirection-sync-for-astro' ),
				'secondary',
				'submit',
				false,
				array( 'onclick' => 'return confirm(' . wp_json_encode( __( 'Replace the secret? Every frontend stops syncing until it has the new one.', 'wpdoctor-redirection-sync-for-astro' ) ) . ');' )
			);
		} else {
			submit_button( __( 'Generate a secret', 'wpdoctor-redirection-sync-for-astro' ), 'secondary', 'submit', false );
		}
		echo '</form>';
	}

	/**
	 * One sentence on where the secret comes from and whether it is used.
	 *
	 * @param Secret $secret The secret.
	 * @return string
	 */
	public static function secret_status( Secret $secret ): string {
		$min = Secret::MIN_LENGTH;
		if ( Secret::SOURCE_CONSTANT === $secret->source() ) {
			if ( ! $secret->is_set() ) {
				return __( 'WPDOCTOR_SECRET is defined in wp-config.php but empty, so nothing is signed. The secret in the settings, if any, is ignored.', 'wpdoctor-redirection-sync-for-astro' );
			}
			if ( ! $secret->is_usable() ) {
				/* translators: %d: the shortest secret allowed, in characters. */
				return sprintf( __( 'WPDOCTOR_SECRET in wp-config.php is shorter than %d characters, so nothing is signed.', 'wpdoctor-redirection-sync-for-astro' ), $min );
			}
			return __( 'A secret is set, by WPDOCTOR_SECRET in wp-config.php. It overrides the settings.', 'wpdoctor-redirection-sync-for-astro' );
		}
		if ( Secret::SOURCE_OPTION === $secret->source() ) {
			if ( ! $secret->is_usable() ) {
				/* translators: %d: the shortest secret allowed, in characters. */
				return sprintf( __( 'The secret in the settings is shorter than %d characters, so nothing is signed. Replace it.', 'wpdoctor-redirection-sync-for-astro' ), $min );
			}
			return __( 'A secret is set, in the settings.', 'wpdoctor-redirection-sync-for-astro' );
		}
		return __( 'No secret is set, so nothing is signed. Generate one here, or define WPDOCTOR_SECRET in wp-config.php.', 'wpdoctor-redirection-sync-for-astro' );
	}

	/**
	 * The Generate button's handler on admin-post.php: generates a secret, then goes back to the
	 * screen, which shows it once.
	 *
	 * @return void
	 */
	public function handle_generate_secret(): void {
		wp_safe_redirect( $this->generate_secret() );
		exit;
	}

	/**
	 * Checks the request's nonce and the user's capability, then stores a new secret and keeps it
	 * for the user to see once. Stops with wp_die() when a check fails or WPDOCTOR_SECRET is
	 * defined.
	 *
	 * @return string Where to go next: the screen.
	 */
	public function generate_secret(): string {
		check_admin_referer( self::GENERATE_SECRET_ACTION );
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to manage these settings.', 'wpdoctor-redirection-sync-for-astro' ), '', array( 'response' => 403 ) );
		}
		if ( Secret::SOURCE_CONSTANT === ( $this->secret )()->source() ) {
			wp_die(
				esc_html__( 'WPDOCTOR_SECRET is defined in wp-config.php, and it overrides the settings, so no secret was generated.', 'wpdoctor-redirection-sync-for-astro' ),
				'',
				array(
					'response'  => 409,
					'back_link' => true,
				)
			);
		}

		$new = Secret::generate();
		update_option( Secret::OPTION, $new, false );
		set_transient( self::NEW_SECRET_TRANSIENT . get_current_user_id(), $new, 10 * MINUTE_IN_SECONDS );

		return self::url();
	}

	/**
	 * Prints the frontends section's introduction.
	 *
	 * @return void
	 */
	public function render_frontends_section(): void {
		echo '<p>' . esc_html__( 'The Astro sites that use this WordPress. Each one is told when the redirects change.', 'wpdoctor-redirection-sync-for-astro' ) . '</p>';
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
			esc_html__( 'One URL per line, such as https://www.example.com. https is required, except for localhost.', 'wpdoctor-redirection-sync-for-astro' )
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
	public static function add_error( string $setting, string $code, string $message ): void {
		foreach ( get_settings_errors( $setting ) as $error ) {
			if ( $error['code'] === $code ) {
				return;
			}
		}
		// settings_errors() prints the message as HTML, so it is escaped here.
		add_settings_error( $setting, $code, esc_html( $message ) );
	}
}

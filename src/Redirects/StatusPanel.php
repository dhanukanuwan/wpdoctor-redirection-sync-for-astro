<?php
/**
 * The sync status panel and its Sync now button.
 *
 * @package WPDoctor\RedirectionSync
 */

namespace WPDoctor\RedirectionSync\Redirects;

use Closure;
use WPDoctor\RedirectionSync\Admin\SettingsPage;
use WPDoctor\RedirectionSync\Core\FrontendUrls;

/**
 * At the top of the settings screen: each frontend's last notify result,
 * when it was, the rules it holds and the payload skips, the rules it can't compile (linked to
 * them in Redirection), its trailingSlash setting with the rules that setting keeps from firing
 * (also linked, and explained with how to fix them below the table), and the next retry. A 401 that names `expired` or `future` is shown as
 * clock skew, not as a bad signature: the secret is right.
 *
 * Sync now notifies every frontend, or the one whose row it is in, through admin-post.php with a
 * nonce, for users who can manage options. The screen then says how many accepted the notify.
 * It doesn't wait for their reports, which would keep this PHP worker busy while the frontends'
 * requests for the rules need another: their rows say they are waiting, and reloading the screen
 * shows the reports that came.
 *
 * @phpstan-import-type Status from StatusStore
 */
final class StatusPanel {

	/**
	 * The admin-post.php action and nonce action of Sync now.
	 */
	public const SYNC_NOW_ACTION = 'wpdoctor_redirects_sync_now';

	/**
	 * The field that names one frontend to sync.
	 */
	public const FRONTEND_FIELD = 'frontend';

	/**
	 * The query arguments that bring the counts of a sync back to the screen.
	 */
	public const SENT_ARG     = 'wpdoctor-sent';
	public const ACCEPTED_ARG = 'wpdoctor-accepted';

	/**
	 * Gives the frontend URLs.
	 *
	 * @var Closure(): list<string>
	 */
	private readonly Closure $frontends;

	/**
	 * Gives the time, in Unix seconds.
	 *
	 * @var Closure(): int
	 */
	private readonly Closure $clock;

	/**
	 * Sets up the panel.
	 *
	 * @param Notifier     $notifier  Sends the notify.
	 * @param StatusStore  $status    Each frontend's last result.
	 * @param RetryQueue   $retries   The pending retries.
	 * @param Closure|null $frontends Gives the frontend URLs. Default: the stored ones.
	 * @param Closure|null $clock     Gives the time, in Unix seconds. Default: time().
	 * @phpstan-param (Closure(): list<string>)|null $frontends
	 * @phpstan-param (Closure(): int)|null $clock
	 */
	public function __construct(
		private readonly Notifier $notifier,
		private readonly StatusStore $status,
		private readonly RetryQueue $retries = new RetryQueue(),
		?Closure $frontends = null,
		?Closure $clock = null,
	) {
		$this->frontends = $frontends ?? FrontendUrls::stored( ... );
		$this->clock     = $clock ?? time( ... );
	}

	/**
	 * Adds the hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( SettingsPage::BEFORE_FORM, array( $this, 'render' ) );
		add_action( 'admin_post_' . self::SYNC_NOW_ACTION, array( $this, 'handle_sync_now' ) );
	}

	/**
	 * Prints the panel.
	 *
	 * @return void
	 */
	public function render(): void {
		$frontends = ( $this->frontends )();
		$status    = $this->status->all();

		echo '<h2>' . esc_html__( 'Sync status', 'wpdoctor-redirection-sync-for-astro' ) . '</h2>';
		$this->render_sync_notice();

		if ( array() === $frontends ) {
			echo '<p>' . esc_html__( 'No frontend URLs are set, so no frontend is told about changes. Add them below.', 'wpdoctor-redirection-sync-for-astro' ) . '</p>';
			return;
		}

		echo '<form action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" method="post">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::SYNC_NOW_ACTION ) . '">';
		wp_nonce_field( self::SYNC_NOW_ACTION );
		echo '<table class="widefat striped wpdoctor-sync-status"><thead><tr>';
		foreach (
			array(
				__( 'Frontend', 'wpdoctor-redirection-sync-for-astro' ),
				__( 'Last notify', 'wpdoctor-redirection-sync-for-astro' ),
				__( 'Result', 'wpdoctor-redirection-sync-for-astro' ),
				__( 'Rules', 'wpdoctor-redirection-sync-for-astro' ),
				__( 'Skipped', 'wpdoctor-redirection-sync-for-astro' ),
				__( 'Can\'t compile', 'wpdoctor-redirection-sync-for-astro' ),
				__( 'Trailing slash', 'wpdoctor-redirection-sync-for-astro' ),
			) as $heading
		) {
			echo '<th scope="col">' . esc_html( $heading ) . '</th>';
		}
		echo '<td></td></tr></thead><tbody>';
		foreach ( $frontends as $frontend ) {
			$this->render_row( $frontend, $status[ $frontend ] ?? null );
		}
		echo '</tbody></table>';
		echo '<p class="description">' . esc_html__( 'The rules a frontend can\'t compile use regular expression features JavaScript lacks, such as possessive quantifiers, so they never match there. Each links to the rule in Redirection.', 'wpdoctor-redirection-sync-for-astro' ) . '</p>';
		foreach ( $frontends as $frontend ) {
			$result = $status[ $frontend ]['result'] ?? null;
			if ( null !== $result && array() !== $result->unreachable ) {
				echo '<div class="notice notice-warning inline"><p>' . wp_kses(
					self::unreachable_notice( $frontend, $result ),
					array(
						'a'    => array( 'href' => true ),
						'code' => array(),
					)
				) . '</p></div>';
			}
		}
		submit_button( __( 'Sync now', 'wpdoctor-redirection-sync-for-astro' ), 'secondary', 'submit', true );
		echo '</form>';
	}

	/**
	 * Prints one frontend's row.
	 *
	 * @param string     $frontend The frontend's URL.
	 * @param array|null $status   Its last result, or null when it has none.
	 * @phpstan-param Status|null $status
	 * @return void
	 */
	private function render_row( string $frontend, ?array $status ): void {
		echo '<tr><td><code>' . esc_html( $frontend ) . '</code></td>';

		if ( null === $status ) {
			echo '<td colspan="6">' . esc_html__( 'Not notified yet. It is notified after the next change, or now with Sync now.', 'wpdoctor-redirection-sync-for-astro' ) . '</td>';
		} else {
			$result = $status['result'];
			echo '<td>' . esc_html( $this->when( $status['time'] ) );
			if ( $status['attempt'] > 0 ) {
				/* translators: %d: the retry's number. */
				echo '<br><span class="description">' . esc_html( sprintf( __( 'Retry %d', 'wpdoctor-redirection-sync-for-astro' ), $status['attempt'] ) ) . '</span>';
			}
			echo '</td>';

			printf(
				'<td><span class="dashicons %s" aria-hidden="true"></span> <strong>%s</strong>',
				esc_attr( $result->succeeded() ? 'dashicons-yes-alt' : ( $result->is_pending() ? 'dashicons-update' : 'dashicons-warning' ) ),
				esc_html( self::label( $result ) )
			);
			$help = self::help( $result );
			if ( '' !== $help ) {
				echo '<br>' . esc_html( $help );
			}
			if ( null !== $result->error && '' !== $result->error ) {
				/* translators: %s: the error, as the frontend or the HTTP client gave it. */
				echo '<br><span class="description">' . esc_html( $result->is_pending() ? $result->error : sprintf( __( 'Said: %s', 'wpdoctor-redirection-sync-for-astro' ), $result->error ) ) . '</span>';
			}
			$next = $this->retries->next( $frontend );
			if ( null !== $next && $result->is_pending() ) {
				/* translators: %s: when, such as "in 1 minute". */
				echo '<br>' . esc_html( sprintf( __( 'If no report comes, it is notified again %s.', 'wpdoctor-redirection-sync-for-astro' ), $this->when( $next ) ) );
			} elseif ( null !== $next && ! $result->succeeded() ) {
				/* translators: 1: the retry's number, 2: the most retries, 3: when, such as "in 3 minutes". */
				echo '<br>' . esc_html( sprintf( __( 'Retry %1$d of %2$d %3$s.', 'wpdoctor-redirection-sync-for-astro' ), $status['attempt'] + 1, RetryQueue::MAX_ATTEMPTS, $this->when( $next ) ) );
			}
			echo '</td>';

			echo '<td>' . esc_html( null === $result->count ? '—' : number_format_i18n( $result->count ) ) . '</td>';
			echo '<td>' . esc_html( null === $status['skipped'] ? '—' : number_format_i18n( $status['skipped'] ) ) . '</td>';
			echo '<td>' . wp_kses( self::rule_links( $result ), array( 'a' => array( 'href' => true ) ) ) . '</td>';
			echo '<td>' . wp_kses(
				self::trailing_slash_cell( $result ),
				array(
					'a'      => array( 'href' => true ),
					'code'   => array(),
					'br'     => array(),
					'strong' => array(),
				)
			) . '</td>';
		}

		printf(
			'<td><button type="submit" class="button button-small" name="%1$s" value="%2$s">%3$s<span class="screen-reader-text"> %4$s</span></button></td></tr>',
			esc_attr( self::FRONTEND_FIELD ),
			esc_attr( $frontend ),
			esc_html__( 'Sync', 'wpdoctor-redirection-sync-for-astro' ),
			esc_html( $frontend )
		);
	}

	/**
	 * Prints how the last Sync now went, from the query arguments it went back with.
	 *
	 * @return void
	 */
	private function render_sync_notice(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Two counts to show, from the redirect after Sync now, which checked its nonce. Nothing changes.
		if ( ! isset( $_GET[ self::SENT_ARG ], $_GET[ self::ACCEPTED_ARG ] ) ) {
			return;
		}
		$sent     = absint( $_GET[ self::SENT_ARG ] );
		$accepted = min( $sent, absint( $_GET[ self::ACCEPTED_ARG ] ) );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( $accepted === $sent ) {
			/* translators: %d: how many frontends were notified. */
			$message = sprintf( _n( '%d frontend notified. It reports its sync within seconds: reload this page to see the result.', '%d frontends notified. They report their syncs within seconds: reload this page to see the results.', $sent, 'wpdoctor-redirection-sync-for-astro' ), $sent );
		} else {
			/* translators: 1: how many frontends refused the notify or didn't answer, 2: how many were notified. */
			$message = sprintf( _n( '%1$d of %2$d frontend didn\'t take the notify. Its result is below.', '%1$d of %2$d frontends didn\'t take the notify. Their results are below.', $sent - $accepted, 'wpdoctor-redirection-sync-for-astro' ), $sent - $accepted, $sent );
		}
		printf(
			'<div class="notice %s inline"><p>%s</p></div>',
			esc_attr( $accepted === $sent ? 'notice-success' : 'notice-warning' ),
			esc_html( $message )
		);
	}

	/**
	 * A time, as the site shows dates, and how long ago or ahead it is.
	 *
	 * @param int $time The time, in Unix seconds.
	 * @return string
	 */
	private function when( int $time ): string {
		$now  = ( $this->clock )();
		$date = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $time );
		/* translators: 1: a date and time, 2: how long ago, such as "5 mins". */
		$format = $time > $now ? __( 'in %2$s (%1$s)', 'wpdoctor-redirection-sync-for-astro' ) : __( '%1$s (%2$s ago)', 'wpdoctor-redirection-sync-for-astro' );
		return sprintf( $format, false === $date ? '' : $date, human_time_diff( $time, $now ) );
	}

	/**
	 * A result's name, for people.
	 *
	 * @param NotifyResult $result The result.
	 * @return string
	 */
	public static function label( NotifyResult $result ): string {
		return match ( $result->result ) {
			NotifyResult::OK                 => true === $result->changed
				? __( 'Synced: new rules', 'wpdoctor-redirection-sync-for-astro' )
				: __( 'Synced: already up to date', 'wpdoctor-redirection-sync-for-astro' ),
			NotifyResult::PENDING            => __( 'Waiting for the report', 'wpdoctor-redirection-sync-for-astro' ),
			NotifyResult::CLOCK_SKEW         => __( 'Clock skew', 'wpdoctor-redirection-sync-for-astro' ),
			NotifyResult::UNAUTHORIZED       => __( 'Signature refused', 'wpdoctor-redirection-sync-for-astro' ),
			NotifyResult::FRONTEND_NO_SECRET => __( 'The frontend has no secret', 'wpdoctor-redirection-sync-for-astro' ),
			NotifyResult::WORDPRESS_FAILED   => __( 'The frontend couldn\'t pull the rules', 'wpdoctor-redirection-sync-for-astro' ),
			NotifyResult::STORAGE_FAILED     => __( 'The frontend couldn\'t store the rules', 'wpdoctor-redirection-sync-for-astro' ),
			NotifyResult::INVALID_RESPONSE   => __( 'Unexpected answer', 'wpdoctor-redirection-sync-for-astro' ),
			/* translators: %d: an HTTP status code. */
			NotifyResult::HTTP_ERROR         => sprintf( __( 'HTTP error %d', 'wpdoctor-redirection-sync-for-astro' ), $result->status ?? 0 ),
			NotifyResult::TIMEOUT            => __( 'Timed out', 'wpdoctor-redirection-sync-for-astro' ),
			NotifyResult::UNREACHABLE        => __( 'Unreachable', 'wpdoctor-redirection-sync-for-astro' ),
			NotifyResult::NO_SECRET          => __( 'Not sent: no secret', 'wpdoctor-redirection-sync-for-astro' ),
			default                          => $result->result,
		};
	}

	/**
	 * What a result means and what to do about it, or nothing when its name says enough.
	 *
	 * @param NotifyResult $result The result.
	 * @return string
	 */
	public static function help( NotifyResult $result ): string {
		return match ( $result->result ) {
			NotifyResult::PENDING            => __( 'The frontend took the notify, and is fetching the rules. It reports how that went within seconds: reload this page.', 'wpdoctor-redirection-sync-for-astro' ),
			NotifyResult::CLOCK_SKEW         => __( 'The secret is right, but this site\'s clock and the frontend\'s are more than 5 minutes apart. Check that both keep the time with NTP.', 'wpdoctor-redirection-sync-for-astro' ),
			NotifyResult::UNAUTHORIZED       => __( 'The frontend has another secret than this site. Set the same WPDOCTOR_SECRET on both.', 'wpdoctor-redirection-sync-for-astro' ),
			NotifyResult::FRONTEND_NO_SECRET => __( 'Set WPDOCTOR_SECRET on the frontend, the same as this site\'s.', 'wpdoctor-redirection-sync-for-astro' ),
			NotifyResult::WORDPRESS_FAILED   => __( 'The frontend got the notify, but its request for the rules failed. Check that it can reach this site.', 'wpdoctor-redirection-sync-for-astro' ),
			NotifyResult::STORAGE_FAILED     => __( 'The frontend pulled the rules, but its storage refused them.', 'wpdoctor-redirection-sync-for-astro' ),
			NotifyResult::INVALID_RESPONSE,
			NotifyResult::HTTP_ERROR         => __( 'Something other than the redirect sync integration answered, or a version that doesn\'t match this plugin. Check the frontend URL and the sync path, and update both to their newest versions.', 'wpdoctor-redirection-sync-for-astro' ),
			NotifyResult::NO_SECRET          => __( 'This site has no usable secret to sign with. Set one below, then sync.', 'wpdoctor-redirection-sync-for-astro' ),
			default                          => '',
		};
	}

	/**
	 * The rules a frontend can't compile, each linked to the rule in Redirection while it is
	 * loaded, as HTML.
	 *
	 * @param NotifyResult $result The result.
	 * @return string
	 */
	public static function rule_links( NotifyResult $result ): string {
		if ( array() === $result->uncompilable ) {
			return esc_html( NotifyResult::OK === $result->result ? __( 'None', 'wpdoctor-redirection-sync-for-astro' ) : '—' );
		}
		return self::id_links( $result->uncompilable );
	}

	/**
	 * The frontend's trailingSlash setting, and the rules it keeps from firing, each linked to the
	 * rule in Redirection while it is loaded, as HTML. A dash before the first sync that says.
	 *
	 * @param NotifyResult $result The result.
	 * @return string
	 */
	public static function trailing_slash_cell( NotifyResult $result ): string {
		if ( null === $result->trailing_slash ) {
			return '—';
		}
		$cell = '<code>' . esc_html( $result->trailing_slash ) . '</code>';
		if ( array() !== $result->unreachable ) {
			$count = count( $result->unreachable );
			/* translators: %d: how many rules never fire on the frontend. */
			$cell .= '<br><strong>' . esc_html( sprintf( _n( '%d rule never fires:', '%d rules never fire:', $count, 'wpdoctor-redirection-sync-for-astro' ), $count ) ) . '</strong> ' . self::id_links( $result->unreachable );
		}
		return $cell;
	}

	/**
	 * What the rules a frontend's trailingSlash setting keeps from firing come to, and how to fix
	 * them, with %1$s for the frontend and %2$s for the rules. Empty when there are none.
	 *
	 * @param NotifyResult $result The result.
	 * @return string
	 */
	public static function unreachable_text( NotifyResult $result ): string {
		if ( array() === $result->unreachable ) {
			return '';
		}
		$count = count( $result->unreachable );
		/* translators: 1: the frontend's URL, 2: the IDs of the rules, separated by commas. */
		$rules = _n( 'This Redirection rule never fires on %1$s: %2$s.', 'These Redirection rules never fire on %1$s: %2$s.', $count, 'wpdoctor-redirection-sync-for-astro' );
		$why   = match ( $result->trailing_slash ) {
			'always' => __( 'Its Astro site has trailingSlash: \'always\', so it adds a trailing slash to every URL before it tries the redirects, and such a rule matches the URL only without the slash. Switch on "Ignore trailing slashes" in the rule, or end its source URL with a slash. For a regex rule, end the pattern with /?$.', 'wpdoctor-redirection-sync-for-astro' ),
			'never'  => __( 'Its Astro site has trailingSlash: \'never\', so it takes the trailing slash away from every URL before it tries the redirects, and such a rule matches the URL only with the slash. Switch on "Ignore trailing slashes" in the rule, or write its source URL without a slash at the end. For a regex rule, end the pattern with /?$ rather than /$.', 'wpdoctor-redirection-sync-for-astro' ),
			default  => __( 'Its Astro site turns two or more slashes at the end of a URL into one before it tries the redirects, and such a rule matches the URL only with more. Write its source URL with one slash at the end at most.', 'wpdoctor-redirection-sync-for-astro' ),
		};
		return $rules . ' ' . $why;
	}

	/**
	 * The warning for the rules a frontend's trailingSlash setting keeps from firing, as HTML, each
	 * rule linked to it in Redirection while it is loaded.
	 *
	 * @param string       $frontend The frontend's URL.
	 * @param NotifyResult $result   The result.
	 * @return string
	 */
	public static function unreachable_notice( string $frontend, NotifyResult $result ): string {
		return sprintf(
			esc_html( self::unreachable_text( $result ) ),
			'<code>' . esc_html( $frontend ) . '</code>',
			self::id_links( $result->unreachable )
		);
	}

	/**
	 * Rule IDs separated by commas, each linked to the rule in Redirection while it is loaded.
	 *
	 * @param array $ids The IDs.
	 * @phpstan-param list<int> $ids
	 * @return string
	 */
	private static function id_links( array $ids ): string {
		$links = array();
		foreach ( $ids as $id ) {
			$links[] = defined( 'REDIRECTION_FILE' )
				? sprintf( '<a href="%s">%d</a>', esc_url( self::rule_url( $id ) ), $id )
				: (string) $id;
		}
		return implode( ', ', $links );
	}

	/**
	 * Where Redirection shows one rule: its own "View Redirect" link.
	 *
	 * @param int $id The rule's ID.
	 * @return string
	 */
	public static function rule_url( int $id ): string {
		$page = defined( 'REDIRECTION_FILE' ) ? basename( REDIRECTION_FILE ) : 'redirection.php';
		return admin_url( 'tools.php?page=' . rawurlencode( $page ) . '&filterby%5Bid%5D=' . $id );
	}

	/**
	 * Sync now's handler on admin-post.php: notifies, then goes back to the screen.
	 *
	 * @return void
	 */
	public function handle_sync_now(): void {
		wp_safe_redirect( $this->sync_now() );
		exit;
	}

	/**
	 * Checks the request's nonce and the user's capability, then notifies every frontend, or the
	 * one the request names. Stops with wp_die() when a check fails or the frontend named isn't
	 * in the settings.
	 *
	 * @return string Where to go next: the screen, with the counts.
	 */
	public function sync_now(): string {
		check_admin_referer( self::SYNC_NOW_ACTION );
		if ( ! current_user_can( SettingsPage::CAPABILITY ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to manage these settings.', 'wpdoctor-redirection-sync-for-astro' ), '', array( 'response' => 403 ) );
		}

		$named = isset( $_POST[ self::FRONTEND_FIELD ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::FRONTEND_FIELD ] ) ) : '';
		if ( '' === $named ) {
			$results = $this->notifier->notify_all();
		} else {
			$frontend = FrontendUrls::normalize( $named );
			if ( null === $frontend || ! in_array( $frontend, ( $this->frontends )(), true ) ) {
				wp_die(
					esc_html__( 'That frontend is not in the settings, so it was not notified.', 'wpdoctor-redirection-sync-for-astro' ),
					'',
					array(
						'response'  => 400,
						'back_link' => true,
					)
				);
			}
			$results = array( $frontend => $this->notifier->notify( $frontend ) );
		}

		$accepted = count( array_filter( $results, static fn ( NotifyResult $result ): bool => $result->is_pending() ) );
		return add_query_arg(
			array(
				self::SENT_ARG     => count( $results ),
				self::ACCEPTED_ARG => $accepted,
			),
			SettingsPage::url()
		);
	}
}

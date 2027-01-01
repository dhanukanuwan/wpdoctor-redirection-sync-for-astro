<?php
/**
 * The `wp wpdoctor redirects` commands. The comments of the class and its public methods are
 * their help in WP-CLI, so their lines are kept short; WP-CLI shows them as written.
 *
 * @package WPDoctor\RedirectionSync
 */

namespace WPDoctor\RedirectionSync\Redirects;

use Closure;
use WP_CLI;
use WPDoctor\RedirectionSync\Cli\CommandNamespace;
use WPDoctor\RedirectionSync\Cli\Output;
use WPDoctor\RedirectionSync\Cli\WpCliOutput;
use WPDoctor\RedirectionSync\Core\FrontendUrls;

/**
 * Syncs Redirection's rules to the Astro frontends.
 *
 * Notifies the frontends, shows each one's last result, and prints the
 * rules payload.
 *
 * ## EXAMPLES
 *
 *     # Notify every frontend now, as after a change.
 *     $ wp wpdoctor redirects sync
 *
 *     # Each frontend's last result, as JSON.
 *     $ wp wpdoctor redirects status --format=json
 *
 *     # The payload the rules endpoint serves.
 *     $ wp wpdoctor redirects export --pretty
 *
 * @phpstan-import-type Status from StatusStore
 */
final class RedirectsCommand {

	/**
	 * The command's name under `wp`.
	 */
	public const NAME = 'wpdoctor redirects';

	/**
	 * The fields of `status`, in order.
	 */
	public const STATUS_FIELDS = array( 'frontend', 'result', 'time', 'attempt', 'rules', 'skipped', 'uncompilable', 'trailing_slash', 'unreachable', 'next_retry', 'message' );

	/**
	 * The result `status` gives a frontend that hasn't been notified yet.
	 */
	public const NOT_NOTIFIED = 'not-notified';

	/**
	 * How many times `sync` looks for the reports of the notifies it sent, a POLL apart: 15
	 * seconds in all. WP-CLI runs outside the web server's PHP workers, so it can wait for them.
	 */
	public const POLLS = 60;

	/**
	 * How long `sync` waits between looks, in microseconds.
	 */
	public const POLL = 250000;

	/**
	 * Gives the frontend URLs.
	 *
	 * @var Closure(): list<string>
	 */
	private readonly Closure $frontends;

	/**
	 * Gives what RuleSource read.
	 *
	 * @var Closure(): RuleRows
	 */
	private readonly Closure $rules;

	/**
	 * Gives the time, in Unix seconds.
	 *
	 * @var Closure(): int
	 */
	private readonly Closure $clock;

	/**
	 * Waits POLL microseconds.
	 *
	 * @var Closure(): void
	 */
	private readonly Closure $pause;

	/**
	 * Sets up the commands.
	 *
	 * @param Notifier     $notifier  Sends the notify.
	 * @param StatusStore  $status    Each frontend's last result.
	 * @param Output       $output    Where the commands write.
	 * @param RetryQueue   $retries   The pending retries.
	 * @param Closure|null $frontends Gives the frontend URLs. Default: the stored ones.
	 * @param Closure|null $rules     Gives what RuleSource read. Default: the site's rules.
	 * @param Closure|null $clock     Gives the time, in Unix seconds. Default: time().
	 * @param Closure|null $pause     Waits between looks for the reports. Default: usleep(POLL).
	 * @phpstan-param (Closure(): list<string>)|null $frontends
	 * @phpstan-param (Closure(): RuleRows)|null $rules
	 * @phpstan-param (Closure(): int)|null $clock
	 * @phpstan-param (Closure(): void)|null $pause
	 */
	public function __construct(
		private readonly Notifier $notifier,
		private readonly StatusStore $status,
		private readonly Output $output,
		private readonly RetryQueue $retries = new RetryQueue(),
		?Closure $frontends = null,
		?Closure $rules = null,
		?Closure $clock = null,
		?Closure $pause = null,
	) {
		$this->frontends = $frontends ?? FrontendUrls::stored( ... );
		$this->rules     = $rules ?? static fn(): RuleRows => RuleSource::from_wordpress()->read();
		$this->clock     = $clock ?? time( ... );
		$this->pause     = $pause ?? static function (): void {
			usleep( self::POLL );
		};
	}

	/**
	 * Adds the commands to WP-CLI. Only while WP-CLI is running.
	 *
	 * @param Notifier    $notifier Sends the notify.
	 * @param StatusStore $status   Each frontend's last result.
	 * @return void
	 */
	public static function add( Notifier $notifier, StatusStore $status ): void {
		WP_CLI::add_command( 'wpdoctor', CommandNamespace::class );
		WP_CLI::add_command( self::NAME, new self( $notifier, $status, new WpCliOutput() ) );
	}

	/**
	 * Notifies the frontends now, as after a change.
	 *
	 * Each frontend takes the notify at once, then fetches the rules and
	 * reports how that went. The command waits up to 15 seconds for the
	 * reports, prints each frontend's result, and exits with status 1 when
	 * any fails to sync or doesn't report in time. WP-Cron retries those.
	 *
	 * ## OPTIONS
	 *
	 * [--frontend=<url>]
	 * : Notify only this frontend, one of the frontend URLs in the settings.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp wpdoctor redirects sync
	 *     https://www.example.com: Synced: new rules. 8 rules, 1 it can't compile: 13.
	 *     Success: 1 frontend synced.
	 *
	 * A rule the frontend's trailingSlash setting keeps from firing is counted
	 * in the line, and a warning says how to fix it.
	 *
	 *     $ wp wpdoctor redirects sync --frontend=https://www.example.com
	 *
	 * @param array $args       The positional arguments: none.
	 * @param array $assoc_args The named arguments.
	 * @phpstan-param list<string> $args
	 * @phpstan-param array<string, mixed> $assoc_args
	 * @return void
	 */
	public function sync( array $args, array $assoc_args ): void {
		$frontends = ( $this->frontends )();
		if ( array() === $frontends ) {
			$this->output->error( __( 'No frontend URLs are set. Add them in Settings → Redirection Sync for Astro, or with: wp option update wpdoctor_frontends \'["https://www.example.com"]\' --format=json', 'wpdoctor-redirection-sync-for-astro' ) );
		}

		$named = $assoc_args['frontend'] ?? null;
		if ( null === $named ) {
			$results = $this->notifier->notify_all();
		} else {
			$frontend = is_string( $named ) ? FrontendUrls::normalize( $named ) : null;
			if ( null === $frontend || ! in_array( $frontend, $frontends, true ) ) {
				/* translators: %s: the frontend URLs in the settings, separated by commas. */
				$this->output->error( sprintf( __( 'That frontend is not in the settings. The frontends are: %s', 'wpdoctor-redirection-sync-for-astro' ), implode( ', ', $frontends ) ) );
			}
			$results = array( $frontend => $this->notifier->notify( $frontend ) );
		}
		$results = $this->await_reports( $results );

		$failed = 0;
		foreach ( $results as $frontend => $result ) {
			$this->output->line( $frontend . ': ' . self::describe( $result ) );
			$unreachable = StatusPanel::unreachable_text( $result );
			if ( '' !== $unreachable ) {
				$this->output->warning( sprintf( $unreachable, $frontend, implode( ', ', $result->unreachable ) ) );
			}
			if ( ! $result->succeeded() ) {
				++$failed;
			}
		}

		$sent = count( $results );
		if ( 0 === $failed ) {
			/* translators: %d: how many frontends synced. */
			$this->output->success( sprintf( _n( '%d frontend synced.', '%d frontends synced.', $sent, 'wpdoctor-redirection-sync-for-astro' ), $sent ) );
			return;
		}
		/* translators: 1: how many frontends failed, 2: how many were notified. */
		$this->output->error( sprintf( _n( '%1$d of %2$d frontend failed to sync. It is retried by WP-Cron.', '%1$d of %2$d frontends failed to sync. They are retried by WP-Cron.', $failed, 'wpdoctor-redirection-sync-for-astro' ), $failed, $sent ) );
	}

	/**
	 * The results once the frontends that took the notify have reported, or POLLS looks later.
	 * A frontend whose status another notify has replaced meanwhile keeps its pending result.
	 *
	 * @param array<string, NotifyResult> $results The answers' results, by frontend.
	 * @return array<string, NotifyResult>
	 */
	private function await_reports( array $results ): array {
		$ids = array();
		foreach ( $results as $frontend => $result ) {
			$id = $result->is_pending() ? ( $this->status->get( $frontend )['id'] ?? null ) : null;
			if ( null !== $id ) {
				$ids[ $frontend ] = $id;
			}
		}
		for ( $poll = 0; $poll < self::POLLS && array() !== $ids; $poll++ ) {
			( $this->pause )();
			$status = $this->status->all();
			foreach ( $ids as $frontend => $id ) {
				$entry = $status[ $frontend ] ?? null;
				if ( null === $entry || $id !== $entry['id'] ) {
					unset( $ids[ $frontend ] );
				} elseif ( ! $entry['result']->is_pending() ) {
					$results[ $frontend ] = $entry['result'];
					unset( $ids[ $frontend ] );
				}
			}
		}
		return $results;
	}

	/**
	 * Shows each frontend's last notify result.
	 *
	 * Times are in UTC, as ISO 8601. The result is `not-notified` for a
	 * frontend that hasn't been notified yet; the plugin's README lists the
	 * others.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : How to show it.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 *   - yaml
	 * ---
	 *
	 * ## AVAILABLE FIELDS
	 *
	 * * frontend: the frontend's URL
	 * * result: what the last notify came to
	 * * time: when it was sent
	 * * attempt: 0 after a change, n for retry n
	 * * rules: how many rules the frontend holds, after a sync
	 * * skipped: how many enabled rules the payload leaves out
	 * * uncompilable: the IDs of the rules the frontend can't compile
	 * * trailing_slash: the frontend's trailingSlash setting, after a sync
	 * * unreachable: the IDs of the rules that setting keeps from firing
	 * * next_retry: when the next retry runs, if one is pending
	 * * message: what went wrong, as the frontend or the HTTP client said it
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp wpdoctor redirects status
	 *     $ wp wpdoctor redirects status --format=json
	 *
	 * @param array $args       The positional arguments: none.
	 * @param array $assoc_args The named arguments.
	 * @phpstan-param list<string> $args
	 * @phpstan-param array<string, mixed> $assoc_args
	 * @return void
	 */
	public function status( array $args, array $assoc_args ): void {
		$format = $assoc_args['format'] ?? 'table';
		$format = is_string( $format ) ? $format : 'table';
		$native = in_array( $format, array( 'json', 'yaml' ), true );
		$status = $this->status->all();

		$items = array();
		foreach ( ( $this->frontends )() as $frontend ) {
			$item    = $this->status_item( $frontend, $status[ $frontend ] ?? null );
			$items[] = $native ? $item : array_map( self::flat( ... ), $item );
		}
		$this->output->items( $format, $items, self::STATUS_FIELDS );
	}

	/**
	 * Prints the payload the rules endpoint serves, as JSON.
	 *
	 * Warns, on standard error, when Redirection isn't active or its table is
	 * missing, and exits with status 1 when its table can't be read.
	 *
	 * ## OPTIONS
	 *
	 * [--pretty]
	 * : Indent the JSON.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp wpdoctor redirects export > redirects.json
	 *     $ wp wpdoctor redirects export --pretty
	 *
	 * @param array $args       The positional arguments: none.
	 * @param array $assoc_args The named arguments.
	 * @phpstan-param list<string> $args
	 * @phpstan-param array<string, mixed> $assoc_args
	 * @return void
	 */
	public function export( array $args, array $assoc_args ): void {
		$read = ( $this->rules )();
		if ( SourceState::QueryFailed === $read->state ) {
			$this->output->error( __( 'Redirection\'s rules couldn\'t be read from the database.', 'wpdoctor-redirection-sync-for-astro' ) );
		}
		if ( SourceState::Ready !== $read->state ) {
			$this->output->warning( __( 'Redirection isn\'t active, or its table is missing, so the payload has no rules.', 'wpdoctor-redirection-sync-for-astro' ) );
		}

		$flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;
		if ( isset( $assoc_args['pretty'] ) && false !== $assoc_args['pretty'] ) {
			$flags |= JSON_PRETTY_PRINT;
		}
		$this->output->line( (string) wp_json_encode( RulesPayload::build( $read, ( $this->clock )() ), $flags ) );
	}

	/**
	 * One frontend's status, with native values.
	 *
	 * @param string     $frontend The frontend's URL.
	 * @param array|null $status   Its last result, or null when it has none.
	 * @phpstan-param Status|null $status
	 * @return array<string, mixed>
	 */
	private function status_item( string $frontend, ?array $status ): array {
		$next = $this->retries->next( $frontend );
		$item = array(
			'frontend'       => $frontend,
			'result'         => self::NOT_NOTIFIED,
			'time'           => null,
			'attempt'        => null,
			'rules'          => null,
			'skipped'        => null,
			'uncompilable'   => array(),
			'trailing_slash' => null,
			'unreachable'    => array(),
			'next_retry'     => null === $next ? null : gmdate( 'Y-m-d\TH:i:s\Z', $next ),
			'message'        => null,
		);
		if ( null === $status ) {
			return $item;
		}
		$result = $status['result'];
		return array_merge(
			$item,
			array(
				'result'         => $result->result,
				'time'           => gmdate( 'Y-m-d\TH:i:s\Z', $status['time'] ),
				'attempt'        => $status['attempt'],
				'rules'          => $result->count,
				'skipped'        => $status['skipped'],
				'uncompilable'   => $result->uncompilable,
				'trailing_slash' => $result->trailing_slash,
				'unreachable'    => $result->unreachable,
				'message'        => $result->error,
			)
		);
	}

	/**
	 * A value for a table or CSV cell: a list joined with commas, nothing for null.
	 *
	 * @param mixed $value The value.
	 * @return mixed
	 */
	private static function flat( mixed $value ): mixed {
		if ( is_array( $value ) ) {
			return implode( ',', array_map( static fn ( mixed $part ): string => is_scalar( $part ) ? (string) $part : '', $value ) );
		}
		return $value ?? '';
	}

	/**
	 * A result in one line, for people.
	 *
	 * @param NotifyResult $result The result.
	 * @return string
	 */
	public static function describe( NotifyResult $result ): string {
		$text = StatusPanel::label( $result ) . '.';
		if ( $result->succeeded() ) {
			$count = $result->count ?? 0;
			/* translators: %d: how many rules the frontend holds. */
			$text .= ' ' . sprintf( _n( '%d rule', '%d rules', $count, 'wpdoctor-redirection-sync-for-astro' ), $count );
			$bad   = count( $result->uncompilable );
			if ( $bad > 0 ) {
				/* translators: 1: how many rules the frontend can't compile, 2: their IDs, separated by commas. */
				$text .= ', ' . sprintf( _n( '%1$d it can\'t compile: %2$s', '%1$d it can\'t compile: %2$s', $bad, 'wpdoctor-redirection-sync-for-astro' ), $bad, implode( ', ', $result->uncompilable ) );
			}
			$never = count( $result->unreachable );
			if ( $never > 0 ) {
				/* translators: 1: how many rules never fire on the frontend, 2: their IDs, separated by commas. */
				$text .= ', ' . sprintf( _n( '%1$d never fires: %2$s', '%1$d never fire: %2$s', $never, 'wpdoctor-redirection-sync-for-astro' ), $never, implode( ', ', $result->unreachable ) );
			}
			return $text . '.';
		}
		$help = $result->is_pending()
			? __( 'The frontend took the notify, but its report didn\'t come within 15 seconds. If none comes, WordPress notifies it again in a minute; its log says why.', 'wpdoctor-redirection-sync-for-astro' )
			: StatusPanel::help( $result );
		if ( '' !== $help ) {
			$text .= ' ' . $help;
		}
		if ( null !== $result->error && '' !== $result->error ) {
			/* translators: %s: the error, as the frontend or the HTTP client gave it. */
			$text .= ' ' . ( $result->is_pending() ? $result->error : sprintf( __( 'Said: %s', 'wpdoctor-redirection-sync-for-astro' ), $result->error ) );
		}
		return $text;
	}
}

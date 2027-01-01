<?php
/**
 * Tells the frontends that the rules changed.
 *
 * @package WPDoctor\RedirectionSync
 */

namespace WPDoctor\RedirectionSync\Redirects;

use Closure;
use WP_Error;
use WPDoctor\RedirectionSync\Core\FrontendUrls;
use WPDoctor\RedirectionSync\Core\Secret;
use WPDoctor\RedirectionSync\Core\Signer;

/**
 * Sends each frontend a signed `POST {frontend}{sync path}` with
 * `{"event":"redirects.changed","id":"…"}`, a new random ID each time, as
 * tests/contract/notify.json describes, when the change watcher announces a change. The sync path
 * is the site's (SyncPath), `/_wpdoctor/redirect-sync` unless it sets another.
 *
 * The frontend answers at once: 202 with the ID when it accepts the notify, and then it pulls the
 * rules from the rules endpoint and reports to the report endpoint (ReportEndpoint). So this
 * request never holds a PHP worker while the frontend's pull needs another. Each frontend's
 * result goes to the StatusStore, with the ID and the number of rules the payload skips: pending
 * until the report replaces it, or the frontend's error straight away.
 *
 * The frontends are sent one after another, each with a TIMEOUT-second limit, from shutdown, after
 * the response is finished. Redirects aren't followed: the signature covers the path, so a
 * redirected notify would fail anyway.
 *
 * Each send first cancels the frontend's pending retry, so a newer change or a success replaces
 * it, and records the pending result before it sends, since the report may come before the
 * answer does. It then schedules the next retry (RetryQueue) at once: a failure keeps it, a report
 * of success cancels it, and a report that never comes leaves it to run. The first retry runs 60
 * seconds after the notify, the wait the contract gives a report. Nothing is retried when this
 * site has no secret to sign with, which no retry can mend.
 *
 * @phpstan-type NotifyRequest array{url: string, path: string, headers: array<string, string>, body: string}
 */
final class Notifier {

	/**
	 * The event every notify names.
	 */
	public const EVENT = 'redirects.changed';

	/**
	 * How long each frontend has to answer, in seconds. It answers before it pulls the rules, so
	 * this covers only reaching it, such as a serverless host's cold start.
	 */
	public const TIMEOUT = 10;

	/**
	 * The most of an answer read, in bytes. The contract's answers are far smaller.
	 */
	public const MAX_ANSWER = 65536;

	/**
	 * Gives the frontend URLs.
	 *
	 * @var Closure(): list<string>
	 */
	private readonly Closure $frontends;

	/**
	 * Gives the shared secret.
	 *
	 * @var Closure(): Secret
	 */
	private readonly Closure $secret;

	/**
	 * Gives how many enabled rules the payload skips, or null when they can't be read.
	 *
	 * @var Closure(): (int|null)
	 */
	private readonly Closure $skipped;

	/**
	 * Gives the time, in Unix seconds.
	 *
	 * @var Closure(): int
	 */
	private readonly Closure $clock;

	/**
	 * Gives the sync path, valid.
	 *
	 * @var Closure(): string
	 */
	private readonly Closure $sync_path;

	/**
	 * Gives a new notify ID: 32 lowercase hex digits.
	 *
	 * @var Closure(): string
	 */
	private readonly Closure $ids;

	/**
	 * Sets up the notifier.
	 *
	 * @param StatusStore  $status    Where each frontend's result goes.
	 * @param Closure|null $frontends Gives the frontend URLs. Default: the stored ones.
	 * @param Closure|null $secret    Gives the shared secret. Default: the site's.
	 * @param Closure|null $skipped   Gives how many enabled rules the payload skips. Default: from
	 *                                the site's rules.
	 * @param Closure|null $clock     Gives the time, in Unix seconds. Default: time().
	 * @param Closure|null $sync_path Gives the sync path, valid. Default: the stored one.
	 * @param RetryQueue   $retries   Schedules and cancels the retries.
	 * @param Closure|null $ids       Gives a new notify ID. Default: 16 random bytes in hex.
	 * @phpstan-param (Closure(): list<string>)|null $frontends
	 * @phpstan-param (Closure(): Secret)|null $secret
	 * @phpstan-param (Closure(): (int|null))|null $skipped
	 * @phpstan-param (Closure(): int)|null $clock
	 * @phpstan-param (Closure(): string)|null $sync_path
	 * @phpstan-param (Closure(): string)|null $ids
	 */
	public function __construct(
		private readonly StatusStore $status,
		?Closure $frontends = null,
		?Closure $secret = null,
		?Closure $skipped = null,
		?Closure $clock = null,
		?Closure $sync_path = null,
		private readonly RetryQueue $retries = new RetryQueue(),
		?Closure $ids = null,
	) {
		$this->frontends = $frontends ?? FrontendUrls::stored( ... );
		$this->secret    = $secret ?? Secret::from_wordpress( ... );
		$this->skipped   = $skipped ?? self::skipped_on_site( ... );
		$this->clock     = $clock ?? time( ... );
		$this->sync_path = $sync_path ?? SyncPath::stored( ... );
		$this->ids       = $ids ?? static fn(): string => bin2hex( random_bytes( 16 ) );
	}

	/**
	 * Adds the hooks that notify the frontends after a change, and retry one that failed.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( ChangeWatcher::CHANGED, array( $this, 'changed' ), 10, 0 );
		add_action( RetryQueue::HOOK, array( $this, 'retry' ), 10, 1 );
	}

	/**
	 * After the change watcher announced a change: notifies every frontend.
	 *
	 * @return void
	 */
	public function changed(): void {
		$this->notify_all();
	}

	/**
	 * Notifies every frontend. Frontends no longer in the settings lose their result and their
	 * pending retry.
	 *
	 * @return array<string, NotifyResult> Each frontend's result.
	 */
	public function notify_all(): array {
		$frontends = ( $this->frontends )();
		foreach ( array_diff( array_keys( $this->status->all() ), $frontends ) as $removed ) {
			$this->retries->cancel( $removed );
		}
		$this->status->keep( $frontends );
		if ( array() === $frontends ) {
			return array();
		}

		$skipped  = ( $this->skipped )();
		$prepared = array();
		foreach ( $frontends as $frontend ) {
			$prepared[ $frontend ] = $this->prepare( $frontend, $skipped );
		}
		$results = array();
		foreach ( $prepared as $frontend => $notify ) {
			$results[ $frontend ] = $this->deliver( $frontend, $notify );
		}
		return $results;
	}

	/**
	 * Notifies one frontend, and records the result.
	 *
	 * @param string $frontend The frontend's URL, normalized.
	 * @return NotifyResult
	 */
	public function notify( string $frontend ): NotifyResult {
		return $this->deliver( $frontend, $this->prepare( $frontend, ( $this->skipped )() ) );
	}

	/**
	 * Retries a frontend's notify: the next attempt after the one in its status. Runs on the
	 * RetryQueue's cron hook, after a failure or when a report never came. A frontend no longer in
	 * the settings isn't sent anything, and neither is one whose last result is a success: WP-Cron
	 * keeps its events in one option that requests write without a lock, so a retry that a report
	 * of success cancelled can come back when another request wrote the option at the same time.
	 *
	 * @param mixed $frontend The frontend's URL, from the event's arguments.
	 * @return void
	 */
	public function retry( mixed $frontend ): void {
		if ( ! is_string( $frontend ) || ! in_array( $frontend, ( $this->frontends )(), true ) ) {
			return;
		}
		$previous = $this->status->get( $frontend );
		if ( null !== $previous && $previous['result']->succeeded() ) {
			return;
		}
		$silent = null !== $previous && $previous['result']->is_pending();
		$notify = $this->prepare(
			$frontend,
			( $this->skipped )(),
			( $previous['attempt'] ?? 0 ) + 1,
			$silent ? __( 'The frontend accepted the notify before this one, but its report never came.', 'wpdoctor-redirection-sync-for-astro' ) : null
		);
		$this->deliver( $frontend, $notify );
	}

	/**
	 * Gets a notify to one frontend ready, with a skipped count already known: cancels its pending
	 * retry, records its result as pending with a new ID, and schedules its next retry, in place
	 * of the pending one; the report of a sync that worked cancels it. Without a secret to sign
	 * with, records that instead, and nothing is to be sent.
	 *
	 * Every notify of a round is got ready before the first is sent. The status and WP-Cron's
	 * events are written from this request before any frontend can report, then: WP-Cron writes
	 * its whole list of events from the copy this request read, so a retry scheduled after a report
	 * had cancelled another would bring that one back.
	 *
	 * @param string      $frontend The frontend's URL, normalized.
	 * @param int|null    $skipped  How many rules the payload skips, or null when unknown.
	 * @param int         $attempt  0 for a notify after a change, n for retry n.
	 * @param string|null $note     Why it is sent, for the pending result.
	 * @return array|null The notify to send, or null when there is no secret to sign with.
	 * @phpstan-return array{request: NotifyRequest, id: string}|null
	 */
	private function prepare( string $frontend, ?int $skipped, int $attempt = 0, ?string $note = null ): ?array {
		$this->retries->cancel( $frontend );
		$now    = ( $this->clock )();
		$signer = ( $this->secret )()->signer();
		if ( null === $signer ) {
			$this->status->put( $frontend, NotifyResult::no_secret(), $now, $skipped, $attempt );
			return null;
		}

		$id = ( $this->ids )();
		$this->status->put( $frontend, NotifyResult::pending( $note ), $now, $skipped, $attempt, $id );
		$this->retries->schedule( $frontend, $attempt + 1, $now );
		return array(
			'request' => self::request( $frontend, $signer, $now, ( $this->sync_path )(), $id ),
			'id'      => $id,
		);
	}

	/**
	 * Sends a notify that prepare() got ready, and records its answer unless the frontend took it:
	 * then the status stays pending until the report.
	 *
	 * @param string     $frontend The frontend's URL, normalized.
	 * @param array|null $notify   What prepare() gave.
	 * @phpstan-param array{request: NotifyRequest, id: string}|null $notify
	 * @return NotifyResult The answer's result: PENDING when the frontend accepted the notify.
	 */
	private function deliver( string $frontend, ?array $notify ): NotifyResult {
		if ( null === $notify ) {
			return NotifyResult::no_secret();
		}
		$result = self::send( $notify['request'], $notify['id'] );
		if ( ! $result->is_pending() ) {
			$this->status->settle( $frontend, $notify['id'], $result );
		}
		return $result;
	}

	/**
	 * The body of a notify.
	 *
	 * @param string $id The notify's ID.
	 * @return string
	 */
	public static function body( string $id ): string {
		return (string) wp_json_encode(
			array(
				'event' => self::EVENT,
				'id'    => $id,
			)
		);
	}

	/**
	 * The notify for a frontend, signed at a time.
	 *
	 * @param string $frontend  The frontend's URL, normalized: no trailing slash, query or fragment.
	 * @param Signer $signer    Signs it.
	 * @param int    $now       The time of signing, in Unix seconds.
	 * @param string $sync_path The sync path, valid.
	 * @param string $id        The notify's ID.
	 * @return array
	 * @phpstan-return NotifyRequest
	 */
	public static function request( string $frontend, Signer $signer, int $now, string $sync_path, string $id ): array {
		$own_path = wp_parse_url( $frontend, PHP_URL_PATH );
		$path     = ( is_string( $own_path ) ? $own_path : '' ) . $sync_path;
		$body     = self::body( $id );
		return array(
			'url'     => $frontend . $sync_path,
			'path'    => $path,
			'headers' => array( 'Content-Type' => 'application/json' ) + $signer->headers( 'POST', $path, $body, $now ),
			'body'    => $body,
		);
	}

	/**
	 * Sends a notify and reads the answer.
	 *
	 * @param array  $request The notify.
	 * @param string $id      The notify's ID, which an answer that accepts it gives back.
	 * @phpstan-param NotifyRequest $request
	 * @return NotifyResult
	 */
	private static function send( array $request, string $id ): NotifyResult {
		$response = wp_remote_post(
			$request['url'],
			array(
				'headers'             => $request['headers'] + array( 'Accept' => 'application/json' ),
				'body'                => $request['body'],
				'timeout'             => self::TIMEOUT,
				'redirection'         => 0,
				'limit_response_size' => self::MAX_ANSWER,
			)
		);
		if ( $response instanceof WP_Error ) {
			return NotifyResult::from_transport_error( $response->get_error_message() );
		}
		$status = wp_remote_retrieve_response_code( $response );
		return NotifyResult::from_answer( is_int( $status ) ? $status : 0, wp_remote_retrieve_body( $response ), $id );
	}

	/**
	 * How many enabled rules the site's payload skips.
	 *
	 * @return int|null Null when Redirection's table can't be read.
	 */
	private static function skipped_on_site(): ?int {
		$read = RuleSource::from_wordpress()->read();
		if ( SourceState::QueryFailed === $read->state ) {
			return null;
		}
		return RulesPayload::build( $read, 0 )['skipped']['total'];
	}
}

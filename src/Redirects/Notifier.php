<?php
/**
 * Tells the frontends that the rules changed.
 *
 * @package WPDoctor\AstroHeadlessBridge
 */

namespace WPDoctor\AstroHeadlessBridge\Redirects;

use Closure;
use WP_Error;
use WPDoctor\AstroHeadlessBridge\Core\FrontendUrls;
use WPDoctor\AstroHeadlessBridge\Core\Secret;
use WPDoctor\AstroHeadlessBridge\Core\Signer;

/**
 * Sends each frontend a signed `POST {frontend}{sync path}` with `{"event":"redirects.changed"}`,
 * as tests/contract/notify.json describes, when the change watcher announces a change. The sync
 * path is the site's (SyncPath), `/_wpdoctor/redirect-sync` unless it sets another. The frontend then pulls the rules from the rules endpoint. Each
 * frontend's result goes to the StatusStore, with the number of rules the payload skips.
 *
 * The frontends are sent one after another, each with a TIMEOUT-second limit, from shutdown, after
 * the response is finished. Redirects aren't followed: the signature covers the path, so a
 * redirected notify would fail anyway.
 *
 * Each send first cancels the frontend's pending retry, so a newer change or a success replaces
 * it. A failed send schedules the next retry (RetryQueue), unless this site has no secret to sign
 * with, which no retry can mend.
 *
 * @phpstan-type NotifyRequest array{url: string, path: string, headers: array<string, string>, body: string}
 */
final class Notifier {

	/**
	 * The body of every notify, exactly.
	 */
	public const BODY = '{"event":"redirects.changed"}';

	/**
	 * How long each frontend has to answer, in seconds. Its answer waits for it to pull the rules.
	 */
	public const TIMEOUT = 15;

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
	 * @phpstan-param (Closure(): list<string>)|null $frontends
	 * @phpstan-param (Closure(): Secret)|null $secret
	 * @phpstan-param (Closure(): (int|null))|null $skipped
	 * @phpstan-param (Closure(): int)|null $clock
	 * @phpstan-param (Closure(): string)|null $sync_path
	 */
	public function __construct(
		private readonly StatusStore $status,
		?Closure $frontends = null,
		?Closure $secret = null,
		?Closure $skipped = null,
		?Closure $clock = null,
		?Closure $sync_path = null,
		private readonly RetryQueue $retries = new RetryQueue(),
	) {
		$this->frontends = $frontends ?? FrontendUrls::stored( ... );
		$this->secret    = $secret ?? Secret::from_wordpress( ... );
		$this->skipped   = $skipped ?? self::skipped_on_site( ... );
		$this->clock     = $clock ?? time( ... );
		$this->sync_path = $sync_path ?? SyncPath::stored( ... );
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

		$skipped = ( $this->skipped )();
		$results = array();
		foreach ( $frontends as $frontend ) {
			$results[ $frontend ] = $this->notify_and_record( $frontend, $skipped );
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
		return $this->notify_and_record( $frontend, ( $this->skipped )() );
	}

	/**
	 * Retries a frontend's notify: the next attempt after the one in its status. Runs on the
	 * RetryQueue's cron hook. A frontend no longer in the settings isn't sent anything.
	 *
	 * @param mixed $frontend The frontend's URL, from the event's arguments.
	 * @return void
	 */
	public function retry( mixed $frontend ): void {
		if ( ! is_string( $frontend ) || ! in_array( $frontend, ( $this->frontends )(), true ) ) {
			return;
		}
		$previous = $this->status->get( $frontend );
		$this->notify_and_record( $frontend, ( $this->skipped )(), ( $previous['attempt'] ?? 0 ) + 1 );
	}

	/**
	 * Notifies one frontend and records the result, with a skipped count already known. A failure
	 * schedules the next retry, in place of the pending one.
	 *
	 * @param string   $frontend The frontend's URL, normalized.
	 * @param int|null $skipped  How many rules the payload skips, or null when unknown.
	 * @param int      $attempt  0 for a notify after a change, n for retry n.
	 * @return NotifyResult
	 */
	private function notify_and_record( string $frontend, ?int $skipped, int $attempt = 0 ): NotifyResult {
		$this->retries->cancel( $frontend );
		$now    = ( $this->clock )();
		$signer = ( $this->secret )()->signer();
		$result = null === $signer ? NotifyResult::no_secret() : self::send( self::request( $frontend, $signer, $now, ( $this->sync_path )() ) );
		$this->status->put( $frontend, $result, $now, $skipped, $attempt );
		if ( ! $result->succeeded() && NotifyResult::NO_SECRET !== $result->result ) {
			$this->retries->schedule( $frontend, $attempt + 1, $now );
		}
		return $result;
	}

	/**
	 * The notify for a frontend, signed at a time.
	 *
	 * @param string $frontend  The frontend's URL, normalized: no trailing slash, query or fragment.
	 * @param Signer $signer    Signs it.
	 * @param int    $now       The time of signing, in Unix seconds.
	 * @param string $sync_path The sync path, valid.
	 * @return array
	 * @phpstan-return NotifyRequest
	 */
	public static function request( string $frontend, Signer $signer, int $now, string $sync_path = SyncPath::DEFAULT ): array {
		$own_path = wp_parse_url( $frontend, PHP_URL_PATH );
		$path     = ( is_string( $own_path ) ? $own_path : '' ) . $sync_path;
		return array(
			'url'     => $frontend . $sync_path,
			'path'    => $path,
			'headers' => array( 'Content-Type' => 'application/json' ) + $signer->headers( 'POST', $path, self::BODY, $now ),
			'body'    => self::BODY,
		);
	}

	/**
	 * Sends a notify and reads the answer.
	 *
	 * @param array $request The notify.
	 * @phpstan-param NotifyRequest $request
	 * @return NotifyResult
	 */
	private static function send( array $request ): NotifyResult {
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
		return NotifyResult::from_answer( is_int( $status ) ? $status : 0, wp_remote_retrieve_body( $response ) );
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

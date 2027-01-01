<?php
/**
 * Integration tests: the `wp wpdoctor redirects` commands.
 *
 * @package WPDoctor\RedirectionSync
 */

namespace WPDoctor\RedirectionSync\Tests\Integration;

use RuntimeException;
use WP_Error;
use WP_UnitTestCase;
use WPDoctor\RedirectionSync\Core\FrontendUrls;
use WPDoctor\RedirectionSync\Core\Secret;
use WPDoctor\RedirectionSync\Redirects\Notifier;
use WPDoctor\RedirectionSync\Redirects\NotifyResult;
use WPDoctor\RedirectionSync\Redirects\RedirectsCommand;
use WPDoctor\RedirectionSync\Redirects\RetryQueue;
use WPDoctor\RedirectionSync\Redirects\RuleRows;
use WPDoctor\RedirectionSync\Redirects\RuleSource;
use WPDoctor\RedirectionSync\Redirects\RulesPayload;
use WPDoctor\RedirectionSync\Redirects\SourceState;
use WPDoctor\RedirectionSync\Redirects\StatusStore;
use WPDoctor\RedirectionSync\Redirects\SyncPath;

/**
 * `sync` notifies every frontend or the one named, waits for their reports, and fails when any
 * fails or doesn't report; `status` lists each frontend's last result; `export` prints the
 * payload. Each command is called as WP-CLI calls it, with its output recorded; the smoke script
 * runs them through `wp`.
 */
final class RedirectsCommandTest extends WP_UnitTestCase {

	/**
	 * Two frontends.
	 */
	private const FRONTENDS = array( 'https://www.example.com', 'https://example.com/shop' );

	/**
	 * The time, in Unix seconds.
	 */
	private const NOW = 1798761600;

	/**
	 * The warning for the contract's answers, where rule 2 never fires with trailingSlash: 'always',
	 * with %s for the frontend.
	 */
	private const UNREACHABLE_ALWAYS = 'This Redirection rule never fires on %s: 2. Its Astro site has trailingSlash: \'always\', so it adds a trailing slash to every URL before it tries the redirects, and such a rule matches the URL only without the slash. Switch on "Ignore trailing slashes" in the rule, or end its source URL with a slash. For a regex rule, end the pattern with /?$.';

	/**
	 * The URLs notified, in order.
	 *
	 * @var list<string>
	 */
	private array $sent = array();

	/**
	 * The frontends that accept the notify; the others are unreachable.
	 *
	 * @var list<string>
	 */
	private array $up = array();

	/**
	 * The frontends that report their sync, the first time the command looks for reports.
	 *
	 * @var list<string>
	 */
	private array $reporting = array();

	/**
	 * How many times the command waited for reports.
	 *
	 * @var int
	 */
	private int $pauses = 0;

	/**
	 * Where the command writes.
	 *
	 * @var RecordingOutput
	 */
	private RecordingOutput $output;

	/**
	 * A secret, two frontends, and HTTP answered from $up.
	 */
	public function set_up(): void {
		parent::set_up();
		update_option( Secret::OPTION, str_repeat( 'a', 64 ) );
		update_option( FrontendUrls::OPTION, self::FRONTENDS );
		$this->sent      = array();
		$this->up        = self::FRONTENDS;
		$this->reporting = self::FRONTENDS;
		$this->pauses    = 0;
		$this->output    = new RecordingOutput();
		add_filter( 'pre_http_request', array( $this, 'answer_request' ), 10, 3 );
	}

	/**
	 * Cancels the retries the failed notifies left.
	 */
	public function tear_down(): void {
		( new RetryQueue() )->cancel_all();
		parent::tear_down();
	}

	/**
	 * Answers a notify: 202 with its ID for a frontend in $up, otherwise a refused connection.
	 * Runs on pre_http_request.
	 *
	 * @param mixed $preempt What another filter returned.
	 * @param mixed $args    The request's arguments.
	 * @param mixed $url     The request's URL.
	 * @return array<string, mixed>|WP_Error
	 */
	public function answer_request( mixed $preempt, mixed $args, mixed $url ): array|WP_Error {
		$url          = is_string( $url ) ? $url : '';
		$this->sent[] = $url;
		if ( ! in_array( substr( $url, 0, -strlen( SyncPath::DEFAULT ) ), $this->up, true ) ) {
			return new WP_Error( 'http_request_failed', 'cURL error 7: Connection refused' );
		}
		$body = json_decode( is_array( $args ) && is_string( $args['body'] ?? null ) ? $args['body'] : '', true );
		return array(
			'headers'  => array(),
			'body'     => (string) wp_json_encode( array( 'id' => is_array( $body ) ? ( $body['id'] ?? null ) : null ) ),
			'response' => array(
				'code'    => 202,
				'message' => 'Accepted',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/**
	 * The contract's synced report, less its ID, as a result.
	 *
	 * @return NotifyResult
	 */
	private static function synced(): NotifyResult {
		foreach ( ContractData::read( 'notify.json' )['report']['requests'] as $request ) {
			if ( 'synced' === $request['name'] ) {
				$report = json_decode( $request['body'], true );
				unset( $report['id'] );
				$result = NotifyResult::from_report( $report );
				if ( null !== $result ) {
					return $result;
				}
			}
		}
		self::fail( 'notify.json has no synced report.' );
	}

	/**
	 * What the command does while it waits for reports: the first time, each frontend in
	 * $reporting reports the contract's synced report for its last notify.
	 *
	 * @return void
	 */
	public function pause(): void {
		if ( 0 === $this->pauses++ ) {
			$store = new StatusStore();
			foreach ( $this->reporting as $frontend ) {
				$store->record_report( (string) ( $store->get( $frontend )['id'] ?? '' ), self::synced(), self::NOW + 1 );
			}
		}
	}

	/**
	 * The commands, at NOW, writing to $output.
	 *
	 * @param \Closure|null $rules Gives what RuleSource read. Default: the site's rules.
	 * @phpstan-param (\Closure(): RuleRows)|null $rules
	 * @return RedirectsCommand
	 */
	private function command( ?\Closure $rules = null ): RedirectsCommand {
		$status   = new StatusStore();
		$notifier = new Notifier( $status, skipped: static fn(): int => 4, clock: static fn(): int => self::NOW );
		return new RedirectsCommand( $notifier, $status, $this->output, rules: $rules, clock: static fn(): int => self::NOW, pause: $this->pause( ... ) );
	}

	/**
	 * Runs a command that must stop with an error, and returns the error.
	 *
	 * @param callable $run Runs the command.
	 * @return string
	 */
	private function error_of( callable $run ): string {
		try {
			$run();
		} catch ( RuntimeException $e ) {
			return $e->getMessage();
		}
		$this->fail( 'The command did not stop with an error.' );
	}

	/**
	 * `sync` notifies every frontend, waits for their reports, writes a line for each, and
	 * succeeds when all synced.
	 */
	public function test_sync_notifies_every_frontend(): void {
		$this->command()->sync( array(), array() );

		$this->assertSame( 1, $this->pauses, 'It stops looking once every report came.' );
		$this->assertSame( array_map( static fn( string $frontend ): string => $frontend . SyncPath::DEFAULT, self::FRONTENDS ), $this->sent );
		$this->assertSame(
			array(
				array( 'line', 'https://www.example.com: Synced: new rules. 8 rules, 1 it can\'t compile: 13, 1 never fires: 2.' ),
				array( 'warning', sprintf( self::UNREACHABLE_ALWAYS, 'https://www.example.com' ) ),
				array( 'line', 'https://example.com/shop: Synced: new rules. 8 rules, 1 it can\'t compile: 13, 1 never fires: 2.' ),
				array( 'warning', sprintf( self::UNREACHABLE_ALWAYS, 'https://example.com/shop' ) ),
				array( 'success', '2 frontends synced.' ),
			),
			$this->output->written
		);
		$this->assertCount( 2, ( new StatusStore() )->all() );
	}

	/**
	 * `sync` stops with an error when any frontend fails, after the line for each, and the failed
	 * one is retried.
	 */
	public function test_sync_fails_when_a_frontend_fails(): void {
		$this->up = array( self::FRONTENDS[0] );

		$error = $this->error_of( fn() => $this->command()->sync( array(), array() ) );

		$this->assertSame( '1 of 2 frontend failed to sync. It is retried by WP-Cron.', $error );
		// The first frontend's line and its warning, then the second's line.
		$this->assertSame( 'warning', $this->output->written[1][0] );
		$this->assertSame( 'line', $this->output->written[2][0] );
		$this->assertStringStartsWith( 'https://example.com/shop: Unreachable. Said: cURL error 7', $this->output->written[2][1] );
		$this->assertNotNull( ( new RetryQueue() )->next( self::FRONTENDS[1] ) );
	}

	/**
	 * A frontend that takes the notify but doesn't report within POLLS looks is a failure too,
	 * and says so; WP-Cron notifies it again.
	 */
	public function test_sync_fails_when_a_report_doesnt_come(): void {
		$this->reporting = array( self::FRONTENDS[0] );

		$error = $this->error_of( fn() => $this->command()->sync( array(), array() ) );

		$this->assertSame( RedirectsCommand::POLLS, $this->pauses );
		$this->assertSame( '1 of 2 frontend failed to sync. It is retried by WP-Cron.', $error );
		$this->assertSame(
			array( 'line', 'https://example.com/shop: Waiting for the report. The frontend took the notify, but its report didn\'t come within 15 seconds. If none comes, WordPress notifies it again in a minute; its log says why.' ),
			$this->output->written[2]
		);
		$this->assertNotNull( ( new RetryQueue() )->next( self::FRONTENDS[1] ) );
	}

	/**
	 * A report of a failure is the line for that frontend.
	 */
	public function test_sync_shows_a_reported_failure(): void {
		$store   = new StatusStore();
		$command = new RedirectsCommand(
			new Notifier( $store, skipped: static fn(): int => 4, clock: static fn(): int => self::NOW ),
			$store,
			$this->output,
			clock: static fn(): int => self::NOW,
			pause: static function () use ( $store ): void {
				foreach ( self::FRONTENDS as $frontend ) {
					$store->record_report( (string) ( $store->get( $frontend )['id'] ?? '' ), new NotifyResult( NotifyResult::STORAGE_FAILED, error: 'The rules could not be written to storage.' ), self::NOW );
				}
			}
		);

		$error = $this->error_of( static fn() => $command->sync( array(), array() ) );

		$this->assertSame( '2 of 2 frontends failed to sync. They are retried by WP-Cron.', $error );
		$this->assertSame(
			array( 'line', 'https://www.example.com: The frontend couldn\'t store the rules. The frontend pulled the rules, but its storage refused them. Said: The rules could not be written to storage.' ),
			$this->output->written[0]
		);
	}

	/**
	 * `sync --frontend` notifies that frontend alone, given in any form that normalizes to one in
	 * the settings; another is refused and nothing is sent.
	 */
	public function test_sync_one_frontend(): void {
		$this->command()->sync( array(), array( 'frontend' => 'HTTPS://example.com/shop/' ) );

		$this->assertSame( array( self::FRONTENDS[1] . SyncPath::DEFAULT ), $this->sent );
		$this->assertSame( array( 'warning', sprintf( self::UNREACHABLE_ALWAYS, self::FRONTENDS[1] ) ), $this->output->written[1] );
		$this->assertSame( array( 'success', '1 frontend synced.' ), $this->output->written[2] );

		$this->sent = array();
		$error      = $this->error_of( fn() => $this->command()->sync( array(), array( 'frontend' => 'https://other.example' ) ) );
		$this->assertSame( 'That frontend is not in the settings. The frontends are: https://www.example.com, https://example.com/shop', $error );
		$this->assertSame( array(), $this->sent );
	}

	/**
	 * `sync` with no frontends set says how to set them.
	 */
	public function test_sync_without_frontends(): void {
		update_option( FrontendUrls::OPTION, array() );

		$this->assertStringStartsWith( 'No frontend URLs are set.', $this->error_of( fn() => $this->command()->sync( array(), array() ) ) );
		$this->assertSame( array(), $this->sent );
	}

	/**
	 * `status` lists every frontend in the settings, in order, with every field: the last result,
	 * or `not-notified`. As JSON the values keep their types.
	 */
	public function test_status_as_json(): void {
		( new StatusStore() )->put( self::FRONTENDS[1], new NotifyResult( NotifyResult::UNREACHABLE, error: 'Refused' ), self::NOW, 4, 2 );
		( new RetryQueue() )->schedule( self::FRONTENDS[1], 3, self::NOW );
		update_option( FrontendUrls::OPTION, array( 'https://new.example.com', ...self::FRONTENDS ) );
		( new StatusStore() )->put( self::FRONTENDS[0], new NotifyResult( NotifyResult::OK, 200, str_repeat( 'b', 64 ), 8, true, array( 13 ) ), self::NOW, 4 );

		$this->command()->status( array(), array( 'format' => 'json' ) );

		$this->assertCount( 1, $this->output->lists );
		$list = $this->output->lists[0];
		$this->assertSame( 'json', $list['format'] );
		$this->assertSame( RedirectsCommand::STATUS_FIELDS, $list['fields'] );
		$this->assertSame(
			array(
				array(
					'frontend'       => 'https://new.example.com',
					'result'         => RedirectsCommand::NOT_NOTIFIED,
					'time'           => null,
					'attempt'        => null,
					'rules'          => null,
					'skipped'        => null,
					'uncompilable'   => array(),
					'trailing_slash' => null,
					'unreachable'    => array(),
					'next_retry'     => null,
					'message'        => null,
				),
				array(
					'frontend'       => self::FRONTENDS[0],
					'result'         => NotifyResult::OK,
					'time'           => '2027-01-01T00:00:00Z',
					'attempt'        => 0,
					'rules'          => 8,
					'skipped'        => 4,
					'uncompilable'   => array( 13 ),
					'trailing_slash' => null,
					'unreachable'    => array(),
					'next_retry'     => null,
					'message'        => null,
				),
				array(
					'frontend'       => self::FRONTENDS[1],
					'result'         => NotifyResult::UNREACHABLE,
					'time'           => '2027-01-01T00:00:00Z',
					'attempt'        => 2,
					'rules'          => null,
					'skipped'        => 4,
					'uncompilable'   => array(),
					'trailing_slash' => null,
					'unreachable'    => array(),
					'next_retry'     => '2027-01-01T00:03:00Z',
					'message'        => 'Refused',
				),
			),
			$list['items']
		);
		$this->assertSame( array(), $this->sent );
	}

	/**
	 * As a table, a list is joined with commas and nothing is empty.
	 */
	public function test_status_as_a_table(): void {
		( new StatusStore() )->put( self::FRONTENDS[0], new NotifyResult( NotifyResult::OK, 200, str_repeat( 'b', 64 ), 8, false, array( 13, 21 ) ), self::NOW, null );

		$this->command()->status( array(), array() );

		$items = $this->output->lists[0]['items'];
		$this->assertSame( 'table', $this->output->lists[0]['format'] );
		$this->assertSame( '13,21', $items[0]['uncompilable'] );
		$this->assertSame( '', $items[0]['skipped'] );
		$this->assertSame( '', $items[0]['message'] );
		$this->assertSame( '', $items[1]['uncompilable'] );
		$this->assertSame( RedirectsCommand::NOT_NOTIFIED, $items[1]['result'] );
	}

	/**
	 * `export` prints the payload the endpoint serves, as JSON, compact or indented.
	 */
	public function test_export_prints_the_payload(): void {
		$rows = ContractData::read( 'payload.json' );
		update_option( RuleSource::OPTIONS, $rows['redirection']['options'] );
		foreach ( $rows['redirection']['items'] as $item ) {
			RedirectionTable::insert( $item );
		}

		$this->command()->export( array(), array() );
		$this->command()->export( array(), array( 'pretty' => true ) );

		$this->assertCount( 2, $this->output->written );
		[ $compact, $pretty ] = $this->output->written;
		$this->assertSame( 'line', $compact[0] );
		$payload = json_decode( $compact[1], true );
		$this->assertSame( RulesPayload::build( RuleSource::from_wordpress()->read(), self::NOW ), $payload );
		$this->assertSame( $rows['payload']['version'], $payload['version'] );
		$this->assertStringNotContainsString( "\n", $compact[1] );
		$this->assertStringNotContainsString( '\/', $compact[1] );
		$this->assertStringContainsString( "\n    \"version\": ", $pretty[1] );
		$this->assertSame( $payload, json_decode( $pretty[1], true ) );
	}

	/**
	 * Without Redirection's rules, `export` warns and prints an empty payload; when the table
	 * can't be read, it stops with an error.
	 */
	public function test_export_without_rules(): void {
		$this->command( static fn(): RuleRows => new RuleRows( SourceState::RedirectionInactive ) )->export( array(), array() );

		$this->assertSame( 'warning', $this->output->written[0][0] );
		$payload = json_decode( $this->output->written[1][1], true );
		$this->assertIsArray( $payload );
		$this->assertSame( array(), $payload['rules'] );

		$error = $this->error_of( fn() => $this->command( static fn(): RuleRows => new RuleRows( SourceState::QueryFailed ) )->export( array(), array() ) );
		$this->assertSame( 'Redirection\'s rules couldn\'t be read from the database.', $error );
	}
}

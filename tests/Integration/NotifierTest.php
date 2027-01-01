<?php
/**
 * Integration tests: the notifier and the status store.
 *
 * @package WPDoctor\RedirectionSync
 */

namespace WPDoctor\RedirectionSync\Tests\Integration;

use WP_Error;
use WP_UnitTestCase;
use WPDoctor\RedirectionSync\Core\FrontendUrls;
use WPDoctor\RedirectionSync\Core\Secret;
use WPDoctor\RedirectionSync\Core\Signer;
use WPDoctor\RedirectionSync\Redirects\ChangeWatcher;
use WPDoctor\RedirectionSync\Redirects\Notifier;
use WPDoctor\RedirectionSync\Redirects\NotifyResult;
use WPDoctor\RedirectionSync\Redirects\RetryQueue;
use WPDoctor\RedirectionSync\Redirects\RuleSource;
use WPDoctor\RedirectionSync\Redirects\StatusStore;
use WPDoctor\RedirectionSync\Redirects\SyncPath;

/**
 * Each frontend gets the signed notify of tests/contract/notify.json, recorded as pending with its
 * ID before it is sent; its answer, or the lack of one, is recorded per frontend, with the
 * payload's skipped count. HTTP is answered through pre_http_request, so nothing leaves the test.
 */
final class NotifierTest extends WP_UnitTestCase {

	/**
	 * The frontends of the contract's requests.
	 */
	private const FRONTENDS = array( 'https://www.example.com', 'https://example.com/shop' );

	/**
	 * The time the contract's requests are signed at.
	 */
	private const NOW = 1798761600;

	/**
	 * The requests sent, in order.
	 *
	 * @var list<array{url: string, args: array<string, mixed>}>
	 */
	private array $sent = array();

	/**
	 * What each frontend answers, by URL: a response as pre_http_request returns it, an error, or
	 * ACCEPT for a 202 with the ID the notify carries.
	 *
	 * @var array<string, array<string, mixed>|WP_Error|string>
	 */
	private array $answers = array();

	/**
	 * Each frontend's status when its notify was sent, by URL.
	 *
	 * @var array<string, array<string, mixed>|null>
	 */
	private array $status_when_sent = array();

	/**
	 * An answer in $answers: accept the notify, whatever its ID.
	 */
	private const ACCEPT = 'accept';

	/**
	 * The contract's secret and frontends, and HTTP answered from $answers.
	 */
	public function set_up(): void {
		parent::set_up();
		$example = ContractData::read( 'notify.json' );
		update_option( Secret::OPTION, $example['secret'] );
		update_option( FrontendUrls::OPTION, self::FRONTENDS );

		$this->sent             = array();
		$this->answers          = array();
		$this->status_when_sent = array();
		add_filter( 'pre_http_request', array( $this, 'answer_request' ), 10, 3 );
	}

	/**
	 * The contract's notify ID.
	 *
	 * @return string
	 */
	private static function id(): string {
		return ContractData::read( 'notify.json' )['id'];
	}

	/**
	 * Answers an HTTP request from $answers, and records it. Runs on pre_http_request.
	 *
	 * @param mixed $preempt What another filter returned.
	 * @param mixed $args    The request's arguments.
	 * @param mixed $url     The request's URL.
	 * @return array<string, mixed>|WP_Error
	 */
	public function answer_request( mixed $preempt, mixed $args, mixed $url ): array|WP_Error {
		$url          = is_string( $url ) ? $url : '';
		$args         = is_array( $args ) ? $args : array();
		$this->sent[] = array(
			'url'  => $url,
			'args' => $args,
		);
		foreach ( self::FRONTENDS as $frontend ) {
			if ( str_starts_with( $url, $frontend . '/' ) ) {
				$this->status_when_sent[ $frontend ] = ( new StatusStore() )->get( $frontend );
			}
		}
		$answer = $this->answers[ $url ] ?? new WP_Error( 'http_request_failed', 'No answer set for ' . $url );
		if ( self::ACCEPT === $answer ) {
			$body = json_decode( is_string( $args['body'] ?? null ) ? $args['body'] : '', true );
			return self::response( 202, array( 'id' => is_array( $body ) ? ( $body['id'] ?? null ) : null ) );
		}
		return is_string( $answer ) ? new WP_Error( 'http_request_failed', $answer ) : $answer;
	}

	/**
	 * A notifier for the site, at the contract's time, with the contract's notify ID, or with IDs
	 * that count up from 1 when each notify must have its own.
	 *
	 * @param \Closure|null $skipped  Gives the skipped count. Default: the site's.
	 * @param bool          $counting Whether each notify gets its own ID.
	 * @phpstan-param (\Closure(): (int|null))|null $skipped
	 * @return Notifier
	 */
	private static function notifier( ?\Closure $skipped = null, bool $counting = false ): Notifier {
		$count = 0;
		return new Notifier(
			new StatusStore(),
			skipped: $skipped,
			clock: static fn(): int => self::NOW,
			ids: $counting ? static function () use ( &$count ): string {
				return sprintf( '%032x', ++$count );
			} : static fn(): string => self::id(),
		);
	}

	/**
	 * Makes every frontend answer with a status and a body.
	 *
	 * @param int   $status The HTTP status.
	 * @param mixed $body   The body: a string as is, anything else as JSON.
	 * @return void
	 */
	private function answer( int $status, mixed $body ): void {
		foreach ( self::FRONTENDS as $frontend ) {
			$this->answers[ $frontend . SyncPath::DEFAULT ] = self::response( $status, $body );
		}
	}

	/**
	 * Makes every frontend accept its notify, with the ID it carries.
	 *
	 * @return void
	 */
	private function accept(): void {
		foreach ( self::FRONTENDS as $frontend ) {
			$this->answers[ $frontend . SyncPath::DEFAULT ] = self::ACCEPT;
		}
	}

	/**
	 * One of the contract's reports, by name: its body, decoded.
	 *
	 * @param string $name The report's name.
	 * @return array<string, mixed>
	 */
	private static function contract_report( string $name ): array {
		foreach ( ContractData::read( 'notify.json' )['report']['requests'] as $request ) {
			if ( $name === $request['name'] ) {
				return json_decode( $request['body'], true );
			}
		}
		self::fail( "notify.json has no report named {$name}." );
	}

	/**
	 * A response as pre_http_request returns it.
	 *
	 * @param int   $status The HTTP status.
	 * @param mixed $body   The body: a string as is, anything else as JSON.
	 * @return array<string, mixed>
	 */
	private static function response( int $status, mixed $body ): array {
		return array(
			'headers'  => array(),
			'body'     => is_string( $body ) ? $body : (string) wp_json_encode( $body ),
			'response' => array(
				'code'    => $status,
				'message' => '',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/**
	 * One of the contract's answers, by name.
	 *
	 * @param string $name The answer's name.
	 * @return array{status: int, body: array<string, mixed>}
	 */
	private static function contract_answer( string $name ): array {
		foreach ( ContractData::read( 'notify.json' )['answers'] as $answer ) {
			if ( $name === $answer['name'] ) {
				return $answer;
			}
		}
		self::fail( "notify.json has no answer named {$name}." );
	}

	/**
	 * Each frontend gets exactly the contract's request: POST to its sync route, signed over its
	 * own path, with the contract's body, a time limit and no redirects followed.
	 */
	public function test_each_frontend_gets_the_contracts_signed_notify(): void {
		$this->answer( 202, self::contract_answer( 'accepted' )['body'] );

		self::notifier()->notify_all();

		$requests = array_values(
			array_filter(
				ContractData::read( 'notify.json' )['requests'],
				static fn( array $request ): bool => SyncPath::DEFAULT === $request['syncPath']
			)
		);
		$this->assertCount( 2, $requests );
		$this->assertCount( 2, $this->sent );
		foreach ( $requests as $i => $request ) {
			$this->assert_sent_as( $request, $this->sent[ $i ] );
		}
	}

	/**
	 * With a sync path of its own, the site sends the contract's request for it: after the
	 * frontend's own path, and signed over both.
	 */
	public function test_the_notify_goes_to_the_sites_sync_path(): void {
		$requests = ContractData::read( 'notify.json' )['requests'];
		$request  = $requests[2];
		$this->assertNotSame( SyncPath::DEFAULT, $request['syncPath'] );
		update_option( SyncPath::OPTION, $request['syncPath'] );
		$this->answers[ $request['url'] ] = self::response( 202, self::contract_answer( 'accepted' )['body'] );

		$result = self::notifier()->notify( $request['frontend'] );

		$this->assertTrue( $result->is_pending() );
		$this->assertCount( 1, $this->sent );
		$this->assert_sent_as( $request, $this->sent[0] );
	}

	/**
	 * A request was sent as the contract's request says: its URL, method, body and signature
	 * headers, a time limit and no redirects followed.
	 *
	 * @param array<string, mixed>                           $request The contract's request.
	 * @param array{url: string, args: array<string, mixed>} $sent    What was sent.
	 * @return void
	 */
	private function assert_sent_as( array $request, array $sent ): void {
		$headers = $request['headers'];
		$this->assertIsArray( $headers );
		$this->assertIsArray( $sent['args']['headers'] );
		$this->assertSame( $request['url'], $sent['url'] );
		$this->assertSame( $request['method'], $sent['args']['method'] );
		$this->assertSame( $request['body'], $sent['args']['body'] );
		$this->assertSame( $headers, array_intersect_key( $sent['args']['headers'], $headers ) );
		$this->assertSame( 'application/json', $sent['args']['headers']['Accept'] );
		$this->assertSame( Notifier::TIMEOUT, $sent['args']['timeout'] );
		$this->assertSame( 0, $sent['args']['redirection'] );
		$this->assertSame( Notifier::MAX_ANSWER, $sent['args']['limit_response_size'] );
	}

	/**
	 * The request a frontend receives verifies with the shared secret, at the frontend's path.
	 */
	public function test_the_notify_verifies_where_the_frontend_receives_it(): void {
		$signer  = new Signer( ContractData::read( 'notify.json' )['secret'] );
		$request = Notifier::request( 'https://example.com/shop', $signer, self::NOW, SyncPath::DEFAULT, self::id() );

		$this->assertSame( '{"event":"redirects.changed","id":"' . self::id() . '"}', Notifier::body( self::id() ) );
		$verified = $signer->verify(
			'POST',
			'/shop/_wpdoctor/redirect-sync',
			Notifier::body( self::id() ),
			$request['headers'][ Signer::TIMESTAMP_HEADER ],
			$request['headers'][ Signer::SIGNATURE_HEADER ],
			self::NOW + 10
		);
		$this->assertTrue( $verified->is_valid() );
	}

	/**
	 * An accepted notify is recorded for each frontend as pending, with its ID, the time and the
	 * number of rules the site's payload skips; each frontend's report then replaces it with the
	 * version, the counts and the rules the frontend can't compile.
	 */
	public function test_a_sync_is_recorded_with_the_payloads_skipped_count(): void {
		$rows = ContractData::read( 'payload.json' );
		update_option( RuleSource::OPTIONS, $rows['redirection']['options'] );
		foreach ( $rows['redirection']['items'] as $item ) {
			RedirectionTable::insert( $item );
		}
		$this->accept();

		$results = self::notifier( counting: true )->notify_all();

		$this->assertSame( self::FRONTENDS, array_keys( $results ) );
		$store  = new StatusStore();
		$status = $store->all();
		$this->assertSame( self::FRONTENDS, array_keys( $status ) );
		foreach ( self::FRONTENDS as $i => $frontend ) {
			$this->assertEquals( NotifyResult::pending(), $results[ $frontend ] );
			$entry = $status[ $frontend ];
			$this->assertSame( $frontend, $entry['frontend'] );
			$this->assertSame( self::NOW, $entry['time'] );
			$this->assertSame( $rows['payload']['skipped']['total'], $entry['skipped'] );
			$this->assertSame( sprintf( '%032x', $i + 1 ), $entry['id'] );
			$this->assertEquals( NotifyResult::pending(), $entry['result'] );
		}

		$report = self::contract_report( 'synced' );
		unset( $report['id'] );
		$reported = NotifyResult::from_report( $report );
		$this->assertNotNull( $reported );
		$this->assertSame( array( StatusStore::RECORDED, self::FRONTENDS[1] ), $store->record_report( sprintf( '%032x', 2 ), $reported, self::NOW + 1 ) );
		$entry = $store->get( self::FRONTENDS[1] );
		$this->assertNotNull( $entry );
		$this->assertEquals( new NotifyResult( NotifyResult::OK, 200, $report['version'], 8, true, array( 13 ), trailing_slash: 'always', unreachable: array( 2 ) ), $entry['result'] );
		$this->assertSame( self::NOW + 1, $entry['time'] );
		$this->assertSame( $rows['payload']['skipped']['total'], $entry['skipped'] );
		$this->assertSame( NotifyResult::PENDING, $store->get( self::FRONTENDS[0] )['result']->result ?? null, 'The other frontend still waits.' );
	}

	/**
	 * The pending result, with the notify's ID, is in the status before the notify goes out: the
	 * report may come before the answer does.
	 */
	public function test_the_pending_result_is_recorded_before_the_notify_is_sent(): void {
		$this->accept();

		self::notifier( counting: true )->notify_all();

		foreach ( self::FRONTENDS as $i => $frontend ) {
			$entry = $this->status_when_sent[ $frontend ] ?? null;
			$this->assertNotNull( $entry, $frontend );
			$this->assertTrue( $entry['result']->is_pending(), $frontend );
			$this->assertSame( sprintf( '%032x', $i + 1 ), $entry['id'] );
		}
	}

	/**
	 * Every frontend's status and retry are written before the first notify goes out, so a report
	 * that comes while later frontends are notified is never undone by this request's writes.
	 */
	public function test_every_notify_is_ready_before_the_first_is_sent(): void {
		$this->accept();
		$at_first_send = null;
		add_filter(
			'pre_http_request',
			static function ( mixed $preempt ) use ( &$at_first_send ): mixed {
				if ( null === $at_first_send ) {
					$at_first_send = array();
					foreach ( self::FRONTENDS as $frontend ) {
						$at_first_send[ $frontend ] = array(
							( new StatusStore() )->get( $frontend )['result']->result ?? null,
							( new RetryQueue() )->next( $frontend ),
						);
					}
				}
				return $preempt;
			},
			5
		);

		self::notifier( counting: true )->notify_all();

		$this->assertSame(
			array(
				self::FRONTENDS[0] => array( NotifyResult::PENDING, self::NOW + 60 ),
				self::FRONTENDS[1] => array( NotifyResult::PENDING, self::NOW + 60 ),
			),
			$at_first_send
		);
	}

	/**
	 * A report that came before the answer isn't overwritten by it.
	 */
	public function test_a_report_before_the_answer_is_kept(): void {
		$this->accept();
		$store = new StatusStore();
		add_filter(
			'pre_http_request',
			static function ( mixed $preempt, mixed $args ) use ( $store ): mixed {
				$body = json_decode( is_array( $args ) && is_string( $args['body'] ?? null ) ? $args['body'] : '', true );
				$store->record_report( is_array( $body ) ? (string) ( $body['id'] ?? '' ) : '', new NotifyResult( NotifyResult::STORAGE_FAILED, error: 'Full.' ), self::NOW );
				return $preempt;
			},
			5,
			2
		);

		self::notifier( counting: true )->notify_all();

		foreach ( self::FRONTENDS as $frontend ) {
			$this->assertSame( NotifyResult::STORAGE_FAILED, $store->get( $frontend )['result']->result ?? null );
		}
	}

	/**
	 * Each notify gets a new ID of 32 lowercase hex digits, random by default.
	 */
	public function test_each_notify_gets_a_new_id(): void {
		$this->accept();

		( new Notifier( new StatusStore() ) )->notify_all();
		( new Notifier( new StatusStore() ) )->notify_all();

		$ids = array_map(
			static fn( array $sent ): string => json_decode( $sent['args']['body'], true )['id'],
			$this->sent
		);
		$this->assertCount( 4, $ids );
		$this->assertCount( 4, array_unique( $ids ) );
		foreach ( $ids as $id ) {
			$this->assertMatchesRegularExpression( NotifyResult::ID_PATTERN, $id );
		}
	}

	/**
	 * Each of the contract's refusals is recorded as its result, in place of the pending one: 400,
	 * 401, 502 and 503, and clock skew told apart from a refused signature.
	 */
	public function test_each_failure_is_recorded_as_what_it_is(): void {
		$expected = array(
			'request'       => NotifyResult::HTTP_ERROR,
			'expired'       => NotifyResult::CLOCK_SKEW,
			'future'        => NotifyResult::CLOCK_SKEW,
			'bad-signature' => NotifyResult::UNAUTHORIZED,
			'malformed'     => NotifyResult::UNAUTHORIZED,
			'no-secret'     => NotifyResult::FRONTEND_NO_SECRET,
			'wordpress'     => NotifyResult::WORDPRESS_FAILED,
		);
		foreach ( $expected as $name => $result ) {
			$answer = self::contract_answer( $name );
			$this->answer( $answer['status'], $answer['body'] );

			self::notifier()->notify_all();

			$entry = ( new StatusStore() )->get( self::FRONTENDS[1] );
			$this->assertNotNull( $entry, $name );
			$this->assertSame( $result, $entry['result']->result, $name );
			$this->assertSame( $answer['status'], $entry['result']->status, $name );
			$this->assertSame( $answer['body']['message'], $entry['result']->error, $name );
			$this->assertSame( self::id(), $entry['id'], $name );
			$this->assertFalse( $entry['result']->succeeded(), $name );
		}
		$this->assertSame( 'expired', NotifyResult::from_answer( 401, (string) wp_json_encode( self::contract_answer( 'expired' )['body'] ) )->signature );
	}

	/**
	 * No answer in time is a timeout; no answer at all, such as a refused connection, is
	 * unreachable; a page the contract doesn't describe is an HTTP error with its status.
	 */
	public function test_no_answer_or_another_answer_is_recorded(): void {
		$timeout = 'cURL error 28: Operation timed out after 15001 milliseconds with 0 bytes received';
		$this->answers[ self::FRONTENDS[0] . SyncPath::DEFAULT ] = new WP_Error( 'http_request_failed', $timeout );
		$refused = 'cURL error 7: Failed to connect to example.com port 443: Connection refused';
		$this->answers[ self::FRONTENDS[1] . SyncPath::DEFAULT ] = new WP_Error( 'http_request_failed', $refused );

		$results = self::notifier( static fn(): int => 0 )->notify_all();

		$this->assertEquals( new NotifyResult( NotifyResult::TIMEOUT, error: $timeout ), $results[ self::FRONTENDS[0] ] );
		$this->assertEquals( new NotifyResult( NotifyResult::UNREACHABLE, error: $refused ), $results[ self::FRONTENDS[1] ] );

		$this->answer( 404, '<!doctype html><title>Not found</title>' );
		$results = self::notifier()->notify_all();
		$this->assertEquals( new NotifyResult( NotifyResult::HTTP_ERROR, 404 ), $results[ self::FRONTENDS[0] ] );

		$this->answer( 202, array( 'id' => str_repeat( 'f', 32 ) ) );
		$results = self::notifier()->notify_all();
		$this->assertEquals( new NotifyResult( NotifyResult::INVALID_RESPONSE, 202 ), $results[ self::FRONTENDS[0] ] );
		$this->assertSame( NotifyResult::INVALID_RESPONSE, ( new StatusStore() )->get( self::FRONTENDS[0] )['result']->result ?? null );
	}

	/**
	 * Without a usable secret nothing is sent, and each frontend's status says why.
	 */
	public function test_without_a_secret_nothing_is_sent(): void {
		update_option( Secret::OPTION, 'too-short' );

		$results = self::notifier()->notify_all();

		$this->assertSame( array(), $this->sent );
		foreach ( self::FRONTENDS as $frontend ) {
			$this->assertEquals( NotifyResult::no_secret(), $results[ $frontend ] );
			$this->assertSame( NotifyResult::NO_SECRET, ( new StatusStore() )->get( $frontend )['result']->result ?? null );
		}
	}

	/**
	 * The skipped count is left out when the rules can't be read, and counted once per round.
	 */
	public function test_the_skipped_count_is_counted_once_and_may_be_unknown(): void {
		$this->accept();
		$counted = 0;

		self::notifier(
			static function () use ( &$counted ): ?int {
				++$counted;
				return null;
			}
		)->notify_all();

		$this->assertSame( 1, $counted );
		$entry = ( new StatusStore() )->get( self::FRONTENDS[0] );
		$this->assertNotNull( $entry );
		$this->assertNull( $entry['skipped'] );
	}

	/**
	 * A frontend removed from the settings loses its status at the next round; with no frontends,
	 * nothing is sent and no status is kept.
	 */
	public function test_removed_frontends_lose_their_status(): void {
		$this->accept();
		self::notifier()->notify_all();

		update_option( FrontendUrls::OPTION, array( self::FRONTENDS[1] ) );
		self::notifier()->notify_all();
		$this->assertSame( array( self::FRONTENDS[1] ), array_keys( ( new StatusStore() )->all() ) );

		update_option( FrontendUrls::OPTION, array() );
		$this->sent = array();
		$this->assertSame( array(), self::notifier()->notify_all() );
		$this->assertSame( array(), $this->sent );
		$this->assertSame( array(), ( new StatusStore() )->all() );
	}

	/**
	 * The status option isn't autoloaded, and entries that don't read are left out.
	 */
	public function test_the_status_is_not_autoloaded_and_bad_entries_are_ignored(): void {
		$this->accept();
		self::notifier()->notify_all();

		wp_cache_delete( 'alloptions', 'options' );
		$this->assertArrayNotHasKey( StatusStore::OPTION, wp_load_alloptions() );

		$stored                         = get_option( StatusStore::OPTION );
		$stored['https://bad.example']  = array( 'result' => 'great' );
		$stored['https://late.example'] = array( 'result' => 'ok' );
		$stored[7]                      = array();
		update_option( StatusStore::OPTION, $stored, false );
		$this->assertSame( self::FRONTENDS, array_keys( ( new StatusStore() )->all() ) );

		update_option( StatusStore::OPTION, 'broken', false );
		$this->assertSame( array(), ( new StatusStore() )->all() );
	}

	/**
	 * One frontend can be notified alone; the others' status is left as it was.
	 */
	public function test_one_frontend_is_notified_alone(): void {
		$this->accept();
		self::notifier()->notify_all();
		$this->answer( 401, self::contract_answer( 'future' )['body'] );
		$this->sent = array();

		$result = self::notifier( static fn(): int => 3 )->notify( self::FRONTENDS[1] );

		$this->assertSame( NotifyResult::CLOCK_SKEW, $result->result );
		$this->assertSame( array( self::FRONTENDS[1] . SyncPath::DEFAULT ), array_column( $this->sent, 'url' ) );
		$status = ( new StatusStore() )->all();
		$this->assertTrue( $status[ self::FRONTENDS[0] ]['result']->is_pending() );
		$this->assertSame( NotifyResult::CLOCK_SKEW, $status[ self::FRONTENDS[1] ]['result']->result );
		$this->assertSame( 3, $status[ self::FRONTENDS[1] ]['skipped'] );
	}

	/**
	 * A change to one frontend's entry never puts back an older copy of another's: the row is read
	 * from the database, not from the object cache, and written only if no other request changed
	 * it since.
	 */
	public function test_a_status_change_keeps_what_another_request_wrote(): void {
		global $wpdb;
		$store = new StatusStore();
		$store->put( self::FRONTENDS[0], NotifyResult::pending(), self::NOW, 1, 0, self::id() );
		$this->assertSame( NotifyResult::PENDING, get_option( StatusStore::OPTION )[ self::FRONTENDS[0] ]['result'] ?? null, 'The object cache holds the pending entry.' );

		// Another request records the report, behind this request's object cache.
		$stored                                 = get_option( StatusStore::OPTION );
		$stored[ self::FRONTENDS[0] ]['result'] = NotifyResult::OK;
		$wpdb->update( $wpdb->options, array( 'option_value' => maybe_serialize( $stored ) ), array( 'option_name' => StatusStore::OPTION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Another request's write, which this request's cache doesn't see.

		$store->put( self::FRONTENDS[1], new NotifyResult( NotifyResult::UNREACHABLE ), self::NOW, 1 );

		$this->assertSame( NotifyResult::OK, $store->get( self::FRONTENDS[0] )['result']->result ?? null );
		$this->assertSame( NotifyResult::UNREACHABLE, $store->get( self::FRONTENDS[1] )['result']->result ?? null );
		$this->assertSame( NotifyResult::OK, get_option( StatusStore::OPTION )[ self::FRONTENDS[0] ]['result'] ?? null, 'The cache was cleared.' );
	}

	/**
	 * The plugin notifies every frontend when the change watcher announces a change.
	 */
	public function test_an_announced_change_notifies_every_frontend(): void {
		$this->accept();

		do_action( ChangeWatcher::CHANGED, array( 'redirection_redirect_updated' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- The plugin's own action, by its constant.

		$this->assertSame(
			array_map( static fn( string $frontend ): string => $frontend . SyncPath::DEFAULT, self::FRONTENDS ),
			array_column( $this->sent, 'url' )
		);
	}
}

<?php
/**
 * IndexNow\Sender: the one POST and what each answer does to the rows (SPEC F4).
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus\Tests\IndexNow;

use Performant\IndexingStatus\IndexNow\Key;
use Performant\IndexingStatus\IndexNow\Log;
use Performant\IndexingStatus\IndexNow\Sender;
use Performant\IndexingStatus\Lifecycle;
use Performant\IndexingStatus\Status;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- our own table in tests.

/**
 * Covers IndexNow\Sender.
 */
class SenderTest extends WP_UnitTestCase {

	/**
	 * Requests seen: url, args.
	 *
	 * @var array<int, array{0: string, 1: array<string, mixed>}>
	 */
	private array $requests = array();

	/**
	 * What the fake engine answers: a code, or a WP_Error.
	 *
	 * @var mixed
	 */
	private $answer = 200;

	/**
	 * Body of the answer.
	 *
	 * @var string
	 */
	private string $body = '';

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		Lifecycle::create_tables();
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . Lifecycle::table() );
		$wpdb->query( 'DELETE FROM ' . Lifecycle::log_table() );
		delete_option( Status::STATE_OPTION );
		Key::ensure();
		$this->requests = array();
		$this->answer   = 200;
		$this->body     = '';
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) {
				$this->requests[] = array( $url, $args );
				if ( is_wp_error( $this->answer ) ) {
					return $this->answer;
				}
				return array(
					'response' => array(
						'code'    => $this->answer,
						'message' => '',
					),
					'body'     => $this->body,
					'headers'  => array(),
					'cookies'  => array(),
				);
			},
			10,
			3
		);
	}

	public function tear_down() {
		global $wpdb;
		$wpdb->query( 'ROLLBACK' ); // DROP TABLE commits: undo this test's writes first, or they leak into later tests.
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Lifecycle::table() );
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Lifecycle::log_table() );
		delete_option( Lifecycle::VERSION_OPTION );
		delete_option( Key::OPTION );
		parent::tear_down();
	}

	/**
	 * Insert rows and return them as the sender gets them.
	 *
	 * @param int $n Number of rows.
	 * @return array<int, array<string, mixed>>
	 */
	private function rows( int $n ): array {
		global $wpdb;
		for ( $i = 1; $i <= $n; $i++ ) {
			$wpdb->insert(
				Lifecycle::table(),
				array(
					'url_hash'       => md5( "page-$i" ),
					'url'            => home_url( "/page-$i/" ),
					'modified'       => '2026-01-01 00:00:00',
					'indexnow_state' => 'queued',
				)
			);
		}
		return $wpdb->get_results( 'SELECT * FROM ' . Lifecycle::table() . ' ORDER BY id', ARRAY_A );
	}

	/**
	 * Fresh copies of the rows from the table.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function fresh(): array {
		global $wpdb;
		return $wpdb->get_results( 'SELECT * FROM ' . Lifecycle::table() . ' ORDER BY id', ARRAY_A );
	}

	/**
	 * Number of log entries of the ping kind.
	 */
	private function entries(): int {
		return Log::total();
	}

	public function test_one_post_with_the_body_timeout_and_one_entry(): void {
		$result = Sender::send( $this->rows( 3 ) );
		$this->assertSame( 'sent', $result['outcome'] );
		$this->assertCount( 1, $this->requests );
		list( $url, $args ) = $this->requests[0];
		$this->assertSame( 'https://api.indexnow.org/indexnow', $url );
		$this->assertSame( 'POST', $args['method'] );
		$this->assertSame( 10, $args['timeout'] );
		$body = json_decode( $args['body'], true );
		$this->assertSame( wp_parse_url( home_url(), PHP_URL_HOST ), $body['host'] );
		$this->assertSame( Key::get(), $body['key'] );
		$this->assertSame( Key::location(), $body['keyLocation'] );
		$this->assertCount( 3, $body['urlList'] );
		$entries = Log::entries();
		$this->assertCount( 1, $entries );
		$this->assertSame( 3, $entries[0]['count'] );
		$this->assertSame( $body['urlList'], $entries[0]['urls'] );
	}

	public function test_no_key_sends_nothing(): void {
		delete_option( Key::OPTION );
		$result = Sender::send( $this->rows( 1 ) );
		$this->assertSame( 'no_key', $result['outcome'] );
		$this->assertCount( 0, $this->requests );
	}

	/**
	 * Each answer with its expected row state, detail and log text.
	 *
	 * @return array<string, array{0: mixed, 1: string, 2: string, 3: string, 4: string}>
	 */
	public function answers(): array {
		return array(
			'200'     => array( 200, '', 'sent', '', 'Sent' ),
			'202'     => array( 202, '', 'sent', 'Sent; the engines are still verifying the key', 'Sent; the engines are still verifying the key' ),
			'400'     => array( 400, 'Bad things', 'failed', 'Failed: 400 Bad things', 'Failed: 400 Bad things' ),
			'403'     => array( 403, '', 'failed', 'KEY', 'The key file could not be read at KEY' ),
			'422'     => array( 422, '', 'failed', Log::TEXT_422, Log::TEXT_422 ),
			'429'     => array( 429, '', 'waiting', 'Waiting: 429', 'Waiting: 429' ),
			'500'     => array( 500, '', 'waiting', 'Waiting: 500', 'Waiting: 500' ),
			'timeout' => array( 'timeout', '', 'waiting', 'Waiting: timed out', 'Waiting: timed out' ),
		);
	}

	/**
	 * Each line of the F4 response table.
	 *
	 * @dataProvider answers
	 *
	 * @param mixed  $answer  Code or 'timeout'.
	 * @param string $body    Response body.
	 * @param string $state   Expected row state.
	 * @param string $detail  Expected detail ('KEY' = key address).
	 * @param string $text    Expected log text.
	 */
	public function test_each_answer( $answer, string $body, string $state, string $detail, string $text ): void {
		$this->answer = 'timeout' === $answer ? new \WP_Error( 'http_request_failed', 'timed out' ) : $answer;
		$this->body   = $body;
		$detail       = str_replace( 'KEY', (string) Key::location(), $detail );
		$text         = str_replace( 'KEY', (string) Key::location(), $text );
		Sender::send( $this->rows( 1 ) );
		$row = $this->fresh()[0];
		$this->assertSame( $state, $row['indexnow_state'] );
		$this->assertSame( 'timeout' === $answer ? null : (string) $answer, $row['indexnow_code'] );
		$this->assertSame( '' === $detail ? null : $detail, $row['indexnow_detail'] );
		$entries = Log::entries();
		$this->assertCount( 1, $entries );
		$this->assertSame( $text, $entries[0]['text'] );
	}

	public function test_500_walks_the_backoff_then_fails(): void {
		$this->answer = 500;
		$this->rows( 1 );
		$expect = array( 600, 3600, 21600 );
		global $wpdb;
		foreach ( $expect as $i => $seconds ) {
			$before = time();
			Sender::send( $this->fresh() );
			$row = $this->fresh()[0];
			$this->assertSame( 'waiting', $row['indexnow_state'] );
			$this->assertSame( (string) ( $i + 1 ), $row['indexnow_attempts'] );
			$this->assertEqualsWithDelta( $before + $seconds, strtotime( $row['indexnow_next_try'] . ' UTC' ), 5 );
			$wpdb->query( 'UPDATE ' . Lifecycle::table() . " SET indexnow_next_try = '2000-01-01 00:00:00'" );
		}
		Sender::send( $this->fresh() );
		$this->assertSame( 'failed', $this->fresh()[0]['indexnow_state'] );
		$this->assertCount( 4, $this->requests, 'One request per send: C7 retries nothing.' );
		$this->assertSame( 4, $this->entries() );
	}

	public function test_429_then_200(): void {
		$this->answer = 429;
		$this->rows( 1 );
		Sender::send( $this->fresh() );
		$this->assertSame( 'waiting', $this->fresh()[0]['indexnow_state'] );
		$this->answer = 200;
		Sender::send( $this->fresh() );
		$row = $this->fresh()[0];
		$this->assertSame( 'sent', $row['indexnow_state'] );
		$this->assertSame( '0', $row['indexnow_attempts'] );
		$this->assertNull( $row['indexnow_detail'] );
		$this->assertSame( 2, $this->entries() );
	}

	public function test_403_sets_the_state_and_a_later_200_clears_it(): void {
		$this->answer = 403;
		$this->rows( 1 );
		Sender::send( $this->fresh() );
		$state = Status::state();
		$this->assertSame( Key::location(), $state['indexnow_403'] );
		$this->assertSame( 403, $state['last_ping_code'] );
		$this->answer = 200;
		Sender::send( $this->fresh() );
		$state = Status::state();
		$this->assertNull( $state['indexnow_403'] );
		$this->assertSame( 200, $state['last_ping_code'] );
	}

	/**
	 * A post URL with non-ASCII characters is stored and sent percent-encoded, as WordPress returns it (SPEC §12).
	 */
	public function test_a_non_ascii_url_is_sent_percent_encoded(): void {
		$this->set_permalink_structure( '/%postname%/' );
		$id  = self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'post_name'   => '日本語-ページ',
			)
		);
		$url = get_permalink( $id );
		$this->assertStringContainsString( '%', $url, 'WordPress percent-encodes the slug.' );
		$this->assertDoesNotMatchRegularExpression( '/[^\x20-\x7e]/', $url );

		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . Lifecycle::table() );
		$wpdb->insert(
			Lifecycle::table(),
			array(
				'url_hash'       => md5( $url ),
				'url'            => $url,
				'modified'       => '2026-01-01 00:00:00',
				'indexnow_state' => 'queued',
			)
		);
		$this->assertSame( $url, $this->fresh()[0]['url'] );
		Sender::send( $this->fresh() );
		$body = json_decode( $this->requests[0][1]['body'], true );
		$this->assertSame( array( $url ), $body['urlList'] );
	}

	/**
	 * An `http` home URL is sent as `http`: the host is the bare host and the URL and key location keep the scheme (SPEC §12).
	 */
	public function test_an_http_home_url_is_sent_as_http(): void {
		update_option( 'home', 'http://example.org' );
		update_option( 'siteurl', 'http://example.org' );
		$result = Sender::send( $this->rows( 1 ) );
		$this->assertSame( 'sent', $result['outcome'] );
		$this->assertCount( 1, $this->requests );
		$body = json_decode( $this->requests[0][1]['body'], true );
		$this->assertSame( 'example.org', $body['host'] );
		$this->assertCount( 1, $body['urlList'] );
		$this->assertStringStartsWith( 'http://', $body['urlList'][0] );
		$this->assertStringStartsWith( 'http://', $body['keyLocation'] );
	}
}

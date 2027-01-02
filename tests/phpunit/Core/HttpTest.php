<?php
/**
 * Safe HTTP (CORE C7): one logged call per request, retries, no secrets in the log.
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus\Tests\Core;

use Performant\IndexingStatus\Core\Events;
use Performant\IndexingStatus\Core\Http;
use Performant\IndexingStatus\Lifecycle;
use WP_Error;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders -- our own table in tests.

/**
 * Covers Core\Http.
 */
class HttpTest extends WP_UnitTestCase {

	/**
	 * Recorded transport calls: [ url, args ].
	 *
	 * @var array
	 */
	private array $calls = array();

	/**
	 * Queued answers, one per transport call: an array (a response) or a WP_Error.
	 *
	 * @var array
	 */
	private array $answers = array();

	/**
	 * Backoff waits requested, in seconds.
	 *
	 * @var int[]
	 */
	private array $pauses = array();

	public function set_up() {
		parent::set_up();
		// Real tables, not the suite's temporary ones.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Lifecycle::log_table() );
		Lifecycle::create_tables();

		$this->calls   = array();
		$this->answers = array();
		$this->pauses  = array();
		Http::$pause   = function ( int $seconds ): void {
			$this->pauses[] = $seconds;
		};
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) {
				$this->calls[] = array( $url, $args );
				$answer        = array_shift( $this->answers );
				return $answer ?? self::answer( 200 );
			},
			10,
			3
		);
	}

	public function tear_down() {
		Http::$pause = null;
		remove_all_filters( 'pre_http_request' );
		global $wpdb;
		$wpdb->query( 'ROLLBACK' ); // DROP TABLE commits: undo this test's writes first, or they leak into later tests.
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Lifecycle::log_table() );
		parent::tear_down();
	}

	private static function answer( int $code, string $body = '' ): array {
		return array(
			'headers'  => array(),
			'body'     => $body,
			'response' => array(
				'code'    => $code,
				'message' => '',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	public function test_post_json_sends_the_body_as_json_with_safe_defaults() {
		$this->answers[] = self::answer( 200, 'accepted' );

		$args   = array(
			'kind' => 'indexnow',
		);
		$result = Http::post_json( 'https://api.indexnow.org/indexnow', array( 'host' => 'example.org' ), $args );

		$this->assertCount( 1, $this->calls );
		list( $url, $args ) = $this->calls[0];
		$this->assertSame( 'https://api.indexnow.org/indexnow', $url );
		$this->assertSame( 'POST', $args['method'] );
		$this->assertSame( '{"host":"example.org"}', $args['body'] );
		$this->assertSame( 'application/json; charset=utf-8', $args['headers']['Content-Type'] );
		$this->assertSame( 0, $args['redirection'] );
		$this->assertSame( 10, $args['timeout'] );
		$this->assertSame( 200, $result['code'] );
		$this->assertSame( 'accepted', $result['body'] );
		$this->assertNull( $result['error'] );
	}

	public function test_a_success_writes_one_ok_entry_without_path_query_or_body() {
		$this->answers[] = self::answer( 200, 'secret-response-body' );

		$result = Http::request(
			'POST',
			'https://api.indexnow.org/some/secret/path?key=abc123',
			array(
				'kind'    => 'indexnow',
				'body'    => '{"key":"abc123"}',
				'headers' => array( 'X-Token' => 'hidden' ),
			)
		);

		$rows = Events::recent( 'indexnow' );
		$this->assertCount( 1, $rows );
		$this->assertSame( $result['event_id'], $rows[0]['id'] );
		$this->assertSame( 'ok', $rows[0]['result'] );
		$this->assertSame( 200, $rows[0]['code'] );
		$this->assertSame( 'api.indexnow.org', $rows[0]['data']['host'] );
		$this->assertArrayHasKey( 'ms', $rows[0]['data'] );
		$this->assertSame( 1, $rows[0]['data']['attempts'] );
		$stored = wp_json_encode( $rows[0] );
		foreach ( array( '/some/secret/path', 'abc123', 'hidden', 'secret-response-body', 'X-Token' ) as $secret ) {
			$this->assertStringNotContainsString( $secret, $stored );
		}
	}

	public function test_without_retries_a_500_is_one_request_and_one_failed_entry() {
		$this->answers[] = self::answer( 500 );

		$result = Http::request( 'GET', 'https://example.org/check', array( 'kind' => 'check' ) );

		$this->assertCount( 1, $this->calls );
		$this->assertSame( array(), $this->pauses );
		$this->assertSame( 500, $result['code'] );
		$rows = Events::recent( 'check' );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'failed', $rows[0]['result'] );
		$this->assertSame( 500, $rows[0]['code'] );
	}

	public function test_retries_back_off_one_then_two_seconds_and_log_once() {
		$this->answers = array( self::answer( 503 ), self::answer( 503 ), self::answer( 200 ) );

		$args   = array(
			'kind'    => 'check',
			'retries' => 2,
		);
		$result = Http::request( 'GET', 'https://example.org/check', $args );

		$this->assertCount( 3, $this->calls );
		$this->assertSame( array( 1, 2 ), $this->pauses );
		$this->assertSame( 200, $result['code'] );
		$rows = Events::recent( 'check' );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'ok', $rows[0]['result'] );
		$this->assertSame( 3, $rows[0]['data']['attempts'] );
	}

	public function test_a_404_is_not_retried() {
		$this->answers[] = self::answer( 404 );

		$args = array(
			'kind'    => 'check',
			'retries' => 2,
		);
		Http::request( 'GET', 'https://example.org/missing', $args );

		$this->assertCount( 1, $this->calls );
		$this->assertSame( array(), $this->pauses );
	}

	public function test_a_transport_error_returns_null_code_and_one_failed_entry() {
		$this->answers[] = new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );

		$result = Http::request( 'GET', 'https://example.org/slow', array( 'kind' => 'check' ) );

		$this->assertNull( $result['code'] );
		$this->assertSame( 'cURL error 28: Operation timed out', $result['error'] );
		$rows = Events::recent( 'check' );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'failed', $rows[0]['result'] );
		$this->assertNull( $rows[0]['code'] );
	}

	public function test_a_custom_message_replaces_the_default_line() {
		$this->answers[] = self::answer( 200 );

		$args = array(
			'kind'    => 'check',
			'message' => 'Checked the home page',
		);
		Http::request( 'GET', 'https://example.org/check', $args );

		$this->assertSame( 'Checked the home page', Events::recent( 'check' )[0]['message'] );
	}

	public function test_a_private_address_is_refused_by_the_safe_wrapper() {
		// No stubbed answer: the wrapper's own check must refuse the address, not a fake reply.
		remove_all_filters( 'pre_http_request' );
		$result = Http::request( 'GET', 'http://127.0.0.1/private', array( 'kind' => 'check' ) );

		$this->assertNull( $result['code'] );
		$this->assertNotNull( $result['error'] );
		$rows = Events::recent( 'check' );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'failed', $rows[0]['result'] );
	}
}

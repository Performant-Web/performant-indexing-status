<?php
/**
 * The local check job (SPEC F2).
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus\Tests\Jobs;

use Performant\IndexingStatus\Core\Events;
use Performant\IndexingStatus\Core\Jobs;
use Performant\IndexingStatus\Jobs\LocalCheckJob;
use Performant\IndexingStatus\Lifecycle;
use Performant\IndexingStatus\Status;
use Performant\IndexingStatus\Urls;
use WP_Error;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- our own table in tests.

/**
 * Covers Jobs\LocalCheckJob.
 */
class LocalCheckJobTest extends WP_UnitTestCase {

	/**
	 * Answers by URL; a missing URL gets 200 plain.
	 *
	 * @var array
	 */
	private array $answers = array();

	/**
	 * Requested URLs.
	 *
	 * @var string[]
	 */
	private array $calls = array();

	public function set_up(): void {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		Lifecycle::create_tables();
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . Lifecycle::table() );
		$wpdb->query( 'DELETE FROM ' . Lifecycle::log_table() );
		delete_option( Status::STATE_OPTION );
		delete_option( Jobs::OPTION . 'local_check' );
		delete_transient( 'perfindex_robots' );
		LocalCheckJob::$interval = 0.0;
		$this->answers           = array();
		$this->calls             = array();
		Jobs::register(
			'local_check',
			array(
				'callback'   => array( LocalCheckJob::class, 'batch' ),
				'time_limit' => 20,
			)
		);
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) {
				$this->calls[] = $url;
				$answer        = $this->answers[ $url ] ?? self::answer( 200, '<html><head></head></html>' );
				return $answer;
			},
			10,
			3
		);
	}

	public function tear_down(): void {
		global $wpdb;
		$wpdb->query( 'ROLLBACK' ); // DROP TABLE commits: undo this test's writes first, or they leak into later tests.
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Lifecycle::table() );
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Lifecycle::log_table() );
		delete_option( Lifecycle::VERSION_OPTION );
		LocalCheckJob::$interval = 1.0;
		parent::tear_down();
	}

	/**
	 * A canned response, or an error.
	 *
	 * @param int    $code    Status.
	 * @param string $body    Body.
	 * @param array  $headers Headers.
	 */
	private static function answer( int $code, string $body = '', array $headers = array() ): array {
		return array(
			'headers'  => $headers,
			'body'     => $body,
			'response' => array(
				'code'    => $code,
				'message' => '',
			),
			'cookies'  => array(),
		);
	}

	/**
	 * Add a row for /p<n>/.
	 *
	 * @param int   $n      Number.
	 * @param array $fields Extra columns.
	 */
	private function row( int $n, array $fields = array() ): int {
		return Urls::insert(
			array_merge(
				array(
					'url'         => home_url( "/p{$n}/" ),
					'object_type' => 'other',
				),
				$fields
			)
		);
	}

	private function run_job(): int {
		Jobs::start( 'local_check' );
		$n = 0;
		while ( Jobs::run_batch( 'local_check' ) && $n < 50 ) {
			++$n;
		}
		return $n + 1;
	}

	private function stored( int $id ): array {
		return Urls::find( $id );
	}

	public function test_each_answer_is_stored(): void {
		$ids = array();
		foreach ( array( 1, 2, 3, 4, 5 ) as $n ) {
			$ids[ $n ] = $this->row( $n );
		}
		$this->answers[ home_url( '/p2/' ) ] = self::answer( 200, '<html><head><meta name="robots" content="noindex"></head></html>' );
		$this->answers[ home_url( '/p3/' ) ] = self::answer( 301, '', array( 'Location' => home_url( '/new/' ) ) );
		$this->answers[ home_url( '/p4/' ) ] = self::answer( 404 );
		$this->answers[ home_url( '/p5/' ) ] = new WP_Error( 'x', 'Connection refused' );
		$post                                = self::factory()->post->create( array( 'post_password' => 'secret' ) );
		$pw                                  = $this->row( 6, array( 'object_type' => 'post', 'object_id' => $post ) ); // phpcs:ignore
		$fired                               = array();
		add_action(
			'perfindex_url_checked',
			function ( $id, $kind ) use ( &$fired ) {
				$fired[] = array( $id, $kind );
			},
			10,
			2
		);

		$this->run_job();

		$expect = array(
			1 => array( 'indexable', '' ),
			2 => array( 'noindex', 'meta' ),
			3 => array( 'redirect', home_url( '/new/' ) ),
			4 => array( 'error', '404' ),
			5 => array( 'failed', 'Connection refused' ),
		);
		foreach ( $expect as $n => $want ) {
			$row = $this->stored( $ids[ $n ] );
			$this->assertSame( $want[0], $row['local_status'] );
			$this->assertSame( $want[1], $row['local_detail'] );
			$this->assertNotEmpty( $row['local_checked'] );
			$this->assertSame( '0', (string) $row['recheck'] );
		}
		$this->assertSame( 'password', $this->stored( $pw )['local_status'] );
		$this->assertNotContains( home_url( '/p6/' ), $this->calls );
		$mine = array_filter( $fired, static fn( $f ) => in_array( $f[0], array_merge( $ids, array( $pw ) ), true ) );
		$this->assertCount( 6, $mine );
		$this->assertSame( array( 'local' ), array_values( array_unique( array_column( $fired, 1 ) ) ) );
	}

	public function test_run_batches_summary_and_state(): void {
		for ( $n = 1; $n <= 25; $n++ ) {
			$this->row( $n );
		}
		$this->answers[ home_url( '/p3/' ) ] = new WP_Error( 'x', 'Timed out' );
		$this->assertSame( 3, $this->run_job() );
		$this->assertSame( 25, Jobs::status( 'local_check' )['progress']['done'] );

		$summary = Events::recent( 'check' );
		$this->assertCount( 1, $summary );
		$this->assertSame( 'Checked 25 pages: 24 can be indexed, 0 can\'t, 1 could not be checked', $summary[0]['message'] );
		$this->assertCount( 1, Events::recent( 'check_row' ) );
		$state = Status::state();
		$this->assertNotEmpty( $state['last_check'] );
		$this->assertNull( $state['self_unreachable'] );
	}

	public function test_the_summary_count_equals_the_rows_checked_in_the_table(): void {
		global $wpdb;
		for ( $n = 1; $n <= 12; $n++ ) {
			$this->row( $n );
		}
		$this->run_job();
		// The second source is the table itself, not the job's counter.
		$checked = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Lifecycle::table() . ' WHERE local_checked IS NOT NULL AND gone = 0' );
		$this->assertSame( 12, $checked );
		$summary = Events::recent( 'check' );
		$this->assertCount( 1, $summary );
		$this->assertStringStartsWith( sprintf( 'Checked %d pages: ', $checked ), $summary[0]['message'] );
	}

	public function test_unreachable_site_sets_and_clears_the_state(): void {
		$this->row( 1 );
		$this->row( 2 );
		add_filter(
			'pre_http_request',
			static function () {
				return new WP_Error( 'http_request_failed', 'cURL error 7' );
			},
			20
		);
		$this->run_job();
		$this->assertSame( 'failed', $this->stored( Urls::find_by_hash( Urls::hash( home_url( '/p1/' ) ) )['id'] )['local_status'] );
		$this->assertSame( 'cURL error 7', Status::state()['self_unreachable'] );

		remove_all_filters( 'pre_http_request' );
		add_filter( 'pre_http_request', fn() => self::answer( 200, '<html></html>' ) );
		delete_transient( 'perfindex_robots' );
		$this->run_job();
		$this->assertNull( Status::state()['self_unreachable'] );
	}

	public function test_robots_5xx_fails_rows_without_self_unreachable(): void {
		$this->row( 1 );
		$this->row( 2 );
		$this->answers[ untrailingslashit( home_url() ) . '/robots.txt' ] = self::answer( 500 );
		$this->run_job();
		$row = $this->stored( Urls::find_by_hash( Urls::hash( home_url( '/p1/' ) ) )['id'] );
		$this->assertSame( 'failed', $row['local_status'] );
		$this->assertStringStartsWith( 'robots.txt: ', $row['local_detail'] );
		$this->assertNull( Status::state()['self_unreachable'] );
	}

	public function test_drain_batch_takes_ten_queued_first(): void {
		$ids = array();
		for ( $n = 1; $n <= 12; $n++ ) {
			$ids[ $n ] = $this->row( $n, array( 'recheck' => 1 ) );
		}
		Urls::update( $ids[11], array( 'indexnow_state' => 'queued', 'indexnow_queued' => '2026-01-02 00:00:00' ) ); // phpcs:ignore
		Urls::update( $ids[12], array( 'indexnow_state' => 'queued', 'indexnow_queued' => '2026-01-01 00:00:00' ) ); // phpcs:ignore

		$this->assertSame( 10, LocalCheckJob::drain_batch() );
		$this->assertSame( 'indexable', $this->stored( $ids[12] )['local_status'] );
		$this->assertSame( 'indexable', $this->stored( $ids[11] )['local_status'] );
		$this->assertSame( 'indexable', $this->stored( $ids[8] )['local_status'] );
		$this->assertSame( 'new', $this->stored( $ids[9] )['local_status'] );
		$this->assertSame( 'new', $this->stored( $ids[10] )['local_status'] );
		$this->assertSame( array(), Events::recent( 'check' ) );
		$this->assertArrayNotHasKey( 'last_check', Status::state() );
	}

	public function test_drain_batch_with_nothing_flagged_is_one_query(): void {
		$this->row( 1 );
		global $wpdb;
		$before = $wpdb->num_queries;
		$this->assertSame( 0, LocalCheckJob::drain_batch() );
		$this->assertSame( 1, $wpdb->num_queries - $before );
	}

	public function test_cancel_keeps_finished_rows(): void {
		$ids = array();
		for ( $n = 1; $n <= 25; $n++ ) {
			$ids[ $n ] = $this->row( $n );
		}
		Jobs::start( 'local_check' );
		Jobs::run_batch( 'local_check' );
		Jobs::cancel( 'local_check' );
		$this->assertFalse( Jobs::run_batch( 'local_check' ) );
		$this->assertSame( 'indexable', $this->stored( $ids[10] )['local_status'] );
		$this->assertSame( 'new', $this->stored( $ids[11] )['local_status'] );
		$this->assertArrayNotHasKey( 'last_check', Status::state() );
	}

	/**
	 * Set the running batch's deadline to now, so time_left() is 0 from here (no sleep).
	 */
	private static function expire_batch(): void {
		$deadlines = perfindex_accessible( new \ReflectionProperty( Jobs::class, 'deadlines' ) );
		$deadlines->setValue( null, array( 'local_check' => 0.0 ) );
	}

	public function test_time_limit_in_a_short_last_batch_does_not_end_the_run(): void {
		$ids = array();
		for ( $n = 1; $n <= 7; $n++ ) {
			$ids[ $n ] = $this->row( $n );
		}
		$checked = 0;
		$expire  = function () use ( &$checked ) {
			if ( 3 === ++$checked ) {
				self::expire_batch();
			}
		};
		add_action( 'perfindex_url_checked', $expire );
		Jobs::start( 'local_check' );

		$this->assertTrue( Jobs::run_batch( 'local_check' ), 'The cut batch is not the last.' );
		$this->assertSame( $ids[3], (int) Jobs::state( 'local_check' )['cursor'] );
		$this->assertSame( 'indexable', $this->stored( $ids[3] )['local_status'] );
		$this->assertSame( 'new', $this->stored( $ids[4] )['local_status'] );
		$this->assertSame( array(), Events::recent( 'check' ) );
		$this->assertArrayNotHasKey( 'last_check', Status::state() );

		remove_action( 'perfindex_url_checked', $expire );
		$this->assertFalse( Jobs::run_batch( 'local_check' ) );
		foreach ( $ids as $id ) {
			$this->assertSame( 'indexable', $this->stored( $id )['local_status'] );
		}
		$summary = Events::recent( 'check' );
		$this->assertCount( 1, $summary );
		$this->assertStringStartsWith( 'Checked 7 pages', $summary[0]['message'] );
		$this->assertNotEmpty( Status::state()['last_check'] );
	}

	public function test_a_batch_with_no_time_left_checks_nothing_and_is_not_finished(): void {
		$id = $this->row( 1 );
		Jobs::start( 'local_check' );
		$result = LocalCheckJob::batch( array() ); // No batch running: time_left() is 0.
		$this->assertFalse( $result['done'] );
		$this->assertSame( 0, $result['state']['done'] );
		$this->assertSame( 'new', $this->stored( $id )['local_status'] );
		$this->assertSame( array(), Events::recent( 'check' ) );
	}
}

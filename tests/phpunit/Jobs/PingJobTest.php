<?php
/**
 * Jobs\PingJob: the drain's ping step, which rows go, which wait and which are skipped (SPEC F4).
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus\Tests\Jobs;

use Performant\IndexingStatus\IndexNow\Key;
use Performant\IndexingStatus\IndexNow\Sender;
use Performant\IndexingStatus\Jobs\Drain;
use Performant\IndexingStatus\Jobs\LocalCheckJob;
use Performant\IndexingStatus\Jobs\PingJob;
use Performant\IndexingStatus\Lifecycle;
use Performant\IndexingStatus\Status;
use Performant\IndexingStatus\Urls;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- our own table in tests.

/**
 * Covers Jobs\PingJob, through the drain where the criterion is about runs.
 */
class PingJobTest extends WP_UnitTestCase {

	/**
	 * The URL lists of the POSTs to IndexNow, in order.
	 *
	 * @var array<int, string[]>
	 */
	private array $posts = array();

	/**
	 * What IndexNow answers.
	 *
	 * @var int
	 */
	private int $answer = 200;

	public function set_up(): void {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		Lifecycle::create_tables();
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . Lifecycle::table() );
		$wpdb->query( 'DELETE FROM ' . Lifecycle::log_table() );
		delete_option( Status::STATE_OPTION );
		delete_transient( 'perfindex_robots' );
		update_option( 'blog_public', '1' );
		update_option( Key::SWITCH_OPTION, 1 );
		Key::ensure();
		LocalCheckJob::$interval = 0.0;
		$this->posts             = array();
		$this->answer            = 200;
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) {
				$code = 200;
				$body = '<html><head></head><body>Hello</body></html>';
				if ( Sender::ENDPOINT === $url ) {
					$this->posts[] = (array) json_decode( (string) $args['body'], true )['urlList'];
					$code          = $this->answer;
					$body          = '';
				}
				return array(
					'headers'  => array(),
					'body'     => $body,
					'response' => array(
						'code'    => $code,
						'message' => '',
					),
					'cookies'  => array(),
				);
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
		delete_option( Key::SWITCH_OPTION );
		delete_option( Key::OPTION );
		LocalCheckJob::$interval = 1.0;
		parent::tear_down();
	}

	/**
	 * Add a queued row for /p<n>/.
	 *
	 * @param int                  $n      Number.
	 * @param array<string, mixed> $fields Extra columns.
	 */
	private function row( int $n, array $fields = array() ): int {
		return Urls::insert(
			array_merge(
				array(
					'url'             => home_url( "/p{$n}/" ),
					'object_type'     => 'other',
					'local_status'    => 'indexable',
					'local_checked'   => '2026-01-01 00:00:00',
					'indexnow_state'  => 'queued',
					'indexnow_queued' => '2026-01-01 00:00:00',
				),
				$fields
			)
		);
	}

	/**
	 * Every URL sent so far.
	 *
	 * @return string[]
	 */
	private function sent_urls(): array {
		return array_merge( array(), ...$this->posts );
	}

	/**
	 * Move a row's last send back in time.
	 *
	 * @param int $id      Row id.
	 * @param int $seconds How far back.
	 */
	private function sent_ago( int $id, int $seconds ): void {
		Urls::update( $id, array( 'indexnow_sent' => gmdate( 'Y-m-d H:i:s', time() - $seconds ) ) );
	}

	public function test_a_published_indexable_post_is_sent_once_by_one_drain_run(): void {
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$url     = get_permalink( $post_id );

		Drain::run();

		$this->assertCount( 1, $this->posts );
		$this->assertContains( $url, $this->posts[0] );
		$row = Urls::find_by_object( 'post', $post_id );
		$this->assertSame( 'indexable', $row['local_status'] );
		$this->assertSame( 'sent', $row['indexnow_state'] );
		$this->assertNotNull( $row['indexnow_sent'] );
	}

	/**
	 * Local statuses that must never be sent.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public function blocked_provider(): array {
		return array(
			'password'  => array( 'password', 'Not sent: Password protected' ),
			'failed'    => array( 'failed', 'Not sent: Could not check' ),
			'redirect'  => array( 'redirect', 'Not sent: Redirects' ),
			'error'     => array( 'error', 'Not sent: Error' ),
			'robots'    => array( 'robots', 'Not sent: Blocked by robots.txt' ),
			'noindex'   => array( 'noindex', 'Not sent: Noindex' ),
			'canonical' => array( 'canonical', 'Not sent: Canonical points elsewhere' ),
		);
	}

	/**
	 * A checked row that can't be indexed is skipped with its reason, and never sent.
	 *
	 * @dataProvider blocked_provider
	 *
	 * @param string $status The local status.
	 * @param string $detail The expected detail.
	 */
	public function test_a_row_that_cant_be_indexed_is_skipped_and_not_sent( string $status, string $detail ): void {
		$id = $this->row( 1, array( 'local_status' => $status ) );

		$this->assertSame( 0, PingJob::batch() );

		$this->assertSame( array(), $this->posts );
		$row = Urls::find( $id );
		$this->assertSame( 'skipped', $row['indexnow_state'] );
		$this->assertSame( $detail, $row['indexnow_detail'] );
	}

	public function test_a_row_never_checked_or_flagged_for_a_check_is_left_queued(): void {
		$new     = $this->row(
			1,
			array(
				'local_status'  => 'new',
				'local_checked' => null,
			)
		);
		$flagged = $this->row( 2, array( 'recheck' => 1 ) );
		$this->row( 3 );

		// The indexable row is sent, so the run really ran; the other two stay queued.
		$this->assertSame( 1, PingJob::batch() );

		$this->assertSame( array( array( home_url( '/p3/' ) ) ), $this->posts );
		$this->assertSame( 'queued', Urls::find( $new )['indexnow_state'] );
		$this->assertSame( 'queued', Urls::find( $flagged )['indexnow_state'] );
	}

	public function test_nothing_is_sent_or_read_while_indexnow_is_off(): void {
		$this->row( 1 );
		update_option( Key::SWITCH_OPTION, 0 );
		$queries = 0;
		add_filter(
			'query',
			static function ( $sql ) use ( &$queries ) {
				if ( str_contains( $sql, Lifecycle::table() ) ) {
					++$queries;
				}
				return $sql;
			}
		);

		$this->assertSame( 0, PingJob::batch() );

		$this->assertSame( 0, $queries );
		$this->assertSame( array(), $this->posts );

		// The same row is sent once IndexNow is back on, so the run above was not a no-op.
		update_option( Key::SWITCH_OPTION, 1 );
		$this->assertSame( 1, PingJob::batch() );
	}

	public function test_a_post_saved_five_times_is_sent_once_over_three_runs(): void {
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		for ( $i = 1; $i <= 4; $i++ ) {
			wp_update_post(
				array(
					'ID'           => $post_id,
					'post_content' => "Edit {$i}",
				)
			);
		}
		$url = get_permalink( $post_id );

		Drain::run();
		Drain::run();
		Drain::run();

		$this->assertSame( array( $url ), array_values( array_filter( $this->sent_urls(), static fn( $u ) => $u === $url ) ) );
	}

	public function test_a_row_sent_less_than_ten_minutes_ago_waits_for_the_ten_minutes(): void {
		$id = $this->row( 1 );
		$this->sent_ago( $id, 120 );

		$this->assertSame( 0, PingJob::batch() );
		$this->assertSame( array(), $this->posts );
		$this->assertSame( 'queued', Urls::find( $id )['indexnow_state'] );

		$this->sent_ago( $id, 601 );

		$this->assertSame( 1, PingJob::batch() );
		$this->assertSame( array( array( home_url( '/p1/' ) ) ), $this->posts );
	}

	/**
	 * Answers after which a removal ping is final.
	 *
	 * @return array<string, array{0: int}>
	 */
	public function final_answer_provider(): array {
		return array(
			'200' => array( 200 ),
			'422' => array( 422 ),
		);
	}

	/**
	 * A sent post that is trashed is sent once more, then its row goes.
	 *
	 * @dataProvider final_answer_provider
	 *
	 * @param int $code IndexNow's answer.
	 */
	public function test_a_trashed_sent_post_gets_its_removal_ping_then_its_row_goes( int $code ): void {
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$url     = get_permalink( $post_id );
		Drain::run();
		$id = (int) Urls::find_by_object( 'post', $post_id )['id'];
		$this->sent_ago( $id, 3600 );
		$this->answer = $code;

		wp_trash_post( $post_id );
		Drain::run();

		$this->assertCount( 2, $this->posts );
		$this->assertContains( $url, $this->posts[1] );
		$this->assertNull( Urls::find( $id ) );
	}

	public function test_a_removal_ping_answered_500_stays_until_the_third_retry_fails(): void {
		$id           = $this->row(
			1,
			array(
				'gone'          => 1,
				'indexnow_sent' => '2026-01-01 00:00:00',
			)
		);
		$this->answer = 500;

		for ( $try = 1; $try <= 3; $try++ ) {
			PingJob::batch();
			$this->assertSame( 'waiting', Urls::find( $id )['indexnow_state'] );
			// A failed send must not move the 10-minute hold, or the retry would wait for it.
			$this->assertSame( '2026-01-01 00:00:00', Urls::find( $id )['indexnow_sent'] );
			Urls::update( $id, array( 'indexnow_next_try' => gmdate( 'Y-m-d H:i:s', time() - 1 ) ) );
		}
		PingJob::batch();

		$this->assertCount( 4, $this->posts );
		$this->assertNull( Urls::find( $id ) );
	}

	public function test_one_run_sends_the_hundred_oldest_and_the_next_the_rest(): void {
		for ( $n = 1; $n <= 150; $n++ ) {
			// Row 150 was queued first, row 1 last.
			$this->row( $n, array( 'indexnow_queued' => gmdate( 'Y-m-d H:i:s', 1700000000 - $n ) ) );
		}

		$this->assertSame( 100, PingJob::batch() );
		$first = $this->posts[0];
		$this->assertCount( 100, $first );
		$this->assertContains( home_url( '/p150/' ), $first );
		$this->assertContains( home_url( '/p51/' ), $first );
		$this->assertNotContains( home_url( '/p50/' ), $first );

		$this->assertSame( 50, PingJob::batch() );
		$this->assertCount( 50, $this->posts[1] );
		$this->assertContains( home_url( '/p1/' ), $this->posts[1] );
	}

	public function test_a_gone_row_never_sent_is_not_sent(): void {
		$id = $this->row( 1, array( 'gone' => 1 ) );
		$this->row( 2 );

		$this->assertSame( 1, PingJob::batch() );

		$this->assertSame( array( array( home_url( '/p2/' ) ) ), $this->posts );
		$this->assertSame( 'queued', Urls::find( $id )['indexnow_state'] );
	}

	public function test_nothing_included_makes_no_request(): void {
		$this->row( 1, array( 'local_status' => 'noindex' ) );
		$this->row( 2 );

		PingJob::batch();
		PingJob::batch();

		// Only the indexable row makes a request; the second run has nothing to send.
		$this->assertCount( 1, $this->posts );
		$this->assertSame( array( home_url( '/p2/' ) ), $this->posts[0] );
	}

	/**
	 * F11 and Must never 3: a queued month row is sent only when its check says indexable.
	 */
	public function test_a_queued_month_row_is_sent_when_indexable_and_skipped_when_noindex(): void {
		$month = fn( int $n, string $status ) => $this->row(
			$n,
			array(
				'url'            => home_url( "/2026/{$n}/" ),
				'object_type'    => 'archive',
				'object_subtype' => 'month',
				'object_id'      => 202600 + $n,
				'local_status'   => $status,
			)
		);
		$ok    = $month( 1, 'indexable' );
		$no    = $month( 2, 'noindex' );

		PingJob::batch();

		$this->assertSame( array( home_url( '/2026/1/' ) ), $this->sent_urls() );
		$this->assertSame( 'sent', Urls::find( $ok )['indexnow_state'] );
		$this->assertSame( 'skipped', Urls::find( $no )['indexnow_state'] );
		$this->assertSame( 'Not sent: Noindex', Urls::find( $no )['indexnow_detail'] );
	}
}

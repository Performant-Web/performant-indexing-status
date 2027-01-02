<?php
/**
 * IndexNow\Queue: which writes queue a row, the entry points for the routes, and stop (SPEC F4).
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus\Tests\IndexNow;

use Performant\IndexingStatus\IndexNow\Queue;
use Performant\IndexingStatus\Core\Jobs;
use Performant\IndexingStatus\Jobs\InventoryJob;
use Performant\IndexingStatus\Lifecycle;
use Performant\IndexingStatus\Status;
use Performant\IndexingStatus\Urls;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- our own table in tests.

/**
 * Covers IndexNow\Queue and the queueing in Urls.
 */
class QueueTest extends WP_UnitTestCase {

	/**
	 * HTTP requests seen.
	 *
	 * @var int
	 */
	private int $http = 0;

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		Lifecycle::create_tables();
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . Lifecycle::table() );
		delete_option( Status::STATE_OPTION );
		delete_option( 'perfindex_indexnow_on' );
		update_option( 'show_on_front', 'posts' );
		$this->http = 0;
		add_filter(
			'pre_http_request',
			function () {
				++$this->http;
				return new \WP_Error( 'spy', 'no requests in these tests' );
			}
		);
		Urls::register();
	}

	public function tear_down() {
		global $wpdb;
		$wpdb->query( 'ROLLBACK' ); // DROP TABLE commits: undo this test's writes first, or they leak into later tests.
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Lifecycle::table() );
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Lifecycle::log_table() );
		delete_option( Lifecycle::VERSION_OPTION );
		parent::tear_down();
	}

	/**
	 * Rows matching a condition.
	 *
	 * @param string $where SQL condition.
	 * @return array<int, array<string, mixed>>
	 */
	private function rows( string $where = '1=1' ): array {
		global $wpdb;
		return $wpdb->get_results( 'SELECT * FROM ' . Lifecycle::table() . " WHERE $where ORDER BY id", ARRAY_A );
	}

	/**
	 * The row of a post.
	 *
	 * @param int $post_id Post id.
	 * @return array<string, mixed>
	 */
	private function post_row( int $post_id ): array {
		return $this->rows( "object_type = 'post' AND object_id = $post_id" )[0];
	}

	/**
	 * Pretend a row was sent and is settled.
	 *
	 * @param int $id Row id.
	 */
	private function settle( int $id ): void {
		Urls::update(
			$id,
			array(
				'indexnow_state'  => 'sent',
				'indexnow_sent'   => '2026-01-01 00:00:00',
				'indexnow_queued' => null,
				'recheck'         => 0,
			)
		);
	}

	private function assert_queued( array $row ): void {
		$this->assertSame( 'queued', $row['indexnow_state'] );
		$this->assertNotNull( $row['indexnow_queued'] );
		$this->assertSame( '1', $row['recheck'] );
	}

	public function test_off_queues_nothing(): void {
		$id = self::factory()->post->create();
		wp_update_post(
			array(
				'ID'         => $id,
				'post_title' => 'Changed',
			)
		);
		$this->assertSame( 'none', $this->post_row( $id )['indexnow_state'] );
		$this->assertSame( array(), Queue::fields() );
		$this->assertSame( 0, $this->http );
	}

	public function test_post_writes_queue_when_on(): void {
		update_option( 'perfindex_indexnow_on', 1 );
		$id = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$this->assert_queued( $this->post_row( $id ) );
		$this->settle( (int) $this->post_row( $id )['id'] );

		wp_update_post(
			array(
				'ID'         => $id,
				'post_title' => 'Changed',
			)
		);
		$this->assert_queued( $this->post_row( $id ) );
		$this->settle( (int) $this->post_row( $id )['id'] );

		wp_update_post(
			array(
				'ID'          => $id,
				'post_status' => 'draft',
			)
		);
		$row = $this->post_row( $id );
		$this->assertSame( '1', $row['gone'] );
		$this->assertSame( 'queued', $row['indexnow_state'] );

		$other = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$this->settle( (int) $this->post_row( $other )['id'] );
		wp_delete_post( $other, true );
		$row = $this->post_row( $other );
		$this->assertSame( '1', $row['gone'] );
		$this->assertSame( 'queued', $row['indexnow_state'] );
		$this->assertSame( 0, $this->http );
	}

	public function test_trashing_a_never_sent_post_does_not_queue(): void {
		update_option( 'perfindex_indexnow_on', 1 );
		$id = self::factory()->post->create();
		Urls::update( (int) $this->post_row( $id )['id'], array( 'indexnow_state' => 'none' ) );
		wp_trash_post( $id );
		$row = $this->post_row( $id );
		$this->assertSame( '1', $row['gone'] );
		$this->assertSame( 'none', $row['indexnow_state'] );
	}

	public function test_terms(): void {
		update_option( 'perfindex_indexnow_on', 1 );
		$term = self::factory()->category->create();
		$sent = self::factory()->category->create();
		foreach ( array( $term, $sent ) as $t ) {
			Urls::insert(
				array(
					'url'            => get_term_link( $t, 'category' ),
					'object_type'    => 'term',
					'object_subtype' => 'category',
					'object_id'      => $t,
				)
			);
		}
		wp_update_term( $term, 'category', array( 'name' => 'Renamed' ) );
		$this->assert_queued( $this->rows( "object_type = 'term' AND object_id = $term" )[0] );

		$this->settle( (int) $this->rows( "object_type = 'term' AND object_id = $sent" )[0]['id'] );
		wp_delete_term( $sent, 'category' );
		$row = $this->rows( "object_type = 'term' AND object_id = $sent" )[0];
		$this->assertSame( '1', $row['gone'] );
		$this->assertSame( 'queued', $row['indexnow_state'] );
	}

	public function test_home_row(): void {
		update_option( 'perfindex_indexnow_on', 1 );
		Urls::ensure_home_row();
		$home = fn() => $this->rows( "object_type = 'home'" )[0];
		$this->settle( (int) $home()['id'] );

		self::factory()->post->create( array( 'post_type' => 'page' ) );
		$this->assertSame( 'sent', $home()['indexnow_state'] );

		self::factory()->post->create();
		$this->assert_queued( $home() );

		$page = self::factory()->post->create( array( 'post_type' => 'page' ) );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $page );
		$this->settle( (int) $home()['id'] );
		self::factory()->post->create();
		$this->assertSame( 'sent', $home()['indexnow_state'] );
		wp_update_post(
			array(
				'ID'         => $page,
				'post_title' => 'Front',
			)
		);
		$this->assert_queued( $home() );
	}

	public function test_inventory_does_not_queue_live_rows_but_queues_removals(): void {
		self::factory()->post->create_many( 10 );
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . Lifecycle::table() );
		update_option( 'perfindex_indexnow_on', 1 );
		Jobs::register(
			'inventory',
			array(
				'callback'   => array( InventoryJob::class, 'batch' ),
				'time_limit' => 20,
			)
		);
		$run = static function (): void {
			Jobs::start( 'inventory', array() );
			$n = 0;
			while ( Jobs::run_batch( 'inventory' ) && $n < 50 ) {
				++$n;
			}
		};
		$run();
		$live = $this->rows( "object_type = 'post'" );
		$this->assertGreaterThanOrEqual( 10, count( $live ) );
		foreach ( $live as $row ) {
			$this->assertSame( 'none', $row['indexnow_state'] );
		}

		$victim = $live[0];
		$this->settle( (int) $victim['id'] );
		wp_delete_post( (int) $victim['object_id'], true );
		// The hook queued it already; clear that to see the inventory do it.
		Urls::update(
			(int) $victim['id'],
			array(
				'gone'           => 0,
				'indexnow_state' => 'sent',
			)
		);
		$run();
		$row = $this->rows( 'id = ' . (int) $victim['id'] )[0];
		$this->assertSame( '1', $row['gone'] );
		$this->assertSame( 'queued', $row['indexnow_state'] );
	}

	public function test_rows_failed_and_stop(): void {
		update_option( 'perfindex_indexnow_on', 1 );
		$ids = array();
		foreach ( array( 'a', 'b', 'c', 'd' ) as $name ) {
			$ids[ $name ] = Urls::insert(
				array(
					'url'         => "https://example.org/$name/",
					'object_type' => 'post',
				)
			);
		}
		Urls::mark_gone( $ids['d'] );
		$this->assertSame( 2, Queue::rows( array( $ids['a'], $ids['d'], $ids['b'], 99999 ) ) );
		$this->assertSame( 'queued', Urls::find( $ids['a'] )['indexnow_state'] );
		$this->assertSame( 'queued', Urls::find( $ids['b'] )['indexnow_state'] );
		$this->assertSame( 'none', Urls::find( $ids['c'] )['indexnow_state'] );
		$this->assertSame( 'none', Urls::find( $ids['d'] )['indexnow_state'] );

		Urls::update( $ids['a'], array( 'indexnow_state' => 'failed' ) );
		Urls::update( $ids['b'], array( 'indexnow_state' => 'sent' ) );
		Urls::update( $ids['c'], array( 'indexnow_state' => 'waiting' ) );
		$this->assertSame( 1, Queue::failed() );
		$this->assertSame( 'queued', Urls::find( $ids['a'] )['indexnow_state'] );
		$this->assertSame( 'sent', Urls::find( $ids['b'] )['indexnow_state'] );

		Urls::update( $ids['d'], array( 'indexnow_state' => 'failed' ) );
		$this->assertSame( 2, Queue::stop() );
		$this->assertSame( 'none', Urls::find( $ids['a'] )['indexnow_state'] );
		$this->assertSame( 'none', Urls::find( $ids['c'] )['indexnow_state'] );
		$this->assertSame( 'sent', Urls::find( $ids['b'] )['indexnow_state'] );
		$this->assertSame( 'failed', Urls::find( $ids['d'] )['indexnow_state'] );

		delete_option( 'perfindex_indexnow_on' );
		$this->assertSame( 0, Queue::rows( array( $ids['a'] ) ) );
		$this->assertSame( 0, Queue::failed() );
	}

	/**
	 * F9: with IndexNow on, a row left out by a pattern is never queued.
	 */
	public function test_pattern_left_out_rows_are_never_queued(): void {
		$this->set_permalink_structure( '/%postname%/' );
		update_option( 'perfindex_indexnow_on', 1 );
		$id = self::factory()->post->create( array( 'post_name' => 'private-ish' ) );
		update_option( \Performant\IndexingStatus\SkipPatterns::OPTION, "/private-ish/\n", false );
		\Performant\IndexingStatus\SkipPatterns::reset();
		Jobs::register(
			'inventory',
			array(
				'callback'   => array( InventoryJob::class, 'batch' ),
				'time_limit' => 20,
			)
		);
		Jobs::start( 'inventory' );
		while ( Jobs::run_batch( 'inventory' ) ) {} // phpcs:ignore
		wp_update_post(
			array(
				'ID'         => $id,
				'post_title' => 'Changed',
			)
		);
		$this->assertSame( array(), $this->rows( "object_type = 'post' AND object_id = $id" ) );
		$this->assertSame( array(), $this->rows( "indexnow_state = 'queued' AND object_type <> 'home'" ) );
		$this->assertSame( 0, $this->http );
		update_option( \Performant\IndexingStatus\SkipPatterns::OPTION, '', false );
		\Performant\IndexingStatus\SkipPatterns::reset();
	}

	/**
	 * F11: a save never queues its month's row; the owner's action does.
	 */
	public function test_a_save_leaves_the_month_row_alone_and_the_action_queues_it(): void {
		update_option( 'perfindex_indexnow_on', 1 );
		$month = Urls::insert(
			array(
				'url'            => get_month_link( 2026, 12 ),
				'object_type'    => 'archive',
				'object_subtype' => 'month',
				'object_id'      => 202612,
			)
		);
		self::factory()->post->create( array( 'post_date' => '2026-12-05 10:00:00' ) );
		$this->assertSame( 'none', Urls::find( $month )['indexnow_state'] );

		$this->assertSame( 1, Queue::rows( array( $month ) ) );
		$this->assert_queued( Urls::find( $month ) );
		$this->assertSame( 0, $this->http );
	}

	/**
	 * Must never 3, v0.2: one drain run over a pattern-left-out URL and a noindex archive row sends neither.
	 */
	public function test_a_drain_run_never_sends_a_left_out_url_or_a_noindex_archive(): void {
		$this->set_permalink_structure( '/%postname%/' );
		update_option( 'perfindex_indexnow_on', 1 );
		update_option( 'blog_public', '1' );
		\Performant\IndexingStatus\IndexNow\Key::ensure();
		$sent = array();
		add_filter(
			'pre_http_request',
			static function ( $pre, $args, $url ) use ( &$sent ) {
				if ( \Performant\IndexingStatus\IndexNow\Sender::ENDPOINT === $url ) {
					$sent = array_merge( $sent, (array) json_decode( (string) $args['body'], true )['urlList'] );
				}
				return $pre;
			},
			5,
			3
		);
		$id   = self::factory()->post->create( array( 'post_name' => 'left-out-by-pattern' ) );
		$post = $this->post_row( $id );
		Urls::update(
			(int) $post['id'],
			array(
				'indexnow_state'  => 'queued',
				'indexnow_queued' => '2026-01-01 00:00:00',
				'local_status'    => 'indexable',
				'local_checked'   => '2026-01-01 00:00:00',
				'recheck'         => 0,
			)
		);
		update_option( \Performant\IndexingStatus\SkipPatterns::OPTION, "/left-out-by-pattern/\n", false );
		\Performant\IndexingStatus\SkipPatterns::reset();
		Jobs::register(
			'inventory',
			array(
				'callback'   => array( InventoryJob::class, 'batch' ),
				'time_limit' => 20,
			)
		);
		Jobs::start( 'inventory' );
		while ( Jobs::run_batch( 'inventory' ) ) {} // phpcs:ignore
		$this->assertSame( array(), $this->rows( "object_type = 'post' AND object_id = $id" ), 'the inventory deletes the left-out row' );

		$archive_url = get_month_link( 2026, 12 );
		// The inventory may have made this month's row already: take it, or add it, then queue it by hand.
		$found = $this->rows( 'object_id = 202612' );
		$month = $found ? (int) $found[0]['id'] : Urls::insert(
			array(
				'url'            => $archive_url,
				'object_type'    => 'archive',
				'object_subtype' => 'month',
				'object_id'      => 202612,
			)
		);
		Urls::update(
			$month,
			array(
				'local_status'    => 'noindex',
				'local_checked'   => '2026-01-01 00:00:00',
				'recheck'         => 0,
				'indexnow_state'  => 'queued',
				'indexnow_queued' => '2026-01-01 00:00:00',
			)
		);
		\Performant\IndexingStatus\Jobs\Drain::run();

		$this->assertNotContains( get_permalink( $id ), $sent );
		$this->assertNotContains( $archive_url, $sent );
		$this->assertSame( 'skipped', $this->rows( 'object_id = 202612' )[0]['indexnow_state'] );
		update_option( \Performant\IndexingStatus\SkipPatterns::OPTION, '', false );
		\Performant\IndexingStatus\SkipPatterns::reset();
	}
}

<?php
/**
 * The inventory job (SPEC F1).
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus\Tests\Jobs;

use Performant\IndexingStatus\Core\Jobs;
use Performant\IndexingStatus\IndexNow\Key;
use Performant\IndexingStatus\Jobs\InventoryJob;
use Performant\IndexingStatus\Jobs\PingJob;
use Performant\IndexingStatus\Lifecycle;
use Performant\IndexingStatus\Status;
use Performant\IndexingStatus\Urls;
use Performant\IndexingStatus\SkipPatterns;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- reading our own table in tests.

/**
 * Covers Jobs\InventoryJob.
 */
class InventoryJobTest extends WP_UnitTestCase {

	/**
	 * A post date in 2026-11: the posts the counts depend on use it, so no count depends on the clock.
	 */
	private const NOVEMBER = '2026-11-15 10:00:00';

	/**
	 * Start from an empty table and a registered job.
	 */
	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		Lifecycle::create_tables();
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . Lifecycle::table() );
		delete_option( Status::STATE_OPTION );
		delete_option( 'perfindex_indexnow_on' );
		delete_option( Jobs::OPTION . 'inventory' );
		// Other tests leave posts and terms behind: start from a bare site.
		foreach ( get_posts( array( 'post_type' => 'any', 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids' ) ) as $id ) { // phpcs:ignore
			wp_delete_post( $id, true );
		}
		foreach ( get_terms( array( 'taxonomy' => array( 'category', 'post_tag' ), 'hide_empty' => false, 'fields' => 'ids' ) ) as $id ) { // phpcs:ignore
			if ( 1 !== (int) $id ) {
				wp_delete_term( $id, get_term( $id )->taxonomy );
			}
		}
		Jobs::register(
			'inventory',
			array(
				'callback'   => array( InventoryJob::class, 'batch' ),
				'time_limit' => 20,
			)
		);
	}

	/**
	 * Drop the real tables.
	 */
	public function tear_down() {
		global $wpdb;
		$wpdb->query( 'ROLLBACK' ); // DROP TABLE commits: undo this test's writes first, or they leak into later tests.
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Lifecycle::table() );
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Lifecycle::log_table() );
		delete_option( Lifecycle::VERSION_OPTION );
		parent::tear_down();
	}

	/**
	 * Run the job to its end; the number of batches.
	 *
	 * @param array $state First state.
	 */
	private function run_inventory( array $state = array() ): int {
		Jobs::start( 'inventory', $state );
		$n = 0;
		while ( Jobs::run_batch( 'inventory' ) && $n < 50 ) {
			++$n;
		}
		return $n + 1;
	}

	/**
	 * Rows by url.
	 *
	 * @param bool $gone Whether to read gone rows.
	 * @return array<string, array>
	 */
	private function rows( bool $gone = false ): array {
		global $wpdb;
		$out = array();
		foreach ( (array) $wpdb->get_results( 'SELECT * FROM ' . Lifecycle::table() . ' WHERE gone = ' . (int) $gone, ARRAY_A ) as $r ) {
			$out[ $r['url'] ] = $r;
		}
		return $out;
	}

	/**
	 * F1 criterion 1.
	 */
	public function test_rows_for_public_urls_only(): void {
		$cat = self::factory()->category->create();
		// A fixed date, so the one archive row below is always 2026-11, whatever the clock says.
		$posts = self::factory()->post->create_many(
			3,
			array(
				'post_category' => array( $cat ),
				'post_date'     => self::NOVEMBER,
			)
		);
		self::factory()->post->create( array( 'post_status' => 'draft' ) );
		$private = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'private',
			)
		);
		$pw      = self::factory()->post->create(
			array(
				'post_type'     => 'page',
				'post_password' => 'x',
			)
		);
		$this->run_inventory();
		$rows = $this->rows();
		$this->assertArrayHasKey( home_url( '/' ), $rows );
		foreach ( $posts as $id ) {
			$this->assertArrayHasKey( get_permalink( $id ), $rows );
		}
		$this->assertArrayHasKey( get_category_link( $cat ), $rows );
		$this->assertSame( 'password', $rows[ get_permalink( $pw ) ]['local_status'] );
		$this->assertArrayNotHasKey( get_permalink( $private ), $rows );
		$this->assertCount( 7, $rows ); // Home, 3 posts, the category, the password page and the 2026-11 archive.
	}

	/**
	 * Give a post a modified time, one minute after 2026-12-01 per $minute; returns the GMT value.
	 *
	 * @param int $id     Post id.
	 * @param int $minute Minutes after the base time.
	 */
	private function set_modified( int $id, int $minute ): string {
		global $wpdb;
		$gmt = gmdate( 'Y-m-d H:i:s', gmmktime( 0, 0, 0, 12, 1, 2026 ) + 60 * $minute );
		$wpdb->update(
			$wpdb->posts,
			array(
				'post_modified'     => get_date_from_gmt( $gmt ),
				'post_modified_gmt' => $gmt,
			),
			array( 'ID' => $id )
		);
		clean_post_cache( $id );
		return $gmt;
	}

	/**
	 * F1 criterion 2: the rows are the home row and the newest posts, by modified time, up to the cap.
	 */
	public function test_cap_keeps_newest_and_counts_all(): void {
		$posts = self::factory()->post->create_many( 25, array( 'post_date' => self::NOVEMBER ) );
		foreach ( $posts as $i => $id ) {
			$this->set_modified( $id, $i );
		}
		// The hooks would have added rows while the posts were created; the inventory must add them itself.
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . Lifecycle::table() );
		add_filter( 'perfindex_max_urls', static fn() => 20 );
		$this->run_inventory();
		$rows = $this->rows();
		$this->assertCount( 20, $rows );
		$this->assertArrayHasKey( home_url( '/' ), $rows );
		foreach ( array_slice( $posts, -19 ) as $id ) {
			$this->assertArrayHasKey( get_permalink( $id ), $rows );
		}
		foreach ( array_slice( $posts, 0, 6 ) as $id ) {
			$this->assertArrayNotHasKey( get_permalink( $id ), $rows );
		}
		$this->assertSame( 28, Status::state()['total_urls'] ); // Plus the 2026-11 archive, which the posts above make.
	}

	/**
	 * F1: a full table still takes the newer posts; the trim then removes the oldest rows.
	 */
	public function test_full_table_takes_newer_posts(): void {
		add_filter( 'perfindex_max_urls', static fn() => 20 );
		$old = self::factory()->post->create_many( 20 );
		// The hooks added rows while the posts were created; replace them with rows at the posts' modified times.
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . Lifecycle::table() );
		foreach ( $old as $i => $id ) {
			$gmt = $this->set_modified( $id, $i );
			Urls::insert(
				array(
					'url'            => get_permalink( $id ),
					'object_type'    => 'post',
					'object_subtype' => 'post',
					'object_id'      => $id,
					'modified'       => $gmt,
				)
			);
		}
		$new = self::factory()->post->create_many( 5 );
		foreach ( $new as $i => $id ) {
			$this->set_modified( $id, 100 + $i );
		}
		$this->assertSame( 20, Urls::count_tracked(), 'the hooks cannot add rows at the cap' );

		$this->run_inventory();
		foreach ( $new as $id ) {
			$this->assertArrayHasKey( get_permalink( $id ), $this->rows() );
		}
		foreach ( array_slice( $old, 0, 6 ) as $id ) {
			$this->assertArrayNotHasKey( get_permalink( $id ), $this->rows() );
		}
		$this->assertSame( 20, Urls::count_tracked() );
	}

	/**
	 * Gone rows, sweep, permalink change, front page.
	 */
	public function test_gone_rows_sweep_and_permalinks(): void {
		$post = self::factory()->post->create();
		$this->run_inventory();
		$old = get_permalink( $post );
		Urls::insert(
			array(
				'url'         => home_url( '/never-sent/' ),
				'object_type' => 'post',
				'object_id'   => 999999,
				'gone'        => 1,
			)
		);
		$sent = Urls::insert(
			array(
				'url'           => home_url( '/sent/' ),
				'object_type'   => 'post',
				'object_id'     => 999998,
				'gone'          => 1,
				'indexnow_sent' => '2026-01-01 00:00:00',
			)
		);
		update_option( 'perfindex_indexnow_on', 1 );
		$alive = Urls::insert(
			array(
				'url'         => home_url( '/deleted/' ),
				'object_type' => 'post',
				'object_id'   => 999997,
			)
		);
		$term  = Urls::insert(
			array(
				'url'            => home_url( '/empty-term/' ),
				'object_type'    => 'term',
				'object_subtype' => 'category',
				'object_id'      => self::factory()->category->create(),
			)
		);
		$this->run_inventory();
		$this->assertNull( Urls::find_by_hash( Urls::hash( home_url( '/never-sent/' ) ) ) );
		$this->assertNotNull( Urls::find( $sent ) );
		$this->assertNull( Urls::find( $alive ) );
		$this->assertNull( Urls::find( $term ) );

		$this->set_permalink_structure( '/%postname%/' );
		$this->run_inventory();
		$this->assertArrayHasKey( get_permalink( $post ), $this->rows() );
		$this->assertArrayNotHasKey( $old, $this->rows() );

		$page = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$this->run_inventory();
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $page );
		$this->run_inventory();
		$rows = $this->rows();
		$this->assertSame( 'home', $rows[ get_permalink( $page ) ]['object_type'] );
		$this->assertSame( $page, (int) $rows[ home_url( '/' ) ]['object_id'] );
	}

	/**
	 * Bounded batches and chaining.
	 */
	public function test_batches_are_bounded_and_chain(): void {
		self::factory()->post->create_many( 1200 );
		Jobs::register(
			'dummy',
			array(
				'callback' => static fn( array $s ) => array(
					'state' => $s,
					'done'  => true,
				),
			)
		);
		delete_option( Jobs::OPTION . 'dummy' );
		Jobs::start( 'inventory', array( 'then' => 'dummy' ) );
		Jobs::run_batch( 'inventory' );
		$first = Jobs::status( 'inventory' );
		$this->assertTrue( $first['running'], 'one batch must not finish 1,200 posts' );
		$this->assertGreaterThan( 0, $first['progress']['done'] );
		$this->assertLessThanOrEqual( InventoryJob::BATCH, $first['progress']['done'] );

		$batches = 1;
		do {
			++$batches;
		} while ( Jobs::run_batch( 'inventory' ) );
		$this->assertGreaterThanOrEqual( 3, $batches );
		$this->assertTrue( Jobs::status( 'dummy' )['running'] );
	}

	/**
	 * Store patterns for a test.
	 *
	 * @param string $text Pattern text.
	 */
	private function patterns( string $text ): void {
		update_option( SkipPatterns::OPTION, $text, false );
		SkipPatterns::reset();
	}

	/**
	 * F9: left-out pages get no row and are counted; a term archive stays.
	 */
	public function test_patterns_leave_pages_out_and_count_them(): void {
		$this->set_permalink_structure( '/%postname%/' );
		$this->patterns( "/cart/\n/tag/*/feed/$\n" );
		$cart = self::factory()->post->create(
			array(
				'post_type' => 'page',
				'post_name' => 'cart',
			)
		);
		$co   = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_name'   => 'checkout',
				'post_parent' => $cart,
			)
		);
		$tag  = self::factory()->tag->create( array( 'name' => 'news' ) );
		self::factory()->post->create( array( 'tags_input' => array( 'news' ) ) );
		$this->run_inventory();
		$rows = $this->rows();
		$this->assertArrayNotHasKey( get_permalink( $cart ), $rows );
		$this->assertArrayNotHasKey( get_permalink( $co ), $rows );
		$this->assertArrayHasKey( get_tag_link( $tag ), $rows );
		$this->assertSame( 2, Status::state()['left_out_by_patterns'] );
		$this->patterns( '' );
	}

	/**
	 * F9: a pattern added later deletes a sent row with no ping; removing it adds the row back.
	 */
	public function test_pattern_deletes_without_ping_and_comes_back(): void {
		$this->set_permalink_structure( '/%postname%/' );
		update_option( 'perfindex_indexnow_on', 1 );
		$requests = 0;
		add_filter(
			'pre_http_request',
			function () use ( &$requests ) {
				++$requests;
				return new \WP_Error( 'spy', 'none' );
			}
		);
		$id = self::factory()->post->create( array( 'post_name' => 'secret' ) );
		$this->run_inventory();
		$row = Urls::find_by_object( 'post', $id );
		Urls::update(
			(int) $row['id'],
			array(
				'indexnow_state' => 'sent',
				'indexnow_sent'  => '2026-01-01 00:00:00',
			)
		);
		$this->patterns( "/secret/\n" );
		$this->run_inventory();
		$this->assertNull( Urls::find_by_object( 'post', $id ) );
		$this->assertSame( 1, Status::state()['left_out_by_patterns'] );
		$this->assertSame( 0, $requests );
		$this->patterns( '' );
		$this->run_inventory();
		$back = Urls::find_by_object( 'post', $id );
		$this->assertSame( 'new', $back['local_status'] );
		$this->assertSame( 0, Status::state()['left_out_by_patterns'] );
	}

	/**
	 * Three published months and a page in a fourth.
	 *
	 * @return int[] The post ids.
	 */
	private function make_months(): array {
		$this->set_permalink_structure( '/%postname%/' );
		$ids = array();
		foreach ( array( '2026-12-10', '2026-11-10', '2026-09-10' ) as $d ) {
			$ids[] = self::factory()->post->create( array( 'post_date' => $d . ' 10:00:00' ) );
		}
		self::factory()->post->create( array( 'post_type' => 'page', 'post_date' => '2026-07-10 10:00:00' ) ); // phpcs:ignore
		return $ids;
	}

	/**
	 * Archive rows by object id.
	 *
	 * @return array<int, array>
	 */
	private function archive_rows(): array {
		$out = array();
		foreach ( $this->rows() as $r ) {
			if ( 'archive' === $r['object_type'] ) {
				$out[ (int) $r['object_id'] ] = $r;
			}
		}
		return $out;
	}

	/**
	 * F11: one row per month with a post, none for a page's month.
	 */
	public function test_month_rows(): void {
		$this->make_months();
		$this->run_inventory();
		$rows = $this->archive_rows();
		$this->assertSame( array( 202612, 202611, 202609 ), array_keys( $rows ) );
		$this->assertSame( get_month_link( 2026, 12 ), $rows[202612]['url'] );
		$this->assertSame( 'month', $rows[202612]['object_subtype'] );
		$this->assertSame( 'new', $rows[202612]['local_status'] );
	}

	/**
	 * F11: an emptied month is deleted at once, with no request.
	 */
	public function test_emptied_month_is_deleted_without_a_ping(): void {
		update_option( 'perfindex_indexnow_on', 1 );
		update_option( Key::SWITCH_OPTION, 1 );
		Key::ensure(); // The drain only sends with a key; without one it would pass for the wrong reason.
		$posts = $this->make_months();
		$sent  = 0;
		add_filter(
			'pre_http_request',
			function () use ( &$sent ) {
				++$sent;
				return new \WP_Error( 'spy', 'none' );
			}
		);
		$this->run_inventory();
		$rows = $this->archive_rows();
		Urls::update( (int) $rows[202609]['id'], array( 'indexnow_state' => 'sent', 'indexnow_sent' => '2026-01-01 00:00:00' ) ); // phpcs:ignore
		wp_trash_post( $posts[2] );
		$this->run_inventory();
		$this->drain_pings();
		$this->assertArrayNotHasKey( 202609, $this->archive_rows() );
		$this->assertArrayNotHasKey( 202609, $this->archive_rows_gone() );
		$this->assertSame( 0, $sent );
	}

	/**
	 * Run the IndexNow drain until nothing more is due: up to ten batches of up to 100 rows.
	 */
	private function drain_pings(): void {
		for ( $i = 0; $i < 10; ++$i ) {
			// Each batch sends what is due; stop when a batch sends nothing.
			if ( 0 === PingJob::batch() ) {
				return;
			}
		}
	}

	/**
	 * Gone archive rows.
	 *
	 * @return array<int, array>
	 */
	private function archive_rows_gone(): array {
		global $wpdb;
		$out = array();
		foreach ( (array) $wpdb->get_results( 'SELECT * FROM ' . Lifecycle::table() . " WHERE gone = 1 AND object_type = 'archive'", ARRAY_A ) as $r ) {
			$out[ (int) $r['object_id'] ] = $r;
		}
		return $out;
	}

	/**
	 * F11: the filter turns the rows off.
	 */
	public function test_filter_removes_every_archive_row(): void {
		$this->make_months();
		$this->run_inventory();
		$this->assertCount( 3, $this->archive_rows() );
		add_filter( 'perfindex_date_archives', '__return_false' );
		$this->run_inventory();
		$this->assertSame( array(), $this->archive_rows() );
		remove_filter( 'perfindex_date_archives', '__return_false' );
	}

	/**
	 * F11 with F9: a pattern leaves months out and counts them.
	 */
	public function test_pattern_leaves_months_out(): void {
		$this->make_months();
		$this->patterns( "/2026/\n" );
		$this->run_inventory();
		$this->assertSame( array(), $this->archive_rows() );
		$this->assertGreaterThanOrEqual( 3, Status::state()['left_out_by_patterns'] );
		$this->patterns( '' );
	}
}

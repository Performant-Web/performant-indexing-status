<?php
/**
 * The inventory job (SPEC F1).
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus\Tests\Jobs;

use Performant\IndexingStatus\Core\Jobs;
use Performant\IndexingStatus\Jobs\InventoryJob;
use Performant\IndexingStatus\Lifecycle;
use Performant\IndexingStatus\Status;
use Performant\IndexingStatus\Urls;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- reading our own table in tests.

/**
 * Covers Jobs\InventoryJob.
 */
class InventoryJobTest extends WP_UnitTestCase {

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
		$cat   = self::factory()->category->create();
		$posts = self::factory()->post->create_many( 3, array( 'post_category' => array( $cat ) ) );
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
		$this->assertCount( 6, $rows );
	}

	/**
	 * F1 criterion 2.
	 */
	public function test_cap_keeps_newest_and_counts_all(): void {
		self::factory()->post->create_many( 25 );
		add_filter( 'perfindex_max_urls', static fn() => 20 );
		$this->run_inventory();
		$this->assertCount( 20, $this->rows() );
		$this->assertSame( 27, Status::state()['total_urls'] );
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
		$started = array();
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
		$this->assertLessThanOrEqual( 500, Jobs::status( 'inventory' )['progress']['done'] );
		while ( Jobs::run_batch( 'inventory' ) ) {
			$started[] = 1;
		}
		$this->assertTrue( Jobs::status( 'dummy' )['running'] );
	}
}

<?php
/**
 * The URL rows and the hooks that keep them current (SPEC F1, F2, §10).
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus\Tests;

use Performant\IndexingStatus\Lifecycle;
use Performant\IndexingStatus\Status;
use Performant\IndexingStatus\Urls;
use Performant\IndexingStatus\SkipPatterns;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- reading our own table in tests.

/**
 * Covers Urls.
 */
class UrlsTest extends WP_UnitTestCase {

	/**
	 * HTTP requests seen.
	 *
	 * @var int
	 */
	private int $http = 0;

	/**
	 * Start from an empty table, with a request spy.
	 */
	public function set_up() {
		parent::set_up();
		// Real tables, not the suite's temporary ones: SHOW TABLES can't see a temporary table.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		Lifecycle::create_tables();
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . Lifecycle::table() );
		delete_option( Status::STATE_OPTION );
		delete_option( 'perfindex_indexnow_on' );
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

	/**
	 * Drop the real table so no other test sees it.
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
	 * Create a post.
	 *
	 * @param string $type     Post type.
	 * @param string $status   Post status.
	 * @param string $password Post password.
	 * @param string $name     Slug, or '' for the default.
	 */
	private function make( string $type = 'post', string $status = 'publish', string $password = '', string $name = '' ): int {
		$args = array(
			'post_type'     => $type,
			'post_status'   => $status,
			'post_password' => $password,
		);
		if ( '' !== $name ) {
			$args['post_name'] = $name;
		}
		return (int) self::factory()->post->create( $args );
	}

	/**
	 * Update a post's field.
	 *
	 * @param int    $id    Post id.
	 * @param string $field Field name.
	 * @param string $value New value.
	 */
	private function change( int $id, string $field, string $value ): void {
		$args           = array( 'ID' => $id );
		$args[ $field ] = $value;
		wp_update_post( $args );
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
	 * Activation adds one home row; a static front page's saves update it and add no post row.
	 */
	public function test_home_row_and_static_front_page(): void {
		Lifecycle::activate();
		Lifecycle::activate();
		$this->assertCount( 1, $this->rows( "object_type = 'home'" ) );

		$page = $this->make( 'page', 'draft' );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $page );
		$this->change( $page, 'post_status', 'publish' );
		$this->change( $page, 'post_title', 'Changed' );

		$this->assertCount( 0, $this->rows( "object_type = 'post'" ) );
		$home = $this->rows( "object_type = 'home'" );
		$this->assertCount( 1, $home );
		$this->assertSame( $page, (int) $home[0]['object_id'] );
	}

	/**
	 * Publishing adds a `new` row with no request and no event; what must never be tracked is not.
	 */
	public function test_publish_tracks_and_others_do_not(): void {
		$ours = fn() => substr_count( (string) wp_json_encode( _get_cron_array() ), 'perfindex_' );
		$cron = $ours();
		$id   = $this->make();
		$rows = $this->rows( "object_type = 'post'" );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'new', $rows[0]['local_status'] );
		$this->assertSame( '0', $rows[0]['recheck'] );
		$this->assertSame( $id, (int) $rows[0]['object_id'] );
		$this->assertSame( 0, $this->http );
		$this->assertSame( $cron, $ours() );

		$this->make( 'post', 'draft' );
		$this->make( 'page', 'private' );
		register_post_type( 'perfindex_hidden', array( 'public' => false ) );
		$this->make( 'perfindex_hidden' );
		$this->assertCount( 1, $this->rows() );
	}

	/**
	 * Passwords and the skip filter.
	 */
	public function test_password_and_skip_filter(): void {
		$page = $this->make( 'page', 'publish', 'x' );
		$this->assertSame( 'password', $this->rows( "object_id = $page" )[0]['local_status'] );
		$this->change( $page, 'post_password', '' );
		$this->assertSame( 'new', $this->rows( "object_id = $page" )[0]['local_status'] );

		add_filter( 'perfindex_skip_url', '__return_true' );
		$this->make();
		remove_filter( 'perfindex_skip_url', '__return_true' );
		$this->assertCount( 1, $this->rows() );
	}

	/**
	 * Trash, untrash and slug changes.
	 */
	public function test_trash_untrash_and_slug_change(): void {
		$this->set_permalink_structure( '/%postname%/' );
		$id  = $this->make( 'post', 'publish', '', 'first' );
		$row = (int) $this->rows()[0]['id'];

		wp_trash_post( $id );
		$this->assertSame( '1', Urls::find( $row )['gone'] );
		wp_untrash_post( $id );
		wp_publish_post( $id );
		$this->assertSame( '0', Urls::find( $row )['gone'] );
		$this->assertCount( 1, $this->rows() );

		$this->change( $id, 'post_name', 'second' );
		$this->assertSame( '1', Urls::find( $row )['gone'] );
		$new = $this->rows( 'gone = 0' );
		$this->assertCount( 1, $new );
		$this->assertStringContainsString( 'second', $new[0]['url'] );
		$this->assertSame( 0, $this->http );
	}

	/**
	 * Term rows are touched and marked gone.
	 */
	public function test_terms(): void {
		$term = self::factory()->category->create();
		Urls::insert(
			array(
				'url'            => get_term_link( $term ),
				'object_type'    => 'term',
				'object_subtype' => 'category',
				'object_id'      => $term,
				'modified'       => '2000-01-01 00:00:00',
			)
		);
		wp_update_term( $term, 'category', array( 'name' => 'Renamed' ) );
		$this->assertNotSame( '2000-01-01 00:00:00', $this->rows( "object_type = 'term'" )[0]['modified'] );
		wp_delete_term( $term, 'category' );
		$this->assertSame( '1', $this->rows( "object_type = 'term'" )[0]['gone'] );
	}

	/**
	 * Recheck follows a check having run.
	 */
	public function test_recheck(): void {
		$id = $this->make();
		$this->change( $id, 'post_title', 'A' );
		$this->assertSame( '0', $this->rows()[0]['recheck'] );
		Status::update_state( array( 'check_ran' => true ) );
		$this->change( $id, 'post_title', 'B' );
		$this->assertSame( '1', $this->rows()[0]['recheck'] );
	}

	/**
	 * The cap stops new rows.
	 */
	public function test_cap(): void {
		add_filter( 'perfindex_max_urls', fn() => 3 );
		for ( $i = 0; $i < 4; $i++ ) {
			$this->make();
		}
		$this->assertCount( 3, $this->rows() );
	}

	/**
	 * A save costs at most 5 queries of ours.
	 */
	public function test_query_budget(): void {
		$id    = $this->make();
		$count = 0;
		$table = Lifecycle::table();
		$spy   = function ( $sql ) use ( &$count, $table ) {
			if ( false !== strpos( $sql, $table ) ) {
				++$count;
			}
			return $sql;
		};
		add_filter( 'query', $spy );
		$this->change( $id, 'post_title', 'Again' );
		remove_filter( 'query', $spy );
		$this->assertGreaterThan( 0, $count );
		$this->assertLessThanOrEqual( 5, $count );
	}

	/**
	 * With IndexNow on, a save still costs at most 5 queries of ours, no request, nothing scheduled (SPEC §10).
	 */
	public function test_query_budget_with_indexnow_on(): void {
		update_option( 'perfindex_indexnow_on', 1 );
		$id    = $this->make();
		$count = 0;
		$table = Lifecycle::table();
		$spy   = function ( $sql ) use ( &$count, $table ) {
			if ( false !== strpos( $sql, $table ) ) {
				++$count;
			}
			return $sql;
		};
		$cron  = substr_count( (string) wp_json_encode( _get_cron_array() ), 'perfindex_' );
		add_filter( 'query', $spy );
		$this->change( $id, 'post_title', 'Again' );
		remove_filter( 'query', $spy );
		$this->assertGreaterThan( 0, $count );
		$this->assertLessThanOrEqual( 5, $count );
		$this->assertSame( 0, $this->http );
		$this->assertSame( $cron, substr_count( (string) wp_json_encode( _get_cron_array() ), 'perfindex_' ) );
		// The budget alone passes with the queue merges removed; this line is what fails without them.
		$row = $this->rows( "object_type = 'post' AND object_id = $id" )[0];
		$this->assertSame( 'queued', $row['indexnow_state'] );
	}

	/**
	 * Trimming keeps home, then the newest posts, and drops terms first.
	 */
	public function test_trim_to_cap_by_rank(): void {
		add_filter( 'perfindex_max_urls', static fn() => 3 );
		$home = Urls::insert(
			array(
				'url'         => 'https://e.test/',
				'object_type' => 'home',
				'modified'    => '2020-01-01 00:00:00',
			)
		);
		$term = Urls::insert(
			array(
				'url'         => 'https://e.test/t/',
				'object_type' => 'term',
				'modified'    => '2026-01-01 00:00:00',
			)
		);
		$new  = Urls::insert(
			array(
				'url'         => 'https://e.test/new/',
				'object_type' => 'post',
				'modified'    => '2025-01-02 00:00:00',
			)
		);
		$mid  = Urls::insert(
			array(
				'url'         => 'https://e.test/mid/',
				'object_type' => 'post',
				'modified'    => '2025-01-01 00:00:00',
			)
		);
		$old  = Urls::insert(
			array(
				'url'         => 'https://e.test/old/',
				'object_type' => 'post',
				'modified'    => '2024-01-01 00:00:00',
			)
		);
		$this->assertSame( 2, Urls::trim_to_cap() );
		$this->assertNotNull( Urls::find( $home ) );
		$this->assertNotNull( Urls::find( $new ) );
		$this->assertNotNull( Urls::find( $mid ) );
		$this->assertNull( Urls::find( $term ) );
		$this->assertNull( Urls::find( $old ) );
	}

	/**
	 * An `http` home URL is tracked as `http`: nothing upgrades the scheme (SPEC §12).
	 */
	public function test_an_http_home_url_is_tracked_as_http(): void {
		update_option( 'home', 'http://example.org' );
		update_option( 'siteurl', 'http://example.org' );
		$this->set_permalink_structure( '/%postname%/' ); // It relied on a structure other tests leaked.
		$id = $this->make( 'post', 'publish', '', 'plain-http' );
		$this->assertSame( 'http://example.org/plain-http/', untrailingslashit( get_permalink( $id ) ) . '/' );
		$rows = $this->rows( "object_type = 'post'" );
		$this->assertCount( 1, $rows );
		$this->assertStringStartsWith( 'http://example.org/', $rows[0]['url'] );
		$this->assertSame( 0, $this->http );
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
	 * F9: a post on a matched path gets no row, no request; a slug change into one deletes the row.
	 */
	public function test_patterns_leave_posts_out(): void {
		$this->set_permalink_structure( '/%postname%/' );
		update_option( 'perfindex_indexnow_on', 1 );
		$this->patterns( "/cart\n" );
		$this->make( 'post', 'publish', '', 'cart' );
		$this->assertCount( 0, $this->rows() );
		$id = $this->make( 'post', 'publish', '', 'fine' );
		$this->assertCount( 1, $this->rows() );
		$this->change( $id, 'post_name', 'cart-new' );
		$this->assertCount( 0, $this->rows() );
		$this->assertSame( 0, $this->http );
		$this->assertFalse( wp_next_scheduled( 'perfindex_indexnow_drain' ) );
		$this->patterns( '' );
	}

	/**
	 * F9: the filter still leaves a URL out when no pattern matches.
	 */
	public function test_filter_still_skips_with_patterns_stored(): void {
		$this->patterns( "/nothing-here/\n" );
		add_filter( 'perfindex_skip_url', '__return_true' );
		$this->make();
		remove_filter( 'perfindex_skip_url', '__return_true' );
		$this->assertCount( 0, $this->rows() );
		$this->patterns( '' );
	}

	/**
	 * F9: a save costs at most 5 queries of ours with 100 patterns stored.
	 */
	public function test_query_budget_with_patterns(): void {
		$lines = array();
		for ( $i = 0; $i < 100; $i++ ) {
			$lines[] = "/skip-$i/";
		}
		$this->patterns( implode( "\n", $lines ) );
		$id    = $this->make();
		$count = 0;
		$table = Lifecycle::table();
		$spy   = function ( $sql ) use ( &$count, $table ) {
			if ( false !== strpos( $sql, $table ) ) {
				++$count;
			}
			return $sql;
		};
		add_filter( 'query', $spy );
		$this->change( $id, 'post_title', 'Again' );
		remove_filter( 'query', $spy );
		$this->assertGreaterThan( 0, $count );
		$this->assertLessThanOrEqual( 5, $count );
		$this->patterns( '' );
	}

	/**
	 * F11: with the cap reached, archive rows go before terms; Google's list puts them after terms.
	 */
	public function test_archives_rank_after_terms(): void {
		add_filter( 'perfindex_max_urls', static fn() => 2 );
		$post    = Urls::insert( array( 'url' => 'https://e.test/p/', 'object_type' => 'post', 'modified' => '2020-01-01 00:00:00' ) ); // phpcs:ignore
		$term    = Urls::insert( array( 'url' => 'https://e.test/t/', 'object_type' => 'term', 'modified' => '2020-01-01 00:00:00' ) ); // phpcs:ignore
		$archive = Urls::insert( array( 'url' => 'https://e.test/2026/12/', 'object_type' => 'archive', 'object_subtype' => 'month', 'object_id' => 202612, 'modified' => '2026-12-01 00:00:00' ) ); // phpcs:ignore
		$this->assertSame( array( $post, $term, $archive ), Urls::ranked_ids( 10 ) );
		$this->assertSame( 1, Urls::trim_to_cap() );
		$this->assertNull( Urls::find( $archive ) );
		$this->assertNotNull( Urls::find( $term ) );
	}

	/**
	 * F11: a save adds no archive row and no request.
	 */
	public function test_publish_adds_no_archive_row(): void {
		$count = 0;
		$table = Lifecycle::table();
		$spy   = function ( $sql ) use ( &$count, $table ) {
			if ( false !== strpos( $sql, $table ) ) {
				++$count;
			}
			return $sql;
		};
		add_filter( 'query', $spy );
		$this->make();
		remove_filter( 'query', $spy );
		$this->assertGreaterThan( 0, $count ); // The spy sees our table: the count below is not vacuous.
		$this->assertLessThanOrEqual( 5, $count ); // SPEC §10: a save's budget on our table.
		$this->assertSame( array(), $this->rows( "object_type = 'archive'" ) );
		$this->assertSame( 0, $this->http );
	}
}

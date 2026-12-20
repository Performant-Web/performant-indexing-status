<?php
/**
 * The Pages tab: paging, filters, search, sort, the query budget, the capability (SPEC F8).
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus\Tests\Admin;

use Performant\IndexingStatus\Admin\PagesTable;
use Performant\IndexingStatus\Admin\Screen;
use Performant\IndexingStatus\IndexNow\Key;
use Performant\IndexingStatus\Lifecycle;
use Performant\IndexingStatus\Status;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- seeding our own table in tests.

/**
 * Covers Admin\Screen and Admin\PagesTable.
 */
class ScreenTest extends WP_UnitTestCase {

	/**
	 * Real, empty table.
	 */
	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		Lifecycle::create_tables();
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . Lifecycle::table() );
		delete_option( Status::STATE_OPTION );
		Status::forget_counts();
	}

	/**
	 * Drop the real table.
	 */
	public function tear_down() {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Lifecycle::table() );
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Lifecycle::log_table() );
		delete_option( Lifecycle::VERSION_OPTION );
		Status::forget_counts();
		parent::tear_down();
	}

	/**
	 * Insert a home row and $posts post rows with ascending modified times, in one statement.
	 *
	 * @param int    $posts  How many post rows.
	 * @param string $status Their local status.
	 */
	private function seed( int $posts, string $status = 'indexable' ): void {
		global $wpdb;
		$values = array( $wpdb->prepare( "(%s, %s, 'home', '', 0, %s, 'indexable')", md5( 'home' ), home_url( '/' ), '2020-01-01 00:00:00' ) );
		for ( $i = 1; $i <= $posts; $i++ ) {
			$url      = home_url( "/lab-$i/" );
			$values[] = $wpdb->prepare( "(%s, %s, 'post', 'post', %d, %s, %s)", md5( $url ), $url, 1000000 + $i, gmdate( 'Y-m-d H:i:s', 1600000000 + $i * 60 ), $status );
		}
		foreach ( array_chunk( $values, 1000 ) as $chunk ) {
			$wpdb->query( 'INSERT INTO ' . Lifecycle::table() . ' (url_hash, url, object_type, object_subtype, object_id, modified, local_status) VALUES ' . implode( ',', $chunk ) );
		}
		Status::forget_counts();
	}

	/**
	 * Prepared table for some query arguments.
	 *
	 * @param array<string, string> $query Arguments.
	 */
	private function table( array $query = array() ): PagesTable {
		$table = new PagesTable( $query );
		$table->prepare_items();
		return $table;
	}

	public function test_pages_of_fifty_in_rank_order(): void {
		$this->seed( 119 );
		$first = $this->table();
		$this->assertCount( 50, $first->items );
		$this->assertSame( 'home', $first->items[0]['object_type'] );
		$this->assertStringEndsWith( '/lab-119/', $first->items[1]['url'] );
		$this->assertCount( 20, $this->table( array( 'paged' => '3' ) )->items );
		$this->assertSame( 120, $first->get_pagination_arg( 'total_items' ) );
	}

	public function test_filter_search_and_sort(): void {
		$this->seed( 5, 'noindex' );
		$this->seed_extra();
		$this->assertCount( 5, $this->table( array( 'local' => 'noindex' ) )->items );
		$this->assertCount( 1, $this->table( array( 's' => 'other-page' ) )->items );
		$this->assertCount( 5, $this->table( array( 's' => 'lab-' ) )->items );
		$this->assertCount( 0, $this->table( array( 'local' => 'robots' ) )->items );
		ob_start();
		$this->table( array( 'local' => 'robots' ) )->display_rows_or_placeholder();
		$this->assertStringContainsString( 'No pages match these filters.', (string) ob_get_clean() );
	}

	public function test_sort_by_checked_ascending(): void {
		$this->seed( 2 );
		global $wpdb;
		$wpdb->query( 'UPDATE ' . Lifecycle::table() . " SET local_checked = '2021-01-01 00:00:00' WHERE url LIKE '%lab-1/'" );
		$wpdb->query( 'UPDATE ' . Lifecycle::table() . " SET local_checked = '2022-01-01 00:00:00' WHERE url LIKE '%lab-2/'" );
		$items   = $this->table(
			array(
				'orderby' => 'checked',
				'order'   => 'asc',
			)
		)->items;
		$checked = array_values( array_filter( wp_list_pluck( $items, 'local_checked' ) ) );
		$this->assertSame( array( '2021-01-01 00:00:00', '2022-01-01 00:00:00' ), $checked );
	}

	public function test_gone_rows_are_not_listed(): void {
		$this->seed( 3 );
		global $wpdb;
		$wpdb->query( 'UPDATE ' . Lifecycle::table() . " SET gone = 1 WHERE url LIKE '%lab-1/'" );
		$this->assertCount( 3, $this->table()->items );
	}

	/**
	 * The table's HTML for the rows on page one.
	 */
	private function html(): string {
		$table = $this->table();
		ob_start();
		$table->display();
		return (string) ob_get_clean();
	}

	public function test_indexnow_column_reads_off_with_the_switch_off(): void {
		$this->seed( 3 );
		$html = $this->html();
		$this->assertSame( 4, substr_count( $html, '>Off<' ) );
		$this->assertStringNotContainsString( 'perfindex-send', $html );
		$this->assertStringNotContainsString( 'perfindex_send', $html );
	}

	public function test_indexnow_cell_per_state_and_actions_while_on(): void {
		update_option( Key::SWITCH_OPTION, '1' );
		$this->seed( 6 );
		global $wpdb;
		$set = static function ( int $n, string $sql ) use ( $wpdb ): void {
			$wpdb->query( 'UPDATE ' . Lifecycle::table() . ' SET ' . $sql . " WHERE url LIKE '%/lab-$n/'" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		};
		$set( 1, "indexnow_state = 'queued'" );
		$set( 2, "indexnow_state = 'waiting', indexnow_code = 429, indexnow_detail = 'Waiting: 429', indexnow_next_try = '2030-01-01 10:00:00'" );
		$set( 3, "indexnow_state = 'sent', indexnow_code = 202, indexnow_sent = '2030-01-01 10:00:00'" );
		$set( 4, "indexnow_state = 'skipped', indexnow_detail = 'Not sent: Noindex'" );
		$set( 5, "indexnow_state = 'failed', indexnow_code = 403, indexnow_detail = 'https://example.org/key.txt'" );
		$html = $this->html();
		$this->assertStringContainsString( '>Queued<', $html );
		$this->assertStringContainsString( 'Waiting: 429, next try', $html );
		$this->assertStringContainsString( 'the engines are still verifying the key', $html );
		$this->assertStringContainsString( 'Not sent: Noindex', $html );
		$this->assertStringContainsString( 'The key file could not be read at https://example.org/key.txt', $html );
		$this->assertStringContainsString( 'a security or caching plugin may be blocking', $html );
		$this->assertStringNotContainsString( '>Off<', $html );
		preg_match_all( '#<td[^>]*column-indexnow[^>]*>(.*?)</td>#s', $html, $cells );
		$this->assertCount( 7, $cells[1] );
		$this->assertStringNotContainsString( 'indexed', strtolower( implode( ' ', $cells[1] ) ) );
		$this->assertSame( 7, substr_count( $html, 'Send to IndexNow</button>' ) );
		$this->assertSame( 1, substr_count( $html, 'Retry</button>' ) );
		$this->assertStringContainsString( 'value="perfindex_send"', $html );
	}

	/**
	 * One more row, named apart from the lab ones.
	 */
	private function seed_extra(): void {
		global $wpdb;
		$url = home_url( '/other-page/' );
		$wpdb->query( $wpdb->prepare( 'INSERT INTO ' . Lifecycle::table() . " (url_hash, url, object_type, object_subtype, object_id, modified, local_status) VALUES (%s, %s, 'post', 'page', 1, '2020-01-01 00:00:00', 'indexable')", md5( $url ), $url ) );
	}

	/**
	 * The screen's own queries stay within SPEC §10's budget.
	 *
	 * @dataProvider sizes
	 *
	 * @param int $rows Rows to seed.
	 */
	public function test_query_budget( int $rows ): void {
		$this->seed( $rows );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$count      = 0;
		$mine       = Lifecycle::table();
		$count_ours = static function ( $query ) use ( &$count, $mine ) {
			if ( str_contains( $query, $mine ) || str_contains( $query, 'perfindex_' ) ) {
				++$count;
			}
			return $query;
		};
		add_filter( 'query', $count_ours );
		ob_start();
		Screen::render();
		ob_end_clean();
		remove_filter( 'query', $count_ours );
		$this->assertLessThanOrEqual( 8, $count );
	}

	/**
	 * Sizes of the table.
	 *
	 * @return array<string, array{int}>
	 */
	public static function sizes(): array {
		return array(
			'5,000'  => array( 5000 ),
			'20,000' => array( 20000 ),
		);
	}

	public function test_subscriber_is_refused(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$handler = static function ( $message, $title, $args ) {
			throw new \RuntimeException( (string) ( $args['response'] ?? 0 ) ); // phpcs:ignore WordPress.Security.EscapeOutput
		};
		add_filter(
			'wp_die_handler',
			static function () use ( $handler ) {
				return $handler;
			}
		);
		$this->expectExceptionMessage( '403' );
		Screen::render();
	}
}

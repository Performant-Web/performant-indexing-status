<?php
/**
 * The Pages tab: paging, filters, search, sort, the query budget, the capability (SPEC F8).
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus\Tests\Admin;

use Performant\IndexingStatus\Admin\PagesTable;
use Performant\IndexingStatus\Admin\Screen;
use Performant\IndexingStatus\Google\Credentials;
use Performant\IndexingStatus\IndexNow\Key;
use Performant\IndexingStatus\Jobs\InspectJob;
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
		$wpdb->query( 'ROLLBACK' ); // DROP TABLE commits: undo this test's writes first, or they leak into later tests.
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
	 * A plain 200 is "Sent" with no verifying note (F4), and a waiting row with no detail reads "next try" without a
	 * leading comma.
	 */
	public function test_indexnow_cell_for_a_200_sent_row_and_a_waiting_row_without_detail(): void {
		update_option( Key::SWITCH_OPTION, '1' );
		$this->seed( 2 );
		global $wpdb;
		$wpdb->query( 'UPDATE ' . Lifecycle::table() . " SET indexnow_state = 'sent', indexnow_code = 200, indexnow_sent = '2030-01-01 10:00:00' WHERE url LIKE '%/lab-1/'" );
		$wpdb->query( 'UPDATE ' . Lifecycle::table() . " SET indexnow_state = 'waiting', indexnow_code = NULL, indexnow_detail = '', indexnow_next_try = '2030-01-01 10:00:00' WHERE url LIKE '%/lab-2/'" );
		$format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		$when   = (string) wp_date( $format, (int) strtotime( '2030-01-01 10:00:00 UTC' ) );
		$html   = $this->html();
		$this->assertStringContainsString( 'Sent ' . $when, $html );
		$this->assertStringNotContainsString( 'verifying', $html );
		$this->assertStringContainsString( 'next try ' . $when, $html );
		$this->assertStringNotContainsString( ', next try', $html );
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
	 * The screen's queries stay within SPEC §10's budget: every query Screen::render() makes, minus core's own
	 * queries for the same screen with our table empty. The first page holds real posts and terms, so the title
	 * lookups run (SPEC F8: "titles … within the query budget").
	 *
	 * The Google filter case runs the filtered query the Pages tab makes when a reason is chosen (SPEC F6).
	 *
	 * @dataProvider sizes
	 *
	 * @param int    $rows   Rows to seed.
	 * @param string $google A Google filter, or '' for none.
	 */
	public function test_query_budget( int $rows, string $google ): void {
		global $wpdb;
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$saved_get = $_GET; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- restored below.
		// Oldest local check first, so the three terms seeded below land on page one (F1 ranks terms last).
		$_GET = array(
			'orderby' => 'checked',
			'order'   => 'asc',
		);
		if ( '' !== $google ) {
			$_GET['google'] = $google;
		}

		$this->delete_plugin_options();
		// Connected, so the per-row Property::state() call in the Google column is inside the budget.
		$this->connect( true );
		list( $baseline ) = $this->render_counting_queries();

		$this->seed( $rows );
		$this->point_first_page_at_real_objects();
		if ( '' !== $google ) {
			// After the first page is made, so the terms on it carry the reason too and the filter keeps them.
			$wpdb->query( $wpdb->prepare( 'UPDATE ' . Lifecycle::table() . " SET google_reason = %s, google_verdict = 'neutral' WHERE object_type IN ('post', 'term')", $google ) );
		}
		list( $with, $html ) = $this->render_counting_queries();
		$_GET                = $saved_get;

		$this->assertStringContainsString( 'Budget term', $html, 'the terms on page one were listed, so their titles were looked up' );
		$this->assertLessThanOrEqual( 8, $with - $baseline, "Screen::render() made $with queries, the empty baseline $baseline" );
	}

	/**
	 * Render the screen with a cold object cache, counting every query it makes.
	 *
	 * @return array{0: int, 1: string} The number of queries and the HTML.
	 */
	private function render_counting_queries(): array {
		wp_cache_flush();
		$count   = 0;
		$counter = static function ( $query ) use ( &$count ) {
			++$count;
			return $query;
		};
		add_filter( 'query', $counter );
		ob_start();
		Screen::render();
		$html = (string) ob_get_clean();
		remove_filter( 'query', $counter );
		return array( $count, $html );
	}

	/**
	 * Remove the plugin's options, so the baseline has none of them.
	 */
	private function delete_plugin_options(): void {
		foreach ( array( Status::STATE_OPTION, Status::KEEP_OPTION, Credentials::OPTION, Credentials::PROPERTY_OPTION, Key::SWITCH_OPTION, 'perfindex_job_' . InspectJob::NAME ) as $option ) {
			delete_option( $option );
		}
	}

	/**
	 * Make the rows that sort first by check time real: 50 posts, of which the first three become terms.
	 */
	private function point_first_page_at_real_objects(): void {
		global $wpdb;
		$table    = Lifecycle::table();
		$post_ids = self::factory()->post->create_many( 50 );
		$term_ids = array();
		for ( $i = 1; $i <= 3; $i++ ) {
			$term_ids[] = self::factory()->term->create(
				array(
					'taxonomy' => 'category',
					'name'     => 'Budget term ' . wp_generate_password( 8, false ) . " $i",
				)
			);
		}
		$wpdb->query( "UPDATE {$table} SET local_checked = modified" );
		$ids = array_map( 'intval', $wpdb->get_col( "SELECT id FROM {$table} WHERE object_type = 'post' ORDER BY modified DESC, id DESC LIMIT 50" ) );
		$wpdb->query( "UPDATE {$table} SET local_checked = '1999-01-01 00:00:00' WHERE id IN (" . implode( ',', $ids ) . ')' );
		foreach ( $ids as $n => $id ) {
			if ( $n < 3 ) {
				$wpdb->update(
					$table,
					array(
						'object_type'    => 'term',
						'object_subtype' => 'category',
						'object_id'      => $term_ids[ $n ],
					),
					array( 'id' => $id )
				);
			} else {
				$wpdb->update( $table, array( 'object_id' => $post_ids[ $n ] ), array( 'id' => $id ) );
			}
		}
	}

	/**
	 * Sizes of the table.
	 *
	 * @return array<string, array{int, string}> Rows, and the Google filter ('' for none).
	 */
	public static function sizes(): array {
		return array(
			'5,000'          => array( 5000, '' ),
			'20,000'         => array( 20000, '' ),
			'5,000 crawled'  => array( 5000, 'crawled' ),
			'20,000 crawled' => array( 20000, 'crawled' ),
		);
	}

	public function test_foot_renders_the_keep_data_box_and_diagnostics(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		ob_start();
		Screen::render();
		$html = (string) ob_get_clean();
		$this->assertMatchesRegularExpression( '/<input type="checkbox" class="perfindex-keep-data" disabled>/', $html );
		$this->assertStringContainsString( '<textarea readonly', $html );
		$this->assertStringContainsString( 'Copy diagnostics', $html );
		update_option( 'perfindex_keep_data', '1', false );
		ob_start();
		Screen::render();
		$this->assertStringContainsString( 'perfindex-keep-data" disabled checked=\'checked\'', (string) ob_get_clean() );
		delete_option( 'perfindex_keep_data' );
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

	/**
	 * Store a fake key and property, or remove them.
	 *
	 * @param bool $on Connected or not.
	 */
	private function connect( bool $on ): void {
		if ( $on ) {
			update_option( Credentials::OPTION, wp_json_encode( array( 'client_email' => 'a@b.iam.gserviceaccount.com', 'private_key' => 'k' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
			update_option( Credentials::PROPERTY_OPTION, 'sc-domain:example.org' );
		} else {
			delete_option( Credentials::OPTION );
			delete_option( Credentials::PROPERTY_OPTION );
		}
	}

	/**
	 * Seed a row with Google columns and return the table's HTML.
	 *
	 * @param array<string, mixed> $google Columns.
	 */
	private function google_cell( array $google ): string {
		global $wpdb;
		$this->seed( 1 );
		if ( $google ) { // wpdb on WordPress 6.8 sends an empty SET to the database.
			$wpdb->update( Lifecycle::table(), $google, array( 'object_type' => 'post' ) );
		}
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		ob_start();
		( new PagesTable( array() ) )->render();
		return (string) ob_get_clean();
	}

	public function test_google_filter_lists_its_rows_and_counts(): void {
		global $wpdb;
		$this->seed( 4 );
		$set = array(
			'lab-1' => array( 'google_verdict' => 'pass' ),
			'lab-2' => array( 'google_verdict' => 'neutral', 'google_reason' => 'crawled', 'google_coverage' => 'Crawled - currently not indexed' ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
			'lab-3' => array( 'google_reason' => 'not-in-property' ),
		);
		foreach ( $set as $slug => $cols ) {
			$wpdb->update( Lifecycle::table(), $cols, array( 'url' => home_url( "/$slug/" ) ) );
		}
		$expect = array( 'indexed' => 1, 'crawled' => 1, 'not-in-property' => 1, 'not-checked' => 2, 'noindex' => 0 ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
		foreach ( $expect as $value => $n ) {
			$this->assertCount( $n, $this->table( array( 'google' => $value ) )->items, $value );
		}
		$this->assertCount( 5, $this->table( array( 'google' => 'bogus' ) )->items );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		ob_start();
		( new PagesTable( array() ) )->render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'All Google results', $html );
		$this->assertStringContainsString( 'Not checked (2)', $html );
		$this->assertStringContainsString( 'Crawled, not indexed (1)', $html );
		$this->assertStringContainsString( 'Excluded by noindex (0)', $html );
	}

	/**
	 * Screen::render() sends tab=reasons to the Reasons tab, not the Pages table (SPEC F8). ReasonsTabTest renders the
	 * tab directly, so only this case fails when the routing in Screen::tab() is removed.
	 */
	public function test_reasons_tab_is_routed_from_the_address(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->seed( 3 );
		$saved_get = $_GET; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- restored below.
		$_GET      = array( 'tab' => 'reasons' );
		$html      = $this->render_page();
		$_GET      = $saved_get;
		$this->assertStringContainsString( 'class="perfindex-reasons"', $html );
		$this->assertStringNotContainsString( 'perfindex-url', $html, 'the seeded pages are not listed as a Pages table' );
	}

	/**
	 * Screen::query() passes the address's Google filter to the Pages table, so only the rows with that reason are
	 * listed (SPEC F6). The filter test above passes a query array; this one goes through the address.
	 */
	public function test_google_filter_from_the_address_lists_only_its_rows(): void {
		global $wpdb;
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->seed( 2 );
		$wpdb->update( Lifecycle::table(), array( 'google_verdict' => 'neutral', 'google_reason' => 'crawled' ), array( 'url' => home_url( '/lab-1/' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- short.
		$wpdb->update( Lifecycle::table(), array( 'google_reason' => 'not-in-property' ), array( 'url' => home_url( '/lab-2/' ) ) );
		$saved_get = $_GET; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- restored below.
		$_GET      = array( 'google' => 'crawled' );
		$html      = $this->render_page();
		$_GET      = $saved_get;
		$this->assertStringContainsString( 'perfindex-url">' . home_url( '/lab-1/' ) . '<', $html );
		$this->assertStringNotContainsString( home_url( '/lab-2/' ), $html, 'the row with another reason is filtered out' );
	}

	public function test_google_cell_shows_reason_cause_fix_and_the_noindex_disagreement(): void {
		$this->connect( true );
		$html = $this->google_cell( array( 'google_verdict' => 'neutral', 'google_reason' => 'noindex', 'google_coverage' => "Excluded by 'noindex' tag", 'google_last_crawl' => '2026-01-01 00:00:00' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
		$this->assertStringContainsString( 'Excluded by noindex', $html );
		$this->assertStringContainsString( 'Google saw a noindex instruction on the page.', $html );
		$this->assertStringContainsString( '<em>Run the local check', $html );
		$this->assertStringContainsString( 'Google saw noindex on January 1, 2026; the page has none now.', $html );
	}

	public function test_google_cell_pass_with_local_robots_disagrees(): void {
		global $wpdb;
		$this->connect( true );
		$this->seed( 1, 'robots' );
		$wpdb->update( Lifecycle::table(), array( 'google_verdict' => 'pass' ), array( 'object_type' => 'post' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		ob_start();
		( new PagesTable( array() ) )->render();
		$this->assertStringContainsString( 'Google will drop this page at its next visit.', (string) ob_get_clean() );
	}

	public function test_google_column_lines(): void {
		$this->connect( true );
		$html = $this->google_cell( array( 'google_verdict' => 'pass', 'google_checked' => '2026-01-02 03:04:05', 'google_last_crawl' => '2026-01-01 00:00:00', 'google_link' => 'https://search.google.com/x?id=1' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
		$this->assertStringContainsString( '<strong>Indexed</strong>', $html );
		$this->assertStringContainsString( 'Checked January 2, 2026', $html );
		$this->assertStringContainsString( 'Last crawled January 1, 2026', $html );
		$this->assertStringContainsString( 'Open in Search Console', $html );
		$this->assertStringContainsString( 'Check this URL', $html );
		$this->assertStringContainsString( 'Not checked', $html, 'the home row was never inspected' );
	}

	public function test_google_column_not_indexed_and_canonical(): void {
		$this->connect( true );
		$html = $this->google_cell( array( 'google_verdict' => 'neutral', 'google_coverage' => 'Odd new state', 'google_canonical' => 'https://e.test/a/', 'google_user_canonical' => 'https://e.test/b/' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
		$this->assertStringContainsString( 'Not indexed', $html );
		$this->assertStringContainsString( 'Odd new state', $html );
		$this->assertStringContainsString( 'Google chose https://e.test/a/', $html );
		$this->assertStringNotContainsString( 'Open in Search Console', $html );
	}

	public function test_google_column_not_in_property(): void {
		$this->connect( true );
		$html = $this->google_cell( array( 'google_reason' => 'not-in-property' ) );
		$this->assertStringContainsString( 'Not checked: Google says this URL isn&#039;t part of the connected property', $html );
	}

	public function test_google_column_and_controls_when_not_connected(): void {
		$this->connect( false );
		$html = $this->google_cell( array() );
		$this->assertStringContainsString( 'Not connected', $html );
		$this->assertStringContainsString( 'tab=google', $html );
		$this->assertStringNotContainsString( 'Check this URL', $html );
		ob_start();
		Screen::render();
		$page = (string) ob_get_clean();
		$this->assertStringNotContainsString( 'Check with Google', $page );
		$this->assertStringNotContainsString( 'Press Check now first', $page );
	}

	public function test_check_with_google_button_and_press_first_line(): void {
		$this->connect( true );
		$this->seed( 1 );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		ob_start();
		Screen::render();
		$page = (string) ob_get_clean();
		$this->assertStringContainsString( 'Check with Google', $page );
		$this->assertStringContainsString( 'Press Check now first', $page );
		Status::update_state( array( 'check_ran' => true ) );
		ob_start();
		Screen::render();
		$this->assertStringNotContainsString( 'Press Check now first', (string) ob_get_clean() );
	}

	public function test_notice_after_a_finished_200_row_run(): void {
		$this->finish_google_run( 200 );
		$this->assertStringContainsString( 'Checked the 200 most recently changed pages', $this->render_page() );
	}

	public function test_notice_for_fewer_than_200_pages(): void {
		$this->finish_google_run( 50 );
		$this->assertStringContainsString( 'Checked all 50 pages with Google', $this->render_page() );
	}

	public function test_notice_shows_once_after_a_run(): void {
		$this->finish_google_run( 50 );
		$this->assertStringContainsString( 'Checked all 50 pages with Google', $this->render_page(), 'the first render after the run shows it' );
		$this->assertStringNotContainsString( 'Checked all 50 pages with Google', $this->render_page(), 'the second render does not: the transient was consumed' );
	}

	/**
	 * Connected, with one row, and a Google run that finished just now over $total pages.
	 *
	 * @param int $total Pages the run checked.
	 */
	private function finish_google_run( int $total ): void {
		$this->connect( true );
		$this->seed( 1 );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		delete_transient( 'perfindex_google_done' );
		update_option(
			'perfindex_job_' . InspectJob::NAME,
			array_merge( (array) get_option( 'perfindex_job_' . InspectJob::NAME, array() ), array( 'running' => false, 'finished' => gmdate( 'Y-m-d H:i:s' ), 'progress' => array( 'done' => $total, 'total' => $total ) ) ) // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
		);
	}

	public function test_skip_box_shows_stored_text_escaped(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		update_option( 'perfindex_skip_patterns', "/a/\n# <b>note</b>" );
		$html = $this->render_page();
		$this->assertStringContainsString( '<details class="perfindex-skip">', $html );
		$this->assertStringContainsString( "/a/\n# &lt;b&gt;note&lt;/b&gt;</textarea>", $html );
	}

	public function test_skip_box_placeholder_when_empty(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		delete_option( 'perfindex_skip_patterns' );
		$this->assertStringContainsString( "placeholder=\"/cart/\n/tag/*/feed/$\"", $this->render_page() );
	}

	public function test_left_out_line_uses_state_and_is_absent_at_zero(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertStringNotContainsString( 'left out by your patterns', $this->render_page() );
		Status::update_state( array( 'left_out_by_patterns' => 1 ) );
		$this->assertStringContainsString( '1 page is left out by your patterns', $this->render_page() );
		Status::update_state( array( 'left_out_by_patterns' => 2 ) );
		$this->assertStringContainsString( '2 pages are left out by your patterns', $this->render_page() );
		Status::update_state( array( 'left_out_by_patterns' => 0 ) );
		$this->assertStringNotContainsString( 'left out by your patterns', $this->render_page() );
	}

	/**
	 * The Pages tab's HTML as an administrator sees it.
	 */
	private function render_page(): string {
		ob_start();
		Screen::render();
		return (string) ob_get_clean();
	}

	public function test_month_archive_filter_and_title(): void {
		$this->seed( 2 );
		global $wpdb;
		$url = home_url( '/2026/12/' );
		$wpdb->query( $wpdb->prepare( 'INSERT INTO ' . Lifecycle::table() . " (url_hash, url, object_type, object_subtype, object_id, modified, local_status) VALUES (%s, %s, 'archive', 'month', 202612, '2026-12-01 00:00:00', 'indexable')", md5( $url ), $url ) );
		Status::forget_counts();

		$items = $this->table( array( 'subtype' => 'month' ) )->items;
		$this->assertCount( 1, $items );
		$this->assertSame( 'archive', $items[0]['object_type'] );

		$last = $this->table()->items;
		$this->assertSame( 'archive', end( $last )['object_type'] );

		ob_start();
		$this->table( array( 'subtype' => 'month' ) )->display_rows();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'December 2026', $html );

		$this->assertStringContainsString( '>Month archive</option>', $this->html() );
	}
}

<?php
/**
 * The IndexNow tab: the log, its pages, Retry all failed, the query budget, the capability (SPEC F8, F5).
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus\Tests\Admin;

use Performant\IndexingStatus\Admin\IndexNowTab;
use Performant\IndexingStatus\Admin\Screen;
use Performant\IndexingStatus\Core\Events;
use Performant\IndexingStatus\IndexNow\Key;
use Performant\IndexingStatus\IndexNow\Log;
use Performant\IndexingStatus\IndexNow\LogExport;
use Performant\IndexingStatus\Lifecycle;
use Performant\IndexingStatus\Status;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- our own tables in tests.

/**
 * Covers Admin\IndexNowTab.
 */
class IndexNowTabTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Lifecycle::log_table() );
		Lifecycle::create_tables();
		$wpdb->query( 'DELETE FROM ' . Lifecycle::table() );
		delete_option( Status::STATE_OPTION );
		delete_option( Key::SWITCH_OPTION );
		Status::forget_counts();
	}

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
	 * Write $n ping entries, each for its own address.
	 *
	 * @param int $n How many.
	 */
	private function pings( int $n ): void {
		for ( $i = 1; $i <= $n; $i++ ) {
			$id = Events::record( Log::KIND, 'ok', 'POST api.indexnow.org: 200', array( 'count' => 1, 'first_url' => "https://example.org/p$i/", 'ms' => 12 ), 200 ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- short.
			Log::attach( $id, array( "https://example.org/p$i/" ) );
		}
	}

	/**
	 * Mark $n tracked rows failed.
	 *
	 * @param int $n How many.
	 */
	private function failed_rows( int $n ): void {
		global $wpdb;
		for ( $i = 1; $i <= $n; $i++ ) {
			$url = home_url( "/f$i/" );
			$wpdb->query( $wpdb->prepare( 'INSERT INTO ' . Lifecycle::table() . " (url_hash, url, object_type, object_subtype, object_id, modified, local_status, indexnow_state) VALUES (%s, %s, 'post', 'post', %d, '2020-01-01 00:00:00', 'indexable', 'failed')", md5( $url ), $url, $i ) );
		}
	}

	/**
	 * The tab's HTML.
	 *
	 * @param int $page Log page.
	 */
	private function html( int $page = 1 ): string {
		ob_start();
		( new IndexNowTab( $page ) )->render();
		return (string) ob_get_clean();
	}

	public function test_log_table_scrolls_inside_its_own_box_on_a_narrow_screen(): void {
		$this->pings( 1 );
		$html = $this->html();
		// A long address makes the table wider than a phone; the box keeps the page from scrolling sideways.
		$this->assertMatchesRegularExpression( '#<div class="perfindex-log-scroll" style="overflow-x:auto"><table class="widefat striped perfindex-log">.*</table></div>#s', $html );
	}

	public function test_twenty_newest_by_id_and_a_page_link(): void {
		$this->pings( 25 );
		$html = $this->html();
		$this->assertSame( 20, substr_count( $html, 'perfindex-log-entry' ) );
		$this->assertStringContainsString( 'https://example.org/p25/', $html );
		$this->assertStringContainsString( 'https://example.org/p6/', $html );
		$this->assertStringNotContainsString( '/p5/<', $html );
		$this->assertLessThan( strpos( $html, '/p24/' ), strpos( $html, '/p25/' ) );
		$this->assertStringContainsString( 'log_page=2', $html );
		$this->assertSame( 5, substr_count( $this->html( 2 ), 'perfindex-log-entry' ) );
	}

	public function test_empty_state(): void {
		$html = $this->html();
		$this->assertStringContainsString( 'No pings yet. Pages you publish or update are sent within a few minutes.', $html );
		$this->assertStringNotContainsString( 'perfindex-log"', $html );
	}

	public function test_retry_all_shows_the_failed_count_only_while_on(): void {
		$this->failed_rows( 2 );
		$this->assertStringNotContainsString( 'Retry all failed', $this->html() );
		update_option( Key::SWITCH_OPTION, '1' );
		$this->assertStringContainsString( 'Retry all failed (2)', $this->html() );
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . Lifecycle::table() );
		$this->assertStringNotContainsString( 'Retry all failed', $this->html() );
	}

	public function test_key_file_and_new_key_while_a_key_exists(): void {
		$this->assertStringContainsString( 'A key is made when you switch IndexNow on.', $this->html() );
		Key::ensure();
		$html = $this->html();
		$this->assertStringContainsString( (string) Key::location(), $html );
		$this->assertStringContainsString( 'New key', $html );
	}

	public function test_query_budget(): void {
		$this->pings( 25 );
		$this->failed_rows( 3 );
		update_option( Key::SWITCH_OPTION, '1' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_GET['tab'] = 'indexnow';
		$count       = 0;
		$counter     = static function ( $query ) use ( &$count ) {
			if ( str_contains( $query, Lifecycle::table() ) || str_contains( $query, Lifecycle::log_table() ) || str_contains( $query, 'perfindex_' ) ) {
				++$count;
			}
			return $query;
		};
		add_filter( 'query', $counter );
		ob_start();
		Screen::render();
		ob_end_clean();
		remove_filter( 'query', $counter );
		unset( $_GET['tab'] );
		$this->assertLessThanOrEqual( 8, $count );
	}

	public function test_subscriber_is_refused(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		add_filter(
			'wp_die_handler',
			static function () {
				return static function ( $message, $title, $args ) {
					throw new \RuntimeException( (string) ( $args['response'] ?? 0 ) ); // phpcs:ignore WordPress.Security.EscapeOutput
				};
			}
		);
		$this->expectExceptionMessage( '403' );
		Screen::render();
	}

	public function test_download_link_with_a_nonce_when_there_are_entries(): void {
		$this->pings( 1 );
		$html = $this->html();
		$this->assertMatchesRegularExpression( '#<a class="button" href="[^"]*admin-post\.php\?action=perfindex_download_log(?:&amp;|&\#038;)_wpnonce=[a-f0-9]+">Download log \(CSV\)</a>#', $html );
		preg_match( '#_wpnonce=([a-f0-9]+)#', $html, $match );
		$this->assertNotFalse( wp_verify_nonce( $match[1], LogExport::ACTION ) );
	}

	public function test_download_button_is_disabled_with_no_entries(): void {
		$html = $this->html();
		$this->assertStringContainsString( '<button type="button" class="button" disabled>Download log (CSV)</button>', $html );
		$this->assertStringNotContainsString( 'admin-post.php', $html );
	}

	public function test_log_error_notice_shows_once_then_is_gone(): void {
		set_transient( LogExport::ERROR, 'The log could not be read: boom', 60 );
		$html = $this->html();
		$this->assertSame( 1, substr_count( $html, 'The log could not be read: boom' ) );
		$this->assertStringContainsString( '<div class="notice notice-error inline"><p>The log could not be read: boom</p></div>', $html );
		$this->assertFalse( get_transient( LogExport::ERROR ) );
		$this->assertStringNotContainsString( 'could not be read', $this->html() );
	}
}

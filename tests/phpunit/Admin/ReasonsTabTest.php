<?php
/**
 * The Reasons tab: lines, counts, order, links, empty states, the query budget, the capability (SPEC F8, F6).
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus\Tests\Admin;

use Performant\IndexingStatus\Admin\ReasonsTab;
use Performant\IndexingStatus\Admin\Screen;
use Performant\IndexingStatus\Google\Credentials;
use Performant\IndexingStatus\Lifecycle;
use Performant\IndexingStatus\Status;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- seeding our own table in tests.

/**
 * Covers Admin\ReasonsTab.
 */
class ReasonsTabTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		Lifecycle::create_tables();
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . Lifecycle::table() );
		delete_option( Credentials::OPTION );
		delete_option( Credentials::PROPERTY_OPTION );
		Status::forget_counts();
	}

	public function tear_down() {
		global $wpdb;
		$wpdb->query( 'ROLLBACK' ); // DROP TABLE commits: undo this test's writes first, or they leak into later tests.
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Lifecycle::table() );
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Lifecycle::log_table() );
		delete_option( Lifecycle::VERSION_OPTION );
		delete_option( Credentials::OPTION );
		delete_option( Credentials::PROPERTY_OPTION );
		Status::forget_counts();
		unset( $_GET['tab'] );
		parent::tear_down();
	}

	private function connect(): void {
		update_option( Credentials::OPTION, wp_json_encode( array( 'client_email' => 'a@b.iam.gserviceaccount.com', 'private_key' => 'k' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
		update_option( Credentials::PROPERTY_OPTION, 'sc-domain:example.org' );
	}

	/**
	 * Insert $n rows with one local status and the given Google columns.
	 *
	 * @param int    $n      Rows.
	 * @param string $local  Local status.
	 * @param string $google SQL for the Google columns, "verdict, reason, checked".
	 * @param int    $gone   gone flag.
	 */
	private function seed( int $n, string $local, string $google = 'NULL, NULL, NULL', int $gone = 0 ): void {
		global $wpdb;
		static $seq = 0;

		$values = array();
		for ( $i = 0; $i < $n; $i++ ) {
			++$seq;
			$url      = home_url( "/p-$seq/" );
			$values[] = $wpdb->prepare( "(%s, %s, 'post', 'page', %d, '2020-01-01 00:00:00', %s, %d, ", md5( $url ), $url, $seq, $local, $gone ) . $google . ')';
		}
		$wpdb->query( 'INSERT INTO ' . Lifecycle::table() . ' (url_hash, url, object_type, object_subtype, object_id, modified, local_status, gone, google_verdict, google_reason, google_checked) VALUES ' . implode( ',', $values ) );
		Status::forget_counts();
	}

	private function html(): string {
		ob_start();
		( new ReasonsTab() )->render();
		return (string) ob_get_clean();
	}

	public function test_lines_counts_order_and_links(): void {
		$this->connect();
		$this->seed( 2, 'indexable', "'pass', NULL, '2024-01-01 00:00:00'" );
		$this->seed( 3, 'noindex', "'neutral', 'crawled', '2024-01-01 00:00:00'" );
		$this->seed( 1, 'indexable', "'fail', 'noindex', '2024-01-01 00:00:00'" );
		$this->seed( 1, 'redirect', "NULL, 'not-in-property', '2024-01-01 00:00:00'" );
		$this->seed( 4, 'new' );
		$this->seed( 9, 'error', "'pass', NULL, '2024-01-01 00:00:00'", 1 );
		$html = $this->html();

		$this->assertMatchesRegularExpression( '/google=indexed">Indexed<\/a> <strong>2<\/strong>.*google=crawled">Crawled, not indexed<\/a> <strong>3<\/strong>.*google=noindex">Excluded by noindex<\/a> <strong>1<\/strong>.*google=not-in-property">Not in the connected property<\/a> <strong>1<\/strong>.*google=not-checked">Not checked<\/a> <strong>4<\/strong>/s', $html );
		$this->assertStringContainsString( 'Google read the page and chose not to keep it.', $html );
		$this->assertStringNotContainsString( 'google=redirect', $html, 'zero-count lines are left out' );
		$this->assertStringContainsString( 'tab=pages', $html );

		$this->assertMatchesRegularExpression( '/local=new">Not checked<\/a> <strong>4<\/strong>.*local=redirect">Redirects<\/a> <strong>1<\/strong>.*local=noindex">Noindex<\/a> <strong>3<\/strong>.*local=indexable">Can be indexed<\/a> <strong>3<\/strong>/s', $html );
		$this->assertStringContainsString( 'Link to the target instead.', $html );
		$this->assertStringNotContainsString( 'local=error', $html, 'gone rows are not counted' );
		$this->assertLessThan( strpos( $html, 'On this site' ), strpos( $html, 'google=indexed' ), 'the Google group comes first' );
	}

	public function test_empty_before_any_check(): void {
		$this->assertStringContainsString( 'No pages tracked yet. Check now lists them.', $this->html() );
	}

	public function test_google_not_connected(): void {
		$this->seed( 2, 'indexable' );
		$html = $this->html();
		$this->assertStringContainsString( 'Not connected', $html );
		$this->assertStringContainsString( 'tab=google', $html );
		$this->assertStringContainsString( 'local=indexable', $html );
	}

	public function test_connected_and_nothing_inspected(): void {
		$this->connect();
		$this->seed( 2, 'indexable' );
		$html = $this->html();
		$this->assertStringContainsString( 'Not checked with Google yet.', $html );
		$this->assertStringNotContainsString( 'google=not-checked', $html );
	}

	public function test_screen_shows_the_tab_second(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_GET['tab'] = 'reasons';
		$this->seed( 1, 'indexable' );
		ob_start();
		Screen::render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'perfindex-reasons', $html );
		$this->assertLessThan( strpos( $html, '>IndexNow<' ), strpos( $html, '>Reasons<' ) );
		$this->assertLessThan( strpos( $html, '>Reasons<' ), strpos( $html, '>Pages<' ) );
	}

	/**
	 * The tab stays within SPEC §10's query budget.
	 *
	 * @dataProvider sizes
	 *
	 * @param int $rows Rows to seed.
	 */
	public function test_query_budget( int $rows ): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->connect();
		$_GET['tab'] = 'reasons';
		$this->seed( $rows, 'indexable', "'neutral', 'crawled', '2024-01-01 00:00:00'" );
		wp_cache_flush();
		$count   = 0;
		$counter = static function ( $query ) use ( &$count ) {
			++$count;
			return $query;
		};
		add_filter( 'query', $counter );
		ob_start();
		( new ReasonsTab() )->render();
		ob_end_clean();
		remove_filter( 'query', $counter );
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
		add_filter(
			'wp_die_handler',
			static function () {
				return static function ( $message, $title, $args ) {
					throw new \RuntimeException( (string) ( $args['response'] ?? 0 ) ); // phpcs:ignore WordPress.Security.EscapeOutput
				};
			}
		);
		$_GET['tab'] = 'reasons';
		$this->expectExceptionMessage( '403' );
		Screen::render();
	}
}

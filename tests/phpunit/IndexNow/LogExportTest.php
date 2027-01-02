<?php
/**
 * IndexNow\LogExport: the CSV download of the ping log (SPEC F10).
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus\Tests\IndexNow;

use Performant\IndexingStatus\Core\Events;
use Performant\IndexingStatus\IndexNow\Log;
use Performant\IndexingStatus\IndexNow\LogExport;
use Performant\IndexingStatus\Lifecycle;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders -- our own table in tests.

/**
 * Covers IndexNow\LogExport.
 */
class LogExportTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Lifecycle::log_table() );
		Lifecycle::create_tables();
		delete_transient( LogExport::ERROR );
	}

	public function tear_down() {
		global $wpdb;
		$wpdb->query( 'ROLLBACK' ); // DROP TABLE commits: undo this test's writes first, or they leak into later tests.
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Lifecycle::log_table() );
		delete_option( Lifecycle::VERSION_OPTION );
		delete_transient( LogExport::ERROR );
		parent::tear_down();
	}

	private function ping( int $urls, int $code = 200, string $prefix = 'a' ): int {
		$list = array();
		for ( $i = 1; $i <= $urls; $i++ ) {
			$list[] = "https://example.org/{$prefix}{$i}/";
		}
		$data = array(
			'count' => $urls,
			'ms'    => 42,
		);
		$id   = Events::record( Log::KIND, 200 === $code ? 'ok' : 'failed', 'POST: ' . $code, $data, $code );
		Log::attach( $id, $list );
		return $id;
	}

	/**
	 * The file the download would send, as rows.
	 *
	 * @return array<int, array<int, string>>
	 */
	private function export(): array {
		$stream = fopen( 'php://temp', 'w+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$newest = Log::newest_id();
		LogExport::write( $stream, $newest, Log::walk( $newest, 0, LogExport::PAGE ) );
		rewind( $stream );
		$rows = array();
		$row  = fgetcsv( $stream, 0, ',', '"', '' );
		while ( false !== $row ) {
			$rows[] = $row;
			$row    = fgetcsv( $stream, 0, ',', '"', '' );
		}
		return $rows;
	}

	public function test_lines_one_per_url_newest_entry_first() {
		$this->ping( 2, 200, 'a' );
		$this->ping( 1, 200, 'b' );
		$this->ping( 100, 200, 'c' );
		$rows = $this->export();
		$this->assertCount( 104, $rows );
		$this->assertSame( array( 'time_utc', 'code', 'result', 'milliseconds', 'url', 'detail' ), $rows[0] );
		$this->assertSame( 'https://example.org/c1/', $rows[1][4] );
		$this->assertSame( 'https://example.org/b1/', $rows[101][4] );
		$this->assertSame( 'https://example.org/a2/', $rows[103][4] );
		$this->assertSame( '200', $rows[1][1] );
		$this->assertSame( '42', $rows[1][3] );
		$this->assertSame( '', $rows[1][5] );
	}

	public function test_a_failed_entry_carries_the_text_and_fix() {
		$id = $this->ping( 2, 403 );
		Events::add_data( $id, array( 'key_address' => 'https://example.org/key.txt' ) );
		$rows = $this->export();
		$this->assertCount( 3, $rows );
		foreach ( array( 1, 2 ) as $i ) {
			$this->assertSame( '403', $rows[ $i ][1] );
			$this->assertStringStartsWith( 'The key file could not be read', $rows[ $i ][5] );
			$this->assertStringContainsString( Log::FIX_403, $rows[ $i ][5] );
		}
	}

	public function test_a_formula_is_guarded() {
		$id = $this->ping( 1, 0 );
		Events::add_data( $id, array( 'urls' => array( '=HYPERLINK("x")' ) ) );
		global $wpdb;
		$wpdb->query( 'UPDATE ' . Lifecycle::log_table() . ' SET code = NULL WHERE id = ' . $id );
		$rows = $this->export();
		$this->assertSame( '', $rows[1][1] );
		$this->assertSame( "'=HYPERLINK(\"x\")", $rows[1][4] );
	}

	public function test_no_entries_gives_the_header_only() {
		$this->assertCount( 1, $this->export() );
	}

	public function test_other_kinds_are_left_out() {
		$this->ping( 1 );
		Events::record( 'google', 'ok', 'inspect', array( 'urls' => array( 'https://example.org/g/' ) ) );
		Events::record( 'check', 'ok', 'summary', array( 'urls' => array( 'https://example.org/s/' ) ) );
		$this->assertCount( 2, $this->export() );
	}

	public function test_a_thousand_entries_in_flat_memory() {
		global $wpdb;
		$table = Lifecycle::log_table();
		$urls  = array();
		for ( $i = 1; $i <= 100; $i++ ) {
			$urls[] = "https://example.org/p{$i}/";
		}
		$json = array(
			'urls' => $urls,
			'ms'   => 5,
		);
		$data = $wpdb->_real_escape( (string) wp_json_encode( $json ) );
		$wpdb->query( "INSERT INTO {$table} (created, kind, result, code, message, data) VALUES " . implode( ',', array_fill( 0, 1000, "(UTC_TIMESTAMP(), 'indexnow', 'ok', 200, 'x', '{$data}')" ) ) );

		$stream = fopen( 'php://temp', 'w+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$newest = Log::newest_id();
		$start  = microtime( true );
		$first  = Log::walk( $newest, 0, LogExport::PAGE );
		$count  = 0;
		$after  = null;
		// Measure the memory after the first page is written, by wrapping the walk.
		$probe = static function () use ( &$after ) {
			$after ??= memory_get_usage();
		};
		add_filter(
			'query',
			static function ( $q ) use ( $probe ) {
				$probe();
				return $q;
			}
		);
		LogExport::write( $stream, $newest, $first );
		$end = memory_get_usage();
		$this->assertLessThan( 10, microtime( true ) - $start );
		rewind( $stream );
		while ( false !== fgets( $stream ) ) {
			++$count;
		}
		$this->assertSame( 100001, $count );
		$this->assertLessThan( 2 * 1024 * 1024, $end - $after );
	}

	public function test_refusals_are_403_and_write_nothing() {
		$this->ping( 1 );
		$die = static function () {
			return static function ( $message, $title, $args ) {
				throw new \RuntimeException( (string) ( $args['response'] ?? 0 ) ); // phpcs:ignore WordPress.Security.EscapeOutput
			};
		};
		add_filter( 'wp_die_handler', $die );
		$cases = array(
			'no nonce'    => array( 'administrator', '' ),
			'wrong nonce' => array( 'administrator', 'nope' ),
			'subscriber'  => array( 'subscriber', 'valid' ),
			'logged out'  => array( null, 'valid' ),
		);
		foreach ( $cases as $name => $case ) {
			list( $role, $nonce ) = $case;
			wp_set_current_user( $role ? self::factory()->user->create( array( 'role' => $role ) ) : 0 );
			$_REQUEST['_wpnonce'] = 'valid' === $nonce ? wp_create_nonce( LogExport::ACTION ) : $nonce;
			ob_start();
			try {
				'logged out' === $name ? LogExport::refuse() : LogExport::handle();
				$this->fail( $name . ' was not refused' );
			} catch ( \RuntimeException $e ) {
				$this->assertSame( '403', $e->getMessage(), $name );
			}
			$this->assertSame( '', ob_get_clean(), $name );
		}
		$this->assertTrue( (bool) has_action( 'admin_post_nopriv_' . LogExport::ACTION ) );
		unset( $_REQUEST['_wpnonce'] );
	}

	public function test_a_database_error_on_the_first_read_sends_no_file() {
		$this->ping( 1 );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( LogExport::ACTION );
		add_filter(
			'query',
			static function ( $q ) {
				return 0 === strpos( $q, 'SELECT *' ) ? 'SELECT broken FROM nowhere_perfindex' : $q;
			}
		);
		add_filter(
			'wp_redirect',
			static function ( $location ) {
				throw new \RuntimeException( $location ); // phpcs:ignore WordPress.Security.EscapeOutput
			}
		);
		ob_start();
		try {
			LogExport::handle();
			$this->fail( 'no redirect' );
		} catch ( \RuntimeException $e ) {
			$this->assertStringContainsString( 'tab=indexnow', $e->getMessage() );
		}
		$this->assertSame( '', ob_get_clean() );
		$this->assertStringStartsWith( 'The log could not be read: ', (string) get_transient( LogExport::ERROR ) );
		unset( $_REQUEST['_wpnonce'] );
	}
}

<?php
/**
 * The event log (CORE C6): write, read, prune.
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus\Tests\Core;

use Performant\IndexingStatus\Core\Events;
use Performant\IndexingStatus\Lifecycle;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders -- our own table in tests.

/**
 * Covers Core\Events.
 */
class EventsTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		// Real tables, not the suite's temporary ones.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Lifecycle::log_table() );
		Lifecycle::create_tables();
	}

	public function tear_down() {
		global $wpdb;
		$wpdb->query( 'ROLLBACK' ); // DROP TABLE commits: undo this test's writes first, or they leak into later tests.
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Lifecycle::log_table() );
		delete_option( Lifecycle::VERSION_OPTION );
		parent::tear_down();
	}

	public function test_record_stores_every_field_and_recent_is_newest_first() {
		$first  = Events::record( 'check', 'ok', 'Checked 3', array( 'rows' => 3 ) );
		$second = Events::failure( 'check_row', 'No answer', array(), 504 );

		$rows = Events::recent();

		$this->assertSame( array( $second, $first ), array_column( $rows, 'id' ) );
		$this->assertSame( 'failed', $rows[0]['result'] );
		$this->assertSame( 504, $rows[0]['code'] );
		$this->assertSame( 'check_row', $rows[0]['kind'] );
		$this->assertNull( $rows[1]['code'] );
		$this->assertSame( 'Checked 3', $rows[1]['message'] );
		$this->assertSame( array( 'rows' => 3 ), $rows[1]['data'] );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $rows[1]['created'] );
		$this->assertCount( 1, Events::recent( null, 1 ) );
		$this->assertSame( array( $first ), array_column( Events::recent( null, 5, 1 ), 'id' ) );
	}

	public function test_the_cap_drops_the_oldest_by_id() {
		global $wpdb;
		$table = Lifecycle::log_table();
		$first = Events::record( 'check', 'ok', 'first' );
		$now   = gmdate( 'Y-m-d H:i:s' );
		$wpdb->query( "INSERT INTO {$table} (created, kind, result, message) VALUES " . implode( ',', array_fill( 0, 998, "('{$now}','check','ok','filler')" ) ) );
		$this->assertSame( 999, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ) );
		Events::record( 'check', 'ok', 'thousandth' );
		$this->assertSame( 1000, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ) );

		Events::record( 'check', 'ok', 'one too many' );

		$this->assertSame( 1000, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ) );
		$this->assertNull( $wpdb->get_var( "SELECT id FROM {$table} WHERE id = {$first}" ) );
	}

	public function test_entries_older_than_30_days_go_on_the_next_write() {
		global $wpdb;
		$table = Lifecycle::log_table();
		$old   = Events::record( 'check', 'ok', 'old' );
		$young = Events::record( 'check', 'ok', 'young' );
		$wpdb->update( $table, array( 'created' => gmdate( 'Y-m-d H:i:s', time() - 31 * DAY_IN_SECONDS ) ), array( 'id' => $old ) );
		$wpdb->update( $table, array( 'created' => gmdate( 'Y-m-d H:i:s', time() - 29 * DAY_IN_SECONDS ) ), array( 'id' => $young ) );

		$new = Events::record( 'check', 'ok', 'new' );

		$this->assertSame( array( $new, $young ), array_column( Events::recent(), 'id' ) );
	}

	public function test_recent_filters_by_kind() {
		Events::record( 'check', 'ok', 'a' );
		$row = Events::record( 'check_row', 'failed', 'b' );

		$this->assertSame( array( $row ), array_column( Events::recent( 'check_row' ), 'id' ) );
	}

	public function test_add_data_merges_keys() {
		$id = Events::record(
			'check',
			'ok',
			'a',
			array(
				'a' => 1,
				'b' => 2,
			)
		);

		Events::add_data(
			$id,
			array(
				'b'    => 3,
				'urls' => array( 'x' ),
			)
		);

		$this->assertSame(
			array(
				'a'    => 1,
				'b'    => 3,
				'urls' => array( 'x' ),
			),
			Events::recent()[0]['data']
		);
	}

	public function test_a_long_message_is_cut_to_255_characters() {
		Events::record( 'check', 'ok', str_repeat( 'é', 300 ) );

		$this->assertSame( 255, mb_strlen( Events::recent()[0]['message'] ) );
	}

	public function test_a_missing_table_is_silent() {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Lifecycle::log_table() );
		$errors = $wpdb->show_errors( true );
		ob_start();

		$id   = Events::record( 'check', 'ok', 'a' );
		$rows = Events::recent();
		Events::add_data( 1, array( 'a' => 1 ) );

		$printed = ob_get_clean();
		$wpdb->show_errors( $errors );
		$this->assertSame( 0, $id );
		$this->assertSame( array(), $rows );
		$this->assertSame( '', $printed );
	}
}

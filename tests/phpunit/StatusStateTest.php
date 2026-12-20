<?php
/**
 * The run state option behind the status header (SPEC §9).
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus\Tests;

use Performant\IndexingStatus\Status;
use WP_UnitTestCase;

/**
 * Covers Status::state() and Status::update_state().
 */
class StatusStateTest extends WP_UnitTestCase {

	public function test_missing_state_reads_as_empty() {
		delete_option( Status::STATE_OPTION );
		$this->assertSame( array(), Status::state() );
	}

	public function test_unreadable_state_reads_as_empty() {
		update_option( Status::STATE_OPTION, '{not json', false );
		$this->assertSame( array(), Status::state() );
	}

	public function test_update_merges_and_keeps_other_keys() {
		Status::update_state(
			array(
				'a'           => 1,
				'table_error' => 'x',
			)
		);
		Status::update_state( array( 'table_error' => null ) );

		$this->assertSame(
			array(
				'a'           => 1,
				'table_error' => null,
			),
			Status::state()
		);
	}

	public function test_state_is_stored_with_autoload_off() {
		global $wpdb;
		Status::update_state( array( 'table_error' => 'x' ) );

		$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", Status::STATE_OPTION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertContains( $autoload, array( 'off', 'no' ) );
		$this->assertArrayNotHasKey( Status::STATE_OPTION, wp_load_alloptions() );
	}
}

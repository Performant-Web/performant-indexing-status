<?php
/**
 * A whole check run through Jobs\Checks (SPEC F8).
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus\Tests\Jobs;

use Performant\IndexingStatus\Core\Jobs;
use Performant\IndexingStatus\Jobs\Checks;
use Performant\IndexingStatus\Jobs\Drain;
use Performant\IndexingStatus\Jobs\LocalCheckJob;
use Performant\IndexingStatus\Lifecycle;
use Performant\IndexingStatus\Status;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- our own table in tests.

/**
 * Covers Jobs\Checks.
 */
class ChecksTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		Lifecycle::create_tables();
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . Lifecycle::table() );
		delete_option( Status::STATE_OPTION );
		delete_option( Jobs::OPTION . 'inventory' );
		delete_option( Jobs::OPTION . 'local_check' );
		delete_transient( 'perfindex_robots' );
		wp_clear_scheduled_hook( Drain::HOOK );
		LocalCheckJob::$interval = 0.0;
		add_filter(
			'pre_http_request',
			static function () {
				return array(
					'headers'  => array(),
					'body'     => '<html><head></head></html>',
					'response' => array(
						'code'    => 200,
						'message' => '',
					),
					'cookies'  => array(),
				);
			}
		);
		self::factory()->post->create_many( 3 );
	}

	/**
	 * Run batches until nothing is left, or until $stop returns true.
	 *
	 * @param callable|null $stop Called after each batch.
	 */
	private function run_until_idle( ?callable $stop = null ): void {
		for ( $i = 0; $i < 50; $i++ ) {
			if ( null === Checks::running() ) {
				return;
			}
			foreach ( array( 'inventory', 'local_check' ) as $job ) {
				Jobs::run_batch( $job );
			}
			if ( $stop && $stop() ) {
				return;
			}
		}
	}

	public function test_a_full_run_checks_every_row_and_the_header_turns_green(): void {
		$this->assertTrue( Checks::start_local() );
		$this->assertFalse( Checks::start_local() );
		$this->run_until_idle();
		$this->assertNull( Checks::running() );
		global $wpdb;
		$rows = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Lifecycle::table() . ' WHERE gone = 0' );
		$this->assertGreaterThan( 0, $rows );
		$this->assertSame( 0, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Lifecycle::table() . ' WHERE gone = 0 AND local_checked IS NULL' ) );
		$this->assertSame( 'green', Status::header()['colour'] );
	}

	public function test_cancel_keeps_the_results_of_finished_rows(): void {
		Checks::start_local();
		global $wpdb;
		$this->run_until_idle(
			static function () use ( $wpdb ) {
				return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Lifecycle::table() . ' WHERE local_checked IS NOT NULL' ) > 0;
			}
		);
		$checked = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Lifecycle::table() . ' WHERE local_checked IS NOT NULL' );
		Checks::cancel();
		$this->assertNull( Checks::running() );
		$this->assertSame( $checked, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Lifecycle::table() . ' WHERE local_checked IS NOT NULL' ) );
	}
}

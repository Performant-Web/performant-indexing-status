<?php
/**
 * A whole check run through Jobs\Checks (SPEC F8).
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus\Tests\Jobs;

use Performant\IndexingStatus\Core\Events;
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
		$wpdb->query( 'DELETE FROM ' . Lifecycle::log_table() );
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

	/**
	 * The check run's summary entries, oldest first.
	 *
	 * @return string[]
	 */
	private static function summaries(): array {
		return array_reverse( array_column( Events::recent( 'check' ), 'message' ) );
	}

	private function checked_count(): int {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Lifecycle::table() . ' WHERE local_checked IS NOT NULL' );
	}

	public function test_cancel_between_batches_writes_one_cancelled_summary(): void {
		self::factory()->post->create_many( 22 );
		Checks::start_local();
		$this->run_until_idle( fn() => $this->checked_count() > 0 );
		global $wpdb;
		$this->assertGreaterThan( 10, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Lifecycle::table() . ' WHERE gone = 0' ) );
		$this->assertSame( 10, $this->checked_count() );

		Checks::cancel();
		Jobs::run_batch( 'local_check' );
		$summaries = self::summaries();
		$this->assertCount( 1, $summaries );
		$this->assertStringStartsWith( 'Cancelled: Checked 10 pages', $summaries[0] );
		$this->assertArrayNotHasKey( 'last_check', Status::state() );
	}

	public function test_cancel_in_the_inventory_phase_writes_one_summary_of_0_pages(): void {
		Checks::start_local();
		$this->run_until_idle();
		$this->assertCount( 1, self::summaries() );
		$this->assertGreaterThan( 0, (int) Jobs::state( 'local_check' )['done'] );
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . Lifecycle::log_table() );

		Checks::start_local(); // The last run's local_check state stays stored; it must not be counted.
		$this->assertSame( 'inventory', Checks::progress()['phase'] );
		Checks::cancel();
		$summaries = self::summaries();
		$this->assertCount( 1, $summaries );
		$this->assertStringStartsWith( 'Cancelled: Checked 0 pages', $summaries[0] );
	}

	public function test_a_cancel_landing_mid_batch_writes_only_the_cancelled_summary(): void {
		Checks::start_local();
		$i = 0;
		while ( $i++ < 20 && ! Jobs::status( 'local_check' )['running'] ) {
			Jobs::run_batch( 'inventory' );
		}
		$cancel = static function () {
			remove_all_actions( 'perfindex_url_checked' );
			Checks::cancel();
		};
		add_action( 'perfindex_url_checked', $cancel );
		Jobs::run_batch( 'local_check' ); // The short last batch: it would finish the run.
		$summaries = self::summaries();
		$this->assertCount( 1, $summaries );
		$this->assertStringStartsWith( 'Cancelled: Checked 0 pages', $summaries[0] );
		$this->assertArrayNotHasKey( 'last_check', Status::state() );
		$this->assertGreaterThan( 0, $this->checked_count(), 'Rows the batch finished keep their results.' );
	}

	public function test_cancel_keeps_the_results_of_finished_rows(): void {
		Checks::start_local();
		$this->run_until_idle( fn() => $this->checked_count() > 0 );
		$checked = $this->checked_count();
		$this->assertGreaterThan( 0, $checked );
		Checks::cancel();
		$this->assertNull( Checks::running() );
		$this->assertFalse( Jobs::run_batch( 'local_check' ) );
		$this->assertSame( $checked, $this->checked_count() );
	}

	public function test_google_start_is_refused_when_busy_or_not_connected_and_one_row_runs(): void {
		delete_option( 'perfindex_google_property' );
		delete_option( 'perfindex_google_key' );
		$this->assertSame( 'not_connected', Checks::start_google() );
		update_option( 'perfindex_google_key', '{"client_email":"a@b.c","private_key":"x"}', false );
		update_option( 'perfindex_google_property', 'sc-domain:example.org', false );

		$this->assertTrue( Checks::start_local() );
		$this->assertSame( 'busy', Checks::start_google() );
		Checks::cancel();

		$this->assertSame( 'not_found', Checks::start_google( 999999 ) );
		$id = \Performant\IndexingStatus\Urls::insert(
			array(
				'url'         => 'https://example.org/one/',
				'object_type' => 'post',
			)
		);
		$this->assertSame( 'started', Checks::start_google( $id ) );
		$this->assertSame( array( $id ), Jobs::state( 'inspect' )['ids'] );
		Checks::cancel();
		$this->assertSame( 'started', Checks::start_google( null, 2 ) );
		$this->assertSame( 'google', Checks::running() );
		$this->assertFalse( Checks::start_local() );
		$progress = Checks::progress();
		$this->assertSame( 'google', $progress['phase'] );
		Checks::cancel();
		$this->assertNull( Checks::running() );
		delete_option( Jobs::OPTION . 'inspect' );
	}

	/**
	 * One inventory and local-check run ends the same on Action Scheduler (WOOCOMMERCE=on) and on plain
	 * WP-Cron: the runner's results do not depend on what dispatches the batches (SPEC §12).
	 */
	public function test_a_run_gives_the_same_results_on_either_scheduler(): void {
		$this->assertTrue( Checks::start_local() );
		$this->run_until_idle();
		global $wpdb;
		$statuses = $wpdb->get_col( 'SELECT DISTINCT local_status FROM ' . Lifecycle::table() . ' WHERE gone = 0' );
		$this->assertSame( array( 'indexable' ), $statuses );
		$total = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Lifecycle::table() . ' WHERE gone = 0' );
		$this->assertSame( array( "Checked $total pages: $total can be indexed, 0 can't, 0 could not be checked" ), self::summaries() );
		$this->assertSame( 'green', Status::header()['colour'] );
	}
}

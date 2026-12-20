<?php
/**
 * The job runner (CORE C5): batches, resume, cancel, locks, schedules.
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus\Tests\Core;

use Performant\IndexingStatus\Core\Jobs;
use Performant\IndexingStatus\Lifecycle;
use WP_UnitTestCase;

/**
 * Covers Core\Jobs.
 */
class JobsTest extends WP_UnitTestCase {

	/**
	 * Times the callback ran.
	 *
	 * @var int
	 */
	private int $calls = 0;

	/**
	 * Register a job that needs three batches; $fail_on lists the call numbers that throw.
	 *
	 * @param array $fail_on Call numbers that throw.
	 */
	private function register_counter( array $fail_on = array() ): void {
		$this->calls = 0;
		Jobs::register(
			't',
			array(
				'callback'   => function ( array $state ) use ( $fail_on ) {
					++$this->calls;
					if ( in_array( $this->calls, $fail_on, true ) ) {
						throw new \RuntimeException( 'boom' );
					}
					$n = ( $state['n'] ?? 0 ) + 1;
					return array(
						'state'    => array( 'n' => $n ),
						'done'     => $n >= 3,
						'progress' => array(
							'done'  => $n,
							'total' => 3,
						),
					);
				},
				'time_limit' => 20,
			)
		);
	}

	/**
	 * Three batches finish the job, by run_batch and by the hook.
	 */
	public function test_three_batches_reach_done(): void {
		$this->register_counter();
		$this->assertTrue( Jobs::start( 't' ) );
		$this->assertFalse( Jobs::start( 't' ) );
		$this->assertTrue( Jobs::run_batch( 't' ) );
		$this->assertSame( 1, Jobs::status( 't' )['progress']['done'] );
		do_action( 'perfindex_job', 't' );
		$this->assertSame( 2, Jobs::status( 't' )['progress']['done'] );
		$this->assertTrue( Jobs::status( 't' )['running'] );
		$this->assertFalse( Jobs::run_batch( 't' ) );
		$status = Jobs::status( 't' );
		$this->assertFalse( $status['running'] );
		$this->assertNotNull( $status['finished'] );
		$this->assertSame( 3, $status['progress']['total'] );
		$this->assertTrue( Jobs::start( 't' ), 'A finished job can start again.' );
	}

	/**
	 * Cancel stops before the next callback and keeps the state.
	 */
	public function test_cancel_keeps_state(): void {
		$this->register_counter();
		Jobs::start( 't' );
		Jobs::run_batch( 't' );
		Jobs::cancel( 't' );
		$this->assertFalse( Jobs::run_batch( 't' ) );
		$this->assertSame( 1, $this->calls );
		$status = Jobs::status( 't' );
		$this->assertTrue( $status['cancelled'] );
		$this->assertFalse( $status['running'] );
		$this->assertSame( 1, $status['progress']['done'] );
		$this->assertFalse( wp_next_scheduled( 'perfindex_job', array( 't' ) ) );
	}

	/**
	 * A throw keeps the state and the next batch resumes.
	 */
	public function test_throw_resumes_from_saved_state(): void {
		$this->register_counter( array( 2 ) );
		Jobs::start( 't' );
		Jobs::run_batch( 't' );
		Jobs::run_batch( 't' );
		$status = Jobs::status( 't' );
		$this->assertSame( 'boom', $status['last_error'] );
		$this->assertTrue( $status['running'] );
		$this->assertSame( 1, $status['progress']['done'] );
		Jobs::run_batch( 't' );
		$this->assertSame( 2, Jobs::status( 't' )['progress']['done'] );
	}

	/**
	 * Three throws in a row stop the job.
	 */
	public function test_three_failures_stop(): void {
		$this->register_counter( array( 1, 2, 3 ) );
		Jobs::start( 't' );
		Jobs::run_batch( 't' );
		Jobs::run_batch( 't' );
		$this->assertTrue( Jobs::status( 't' )['running'] );
		$this->assertFalse( Jobs::run_batch( 't' ) );
		$status = Jobs::status( 't' );
		$this->assertFalse( $status['running'] );
		$this->assertSame( 'boom', $status['last_error'] );
	}

	/**
	 * A young lock makes a batch exit; an old one is taken over.
	 */
	public function test_lock(): void {
		$this->register_counter();
		Jobs::start( 't' );
		$job         = get_option( 'perfindex_job_t' );
		$job['lock'] = time() - 79;
		update_option( 'perfindex_job_t', $job );
		Jobs::run_batch( 't' );
		$this->assertSame( 0, $this->calls );
		$job['lock'] = time() - 81;
		update_option( 'perfindex_job_t', $job );
		Jobs::run_batch( 't' );
		$this->assertSame( 1, $this->calls );
		$this->assertNull( get_option( 'perfindex_job_t' )['lock'] );
	}

	/**
	 * One recurring event on our interval, and none left after stop_all.
	 */
	public function test_recurring_and_stop_all(): void {
		Jobs::schedule_recurring( 'perfindex_drain', 300 );
		Jobs::schedule_recurring( 'perfindex_drain', 300 );
		$this->assertSame( 'perfindex_5min', wp_get_schedule( 'perfindex_drain' ) );
		$count = 0;
		foreach ( _get_cron_array() as $events ) {
			$count += isset( $events['perfindex_drain'] ) ? count( $events['perfindex_drain'] ) : 0;
		}
		$this->assertSame( 1, $count );

		$this->register_counter();
		Jobs::start( 't' );
		Jobs::stop_all();
		$this->assertFalse( wp_next_scheduled( 'perfindex_drain' ) );
		$this->assertFalse( wp_next_scheduled( 'perfindex_job', array( 't' ) ) );
		$this->assertTrue( Jobs::status( 't' )['running'], 'State stays.' );
	}

	/**
	 * Deactivation stops the schedules.
	 */
	public function test_deactivate_stops_all(): void {
		Jobs::schedule_recurring( 'perfindex_drain', 300 );
		Lifecycle::deactivate();
		$this->assertFalse( wp_next_scheduled( 'perfindex_drain' ) );
	}

	/**
	 * With Action Scheduler loaded, batches go to the perfindex group.
	 */
	public function test_action_scheduler_path(): void {
		if ( ! function_exists( 'as_enqueue_async_action' ) ) {
			$this->markTestSkipped( 'Action Scheduler is not loaded (WOOCOMMERCE=on).' );
		}
		$this->register_counter();
		Jobs::start( 't' );
		$pending = as_get_scheduled_actions(
			array(
				'hook'   => 'perfindex_job',
				'group'  => 'perfindex',
				'status' => \ActionScheduler_Store::STATUS_PENDING,
			),
			'ids'
		);
		$this->assertNotEmpty( $pending );
		Jobs::run_batch( 't' );
		Jobs::run_batch( 't' );
		Jobs::run_batch( 't' );
		$this->assertFalse( Jobs::status( 't' )['running'] );
	}

	/**
	 * Jobs::state() reads the stored state of a running and a cancelled job, [] for an unknown one.
	 */
	public function test_state_is_read_only_and_survives_cancel(): void {
		$this->register_counter();
		Jobs::start( 't', array( 'n' => 0 ) );
		$this->assertSame( array( 'n' => 0 ), Jobs::state( 't' ) );
		Jobs::run_batch( 't' );
		$this->assertSame( array( 'n' => 1 ), Jobs::state( 't' ) );
		Jobs::cancel( 't' );
		$this->assertSame( array( 'n' => 1 ), Jobs::state( 't' ) );
		$this->assertSame( array(), Jobs::state( 'no_such_job_' . wp_rand() ) );
	}
}

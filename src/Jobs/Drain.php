<?php
/**
 * The five-minute background job: the check step and the clean-up step (SPEC F4).
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus\Jobs;

use Performant\IndexingStatus\Core\Events;
use Performant\IndexingStatus\Core\Jobs;
use Performant\IndexingStatus\Lifecycle;
use Performant\IndexingStatus\Status;
use Performant\IndexingStatus\Urls;
use Throwable;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- our own table; nothing to cache.

/**
 * Runs every five minutes while IndexNow is on or after the first Check now. Each step is independent:
 * a failure in one is logged and the next still runs. An idle run makes two queries of ours at most.
 */
final class Drain {

	const HOOK     = 'perfindex_drain';
	const INTERVAL = 300;

	/**
	 * Schedule the drain if IndexNow is on or a Check now has run; otherwise do nothing.
	 */
	public static function ensure_scheduled(): void {
		if ( self::wanted() ) {
			Jobs::schedule_recurring( self::HOOK, self::INTERVAL );
		}
	}

	/**
	 * Remove the drain's schedule, for when neither condition holds any more.
	 */
	public static function unschedule(): void {
		Jobs::unschedule( self::HOOK );
	}

	/**
	 * One drain run: the check step, the ping placeholder, then the clean-up.
	 */
	public static function run(): void {
		if ( ! Lifecycle::ensure_table() ) {
			return;
		}
		self::step( array( self::class, 'check_step' ) );
		self::step(
			static function (): void {
				/**
				 * Fires on each drain run. The ping step (milestone 2) hooks in here.
				 */
				do_action( 'perfindex_drain_ping' );
			}
		);
		self::step( array( self::class, 'clean_up' ) );
	}

	/**
	 * Check the flagged rows, unless a full run is in progress: it would check the same rows.
	 */
	private static function check_step(): void {
		if ( Jobs::status( 'inventory' )['running'] || Jobs::status( 'local_check' )['running'] ) {
			return;
		}
		LocalCheckJob::drain_batch();
	}

	/**
	 * Delete the gone rows that nothing waits on, and trim the table to the cap. One count query decides both.
	 */
	private static function clean_up(): void {
		global $wpdb;
		$table  = esc_sql( Lifecycle::table() );
		$counts = (array) $wpdb->get_row( "SELECT SUM(gone = 1) AS gone, SUM(gone = 0) AS tracked FROM {$table}", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		if ( (int) ( $counts['gone'] ?? 0 ) > 0 ) {
			Urls::delete_finished_gone();
		}
		if ( (int) ( $counts['tracked'] ?? 0 ) > Urls::max() ) {
			Urls::trim_to_cap();
		}
	}

	/**
	 * Run one step; an exception is written to the event log and the run goes on.
	 *
	 * @param callable $work The step.
	 */
	private static function step( callable $work ): void {
		try {
			$work();
		} catch ( Throwable $e ) {
			Events::failure( 'drain', $e->getMessage() );
		}
	}

	/**
	 * Whether the drain should exist: a Check now has run, or IndexNow is on.
	 */
	private static function wanted(): bool {
		return ! empty( Status::state()['check_ran'] ) || (bool) get_option( 'perfindex_indexnow_on' );
	}
}

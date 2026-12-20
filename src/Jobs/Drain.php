<?php
/**
 * The five-minute background job: the check step, the ping step and the clean-up step (SPEC F4).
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
	 * One drain run: one probe query says which steps have work; then the check, the ping and the clean-up.
	 */
	public static function run(): void {
		if ( ! Lifecycle::ensure_table() ) {
			return;
		}
		$work = self::probe();
		if ( $work['check'] ) {
			self::step( array( self::class, 'check_step' ) );
		}
		if ( $work['ping'] ) {
			self::step(
				static function (): void {
					/**
					 * Fires on a drain run that has rows to ping. PingJob::batch() is hooked here.
					 */
					do_action( 'perfindex_drain_ping' );
				}
			);
		}
		self::step(
			static function () use ( $work ): void {
				self::clean_up( $work['gone'] );
			}
		);
	}

	/**
	 * Which steps have work, in one query; each EXISTS uses its own index (recheck, indexnow, gone).
	 *
	 * @return array{check: bool, ping: bool, gone: bool}
	 */
	private static function probe(): array {
		global $wpdb;
		$table = esc_sql( Lifecycle::table() );
		$flags = (array) $wpdb->get_row(
			$wpdb->prepare(
				"SELECT EXISTS( SELECT 1 FROM {$table} WHERE recheck = 1 AND gone = 0 ) AS checks,
					EXISTS( SELECT 1 FROM {$table} WHERE indexnow_state = 'queued' ) AS queued,
					EXISTS( SELECT 1 FROM {$table} WHERE indexnow_state = 'waiting' AND indexnow_next_try <= %s ) AS due,
					EXISTS( SELECT 1 FROM {$table} WHERE gone = 1 ) AS gone",
				gmdate( 'Y-m-d H:i:s' )
			),
			ARRAY_A
		);
		return array(
			'check' => (bool) ( $flags['checks'] ?? false ),
			'ping'  => (bool) ( $flags['queued'] ?? false ) || (bool) ( $flags['due'] ?? false ),
			'gone'  => (bool) ( $flags['gone'] ?? false ),
		);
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
	 * Delete the gone rows that nothing waits on, and trim the table to the cap (one count query).
	 *
	 * @param bool $gone Whether the probe found gone rows.
	 */
	private static function clean_up( bool $gone ): void {
		if ( $gone ) {
			Urls::delete_finished_gone();
		}
		if ( Urls::count_tracked() > Urls::max() ) {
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

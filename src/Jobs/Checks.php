<?php
/**
 * Start, cancel and report a check run, for the screen and (later) WP-CLI (SPEC F8).
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus\Jobs;

use Performant\IndexingStatus\Core\Jobs;
use Performant\IndexingStatus\Google\Property;
use Performant\IndexingStatus\Urls;
use Performant\IndexingStatus\Status;

/**
 * One check runs at a time: the inventory, then the local check.
 */
final class Checks {

	const LOCAL_JOBS = array(
		'inventory'   => 'inventory',
		'local_check' => 'local',
	);

	/**
	 * `check` while the inventory or the local check runs, `google` while the Google check runs, otherwise null.
	 */
	public static function running(): ?string {
		if ( Jobs::status( InspectJob::NAME )['running'] ) {
			return 'google';
		}
		return null === self::phase() ? null : 'check';
	}

	/**
	 * Start the Google check: the first rows by rank, or one row.
	 *
	 * @param int|null $row_id One row to inspect, or null for the first $limit by rank.
	 * @param int      $limit  How many rows, 1 to 200.
	 * @return string started, busy, not_connected or not_found.
	 */
	public static function start_google( ?int $row_id = null, int $limit = 200 ): string {
		if ( null !== self::running() ) {
			return 'busy';
		}
		if ( 'connected' !== Property::state() ) {
			return 'not_connected';
		}
		if ( null === $row_id ) {
			$ids = Urls::ranked_ids( max( 1, min( 200, $limit ) ) );
		} else {
			global $wpdb;
			$found = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . esc_sql( \Performant\IndexingStatus\Lifecycle::table() ) . ' WHERE id = %d AND gone = 0', $row_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			if ( null === $found ) {
				return 'not_found';
			}
			$ids = array( (int) $found );
		}
		return Jobs::start( InspectJob::NAME, array( 'ids' => $ids ) ) ? 'started' : 'busy';
	}

	/**
	 * Start the inventory, then the local check. False when a check is already running.
	 */
	public static function start_local(): bool {
		if ( null !== self::running() ) {
			return false;
		}
		Status::update_state( array( 'check_ran' => true ) );
		Drain::ensure_scheduled();
		return Jobs::start( 'inventory', array( 'then' => 'local_check' ) );
	}

	/**
	 * Stop the check. Rows already checked keep their results.
	 */
	public static function cancel(): void {
		if ( Jobs::status( InspectJob::NAME )['running'] ) {
			$state = Jobs::state( InspectJob::NAME );
			Jobs::cancel( InspectJob::NAME );
			InspectJob::summarise_cancelled( $state );
			return;
		}
		$phase = self::phase();
		// Before the cancel: in the inventory phase the stored local_check state is the last run's.
		$state = 'local' === $phase ? Jobs::state( 'local_check' ) : array();
		foreach ( array_keys( self::LOCAL_JOBS ) as $job ) {
			Jobs::cancel( $job );
		}
		if ( null !== $phase ) {
			// The one writer of a cancelled run's summary, whether the cancel lands mid-batch or between (SPEC F2).
			LocalCheckJob::summarise_cancelled( $state );
		}
	}

	/**
	 * What GET /status reports besides the header.
	 *
	 * @return array{running: ?string, phase: ?string, progress: array{done: int, total: int}, last_error: ?string}
	 */
	public static function progress(): array {
		$google   = Jobs::status( InspectJob::NAME )['running'];
		$phase    = $google ? 'google' : self::phase();
		$progress = array(
			'done'  => 0,
			'total' => 0,
		);
		if ( null !== $phase ) {
			$job      = $google ? InspectJob::NAME : array_search( $phase, self::LOCAL_JOBS, true );
			$progress = array_intersect_key( Jobs::status( (string) $job )['progress'], $progress );
		}
		$error = null;
		foreach ( array_merge( array_keys( self::LOCAL_JOBS ), array( InspectJob::NAME ) ) as $job ) {
			$error = $error ?? Jobs::status( $job )['last_error'];
		}
		return array(
			'running'    => $google ? 'google' : ( null === $phase ? null : 'check' ),
			'phase'      => $phase,
			'progress'   => array(
				'done'  => (int) $progress['done'],
				'total' => (int) $progress['total'],
			),
			'last_error' => null === $error ? null : (string) $error,
		);
	}

	/**
	 * The running phase: `inventory` or `local`.
	 */
	private static function phase(): ?string {
		foreach ( self::LOCAL_JOBS as $job => $phase ) {
			if ( Jobs::status( $job )['running'] ) {
				return $phase;
			}
		}
		return null;
	}
}

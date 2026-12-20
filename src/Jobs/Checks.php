<?php
/**
 * Start, cancel and report a check run, for the screen and (later) WP-CLI (SPEC F8).
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus\Jobs;

use Performant\IndexingStatus\Core\Jobs;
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
	 * `check` while the inventory or the local check runs, otherwise null.
	 */
	public static function running(): ?string {
		return null === self::phase() ? null : 'check';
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
		$phase    = self::phase();
		$progress = array(
			'done'  => 0,
			'total' => 0,
		);
		if ( null !== $phase ) {
			$job      = array_search( $phase, self::LOCAL_JOBS, true );
			$progress = array_intersect_key( Jobs::status( (string) $job )['progress'], $progress );
		}
		$error = null;
		foreach ( array_keys( self::LOCAL_JOBS ) as $job ) {
			$error = $error ?? Jobs::status( $job )['last_error'];
		}
		return array(
			'running'    => null === $phase ? null : 'check',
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

<?php
/**
 * The job runner (CORE C5): batched, resumable, time-limited jobs on Action Scheduler or WP-Cron.
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus\Core;

use Throwable;

/**
 * Knows nothing about URLs. A job is a callback that does a slice of work and hands back its state;
 * the runner keeps the state in one option per job and schedules the next batch (SPEC §9, §10, §12).
 */
final class Jobs {

	const HOOK         = 'perfindex_job';
	const GROUP        = 'perfindex';
	const OPTION       = 'perfindex_job_';
	const PREFIX       = 'perfindex_';
	const LOCK_GRACE   = 60;
	const MAX_FAILURES = 3;

	/**
	 * Cron interval names by seconds. Only the drain's interval exists (SPEC F4).
	 */
	const INTERVALS = array( 300 => 'perfindex_5min' );

	/**
	 * Registered jobs: name => callback and time limit.
	 *
	 * @var array<string, array{callback: callable, time_limit: int}>
	 */
	private static array $jobs = array();

	/**
	 * When the running batch of each job must stop (microtime).
	 *
	 * @var array<string, float>
	 */
	private static array $deadlines = array();

	/**
	 * Hook the batch runner and the cron interval. Cheap: nothing here loads on its own until the hook fires.
	 */
	public static function register_hooks(): void {
		add_action( self::HOOK, array( self::class, 'run_hook' ) );
		add_filter( 'cron_schedules', array( self::class, 'cron_schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval.ChangeDetected -- 300 s, SPEC F4.
	}

	/**
	 * The hook's entry: one batch, no return value.
	 *
	 * @param string $name Job name.
	 */
	public static function run_hook( $name ): void {
		self::run_batch( $name );
	}

	/**
	 * Add the drain's five-minute interval.
	 *
	 * @param array<string, mixed> $schedules Core's schedules.
	 * @return array<string, mixed>
	 */
	public static function cron_schedules( $schedules ): array {
		$schedules = (array) $schedules;
		foreach ( self::INTERVALS as $seconds => $name ) {
			$schedules[ $name ] = array(
				'interval' => $seconds,
				'display'  => __( 'Every 5 minutes', 'performant-indexing-status' ),
			);
		}
		return $schedules;
	}

	/**
	 * Register a job. $args: callback (receives the state, returns state, done, progress) and time_limit (seconds, 20).
	 *
	 * @param string               $name Job name.
	 * @param array<string, mixed> $args Callback and time limit.
	 */
	public static function register( string $name, array $args ): void {
		self::$jobs[ $name ] = array(
			'callback'   => $args['callback'],
			'time_limit' => max( 1, (int) ( $args['time_limit'] ?? 20 ) ),
		);
	}

	/**
	 * Seconds left in the current batch of a job; the callback stops its loop at 0.
	 *
	 * @param string $name Job name.
	 */
	public static function time_left( string $name ): float {
		if ( ! isset( self::$deadlines[ $name ] ) ) {
			return 0.0;
		}
		return max( 0.0, self::$deadlines[ $name ] - microtime( true ) );
	}

	/**
	 * Start a job. False when it is already running.
	 *
	 * @param string               $name  Job name.
	 * @param array<string, mixed> $state The job's first state.
	 */
	public static function start( string $name, array $state = array() ): bool {
		if ( self::load( $name )['running'] ) {
			return false;
		}
		self::save(
			$name,
			array_merge(
				self::defaults(),
				array(
					'running' => true,
					'state'   => $state,
					'started' => gmdate( 'Y-m-d H:i:s' ),
				)
			)
		);
		self::schedule_batch( $name, time() );
		return true;
	}

	/**
	 * What a screen or the REST status needs.
	 *
	 * @param string $name Job name.
	 * @return array<string, mixed>
	 */
	public static function status( string $name ): array {
		$job = self::load( $name );
		return array(
			'running'    => $job['running'],
			'progress'   => $job['progress'],
			'started'    => $job['started'],
			'finished'   => $job['finished'],
			'last_error' => $job['last_error'],
			'cancelled'  => $job['cancelled'],
		);
	}

	/**
	 * A job's stored state, read-only; [] when none.
	 *
	 * @param string $name Job name.
	 * @return array<string, mixed>
	 */
	public static function state( string $name ): array {
		return (array) self::load( $name )['state'];
	}

	/**
	 * Stop a job. Its state stays, so finished work keeps its results (SPEC F8).
	 *
	 * @param string $name Job name.
	 */
	public static function cancel( string $name ): void {
		$job = self::load( $name );
		if ( ! $job['running'] ) {
			return;
		}
		$job['running']   = false;
		$job['cancelled'] = true;
		$job['finished']  = gmdate( 'Y-m-d H:i:s' );
		$job['lock']      = null;
		self::save( $name, $job );
		self::unschedule_batch( $name );
	}

	/**
	 * Run one batch here. Whether more remain. The cron hook and WP-CLI both call this.
	 *
	 * @param string $name Job name.
	 */
	public static function run_batch( $name ): bool {
		$name = (string) $name;
		$job  = self::load( $name );
		if ( ! $job['running'] ) {
			return false;
		}
		$limit = self::$jobs[ $name ]['time_limit'] ?? 20;
		if ( null !== $job['lock'] && time() - (int) $job['lock'] < $limit + self::LOCK_GRACE ) {
			// Another batch is working; look again once its lock would count as stale.
			self::schedule_batch( $name, (int) $job['lock'] + $limit + self::LOCK_GRACE + 1 );
			return true;
		}
		$job['lock'] = time();
		self::save( $name, $job );

		self::$deadlines[ $name ] = microtime( true ) + $limit;
		$job                      = self::execute( $name, $job );
		unset( self::$deadlines[ $name ] );

		$job['lock'] = null;
		// A cancel during the batch wins over the batch's own result.
		if ( self::load( $name )['cancelled'] ) {
			$job['running']   = false;
			$job['cancelled'] = true;
			$job['finished']  = $job['finished'] ?? gmdate( 'Y-m-d H:i:s' );
		}
		self::save( $name, $job );
		if ( $job['running'] ) {
			self::schedule_batch( $name, time() );
		}
		return $job['running'];
	}

	// phpcs:disable Squiz.Commenting.FunctionCommentThrowTag -- the throws in execute() are caught in it.
	/**
	 * Call the job's callback and fold its result, or its exception, into the stored job.
	 *
	 * @param string               $name Job name.
	 * @param array<string, mixed> $job  The stored job.
	 * @return array<string, mixed>
	 */
	private static function execute( string $name, array $job ): array {
		try {
			if ( ! isset( self::$jobs[ $name ] ) ) {
				throw new \RuntimeException( 'Unknown job: ' . $name );
			}
			$result = call_user_func( self::$jobs[ $name ]['callback'], $job['state'] );
			if ( ! is_array( $result ) || ! isset( $result['state'] ) ) {
				throw new \UnexpectedValueException( 'The job returned no state.' );
			}
			$job['state']    = (array) $result['state'];
			$job['failures'] = 0;
			if ( isset( $result['progress'] ) ) {
				$job['progress'] = array(
					'done'  => (int) ( $result['progress']['done'] ?? 0 ),
					'total' => (int) ( $result['progress']['total'] ?? 0 ),
				);
			}
			if ( ! empty( $result['done'] ) ) {
				$job['running']  = false;
				$job['finished'] = gmdate( 'Y-m-d H:i:s' );
			}
		} catch ( Throwable $e ) {
			// The last saved state stays, so the next batch resumes from it.
			++$job['failures'];
			$job['last_error'] = $e->getMessage();
			if ( $job['failures'] >= self::MAX_FAILURES ) {
				$job['running']  = false;
				$job['finished'] = gmdate( 'Y-m-d H:i:s' );
			}
		}
		return $job;
	}
	// phpcs:enable Squiz.Commenting.FunctionCommentThrowTag

	/**
	 * Run a hook on a repeating interval (the drain, SPEC F4), once however often this is called.
	 *
	 * @param string $hook    The action's name.
	 * @param int    $seconds The interval.
	 */
	public static function schedule_recurring( string $hook, int $seconds ): void {
		if ( function_exists( 'as_schedule_recurring_action' ) ) {
			if ( function_exists( 'as_has_scheduled_action' ) && ! as_has_scheduled_action( $hook, array(), self::GROUP ) ) {
				as_schedule_recurring_action( time(), $seconds, $hook, array(), self::GROUP );
			}
			return;
		}
		if ( ! isset( self::INTERVALS[ $seconds ] ) ) {
			_doing_it_wrong( __METHOD__, 'No cron interval for ' . (int) $seconds . ' seconds.', '0.1' );
			return;
		}
		if ( ! wp_next_scheduled( $hook ) ) {
			wp_schedule_event( time(), self::INTERVALS[ $seconds ], $hook );
		}
	}

	/**
	 * Remove a recurring hook's schedule.
	 *
	 * @param string $hook The action's name.
	 */
	public static function unschedule( string $hook ): void {
		wp_unschedule_hook( $hook );
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( $hook, array(), self::GROUP );
		}
	}

	/**
	 * Unschedule every batch and every recurring hook of ours, keeping the jobs' state (SPEC §14).
	 */
	public static function stop_all(): void {
		$hooks = array();
		foreach ( (array) _get_cron_array() as $events ) {
			foreach ( array_keys( (array) $events ) as $hook ) {
				if ( str_starts_with( (string) $hook, self::PREFIX ) ) {
					$hooks[ (string) $hook ] = true;
				}
			}
		}
		foreach ( array_keys( $hooks ) as $hook ) {
			wp_unschedule_hook( $hook );
		}
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( '', array(), self::GROUP );
		}
	}

	/**
	 * Delete every Action Scheduler action of ours, in any status, and then the group's name (uninstall, SPEC §14).
	 *
	 * Action Scheduler keeps a group's name in its own table after its actions go, and has no call to remove it.
	 * Bounded: a few rounds of 100; whatever is left is cleaned up by Action Scheduler's own retention.
	 */
	public static function delete_group(): void {
		if ( ! function_exists( 'as_get_scheduled_actions' ) || ! class_exists( 'ActionScheduler' ) ) {
			return;
		}
		$store = \ActionScheduler::store();
		for ( $round = 0; $round < 20; $round++ ) {
			$ids = as_get_scheduled_actions(
				array(
					'group'    => self::GROUP,
					'per_page' => 100,
				),
				'ids'
			);
			if ( ! $ids ) {
				break;
			}
			foreach ( $ids as $id ) {
				$store->delete_action( (int) $id );
			}
		}
		if ( $ids ) {
			return;
		}
		global $wpdb;
		$wpdb->delete( $wpdb->prefix . 'actionscheduler_groups', array( 'slug' => self::GROUP ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Action Scheduler's own table, no API to remove a group.
	}

	/**
	 * Queue the next batch for a Unix time.
	 *
	 * @param string $name Job name.
	 * @param int    $when When.
	 */
	private static function schedule_batch( string $name, int $when ): void {
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			if ( $when <= time() || ! function_exists( 'as_schedule_single_action' ) ) {
				as_enqueue_async_action( self::HOOK, array( $name ), self::GROUP );
			} else {
				as_schedule_single_action( $when, self::HOOK, array( $name ), self::GROUP );
			}
			return;
		}
		wp_schedule_single_event( $when, self::HOOK, array( $name ) );
	}

	/**
	 * Drop a job's pending batches.
	 *
	 * @param string $name Job name.
	 */
	private static function unschedule_batch( string $name ): void {
		wp_clear_scheduled_hook( self::HOOK, array( $name ) );
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK, array( $name ), self::GROUP );
		}
	}

	/**
	 * A job with nothing stored.
	 *
	 * @return array<string, mixed>
	 */
	private static function defaults(): array {
		return array(
			'running'    => false,
			'state'      => array(),
			'progress'   => array(
				'done'  => 0,
				'total' => 0,
			),
			'started'    => null,
			'finished'   => null,
			'last_error' => null,
			'cancelled'  => false,
			'failures'   => 0,
			'lock'       => null,
		);
	}

	/**
	 * The stored job, with every key present.
	 *
	 * @param string $name Job name.
	 * @return array<string, mixed>
	 */
	private static function load( string $name ): array {
		$stored = get_option( self::OPTION . $name, array() );
		return array_merge( self::defaults(), is_array( $stored ) ? $stored : array() );
	}

	/**
	 * Store a job (autoload off).
	 *
	 * @param string               $name Job name.
	 * @param array<string, mixed> $job  The job.
	 */
	private static function save( string $name, array $job ): void {
		update_option( self::OPTION . $name, $job, false );
	}
}

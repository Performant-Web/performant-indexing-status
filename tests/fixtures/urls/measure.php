<?php
/**
 * The nightly large-data measurements against SPEC §10's budgets.
 *
 *   wp eval-file tests/fixtures/urls/measure.php inventory|local|drain|screen
 *
 * Prints one "name: value (budget)" line and exits 1 when over budget.
 * Seed first: tests/fixtures/urls/seed.php (screen, drain, local) or
 * `wp post generate` (inventory). Not part of the plugin.
 *
 * @package Performant\IndexingStatus
 */

use Performant\IndexingStatus\Admin\Screen;
use Performant\IndexingStatus\Core\Jobs;
use Performant\IndexingStatus\Jobs\Drain;
use Performant\IndexingStatus\Jobs\InventoryJob;
use Performant\IndexingStatus\Jobs\LocalCheckJob;

// phpcs:disable WordPress.WP.GlobalVariablesOverride, WordPress.Security.EscapeOutput.OutputNotEscaped -- a dev script, CLI output.

$perfindex_job = (string) ( $args[0] ?? '' );

/**
 * Count queries made by $work, in a cold object cache.
 *
 * @param callable $work What to run.
 * @return array{0: int, 1: float} Queries, seconds.
 */
function perfindex_measure_counted( callable $work ): array {
	wp_cache_flush();
	$count   = 0;
	$counter = static function ( $query ) use ( &$count ) {
		++$count;
		return $query;
	};
	add_filter( 'query', $counter );
	$start = microtime( true );
	$work();
	$secs = microtime( true ) - $start;
	remove_filter( 'query', $counter );
	return array( $count, $secs );
}

/**
 * Run one batch of a job through Jobs::run_batch (which sets the 20-second deadline).
 *
 * Jobs::execute catches a throwing batch and keeps the old state, so `done` stays 0 and
 * the time is tiny. The error is returned too, so a batch that handled nothing fails.
 *
 * @param string $name Job name.
 * @return array{0: int, 1: float, 2: string} Items handled, seconds, last error ('' if none).
 */
function perfindex_measure_batch( string $name ): array {
	Jobs::cancel( $name );
	Jobs::start( $name );
	$start = microtime( true );
	Jobs::run_batch( $name );
	$secs  = microtime( true ) - $start;
	$done  = (int) ( Jobs::state( $name )['done'] ?? 0 );
	$error = (string) ( Jobs::status( $name )['last_error'] ?? '' );
	Jobs::cancel( $name );
	return array( $done, $secs, $error );
}

/**
 * The "; error: …" tail a batch line gets when the job threw, or '' when it did not.
 *
 * @param string $error Last error from the job.
 * @return string
 */
function perfindex_error_suffix( string $error ): string {
	return '' === $error ? '' : "; error: $error";
}

$perfindex_ok = true;
switch ( $perfindex_job ) {
	case 'inventory':
		// SPEC §10b: 100 patterns (none matching) are matched against every URL of the batch.
		update_option( 'perfindex_skip_patterns', implode( "\n", array_map( static fn( $n ) => "/no-such-section-$n/*", range( 1, 100 ) ) ), false );
		\Performant\IndexingStatus\SkipPatterns::reset();
		// Zero handled means nothing was measured, so it fails even though it is fast.
		list( $perfindex_n, $perfindex_secs, $perfindex_err ) = perfindex_measure_batch( 'inventory' );
		$perfindex_ok = $perfindex_n > 0 && $perfindex_n <= InventoryJob::BATCH && $perfindex_secs <= 20 && '' === $perfindex_err;
		echo "inventory batch with 100 patterns: $perfindex_n rows (500), " . round( $perfindex_secs, 2 ) . " s (20)" . perfindex_error_suffix( $perfindex_err ) . "\n";
		if ( $perfindex_n > InventoryJob::BATCH ) {
			echo 'FAIL: inventory rows per batch over budget by ' . ( $perfindex_n - InventoryJob::BATCH ) . "\n";
		}
		if ( $perfindex_secs > 20 ) {
			echo 'FAIL: inventory batch time over budget by ' . round( $perfindex_secs - 20, 2 ) . " s\n";
		}
		break;
	case 'local':
		LocalCheckJob::$interval                              = 1.0;
		list( $perfindex_n, $perfindex_secs, $perfindex_err ) = perfindex_measure_batch( 'local_check' );
		$perfindex_ok = $perfindex_n > 0 && $perfindex_n <= LocalCheckJob::BATCH && $perfindex_secs <= 20 && '' === $perfindex_err;
		echo "local-check batch: $perfindex_n URLs (10), " . round( $perfindex_secs, 2 ) . " s (20)" . perfindex_error_suffix( $perfindex_err ) . "\n";
		break;
	case 'drain':
		// Idle means nothing to do: no flagged, queued or gone rows. Queries of ours are those on our table.
		global $wpdb;
		$perfindex_table = \Performant\IndexingStatus\Lifecycle::table();
		$wpdb->query( "UPDATE {$perfindex_table} SET indexnow_state = 'none', recheck = 0 WHERE indexnow_state <> 'none' OR recheck = 1" ); // phpcs:ignore WordPress.DB
		$wpdb->query( "DELETE FROM {$perfindex_table} WHERE gone = 1" ); // phpcs:ignore WordPress.DB
		$perfindex_q = 0;
		add_filter(
			'query',
			static function ( $query ) use ( &$perfindex_q, $perfindex_table ) {
				if ( false !== strpos( $query, $perfindex_table ) ) {
					++$perfindex_q;
				}
				return $query;
			}
		);
		Drain::run();
		$perfindex_ok = $perfindex_q <= 2;
		echo "idle drain run: $perfindex_q queries of ours (2)\n";
		break;
	case 'screen':
		wp_set_current_user( (int) get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0] );
		global $wpdb;
		$perfindex_table = \Performant\IndexingStatus\Lifecycle::table();
		$perfindex_page  = static function (): void {
			ob_start();
			Screen::render();
			ob_end_clean();
		};
		// Baseline as in ScreenTest::test_query_budget: core's own queries with our table empty; the 8 is the delta over it.
		$wpdb->query( "CREATE TABLE {$perfindex_table}_empty LIKE {$perfindex_table}" ); // phpcs:ignore WordPress.DB
		$wpdb->query( "RENAME TABLE {$perfindex_table} TO {$perfindex_table}_real, {$perfindex_table}_empty TO {$perfindex_table}" ); // phpcs:ignore WordPress.DB
		$perfindex_base = perfindex_measure_counted( $perfindex_page )[0];
		$wpdb->query( "DROP TABLE {$perfindex_table}" ); // phpcs:ignore WordPress.DB
		$wpdb->query( "RENAME TABLE {$perfindex_table}_real TO {$perfindex_table}" ); // phpcs:ignore WordPress.DB
		list( $perfindex_q, $perfindex_secs ) = perfindex_measure_counted( $perfindex_page );
		$perfindex_rows   = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$perfindex_table}" ); // phpcs:ignore WordPress.DB
		$perfindex_budget = $perfindex_rows > 5000 ? 0.6 : 0.3;
		$perfindex_ok     = $perfindex_q - $perfindex_base <= 8 && $perfindex_secs <= $perfindex_budget;
		if ( $perfindex_q - $perfindex_base > 8 ) {
			echo 'FAIL: screen queries over budget by ' . ( $perfindex_q - $perfindex_base - 8 ) . "\n";
		}
		if ( $perfindex_secs > $perfindex_budget ) {
			echo 'FAIL: screen time over budget by ' . round( ( $perfindex_secs - $perfindex_budget ) * 1000 ) . " ms\n";
		}
		echo "Pages tab at $perfindex_rows rows: " . round( $perfindex_secs * 1000 ) . " ms ({$perfindex_budget} s), " . ( $perfindex_q - $perfindex_base ) . " queries (8)\n";
		break;
	default:
		WP_CLI::error( 'Pass inventory|local|drain|screen.' );
}
if ( ! $perfindex_ok ) {
	WP_CLI::halt( 1 );
}

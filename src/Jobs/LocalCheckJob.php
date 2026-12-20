<?php
/**
 * The local check: fetch each tracked page and store what the page itself says (SPEC F2).
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus\Jobs;

use Performant\IndexingStatus\Core\Events;
use Performant\IndexingStatus\Core\Jobs;
use Performant\IndexingStatus\Lifecycle;
use Performant\IndexingStatus\LocalCheck\Analyzer;
use Performant\IndexingStatus\LocalCheck\Fetcher;
use Performant\IndexingStatus\Status;
use Performant\IndexingStatus\Urls;
use Throwable;
use WP_Error;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- our own table; nothing to cache.

/**
 * A check run walks the rows by id, 10 a batch or 20 seconds; a drain batch takes the flagged rows.
 */
final class LocalCheckJob {

	const BATCH = 10;
	const NAME  = 'local_check';

	/**
	 * Seconds between requests; tests set 0.
	 *
	 * @var float
	 */
	public static float $interval = 1.0;

	/**
	 * Whether the current call made a request and whether any got an HTTP answer.
	 *
	 * @var array{asked: bool, answered: bool, error: string}
	 */
	private static array $seen = array(
		'asked'    => false,
		'answered' => false,
		'error'    => '',
	);

	/**
	 * One batch of a check run.
	 *
	 * @param array<string, mixed> $state The job's state.
	 * @return array<string, mixed> state, done, progress.
	 */
	public static function batch( array $state ): array {
		$fetcher = new Fetcher( self::$interval );
		if ( ! isset( $state['total'] ) ) {
			$fetcher->forget_robots();
			$state = array(
				'total'    => Urls::count_tracked(),
				'done'     => 0,
				'cursor'   => 0,
				'counts'   => array(),
				'asked'    => false,
				'answered' => false,
				'error'    => '',
			);
		}
		global $wpdb;
		$table = esc_sql( Lifecycle::table() );
		$rows  = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE gone = 0 AND id > %d ORDER BY id LIMIT %d", (int) $state['cursor'], self::BATCH ), ARRAY_A );

		self::$seen = array(
			'asked'    => (bool) $state['asked'],
			'answered' => (bool) $state['answered'],
			'error'    => (string) $state['error'],
		);

		$cut = false;
		foreach ( $rows as $row ) {
			if ( Jobs::time_left( self::NAME ) <= 0.0 ) {
				$cut = true;
				break;
			}
			$stored          = self::check_row( $row, $fetcher );
			$state['cursor'] = (int) $row['id'];
			$status          = (string) $stored['local_status'];

			$state['counts'][ $status ] = (int) ( $state['counts'][ $status ] ?? 0 ) + 1;
			++$state['done'];
		}
		$state['asked']    = self::$seen['asked'];
		$state['answered'] = self::$seen['answered'];
		$state['error']    = self::$seen['error'];

		// A batch cut by the time limit is never the last: the next one starts after the cursor.
		$finished = ! $cut && count( $rows ) < self::BATCH;
		// A cancel that landed during this batch is summarised by Checks::cancel(), not here.
		if ( $finished && ! Jobs::status( self::NAME )['cancelled'] ) {
			self::finish( $state, false );
		}
		return array(
			'state'    => $state,
			'done'     => $finished,
			'progress' => array(
				'done'  => $state['done'],
				'total' => $state['total'],
			),
		);
	}

	/**
	 * One drain batch: flagged rows, queued first. Rows checked.
	 */
	public static function drain_batch(): int {
		global $wpdb;
		$table = esc_sql( Lifecycle::table() );
		$rows  = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE gone = 0 AND recheck = 1 ORDER BY (indexnow_state = 'queued') DESC, (indexnow_queued IS NULL), indexnow_queued, id LIMIT %d",
				self::BATCH
			),
			ARRAY_A
		);
		if ( ! $rows ) {
			return 0;
		}
		$fetcher = new Fetcher( self::$interval );
		foreach ( $rows as $row ) {
			self::check_row( $row, $fetcher );
		}
		return count( $rows );
	}

	/**
	 * Check one row and store the result.
	 *
	 * @param array<string, mixed> $row     The table row.
	 * @param Fetcher|null         $fetcher The fetcher, so one instance spaces the requests.
	 * @return array<string, mixed> The row as stored.
	 */
	public static function check_row( array $row, ?Fetcher $fetcher = null ): array {
		$fetcher = $fetcher ?? new Fetcher( self::$interval );
		$url     = (string) $row['url'];
		try {
			$result = self::is_password( $row ) ? Analyzer::password() : self::analyse( $url, $fetcher );
		} catch ( Throwable $e ) {
			$result = array(
				'status' => 'failed',
				'detail' => mb_substr( $e->getMessage(), 0, 255 ),
			);
		}
		$changes = array(
			'local_status'  => $result['status'],
			'local_detail'  => $result['detail'],
			'local_checked' => gmdate( 'Y-m-d H:i:s' ),
			'recheck'       => 0,
		);
		global $wpdb;
		$wpdb->update( Lifecycle::table(), $changes, array( 'id' => (int) $row['id'] ) );
		$stored = array_merge( $row, $changes );
		if ( 'failed' === $result['status'] ) {
			Events::failure(
				'check_row',
				$url . ': ' . $result['detail'],
				array(
					'id'  => (int) $row['id'],
					'url' => $url,
				)
			);
		}
		/**
		 * Fires after a row's result is stored.
		 *
		 * @param int    $row_id The row id.
		 * @param string $kind   'local'.
		 * @param array  $row    The row as stored.
		 */
		do_action( 'perfindex_url_checked', (int) $row['id'], 'local', $stored );
		return $stored;
	}

	/**
	 * Fetch and analyse one URL, noting whether the site answered.
	 *
	 * @param string  $url     The URL.
	 * @param Fetcher $fetcher The fetcher.
	 * @return array{status: string, detail: string}
	 */
	private static function analyse( string $url, Fetcher $fetcher ): array {
		$response = $fetcher->fetch( $url );
		$robots   = $fetcher->robots();

		self::$seen['asked'] = true;
		if ( $response instanceof WP_Error ) {
			if ( '' === self::$seen['error'] ) {
				self::$seen['error'] = $response->get_error_message();
			}
		} else {
			self::$seen['answered'] = true;
		}
		return Analyzer::analyze( $url, $response, $fetcher->robots_rule( $url ), 'failed' === $robots['state'], $robots['error'], (bool) get_option( 'blog_public' ) );
	}

	/**
	 * Whether the row's post has a password.
	 *
	 * @param array<string, mixed> $row The row.
	 */
	private static function is_password( array $row ): bool {
		if ( 'post' !== $row['object_type'] ) {
			return false;
		}
		$post = get_post( (int) $row['object_id'] );
		return $post && '' !== $post->post_password;
	}

	/**
	 * The one "Cancelled:" summary of a cancelled run (SPEC F2), from the job's state; [] counts 0 pages.
	 *
	 * @param array<string, mixed> $state The local check's state, or [] when it had not started.
	 */
	public static function summarise_cancelled( array $state ): void {
		self::finish( $state, true );
	}

	/**
	 * The summary entry and the run state.
	 *
	 * @param array<string, mixed> $state     The final state.
	 * @param bool                 $cancelled Whether the run was cancelled.
	 */
	private static function finish( array $state, bool $cancelled ): void {
		$counts  = (array) ( $state['counts'] ?? array() );
		$done    = (int) ( $state['done'] ?? 0 );
		$yes     = (int) ( $counts['indexable'] ?? 0 );
		$failed  = (int) ( $counts['failed'] ?? 0 );
		$no      = $done - $yes - $failed;
		$message = sprintf( 'Checked %d pages: %d can be indexed, %d can\'t, %d could not be checked', $done, $yes, max( 0, $no ), $failed );
		Events::record( 'check', 'ok', ( $cancelled ? 'Cancelled: ' : '' ) . $message, $counts );
		if ( $cancelled ) {
			return;
		}
		$unreachable = $state['asked'] && ! $state['answered'] && '' !== $state['error'] ? (string) $state['error'] : null;
		Status::update_state(
			array(
				'last_check'       => gmdate( 'Y-m-d H:i:s' ),
				'self_unreachable' => $unreachable,
			)
		);
		Status::forget_counts();
	}
}

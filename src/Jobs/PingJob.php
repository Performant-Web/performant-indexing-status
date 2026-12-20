<?php
/**
 * The drain's ping step: which queued rows go to IndexNow, which wait and which are skipped (SPEC F4).
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus\Jobs;

use Performant\IndexingStatus\IndexNow\Queue;
use Performant\IndexingStatus\IndexNow\Sender;
use Performant\IndexingStatus\Lifecycle;
use Performant\IndexingStatus\LocalCheck\Analyzer;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- our own table; rows change on every run, so nothing is cached.

/**
 * One batch: up to 100 due rows, F4's five rules per row, at most one POST.
 */
final class PingJob {

	/**
	 * Seconds a sent row waits before it is sent again.
	 */
	private const HOLD = 600;

	/**
	 * One ping batch, on the drain's `perfindex_drain_ping` action.
	 *
	 * @return int URLs sent.
	 */
	public static function batch(): int {
		if ( ! Queue::on() ) {
			return 0;
		}
		$included = array();
		$skipped  = array();
		foreach ( self::due_rows() as $row ) {
			$rule = self::rule( $row );
			if ( 'include' === $rule ) {
				$included[] = $row;
			} elseif ( 'skip' === $rule ) {
				$skipped[ (string) $row['local_status'] ][] = (int) $row['id'];
			}
		}
		self::skip( $skipped );
		if ( array() === $included ) {
			return 0;
		}
		$result = Sender::send( $included );
		self::delete_finished_gone( $included );
		return 'no_key' === $result['outcome'] ? 0 : count( $included );
	}

	/**
	 * Up to 100 rows that are queued, or waiting with their next try due; oldest queued first.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function due_rows(): array {
		global $wpdb;
		$table = esc_sql( Lifecycle::table() );
		return (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE indexnow_state = 'queued' OR ( indexnow_state = 'waiting' AND indexnow_next_try <= %s ) ORDER BY indexnow_queued ASC, id ASC LIMIT %d",
				gmdate( 'Y-m-d H:i:s' ),
				Sender::MAX_URLS
			),
			ARRAY_A
		);
	}

	/**
	 * The first of F4's rules that applies: hold, include, leave or skip.
	 *
	 * @param array<string, mixed> $row A due row.
	 */
	private static function rule( array $row ): string {
		$sent = null === $row['indexnow_sent'] ? null : strtotime( $row['indexnow_sent'] . ' UTC' );
		if ( null !== $sent && $sent > time() - self::HOLD ) {
			return 'hold';
		}
		if ( (int) $row['gone'] ) {
			// The removal ping, for a page the engines were told about; a page never sent is not sent now.
			return null === $sent ? 'leave' : 'include';
		}
		if ( (int) $row['recheck'] || null === $row['local_checked'] ) {
			// Not known to be indexable yet; the check step gets to it first (Must never 3).
			return 'leave';
		}
		return 'indexable' === $row['local_status'] ? 'include' : 'skip';
	}

	/**
	 * Mark rows that can't be indexed as skipped, with the reason; one UPDATE per local status.
	 *
	 * @param array<string, int[]> $by_status Row ids by local status.
	 */
	private static function skip( array $by_status ): void {
		global $wpdb;
		$table = esc_sql( Lifecycle::table() );
		foreach ( $by_status as $status => $ids ) {
			/* translators: %s: why the page can't be indexed, e.g. "Noindex". */
			$detail = sprintf( __( 'Not sent: %s', 'performant-indexing-status' ), Analyzer::label( (string) $status ) );
			$in     = implode( ',', array_map( 'intval', $ids ) );
			$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET indexnow_state = 'skipped', indexnow_detail = %s WHERE id IN ({$in})", mb_substr( $detail, 0, 255 ) ) );
		}
	}

	/**
	 * Delete the gone rows just sent whose removal ping is over (sent or failed); waiting ones stay for their retries.
	 *
	 * @param array<int, array<string, mixed>> $rows The rows sent.
	 */
	private static function delete_finished_gone( array $rows ): void {
		$ids = array();
		foreach ( $rows as $row ) {
			if ( (int) $row['gone'] ) {
				$ids[] = (int) $row['id'];
			}
		}
		if ( array() === $ids ) {
			return;
		}
		global $wpdb;
		$table = esc_sql( Lifecycle::table() );
		$in    = implode( ',', $ids );
		$wpdb->query( "DELETE FROM {$table} WHERE gone = 1 AND indexnow_state IN ( 'sent', 'failed' ) AND id IN ({$in})" );
	}
}

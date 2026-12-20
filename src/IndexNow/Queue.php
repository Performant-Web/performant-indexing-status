<?php
/**
 * The IndexNow queue: which rows wait to be sent. No HTTP, nothing scheduled (SPEC F4).
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus\IndexNow;

use Performant\IndexingStatus\Lifecycle;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- our own table; rows change on every save, so nothing is cached.

/**
 * Puts rows in the queue and takes them out again. Sending is somebody else's job.
 */
final class Queue {

	/**
	 * Ids per UPDATE.
	 */
	private const CHUNK = 1000;

	/**
	 * Whether IndexNow is on.
	 */
	public static function on(): bool {
		return (bool) get_option( Key::SWITCH_OPTION );
	}

	/**
	 * The columns that queue a row: empty while IndexNow is off.
	 *
	 * @return array<string, int|string>
	 */
	public static function fields(): array {
		if ( ! self::on() ) {
			return array();
		}
		return array(
			'indexnow_state'    => 'queued',
			'indexnow_queued'   => gmdate( 'Y-m-d H:i:s' ),
			'indexnow_attempts' => 0,
			'recheck'           => 1,
		);
	}

	/**
	 * Queue the home row, for a post of type post published, unpublished or deleted while the home page shows posts.
	 */
	public static function home(): void {
		if ( ! self::on() || 'posts' !== get_option( 'show_on_front', 'posts' ) ) {
			return;
		}
		global $wpdb;
		$table = esc_sql( Lifecycle::table() );
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET indexnow_state = 'queued', indexnow_queued = %s, indexnow_attempts = 0, recheck = 1 WHERE object_type = 'home'", gmdate( 'Y-m-d H:i:s' ) ) );
	}

	/**
	 * Queue the tracked rows among the given ids; unknown and gone ids are ignored.
	 *
	 * @param int[] $ids Row ids.
	 * @return int Rows queued.
	 */
	public static function rows( array $ids ): int {
		if ( ! self::on() ) {
			return 0;
		}
		global $wpdb;
		$table = esc_sql( Lifecycle::table() );
		$now   = gmdate( 'Y-m-d H:i:s' );
		$count = 0;
		foreach ( array_chunk( array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) ), self::CHUNK ) as $chunk ) {
			$in     = implode( ',', array_map( 'intval', $chunk ) );
			$count += (int) $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET indexnow_state = 'queued', indexnow_queued = %s, indexnow_attempts = 0, recheck = 1 WHERE gone = 0 AND id IN ({$in})", $now ) );
		}
		return $count;
	}

	/**
	 * Queue every tracked row whose last ping failed.
	 *
	 * @return int Rows queued.
	 */
	public static function failed(): int {
		if ( ! self::on() ) {
			return 0;
		}
		global $wpdb;
		$table = esc_sql( Lifecycle::table() );
		return (int) $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET indexnow_state = 'queued', indexnow_queued = %s, indexnow_attempts = 0, recheck = 1 WHERE gone = 0 AND indexnow_state = 'failed'", gmdate( 'Y-m-d H:i:s' ) ) );
	}

	/**
	 * Empty the queue, for the switch going off: queued and waiting rows become none.
	 *
	 * @return int Rows changed.
	 */
	public static function stop(): int {
		global $wpdb;
		$table = esc_sql( Lifecycle::table() );
		return (int) $wpdb->query( "UPDATE {$table} SET indexnow_state = 'none' WHERE indexnow_state IN ( 'queued', 'waiting' )" );
	}
}

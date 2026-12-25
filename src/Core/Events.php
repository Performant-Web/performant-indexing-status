<?php
/**
 * The event log (CORE C6): a capped, 30-day record of checks and failures.
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus\Core;

use Performant\IndexingStatus\Lifecycle;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- our own table; the log is never cached.

/**
 * Writes, reads and prunes the log. Callers must never pass it a secret (SPEC Must never 5).
 */
final class Events {

	const KEEP_DAYS   = 30;
	const MAX_ENTRIES = 1000;
	const MAX_MESSAGE = 255;

	/**
	 * Add an entry, then prune.
	 *
	 * @param string               $kind    What wrote it: check, check_row, ping, google.
	 * @param string               $result  ok or failed.
	 * @param string               $message A short, readable line.
	 * @param array<string, mixed> $data    Anything else worth keeping.
	 * @param int|null             $code    An HTTP status, when there is one.
	 * @return int The entry's id, or 0 when the table is missing.
	 */
	public static function record( string $kind, string $result, string $message, array $data = array(), ?int $code = null ): int {
		global $wpdb;
		$table      = esc_sql( Lifecycle::log_table() );
		$suppressed = $wpdb->suppress_errors( true );
		$inserted   = $wpdb->insert(
			$table,
			array(
				'created' => gmdate( 'Y-m-d H:i:s' ),
				'kind'    => substr( $kind, 0, 16 ),
				'result'  => substr( $result, 0, 8 ),
				'code'    => $code,
				'message' => mb_substr( $message, 0, self::MAX_MESSAGE ),
				'data'    => array() === $data ? '' : (string) wp_json_encode( $data ),
			)
		);
		$id         = $inserted ? (int) $wpdb->insert_id : 0;
		if ( $id ) {
			self::prune( $id );
		}
		$wpdb->suppress_errors( $suppressed );
		return $id;
	}

	/**
	 * Add a failed entry.
	 *
	 * @param string               $kind    What wrote it.
	 * @param string               $message A short, readable line.
	 * @param array<string, mixed> $data    Anything else worth keeping.
	 * @param int|null             $code    An HTTP status, when there is one.
	 */
	public static function failure( string $kind, string $message, array $data = array(), ?int $code = null ): int {
		return self::record( $kind, 'failed', $message, $data, $code );
	}

	/**
	 * Entries, newest first.
	 *
	 * @param string|null $kind   Only this kind, or all.
	 * @param int         $limit  How many.
	 * @param int         $offset    How many to skip.
	 * @param int         $max_id    Only entries with an id up to this one, or 0 for all.
	 * @param int         $before_id Only entries with an id below this one, or 0 for all (a page that doesn't shift as entries arrive).
	 * @return array<int, array<string, mixed>> Each with id, created, kind, result, code, message and data (decoded).
	 */
	public static function recent( ?string $kind = null, int $limit = 50, int $offset = 0, int $max_id = 0, int $before_id = 0 ): array {
		global $wpdb;
		$table   = esc_sql( Lifecycle::log_table() );
		$clauses = array( '1=1' );
		if ( null !== $kind ) {
			$clauses[] = $wpdb->prepare( 'kind = %s', $kind );
		}
		if ( $max_id > 0 ) {
			$clauses[] = $wpdb->prepare( 'id <= %d', $max_id );
		}
		if ( $before_id > 0 ) {
			$clauses[] = $wpdb->prepare( 'id < %d', $before_id );
		}
		$where      = 'WHERE ' . implode( ' AND ', $clauses );
		$suppressed = $wpdb->suppress_errors( true );
		$rows       = $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$table} {$where} ORDER BY id DESC LIMIT %d OFFSET %d", max( 1, $limit ), max( 0, $offset ) ),
			ARRAY_A
		);
		$wpdb->suppress_errors( $suppressed );
		$entries = array();
		foreach ( (array) $rows as $row ) {
			$row['id']   = (int) $row['id'];
			$row['code'] = null === $row['code'] ? null : (int) $row['code'];
			$row['data'] = self::decode( (string) $row['data'] );
			$entries[]   = $row;
		}
		return $entries;
	}

	/**
	 * Merge keys into an entry's data.
	 *
	 * @param int                  $id   The entry.
	 * @param array<string, mixed> $data Keys to add or replace.
	 */
	public static function add_data( int $id, array $data ): void {
		global $wpdb;
		// get_row, not get_var: get_var returns null for an empty data column, which would read as "no such entry".
		$table      = esc_sql( Lifecycle::log_table() );
		$suppressed = $wpdb->suppress_errors( true );
		$row        = $wpdb->get_row( $wpdb->prepare( "SELECT data FROM {$table} WHERE id = %d", $id ), ARRAY_A );
		if ( is_array( $row ) ) {
			$wpdb->update( $table, array( 'data' => (string) wp_json_encode( array_merge( self::decode( (string) $row['data'] ), $data ) ) ), array( 'id' => $id ) );
		}
		$wpdb->suppress_errors( $suppressed );
	}

	/**
	 * Failed entries of one kind written since a time (UTC): how a run counts its failed calls for its exit code.
	 *
	 * @param string $kind  What wrote them.
	 * @param string $since The run's start, Y-m-d H:i:s in UTC.
	 */
	public static function failed_since( string $kind, string $since ): int {
		global $wpdb;
		$table = esc_sql( Lifecycle::log_table() );
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE kind = %s AND result = 'failed' AND created >= %s", $kind, $since ) );
	}

	/**
	 * One DELETE: entries past the age limit and entries outside the newest MAX_ENTRIES.
	 *
	 * @param int $newest The id just inserted, the highest there is.
	 */
	private static function prune( int $newest ): void {
		global $wpdb;
		$table  = esc_sql( Lifecycle::log_table() );
		$oldest = gmdate( 'Y-m-d H:i:s', time() - self::KEEP_DAYS * DAY_IN_SECONDS );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE created < %s OR id <= %d", $oldest, $newest - self::MAX_ENTRIES ) );
	}

	/**
	 * Decode stored JSON.
	 *
	 * @param string $json What is stored.
	 *
	 * @return array<string, mixed>
	 */
	private static function decode( string $json ): array {
		$data = '' === $json ? array() : json_decode( $json, true );
		return is_array( $data ) ? $data : array();
	}
}

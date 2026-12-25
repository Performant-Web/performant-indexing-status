<?php
/**
 * The IndexNow log: the ping entries of the event log, with their URLs and the text and fix for each answer (SPEC F5).
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus\IndexNow;

use Performant\IndexingStatus\Core\Events;
use Performant\IndexingStatus\Lifecycle;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- our own table; the log is never cached.

/**
 * A read-only view of the event log's ping entries (CORE C6). C7 writes each entry; this class adds the URLs.
 */
final class Log {

	/**
	 * The event-log kind of a ping entry.
	 */
	public const KIND = 'indexnow';

	/**
	 * The text of a 422, shared by the rows, the log and the status header.
	 */
	public const TEXT_422 = 'The URL doesn\'t belong to this host, or the key doesn\'t match';

	/**
	 * The fix for a 403, shared by the rows, the log and the status header.
	 */
	public const FIX_403 = 'Open that address logged out; a security or caching plugin may be blocking `.txt` files';

	/**
	 * How many entries a page of the tab shows.
	 */
	public const PER_PAGE = 20;

	/**
	 * Store the URL list on a ping entry.
	 *
	 * @param int          $event_id The entry C7 wrote.
	 * @param array<mixed> $urls     The URLs sent in that request.
	 */
	public static function attach( int $event_id, array $urls ): void {
		Events::add_data( $event_id, array( 'urls' => array_values( $urls ) ) );
	}

	/**
	 * One page of ping entries, newest first.
	 *
	 * @param int $page     From 1.
	 * @param int $per_page Entries a page.
	 * @return array<int, array<string, mixed>> Each with id, time, code, result, count, first_url, urls, ms, text and fix.
	 */
	public static function entries( int $page = 1, int $per_page = self::PER_PAGE ): array {
		$offset = ( max( 1, $page ) - 1 ) * $per_page;
		$rows   = Events::recent( self::KIND, $per_page, $offset );
		return array_map( array( self::class, 'entry' ), $rows );
	}

	/**
	 * The next page of ping entries for a walk through the whole log: below the last id seen, up to the id the walk began at.
	 *
	 * @param int $newest    The newest id when the walk began.
	 * @param int $before_id The oldest id of the previous page, or 0 for the first.
	 * @param int $per_page  Entries a page.
	 * @return array<int, array<string, mixed>> As entries().
	 */
	public static function walk( int $newest, int $before_id, int $per_page ): array {
		$rows = Events::recent( self::KIND, $per_page, 0, $newest, $before_id );
		return array_map( array( self::class, 'entry' ), $rows );
	}

	/**
	 * The id of the newest ping entry, or 0.
	 */
	public static function newest_id(): int {
		global $wpdb;
		$table      = esc_sql( Lifecycle::log_table() );
		$suppressed = $wpdb->suppress_errors( true );
		$id         = (int) $wpdb->get_var( $wpdb->prepare( "SELECT MAX(id) FROM {$table} WHERE kind = %s", self::KIND ) );
		$wpdb->suppress_errors( $suppressed );
		return $id;
	}

	/**
	 * How many ping entries there are, for the pager.
	 */
	public static function total(): int {
		global $wpdb;
		$table      = esc_sql( Lifecycle::log_table() );
		$suppressed = $wpdb->suppress_errors( true );
		$total      = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE kind = %s", self::KIND ) );
		$wpdb->suppress_errors( $suppressed );
		return $total;
	}

	/**
	 * The text and fix for one answer (the F4 response table), in words.
	 *
	 * @param ?int    $code        The response code, or null for a connection error or timeout.
	 * @param string  $detail      The body excerpt or error text.
	 * @param ?string $key_address Where the key file was asked for, for a 403.
	 * @param bool    $exhausted       Whether the retries are used up.
	 * @return array{text: string, fix: string}
	 */
	public static function describe( ?int $code, string $detail, ?string $key_address, bool $exhausted = false ): array {
		if ( 200 === $code ) {
			return self::answer( 'Sent', '' );
		}
		if ( 202 === $code ) {
			return self::answer( 'Sent; the engines are still verifying the key', '' );
		}
		if ( 403 === $code ) {
			$at = null === $key_address ? '' : ' at ' . $key_address;
			return self::answer( 'The key file could not be read' . $at, self::FIX_403 );
		}
		if ( 422 === $code ) {
			return self::answer( self::TEXT_422, '' );
		}
		if ( null === $code || 429 === $code || $code >= 500 ) {
			return self::waiting( $code, $detail, $exhausted );
		}
		return self::answer( trim( sprintf( 'Failed: %d %s', $code, $detail ) ), '' );
	}

	/**
	 * What a row's IndexNow cell says (F4), from the row alone. The switch is the caller's business.
	 *
	 * @param array<string, mixed> $row A table row with the indexnow_* columns.
	 * @return array{text: string, fix: string}
	 */
	public static function cell( array $row ): array {
		$state  = (string) ( $row['indexnow_state'] ?? 'none' );
		$detail = (string) ( $row['indexnow_detail'] ?? '' );
		$code   = isset( $row['indexnow_code'] ) ? (int) $row['indexnow_code'] : null;
		$format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		$when   = static function ( $utc ) use ( $format ): string {
			return empty( $utc ) ? '' : (string) wp_date( $format, (int) strtotime( $utc . ' UTC' ) );
		};
		switch ( $state ) {
			case 'queued':
				return self::answer( 'Queued', '' );
			case 'waiting':
				return self::answer( trim( $detail . ', next try ' . $when( $row['indexnow_next_try'] ?? null ), ', ' ), '' );
			case 'sent':
				$text = 'Sent ' . $when( $row['indexnow_sent'] ?? null );
				return self::answer( trim( 202 === $code ? $text . ': the engines are still verifying the key' : $text ), '' );
			case 'skipped':
				return self::answer( $detail, '' );
			case 'failed':
				// A 403 keeps the key file's address as its detail; the other retryable codes keep their finished text.
				if ( null === $code || 429 === $code || $code >= 500 ) {
					return self::answer( $detail, '' );
				}
				return self::describe( $code, $detail, 403 === $code ? $detail : null );
		}
		return self::answer( '—', '' );
	}

	/**
	 * The line the tab shows when there are no ping entries yet.
	 */
	public static function empty_text(): string {
		return 'No pings yet. Pages you publish or update are sent within a few minutes.';
	}

	/**
	 * One stored entry, as the tab and the tests read it.
	 *
	 * @param array<string, mixed> $row An event-log row from Events::recent().
	 * @return array<string, mixed>
	 */
	private static function entry( array $row ): array {
		$data = (array) $row['data'];
		$urls = is_array( $data['urls'] ?? null ) ? array_values( $data['urls'] ) : array();
		$code = null === $row['code'] ? null : (int) $row['code'];
		$text = self::describe(
			$code,
			(string) ( $data['detail'] ?? '' ),
			isset( $data['key_address'] ) ? (string) $data['key_address'] : null,
			! empty( $data['final'] )
		);
		return array(
			'id'        => (int) $row['id'],
			'time'      => (string) $row['created'],
			'code'      => $code,
			'result'    => (string) $row['result'],
			'count'     => isset( $data['count'] ) ? (int) $data['count'] : count( $urls ),
			'first_url' => (string) ( $data['first_url'] ?? ( $urls[0] ?? '' ) ),
			'urls'      => $urls,
			'ms'        => isset( $data['ms'] ) ? (int) $data['ms'] : null,
			'text'      => $text['text'],
			'fix'       => $text['fix'],
		);
	}

	/**
	 * The waiting line: a 429, a 5xx or a connection error. Once the retries are used up it says so.
	 *
	 * @param ?int   $code   The response code, or null.
	 * @param string $detail The error text, used when there is no code.
	 * @param bool   $exhausted  Whether the retries are used up.
	 * @return array{text: string, fix: string}
	 */
	private static function waiting( ?int $code, string $detail, bool $exhausted ): array {
		$what = null === $code ? $detail : (string) $code;
		$lead = $exhausted ? 'Failed after three retries: ' : 'Waiting: ';
		return self::answer( trim( $lead . $what ), '' );
	}

	/**
	 * One answer's pair of lines.
	 *
	 * @param string $text The line the rows and the log show.
	 * @param string $fix  What the owner can do about it, or ''.
	 * @return array{text: string, fix: string}
	 */
	private static function answer( string $text, string $fix ): array {
		return array(
			'text' => $text,
			'fix'  => $fix,
		);
	}
}

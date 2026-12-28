<?php
/**
 * IndexNow sending: one POST for a set of rows, and what the answer does to them (SPEC F4).
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus\IndexNow;

use Performant\IndexingStatus\Core\Events;
use Performant\IndexingStatus\Core\Http;
use Performant\IndexingStatus\Lifecycle;
use Performant\IndexingStatus\Status;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- our own table; rows change on every ping, so nothing is cached.

/**
 * Sends up to 100 rows in one request. Choosing the rows and the schedule belong to PingJob.
 */
final class Sender {

	/**
	 * The one endpoint. No filter changes it (SPEC §9, Must never 4).
	 */
	public const ENDPOINT = 'https://api.indexnow.org/indexnow';

	/**
	 * URLs per request.
	 */
	public const MAX_URLS = 100;

	/**
	 * Retries before a row fails.
	 */
	private const MAX_ATTEMPTS = 3;

	/**
	 * Seconds to wait before retry 1, 2 and 3.
	 */
	private const BACKOFF = array( 600, 3600, 21600 );

	/**
	 * Send the rows and record the answer on each.
	 *
	 * @param array<int, array<string, mixed>|object> $rows Rows with id, url and indexnow_attempts, 1 to 100.
	 * @return array{code: ?int, outcome: string} Outcome is sent, waiting, failed or no_key.
	 */
	public static function send( array $rows ): array {
		$rows = array_map( array( self::class, 'normalise' ), array_values( $rows ) );
		if ( count( $rows ) > self::MAX_URLS ) {
			_doing_it_wrong( __METHOD__, 'At most 100 rows go in one request.', '0.1.0' );
			$rows = array_slice( $rows, 0, self::MAX_URLS );
		}
		$key      = Key::get();
		$location = Key::location();
		if ( array() === $rows || null === $key || null === $location ) {
			return array(
				'code'    => null,
				'outcome' => 'no_key',
			);
		}

		$urls     = array_column( $rows, 'url' );
		$response = Http::post_json(
			self::ENDPOINT,
			array(
				'host'        => (string) wp_parse_url( home_url(), PHP_URL_HOST ),
				'key'         => $key,
				'keyLocation' => $location,
				'urlList'     => $urls,
			),
			array(
				'timeout' => 10,
				'retries' => 0,
				'kind'    => Log::KIND,
				'data'    => array(
					'count'     => count( $urls ),
					'first_url' => $urls[0],
				),
			)
		);
		Log::attach( $response['event_id'], $urls );

		$code    = $response['code'];
		$detail  = null === $code ? (string) $response['error'] : substr( $response['body'], 0, 200 );
		$outcome = self::apply( $rows, $code, $detail, $location, $response['event_id'] );
		Status::update_state( self::state_changes( $code, $location ) );
		return array(
			'code'    => $code,
			'outcome' => $outcome,
		);
	}

	/**
	 * A row as id, url and attempts, whether it came as an array or an object.
	 *
	 * @param array<string, mixed>|object $row A row.
	 * @return array{id: int, url: string, attempts: int}
	 */
	private static function normalise( $row ): array {
		$row = (array) $row;
		return array(
			'id'       => (int) ( $row['id'] ?? 0 ),
			'url'      => (string) ( $row['url'] ?? '' ),
			'attempts' => (int) ( $row['indexnow_attempts'] ?? 0 ),
		);
	}

	/**
	 * The run-state keys one answer changes.
	 *
	 * @param ?int   $code     The response code.
	 * @param string $location The key file's address.
	 * @return array<string, mixed>
	 */
	private static function state_changes( ?int $code, string $location ): array {
		$changes = array( 'last_ping_code' => $code );
		if ( 403 === $code ) {
			$changes['indexnow_403'] = $location;
		} elseif ( 200 === $code || 202 === $code ) {
			$changes['indexnow_403'] = null;
		}
		return $changes;
	}

	/**
	 * Write the answer to the rows, one UPDATE per outcome, and its text to the log entry.
	 *
	 * @param array<int, array{id: int, url: string, attempts: int}> $rows     The rows sent.
	 * @param ?int                                                   $code     The response code.
	 * @param string                                                 $detail   Error text or body excerpt.
	 * @param string                                                 $location The key file's address.
	 * @param int                                                    $event_id The log entry.
	 * @return string The outcome.
	 */
	private static function apply( array $rows, ?int $code, string $detail, string $location, int $event_id ): string {
		$retryable = null === $code || 429 === $code || $code >= 500;
		$groups    = array();
		foreach ( $rows as $row ) {
			$groups[ $row['attempts'] ][] = $row['id'];
		}
		$outcome   = 'failed';
		$exhausted = true;
		foreach ( $groups as $attempts => $ids ) {
			$last      = $retryable && $attempts >= self::MAX_ATTEMPTS;
			$describe  = Log::describe( $code, $detail, $location, $last );
			$text      = substr( 403 === $code ? $location : $describe['text'], 0, 255 );
			$exhausted = $exhausted && ( ! $retryable || $last );
			if ( 200 === $code || 202 === $code ) {
				$outcome = 'sent';
				self::update(
					$ids,
					$code,
					202 === $code ? $text : null,
					array(
						'indexnow_state'    => 'sent',
						'indexnow_sent'     => gmdate( 'Y-m-d H:i:s' ),
						'indexnow_attempts' => 0,
					)
				);
			} elseif ( $retryable && $attempts < self::MAX_ATTEMPTS ) {
				$outcome = 'waiting';
				self::update(
					$ids,
					$code,
					$text,
					array(
						'indexnow_state'    => 'waiting',
						'indexnow_next_try' => gmdate( 'Y-m-d H:i:s', time() + self::BACKOFF[ $attempts ] ),
						'indexnow_attempts' => $attempts + 1,
					)
				);
			} else {
				self::update( $ids, $code, $text, array( 'indexnow_state' => 'failed' ) );
			}
		}
		Events::add_data(
			$event_id,
			array(
				'detail'      => $detail,
				'key_address' => $location,
				'final'       => $exhausted,
			)
		);
		return $outcome;
	}

	/**
	 * One UPDATE over some ids.
	 *
	 * @param int[]                $ids    Row ids.
	 * @param ?int                 $code   The response code.
	 * @param ?string              $detail The detail, or null to clear it.
	 * @param array<string, mixed> $fields Further columns.
	 */
	private static function update( array $ids, ?int $code, ?string $detail, array $fields ): void {
		global $wpdb;
		$table = esc_sql( Lifecycle::table() );
		$sets  = array( 'indexnow_code = ' . ( null === $code ? 'NULL' : (string) (int) $code ), 'indexnow_detail = ' . ( null === $detail ? 'NULL' : $wpdb->prepare( '%s', $detail ) ) );
		foreach ( $fields as $column => $value ) {
			$sets[] = esc_sql( $column ) . ' = ' . ( is_int( $value ) ? (string) $value : $wpdb->prepare( '%s', $value ) );
		}
		$in = implode( ',', array_map( 'intval', $ids ) );
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- every $sets entry is esc_sql()'d, cast or prepare()d; $in is intval()'d.
		$wpdb->query( "UPDATE {$table} SET " . implode( ', ', $sets ) . " WHERE id IN ({$in})" );
	}
}

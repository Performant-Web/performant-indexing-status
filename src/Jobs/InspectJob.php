<?php
/**
 * The Google check: inspect the first rows by rank, or one row, and store Google's answer (SPEC F6).
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus\Jobs;

use Performant\IndexingStatus\Core\Events;
use Performant\IndexingStatus\Core\Jobs;
use Performant\IndexingStatus\Google\Client;
use Performant\IndexingStatus\Google\Property;
use Performant\IndexingStatus\Google\Token;
use Performant\IndexingStatus\Lifecycle;
use Performant\IndexingStatus\Reasons;
use Performant\IndexingStatus\Status;
use WP_Error;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- our own table; nothing to cache.

/**
 * One request a second, 20 rows or 20 seconds a batch. Runs only from Checks::start_google() (SPEC Must never 4).
 */
final class InspectJob {

	const BATCH = 20;
	const NAME  = 'inspect';

	/**
	 * Seconds between requests; tests set 0.
	 *
	 * @var float
	 */
	public static float $interval = 1.0;

	/**
	 * One batch of a run.
	 *
	 * @param array<string, mixed> $state The job's state.
	 * @return array<string, mixed> state, done, progress.
	 */
	public static function batch( array $state ): array {
		$ids   = array_map( 'intval', (array) ( $state['ids'] ?? array() ) );
		$state = array_merge(
			array(
				'cursor'  => 0,
				'counts'  => array(),
				'fails'   => 0,
				'stopped' => false,
			),
			$state
		);
		$site  = (string) Property::get();
		$total = count( $ids );
		$ended = 0;
		$cut   = false;
		$first = true;
		while ( $state['cursor'] < $total && $ended < self::BATCH ) {
			if ( Jobs::time_left( self::NAME ) <= 0.0 ) {
				$cut = true;
				break;
			}
			if ( ! $first && self::$interval > 0 ) {
				usleep( (int) ( self::$interval * 1000000 ) );
			}
			$first = false;
			$row   = self::row( $ids[ $state['cursor'] ] );
			++$state['cursor'];
			++$ended;
			if ( null === $row ) {
				continue;
			}
			if ( ! self::inspect_row( $row, $site, $state ) ) {
				break;
			}
		}
		$finished = $state['stopped'] || ( ! $cut && $state['cursor'] >= $total );
		if ( $finished && ! Jobs::status( self::NAME )['cancelled'] ) {
			self::summarise( $state, $state['stopped'] ? 'Stopped: ' : '' );
		}
		return array(
			'state'    => $state,
			'done'     => $finished,
			'progress' => array(
				'done'  => $state['cursor'],
				'total' => $total,
			),
		);
	}

	/**
	 * The one "Cancelled:" summary, written by Checks::cancel().
	 *
	 * @param array<string, mixed> $state The job's state.
	 */
	public static function summarise_cancelled( array $state ): void {
		self::summarise( $state, 'Cancelled: ' );
	}

	/**
	 * A tracked row by id, or null.
	 *
	 * @param int $id Row id.
	 * @return array<string, mixed>|null
	 */
	private static function row( int $id ): ?array {
		global $wpdb;
		$table = esc_sql( Lifecycle::table() );
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d AND gone = 0", $id ), ARRAY_A );
	}

	/**
	 * Inspect one row and act on the answer (the F6 table, the first match).
	 *
	 * @param array<string, mixed> $row   The row.
	 * @param string               $site  The property.
	 * @param array<string, mixed> $state Run state, updated.
	 * @return bool False when the run must stop.
	 */
	private static function inspect_row( array $row, string $site, array &$state ): bool {
		$url = (string) $row['url'];
		if ( ! Property::covers( $url, $site ) ) {
			// Decided here, before any call: Google's 403 for an outside URL looks like lost access (#113).
			self::store( $row, self::not_in_property(), $state );
			return true;
		}
		$answer = self::ask( $url, $site );
		if ( is_array( $answer ) && 401 === $answer['code'] ) {
			Token::forget();
			$answer = self::ask( $url, $site );
		}
		$code = $answer instanceof WP_Error ? 0 : $answer['code'];

		if ( ! $answer instanceof WP_Error && in_array( $code, array( 200, 400 ), true ) ) {
			$state['fails'] = 0;
			self::store( $row, 200 === $code ? self::fields( $answer['body'] ) : self::not_in_property(), $state );
			Status::update_state(
				array(
					'google_denied'  => null,
					'google_limited' => null,
				)
			);
			return true;
		}
		self::fail( $row, $answer, $code );
		if ( 'refused' === self::kind( $answer, $code ) ) {
			Status::update_state( array( 'google_denied' => gmdate( 'Y-m-d H:i:s' ) ) );
			return self::stop( $state );
		}
		if ( 429 === $code ) {
			return self::limited( $state, 'quota' );
		}
		++$state['fails'];
		return $state['fails'] >= 3 ? self::limited( $state, 'unreachable' ) : true;
	}

	/**
	 * What kind of failure: refused (403, 401 twice, key refused) or other.
	 *
	 * @param array{code: int, body: array<mixed>}|WP_Error $answer The answer.
	 * @param int                                           $code   Its code, 0 for an error.
	 */
	private static function kind( $answer, int $code ): string {
		if ( $answer instanceof WP_Error ) {
			return in_array( $answer->get_error_code(), array( 'perfindex_google_refused', 'perfindex_no_key' ), true ) ? 'refused' : 'other';
		}
		return in_array( $code, array( 401, 403 ), true ) ? 'refused' : 'other';
	}

	/**
	 * Token, then the request.
	 *
	 * @param string $url   Page URL.
	 * @param string $site  Property.
	 * @return array{code: int, body: array<mixed>}|WP_Error
	 */
	private static function ask( string $url, string $site ) {
		$token = Token::get();
		if ( $token instanceof WP_Error ) {
			return $token;
		}
		return Client::inspect( $token, $url, $site );
	}

	/**
	 * Stop the run.
	 *
	 * @param array<string, mixed> $state Run state.
	 */
	private static function stop( array &$state ): bool {
		$state['stopped'] = true;
		return false;
	}

	/**
	 * Stop with google_limited.
	 *
	 * @param array<string, mixed> $state Run state.
	 * @param string               $kind  quota or unreachable.
	 */
	private static function limited( array &$state, string $kind ): bool {
		Status::update_state(
			array(
				'google_limited' => array(
					'kind' => $kind,
					'time' => gmdate( 'Y-m-d H:i:s' ),
				),
			)
		);
		return self::stop( $state );
	}

	/**
	 * One event per failed call.
	 *
	 * @param array<string, mixed>                          $row    The row.
	 * @param array{code: int, body: array<mixed>}|WP_Error $answer The answer.
	 * @param int                                           $code   Its code.
	 */
	private static function fail( array $row, $answer, int $code ): void {
		$message = $answer instanceof WP_Error ? $answer->get_error_message() : 'HTTP ' . $code;
		Events::failure(
			'google',
			$row['url'] . ': ' . $message,
			array(
				'id'  => (int) $row['id'],
				'url' => $row['url'],
			),
			$answer instanceof WP_Error ? null : $code
		);
	}

	/**
	 * The columns for a 400, and for a URL outside the property (decided on the site, no call).
	 *
	 * @return array<string, mixed>
	 */
	private static function not_in_property(): array {
		return array(
			'google_verdict'        => null,
			'google_reason'         => 'not-in-property',
			'google_coverage'       => null,
			'google_last_crawl'     => null,
			'google_canonical'      => null,
			'google_user_canonical' => null,
			'google_link'           => null,
		);
	}

	/**
	 * The columns for a 200. A non-pass verdict stores its reason key (SPEC F6).
	 *
	 * @param array<mixed> $body Decoded body.
	 * @return array<string, mixed>
	 */
	private static function fields( array $body ): array {
		$result  = is_array( $body['inspectionResult'] ?? null ) ? $body['inspectionResult'] : array();
		$index   = is_array( $result['indexStatusResult'] ?? null ) ? $result['indexStatusResult'] : array();
		$text    = static function ( $key ) use ( $index ): ?string {
			return is_string( $index[ $key ] ?? null ) ? $index[ $key ] : null;
		};
		$verdict = $text( 'verdict' );
		$verdict = null === $verdict ? null : mb_substr( strtolower( $verdict ), 0, 12 );
		$crawl   = $text( 'lastCrawlTime' );
		$time    = null === $crawl ? false : strtotime( $crawl );
		$cover   = $text( 'coverageState' );
		return array(
			'google_verdict'        => $verdict,
			'google_reason'         => 'pass' === $verdict ? null : Reasons::key( $cover ),
			'google_coverage'       => null === $cover ? null : mb_substr( $cover, 0, 255 ),
			'google_last_crawl'     => false === $time ? null : gmdate( 'Y-m-d H:i:s', $time ),
			'google_canonical'      => $text( 'googleCanonical' ),
			'google_user_canonical' => $text( 'userCanonical' ),
			'google_link'           => is_string( $result['inspectionResultLink'] ?? null ) ? $result['inspectionResultLink'] : null,
		);
	}

	/**
	 * Store a result, count it, fire the hook.
	 *
	 * @param array<string, mixed> $row    The row.
	 * @param array<string, mixed> $fields The google_* columns.
	 * @param array<string, mixed> $state  Run state, counts updated.
	 */
	private static function store( array $row, array $fields, array &$state ): void {
		global $wpdb;
		$fields['google_checked'] = gmdate( 'Y-m-d H:i:s' );
		$wpdb->update( Lifecycle::table(), $fields, array( 'id' => (int) $row['id'] ) );
		$key                     = 'not-in-property' === $fields['google_reason'] ? 'missing' : ( 'pass' === $fields['google_verdict'] ? 'indexed' : 'not_indexed' );
		$state['counts'][ $key ] = (int) ( $state['counts'][ $key ] ?? 0 ) + 1;
		/**
		 * Fires after a row's result is stored.
		 *
		 * @param int    $row_id The row id.
		 * @param string $kind   'google'.
		 * @param array  $row    The row as stored.
		 */
		do_action( 'perfindex_url_checked', (int) $row['id'], 'google', array_merge( $row, $fields ) );
	}

	/**
	 * The run's one summary entry.
	 *
	 * @param array<string, mixed> $state  Run state.
	 * @param string               $prefix "", "Stopped: " or "Cancelled: ".
	 */
	private static function summarise( array $state, string $prefix ): void {
		$counts  = (array) ( $state['counts'] ?? array() );
		$indexed = (int) ( $counts['indexed'] ?? 0 );
		$not     = (int) ( $counts['not_indexed'] ?? 0 );
		$missing = (int) ( $counts['missing'] ?? 0 );
		Events::record(
			'google',
			'ok',
			sprintf( '%sChecked %d pages with Google: %d indexed, %d not indexed, %d not in the property', $prefix, $indexed + $not + $missing, $indexed, $not, $missing ),
			$counts
		);
	}
}

<?php
/**
 * Safe HTTP (CORE C7): the calls a user started, with timeouts, size caps, retries and one log entry each.
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus\Core;

use WP_Error;

/**
 * Every outside call a user started goes through here. Nothing calls home by itself (factory#339).
 */
final class Http {

	const DEFAULT_TIMEOUT = 10;
	const MAX_BYTES       = 1048576;
	const MAX_RETRIES     = 2;

	/**
	 * Test seam: receives the wait in seconds in place of sleeping. Null in production.
	 *
	 * @var callable|null
	 */
	public static $pause = null;

	/**
	 * A GET.
	 *
	 * @param string               $url  The URL.
	 * @param array<string, mixed> $args See request().
	 * @return array{code: ?int, body: string, error: ?string, ms: int, event_id: int}
	 */
	public static function get( string $url, array $args = array() ): array {
		return self::request( 'GET', $url, $args );
	}

	/**
	 * A POST with a JSON body.
	 *
	 * @param string               $url  The URL.
	 * @param array<string, mixed> $body What to encode as JSON.
	 * @param array<string, mixed> $args See request().
	 * @return array{code: ?int, body: string, error: ?string, ms: int, event_id: int}
	 */
	public static function post_json( string $url, array $body, array $args = array() ): array {
		$args['body']    = wp_json_encode( $body );
		$args['headers'] = array_merge( array( 'Content-Type' => 'application/json; charset=utf-8' ), $args['headers'] ?? array() );
		return self::request( 'POST', $url, $args );
	}

	/**
	 * One call, its retries, and one event-log entry. Never throws.
	 *
	 * @param string               $method GET, POST and so on.
	 * @param string               $url    The URL. Only its host is logged.
	 * @param array<string, mixed> $args   kind (the log's kind, default http), timeout (seconds, 10), retries (0 to 2,
	 *                                     0 by default; retried on a connection error, 429 or 5xx), max_bytes (1 MB),
	 *                                     headers, body, message (the log line), data (extra keys for the entry).
	 * @return array{code: ?int, body: string, error: ?string, ms: int, event_id: int}
	 */
	public static function request( string $method, string $url, array $args = array() ): array {
		$started  = microtime( true );
		$retries  = min( self::MAX_RETRIES, max( 0, (int) ( $args['retries'] ?? 0 ) ) );
		$attempts = 0;
		do {
			++$attempts;
			$response = wp_safe_remote_request( $url, self::transport_args( $method, $args ) );
			$retry    = self::is_retryable( $response );
			if ( $retry && $attempts <= $retries ) {
				self::pause( $attempts );
			}
		} while ( $retry && $attempts <= $retries );

		$result = self::result( $response, (int) round( ( microtime( true ) - $started ) * 1000 ) );
		$host   = (string) wp_parse_url( $url, PHP_URL_HOST );
		$ok     = null !== $result['code'] && $result['code'] >= 200 && $result['code'] < 300;
		$status = null === $result['code'] ? (string) $result['error'] : (string) $result['code'];
		$line   = $args['message'] ?? sprintf( '%s %s: %s', $method, $host, $status );
		$data   = array(
			'host'     => $host,
			'ms'       => $result['ms'],
			'attempts' => $attempts,
		) + (array) ( $args['data'] ?? array() );

		$result['event_id'] = Events::record( (string) ( $args['kind'] ?? 'http' ), $ok ? 'ok' : 'failed', (string) $line, $data, $result['code'] );
		return $result;
	}

	/**
	 * The arguments for wp_safe_remote_request(): no redirects, the default timeout, our user agent, no cookies.
	 *
	 * @param string               $method The method.
	 * @param array<string, mixed> $args   The caller's arguments.
	 * @return array<string, mixed>
	 */
	private static function transport_args( string $method, array $args ): array {
		$transport = array(
			'method'              => $method,
			'timeout'             => (int) ( $args['timeout'] ?? self::DEFAULT_TIMEOUT ),
			'redirection'         => 0,
			'limit_response_size' => (int) ( $args['max_bytes'] ?? self::MAX_BYTES ),
			'user-agent'          => 'PerformantIndexingStatus/' . PERFINDEX_VERSION,
			'headers'             => $args['headers'] ?? array(),
			'cookies'             => array(),
		);
		if ( isset( $args['body'] ) ) {
			$transport['body'] = $args['body'];
		}
		return $transport;
	}

	/**
	 * Only a connection error, a 429 or a 5xx is worth another try.
	 *
	 * @param array<string, mixed>|WP_Error $response What the transport returned.
	 */
	private static function is_retryable( $response ): bool {
		if ( is_wp_error( $response ) ) {
			return true;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		return 429 === $code || $code >= 500;
	}

	/**
	 * Wait before retry n: 1 second after the first attempt, 2 after the second.
	 *
	 * @param int $attempt The attempt that just failed, counting from 1.
	 */
	private static function pause( int $attempt ): void {
		$seconds = 2 ** ( $attempt - 1 );
		if ( null !== self::$pause ) {
			call_user_func( self::$pause, $seconds );
			return;
		}
		sleep( $seconds );
	}

	/**
	 * The caller's view of one response. The body is cut to MAX_BYTES as read.
	 *
	 * @param array<string, mixed>|WP_Error $response What the transport returned.
	 * @param int                           $ms       Wall time for the whole call.
	 * @return array{code: ?int, body: string, error: ?string, ms: int, event_id: int}
	 */
	private static function result( $response, int $ms ): array {
		if ( is_wp_error( $response ) ) {
			return array(
				'code'     => null,
				'body'     => '',
				'error'    => $response->get_error_message(),
				'ms'       => $ms,
				'event_id' => 0,
			);
		}
		return array(
			'code'     => (int) wp_remote_retrieve_response_code( $response ),
			'body'     => (string) wp_remote_retrieve_body( $response ),
			'error'    => null,
			'ms'       => $ms,
			'event_id' => 0,
		);
	}
}

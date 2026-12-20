<?php
/**
 * The site's request to itself, and the fetch of robots.txt (SPEC F2).
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus\LocalCheck;

use Performant\IndexingStatus\RobotsTxt;
use WP_Error;

/**
 * Requests our own URLs as a logged-out visitor, at most one a second.
 * Not through CORE C7; the job writes the event-log entries.
 */
final class Fetcher {

	private const MAX_BYTES     = 524288;
	private const MAX_REDIRECTS = 5;
	private const CACHE_KEY     = 'perfindex_robots';
	private const CACHE_TTL     = 600;

	/**
	 * Seconds between the starts of two requests.
	 *
	 * @var float
	 */
	private float $interval;

	/**
	 * Start time of the previous request, or 0.
	 *
	 * @var float
	 */
	private float $last_start = 0.0;

	/**
	 * Set the rate limit.
	 *
	 * @param float $interval Minimum seconds between request starts.
	 */
	public function __construct( float $interval = 1.0 ) {
		$this->interval = $interval;
	}

	/**
	 * Fetch one page of this site.
	 *
	 * @param string $url Absolute URL on the home host.
	 * @return array{code: int, headers: array<string, string|string[]>, body: string}|WP_Error
	 */
	public function fetch( string $url ) {
		if ( ! self::same_host( $url, home_url() ) ) {
			return new WP_Error( 'perfindex_foreign_host', 'The URL is not on this site\'s host.' );
		}
		return $this->get( $url );
	}

	/**
	 * Delete the cached robots.txt result.
	 */
	public function forget_robots(): void {
		delete_transient( self::CACHE_KEY );
	}

	/**
	 * The robots.txt result for the site, cached for 10 minutes.
	 *
	 * @return array{state: string, body: string, error: string}
	 */
	public function robots(): array {
		$cached = get_transient( self::CACHE_KEY );
		if ( is_array( $cached ) && isset( $cached['state'] ) ) {
			return self::robots_result( (string) $cached['state'], (string) ( $cached['body'] ?? '' ), (string) ( $cached['error'] ?? '' ) );
		}
		$result = $this->load_robots();
		set_transient( self::CACHE_KEY, $result, self::CACHE_TTL );
		return $result;
	}

	/**
	 * The robots.txt line that blocks a URL, or null.
	 *
	 * @param string $url A URL on this site.
	 * @return string|null
	 */
	public function robots_rule( string $url ): ?string {
		$robots = $this->robots();
		if ( 'ok' !== $robots['state'] ) {
			return null;
		}
		$parts = wp_parse_url( $url );
		$path  = ( $parts['path'] ?? '/' ) . ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' );
		return ( new RobotsTxt( $robots['body'] ) )->disallowed_by( $path );
	}

	/**
	 * Follow same-host redirects by hand and read the verdict.
	 *
	 * @return array{state: string, body: string, error: string}
	 */
	private function load_robots(): array {
		$url = self::origin( home_url() ) . '/robots.txt';

		for ( $hops = 0; $hops <= self::MAX_REDIRECTS; $hops++ ) {
			$response = $this->get( $url );
			if ( is_wp_error( $response ) ) {
				return self::robots_result( 'failed', '', $response->get_error_message() );
			}
			$code = $response['code'];
			if ( $code >= 200 && $code < 300 ) {
				return self::robots_result( 'ok', $response['body'], '' );
			}
			if ( in_array( $code, array( 301, 302, 303, 307, 308 ), true ) ) {
				$location = $response['headers']['location'] ?? '';
				$location = is_array( $location ) ? (string) reset( $location ) : (string) $location;
				$next     = self::resolve( $location, $url );
				if ( '' === $next ) {
					return self::robots_result( 'failed', '', 'robots.txt redirects without a location' );
				}
				if ( ! self::same_host( $next, $url ) ) {
					return self::robots_result( 'failed', '', 'robots.txt redirects to ' . wp_parse_url( $next, PHP_URL_HOST ) );
				}
				$url = $next;
				continue;
			}
			if ( $code >= 400 && $code < 500 ) {
				return self::robots_result( 'allow_all', '', '' );
			}
			return self::robots_result( 'failed', '', 'robots.txt answered ' . $code );
		}
		return self::robots_result( 'failed', '', 'robots.txt redirects more than ' . self::MAX_REDIRECTS . ' times' );
	}

	/**
	 * Build a robots.txt result.
	 *
	 * @param string $state State.
	 * @param string $body  Body.
	 * @param string $error Error text.
	 * @return array{state: string, body: string, error: string}
	 */
	private static function robots_result( string $state, string $body, string $error ): array {
		return array(
			'state' => $state,
			'body'  => $body,
			'error' => $error,
		);
	}

	/**
	 * One rate-limited request.
	 *
	 * @param string $url URL.
	 * @return array{code: int, headers: array<string, string|string[]>, body: string}|WP_Error
	 */
	private function get( string $url ) {
		$this->wait();
		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => 10,
				'redirection'         => 0,
				'limit_response_size' => self::MAX_BYTES,
				'user-agent'          => 'PerformantIndexingStatus/' . PERFINDEX_VERSION,
				'cookies'             => array(),
				'headers'             => array(),
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		return array(
			'code'    => (int) wp_remote_retrieve_response_code( $response ),
			'headers' => self::headers( $response ),
			'body'    => substr( (string) wp_remote_retrieve_body( $response ), 0, self::MAX_BYTES ),
		);
	}

	/**
	 * Lower-cased header names; repeated headers stay arrays.
	 *
	 * @param array<string, mixed> $response HTTP API response.
	 * @return array<string, string|string[]>
	 */
	private static function headers( array $response ): array {
		$raw = $response['headers'] ?? array();
		$out = array();
		if ( is_object( $raw ) && method_exists( $raw, 'getValues' ) && method_exists( $raw, 'getAll' ) ) {
			foreach ( array_keys( $raw->getAll() ) as $name ) {
				$values                              = $raw->getValues( $name );
				$out[ strtolower( (string) $name ) ] = ( is_array( $values ) && count( $values ) > 1 ) ? array_values( $values ) : ( is_array( $values ) ? (string) reset( $values ) : (string) $values );
			}
			return $out;
		}
		foreach ( (array) ( is_object( $raw ) && method_exists( $raw, 'getAll' ) ? $raw->getAll() : $raw ) as $name => $value ) {
			$out[ strtolower( (string) $name ) ] = $value;
		}
		return $out;
	}

	/**
	 * Sleep until the interval since the last request start has passed.
	 */
	private function wait(): void {
		if ( $this->last_start > 0 && $this->interval > 0 ) {
			$remaining = $this->last_start + $this->interval - microtime( true );
			if ( $remaining > 0 ) {
				usleep( (int) ceil( $remaining * 1000000 ) );
			}
		}
		$this->last_start = microtime( true );
	}

	/**
	 * Whether two URLs share a host (case-insensitive).
	 *
	 * @param string $a URL.
	 * @param string $b URL.
	 */
	private static function same_host( string $a, string $b ): bool {
		$host_a = wp_parse_url( $a, PHP_URL_HOST );
		$host_b = wp_parse_url( $b, PHP_URL_HOST );
		return is_string( $host_a ) && is_string( $host_b ) && strtolower( $host_a ) === strtolower( $host_b );
	}

	/**
	 * Scheme, host and port of a URL, without a trailing slash.
	 *
	 * @param string $url URL.
	 */
	private static function origin( string $url ): string {
		$p = wp_parse_url( $url );
		if ( ! is_array( $p ) ) {
			return '';
		}
		return ( $p['scheme'] ?? 'https' ) . '://' . ( $p['host'] ?? '' ) . ( isset( $p['port'] ) ? ':' . $p['port'] : '' );
	}

	/**
	 * Resolve a Location against the current URL.
	 *
	 * @param string $location Location header.
	 * @param string $base     Current URL.
	 */
	private static function resolve( string $location, string $base ): string {
		if ( '' === $location ) {
			return '';
		}
		if ( preg_match( '#^https?://#i', $location ) ) {
			return $location;
		}
		$origin = self::origin( $base );
		if ( str_starts_with( $location, '//' ) ) {
			return (string) wp_parse_url( $base, PHP_URL_SCHEME ) . ':' . $location;
		}
		if ( str_starts_with( $location, '/' ) ) {
			return $origin . $location;
		}
		return $origin . rtrim( dirname( (string) ( wp_parse_url( $base, PHP_URL_PATH ) ?? '/' ) ), '/' ) . '/' . $location;
	}
}

<?php
/**
 * The owner's "leave these pages out" path patterns (SPEC F9, §9b).
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus;

use WP_Error;

/**
 * Parses, validates, stores and matches the patterns. Applying them to the table is Urls' job.
 */
final class SkipPatterns {

	const OPTION       = 'perfindex_skip_patterns';
	const MAX_PATTERNS = 100;
	const MAX_LENGTH   = 200;

	/**
	 * The patterns read from the option, once per request.
	 *
	 * @var list<string>|null
	 */
	private static ?array $cache = null;

	/**
	 * Validate the text. Notes (#) and blank lines are ignored.
	 *
	 * @param string $text The box's text, as sent.
	 * @return list<string>|WP_Error The patterns, or an error whose data carries `line`.
	 */
	public static function parse( string $text ) {
		$patterns = array();
		foreach ( (array) preg_split( '/\r\n|\r|\n/', $text ) as $index => $raw ) {
			$line = $index + 1;
			if ( mb_strlen( (string) $raw ) > self::MAX_LENGTH ) {
				/* translators: 1: line number, 2: character limit. */
				return self::refuse( $line, sprintf( __( 'Line %1$d is longer than %2$d characters', 'performant-indexing-status' ), $line, self::MAX_LENGTH ) );
			}
			$pattern = trim( (string) $raw );
			if ( '' === $pattern || str_starts_with( $pattern, '#' ) ) {
				continue;
			}
			if ( ! str_starts_with( $pattern, '/' ) ) {
				/* translators: %d: line number. */
				return self::refuse( $line, sprintf( __( 'Line %d must start with /', 'performant-indexing-status' ), $line ) );
			}
			if ( count( $patterns ) >= self::MAX_PATTERNS ) {
				/* translators: 1: line number, 2: pattern limit. */
				return self::refuse( $line, sprintf( __( 'Line %1$d is pattern %2$d; the limit is %3$d', 'performant-indexing-status' ), $line, self::MAX_PATTERNS + 1, self::MAX_PATTERNS ) );
			}
			if ( RobotsTxt::matches( $pattern, '/' ) ) {
				/* translators: %d: line number. */
				return self::refuse( $line, sprintf( __( 'Line %d: This pattern would leave out the home page', 'performant-indexing-status' ), $line ) );
			}
			$patterns[] = $pattern;
		}
		return $patterns;
	}

	/**
	 * Validate and store the text exactly as sent (off autoload). Stores nothing on a refusal.
	 *
	 * @param string $text The box's text.
	 * @return true|WP_Error
	 */
	public static function save( string $text ) {
		$parsed = self::parse( $text );
		if ( is_wp_error( $parsed ) ) {
			return $parsed;
		}
		if ( false === get_option( self::OPTION, false ) ) {
			add_option( self::OPTION, $text, '', false );
		} else {
			update_option( self::OPTION, $text, false );
		}
		self::reset();
		return true;
	}

	/**
	 * The stored text, as the owner typed it.
	 */
	public static function text(): string {
		return (string) get_option( self::OPTION, '' );
	}

	/**
	 * The stored patterns, read once per request.
	 *
	 * @return list<string>
	 */
	public static function patterns(): array {
		if ( null === self::$cache ) {
			$parsed      = self::parse( self::text() );
			self::$cache = is_wp_error( $parsed ) ? array() : $parsed;
		}
		return self::$cache;
	}

	/**
	 * Forget the cached patterns (tests, and after a save).
	 */
	public static function reset(): void {
		self::$cache = null;
	}

	/**
	 * Whether a URL's path, below the home path, matches any pattern.
	 *
	 * @param string $url A URL of this site.
	 */
	public static function matches( string $url ): bool {
		$patterns = self::patterns();
		if ( ! $patterns ) {
			return false;
		}
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		$home = rtrim( (string) wp_parse_url( home_url(), PHP_URL_PATH ), '/' );
		if ( '' !== $home && str_starts_with( $path, $home . '/' ) ) {
			$path = substr( $path, strlen( $home ) );
		}
		if ( '' === $path || '/' !== $path[0] ) {
			$path = '/' . $path;
		}
		foreach ( $patterns as $pattern ) {
			if ( RobotsTxt::matches( $pattern, $path ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * A refusal naming the line.
	 *
	 * @param int    $line    1-based line number.
	 * @param string $message The message.
	 */
	private static function refuse( int $line, string $message ): WP_Error {
		return new WP_Error( 'perfindex_bad_pattern', $message, array( 'line' => $line ) );
	}
}

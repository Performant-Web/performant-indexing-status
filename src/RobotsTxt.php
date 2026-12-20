<?php
/**
 * Parse robots.txt and match a URL path (RFC 9309).
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus;

/**
 * Pure parse-and-match: no request, no cache (the fetcher does those).
 */
final class RobotsTxt {

	/**
	 * Bytes of the body that are parsed (RFC 9309 §2.5).
	 */
	private const MAX_BYTES = 512000;

	/**
	 * Rules that apply to us: each [ 'allow' => bool, 'value' => string, 'match' => string ].
	 *
	 * @var array<int, array{allow: bool, value: string, match: string}>
	 */
	private array $rules = array();

	/**
	 * Parse a robots.txt body.
	 *
	 * @param string $body The file contents.
	 */
	public function __construct( string $body ) {
		$this->rules = $this->pick_rules( $this->parse_groups( substr( $body, 0, self::MAX_BYTES ) ) );
	}

	/**
	 * The Disallow line that blocks a path, or null when it is allowed.
	 *
	 * @param string $path URL path plus ?query when there is one, percent-encoded.
	 * @return string|null E.g. "Disallow: /private/".
	 */
	public function disallowed_by( string $path ): ?string {
		$path = self::normalise( $path );
		if ( '/robots.txt' === $path ) {
			return null;
		}
		$best     = null;
		$best_len = -1;
		foreach ( $this->rules as $rule ) {
			if ( ! self::matches( $rule['match'], $path ) ) {
				continue;
			}
			$len = strlen( $rule['value'] );
			if ( $len > $best_len || ( $len === $best_len && $rule['allow'] ) ) {
				$best     = $rule;
				$best_len = $len;
			}
		}
		if ( null === $best || $best['allow'] ) {
			return null;
		}
		return 'Disallow: ' . $best['value'];
	}

	/**
	 * Split the body into groups of user-agent tokens and rules.
	 *
	 * @param string $body Body, already cut to the size limit.
	 * @return array<int, array{agents: array<int, string>, rules: array<int, array{allow: bool, value: string, match: string}>}>
	 */
	private function parse_groups( string $body ): array {
		$groups    = array();
		$in_agents = false;
		$current   = -1;
		$lines     = preg_split( '/\r\n|\r|\n/', $body );
		$lines     = false === $lines ? array() : $lines;
		foreach ( $lines as $line ) {
			$hash = strpos( $line, '#' );
			if ( false !== $hash ) {
				$line = substr( $line, 0, $hash );
			}
			$colon = strpos( $line, ':' );
			if ( false === $colon ) {
				continue;
			}
			$name  = strtolower( trim( substr( $line, 0, $colon ) ) );
			$value = trim( substr( $line, $colon + 1 ) );
			if ( 'user-agent' === $name ) {
				if ( ! $in_agents ) {
					$groups[] = array(
						'agents' => array(),
						'rules'  => array(),
					);
					++$current;
				}
				$groups[ $current ]['agents'][] = strtolower( $value );
				$in_agents                      = true;
				continue;
			}
			if ( 'allow' !== $name && 'disallow' !== $name ) {
				continue;
			}
			$in_agents = false;
			if ( $current < 0 || '' === $value ) {
				continue;
			}
			$groups[ $current ]['rules'][] = array(
				'allow' => 'allow' === $name,
				'value' => $value,
				'match' => self::normalise( $value ),
			);
		}
		return $groups;
	}

	/**
	 * Merge the rules of the googlebot groups, or else the * groups.
	 *
	 * @param array<int, array{agents: array<int, string>, rules: array<int, array{allow: bool, value: string, match: string}>}> $groups Parsed groups.
	 * @return array<int, array{allow: bool, value: string, match: string}>
	 */
	private function pick_rules( array $groups ): array {
		foreach ( array( 'googlebot', '*' ) as $token ) {
			$found = false;
			$rules = array();
			foreach ( $groups as $group ) {
				if ( in_array( $token, $group['agents'], true ) ) {
					$found = true;
					$rules = array_merge( $rules, $group['rules'] );
				}
			}
			if ( $found ) {
				return $rules;
			}
		}
		return array();
	}

	/**
	 * Percent-encode non-ASCII bytes and upper-case the hex of %xx sequences.
	 *
	 * @param string $text Path or rule value.
	 */
	private static function normalise( string $text ): string {
		$text = (string) preg_replace_callback(
			'/[\x80-\xFF]/',
			static fn( array $m ): string => '%' . strtoupper( bin2hex( $m[0] ) ),
			$text
		);
		return (string) preg_replace_callback(
			'/%[0-9a-fA-F]{2}/',
			static fn( array $m ): string => strtoupper( $m[0] ),
			$text
		);
	}

	/**
	 * Whether a rule pattern matches the start of a path. No preg: a hostile
	 * pattern can't backtrack (SPEC §6.6). Segments between * are found left to right.
	 *
	 * @param string $pattern Normalised rule value (* wildcard, trailing $ anchor).
	 * @param string $path    Normalised path.
	 */
	private static function matches( string $pattern, string $path ): bool {
		$anchored = str_ends_with( $pattern, '$' );
		if ( $anchored ) {
			$pattern = substr( $pattern, 0, -1 );
		}
		$parts = explode( '*', $pattern );
		if ( 1 === count( $parts ) ) {
			return $anchored ? $pattern === $path : str_starts_with( $path, $pattern );
		}
		$first = array_shift( $parts );
		if ( ! str_starts_with( $path, $first ) ) {
			return false;
		}
		$pos  = strlen( $first );
		$last = (string) array_pop( $parts );
		foreach ( $parts as $part ) {
			$at = strpos( $path, $part, $pos );
			if ( false === $at ) {
				return false;
			}
			$pos = $at + strlen( $part );
		}
		if ( $anchored ) {
			return strlen( $path ) - strlen( $last ) >= $pos && str_ends_with( $path, $last );
		}
		return false !== strpos( $path, $last, $pos );
	}
}

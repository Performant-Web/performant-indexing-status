<?php
/**
 * Turn one fetched response into a local status (SPEC F2).
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus\LocalCheck;

use WP_Error;
use WP_HTML_Tag_Processor;
use WP_Http;

/**
 * Pure: no request, no database. The first matching line of the F2 table wins.
 */
final class Analyzer {

	private const DETAIL_MAX = 255;

	/**
	 * Line 1: a password-protected page is known without a request.
	 *
	 * @return array{status: string, detail: string}
	 */
	public static function password(): array {
		return self::result( 'password', '' );
	}

	/**
	 * Lines 2 to 8.
	 *
	 * @param string                                                                     $url           The page URL.
	 * @param array{code:int,headers:array<string,string|string[]>,body:string}|WP_Error $response      The fetch result.
	 * @param string|null                                                                $robots_rule   Matching Disallow line, or null.
	 * @param bool                                                                       $robots_failed True when robots.txt could not be read.
	 * @param string                                                                     $robots_error  Why it could not be read.
	 * @param bool                                                                       $blog_public   The "blog_public" setting.
	 * @return array{status: string, detail: string}
	 */
	public static function analyze( string $url, $response, ?string $robots_rule, bool $robots_failed, string $robots_error, bool $blog_public ): array {
		if ( $response instanceof WP_Error ) {
			return self::result( 'failed', $response->get_error_message() );
		}
		$code = $response['code'];
		if ( 401 === $code || 407 === $code ) {
			return self::result( 'failed', (string) $code );
		}
		if ( $robots_failed ) {
			return self::result( 'failed', 'robots.txt: ' . $robots_error );
		}
		if ( in_array( $code, array( 301, 302, 303, 307, 308 ), true ) ) {
			return self::result( 'redirect', self::location( $url, $response['headers'] ) );
		}
		if ( 200 !== $code ) {
			return self::result( 'error', (string) $code );
		}
		if ( null !== $robots_rule ) {
			return self::result( 'robots', $robots_rule );
		}

		$head = self::read_head( $response['body'] );
		if ( $head['noindex'] || self::header_noindex( $response['headers'] ) ) {
			if ( ! $blog_public ) {
				return self::result( 'noindex', 'setting' );
			}
			return self::result( 'noindex', $head['noindex'] ? 'meta' : 'header' );
		}

		$canonical = self::canonical_difference( $url, $head['canonical'] );
		if ( null !== $canonical ) {
			return self::result( 'canonical', $canonical );
		}
		return self::result( 'indexable', '' );
	}

	/**
	 * The words shown for a status (SPEC F2 table, "Shown as"). `new` reads "Not checked".
	 *
	 * @param string $status A local status slug.
	 */
	public static function label( string $status ): string {
		$labels = array(
			'new'       => __( 'Not checked', 'performant-indexing-status' ),
			'password'  => __( 'Password protected', 'performant-indexing-status' ),
			'failed'    => __( 'Could not check', 'performant-indexing-status' ),
			'redirect'  => __( 'Redirects', 'performant-indexing-status' ),
			'error'     => __( 'Error', 'performant-indexing-status' ),
			'robots'    => __( 'Blocked by robots.txt', 'performant-indexing-status' ),
			'noindex'   => __( 'Noindex', 'performant-indexing-status' ),
			'canonical' => __( 'Canonical points elsewhere', 'performant-indexing-status' ),
			'indexable' => __( 'Can be indexed', 'performant-indexing-status' ),
		);
		return $labels[ $status ] ?? $status;
	}

	/**
	 * The statuses in the F2 table's order, `new` first.
	 *
	 * @return string[]
	 */
	public static function statuses(): array {
		return array( 'new', 'password', 'failed', 'redirect', 'error', 'robots', 'noindex', 'canonical', 'indexable' );
	}

	/**
	 * What to do about a status (SPEC F2 table, "Fix shown"); '' when there is nothing to do.
	 *
	 * @param string $status A local status slug.
	 * @param string $detail Its local_detail.
	 */
	public static function fix( string $status, string $detail ): string {
		switch ( $status ) {
			case 'password':
				return __( 'Remove the password to have it indexed.', 'performant-indexing-status' );
			case 'failed':
				return '401' === $detail || '407' === $detail
					? __( 'The host asks for a password before WordPress loads.', 'performant-indexing-status' )
					: __( 'See Site Health → Status → loopback requests.', 'performant-indexing-status' );
			case 'redirect':
				return __( 'Link to the target instead.', 'performant-indexing-status' );
			case 'error':
				return __( 'Open the page logged out to see what visitors get.', 'performant-indexing-status' );
			case 'robots':
				return __( 'Edit or remove that rule.', 'performant-indexing-status' );
			case 'noindex':
				return self::noindex_fix( $detail );
			case 'canonical':
				return __( 'Correct if the other URL is the one you want indexed.', 'performant-indexing-status' );
		}
		return '';
	}

	/**
	 * The fix for a noindex, by where it comes from.
	 *
	 * @param string $detail setting, meta or header.
	 */
	private static function noindex_fix( string $detail ): string {
		if ( 'setting' === $detail ) {
			return __( "Settings → Reading → untick 'Discourage search engines'.", 'performant-indexing-status' );
		}
		if ( 'meta' === $detail ) {
			return __( "The page's HTML carries a noindex tag: look in your SEO plugin's settings for this page or its post type.", 'performant-indexing-status' );
		}
		return __( "The server sends X-Robots-Tag: noindex: check your SEO plugin, then your host's or CDN's header rules.", 'performant-indexing-status' );
	}

	/**
	 * Build the result, cutting the detail to the column length.
	 *
	 * @param string $status Status slug.
	 * @param string $detail Detail text.
	 * @return array{status: string, detail: string}
	 */
	private static function result( string $status, string $detail ): array {
		return array(
			'status' => $status,
			'detail' => mb_substr( $detail, 0, self::DETAIL_MAX ),
		);
	}

	/**
	 * The Location header as an absolute URL.
	 *
	 * @param string                        $url     Page URL.
	 * @param array<string,string|string[]> $headers Lower-case header names.
	 */
	private static function location( string $url, array $headers ): string {
		$location = $headers['location'] ?? '';
		$location = is_array( $location ) ? (string) reset( $location ) : (string) $location;
		if ( '' === $location ) {
			return '';
		}
		return (string) WP_Http::make_absolute_url( $location, $url );
	}

	/**
	 * Read the head's robots meta tags and first usable canonical link.
	 *
	 * @param string $body HTML.
	 * @return array{noindex: bool, canonical: string}
	 */
	private static function read_head( string $body ): array {
		$out  = array(
			'noindex'   => false,
			'canonical' => '',
		);
		$proc = new WP_HTML_Tag_Processor( $body );
		while ( $proc->next_tag() ) {
			$tag = $proc->get_tag();
			if ( 'BODY' === $tag ) {
				break;
			}
			if ( 'META' === $tag ) {
				$name    = $proc->get_attribute( 'name' );
				$content = $proc->get_attribute( 'content' );
				if ( is_string( $name ) && is_string( $content ) && in_array( strtolower( trim( $name ) ), array( 'robots', 'googlebot' ), true ) ) {
					$out['noindex'] = $out['noindex'] || self::has_noindex( explode( ',', $content ) );
				}
			} elseif ( 'LINK' === $tag && '' === $out['canonical'] ) {
				$rel  = $proc->get_attribute( 'rel' );
				$href = $proc->get_attribute( 'href' );
				if ( is_string( $rel ) && is_string( $href ) && in_array( 'canonical', explode( ' ', (string) preg_replace( '/\s+/', ' ', strtolower( trim( $rel ) ) ) ), true ) ) {
					$out['canonical'] = trim( $href );
				}
			}
		}
		return $out;
	}

	/**
	 * Whether any directive is noindex or none.
	 *
	 * @param string[] $directives Directives, already split on commas.
	 */
	private static function has_noindex( array $directives ): bool {
		foreach ( $directives as $directive ) {
			$directive = strtolower( trim( $directive ) );
			if ( 'noindex' === $directive || 'none' === $directive ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether an X-Robots-Tag header says noindex for everyone or for googlebot.
	 *
	 * @param array<string,string|string[]> $headers Lower-case header names.
	 */
	private static function header_noindex( array $headers ): bool {
		$values = (array) ( $headers['x-robots-tag'] ?? array() );
		foreach ( $values as $value ) {
			// A user-agent prefix applies to the directives after it in the same value.
			$applies = true;
			foreach ( explode( ',', (string) $value ) as $part ) {
				if ( preg_match( '/^\s*([a-z0-9_-]+)\s*:\s*(.*)$/i', $part, $m ) && ! in_array( strtolower( $m[1] ), array( 'unavailable_after', 'max-snippet', 'max-image-preview', 'max-video-preview' ), true ) ) {
					$applies = 'googlebot' === strtolower( $m[1] );
					$part    = $m[2];
				}
				if ( $applies && self::has_noindex( array( $part ) ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * The canonical URL when it points somewhere else than the page.
	 *
	 * @param string $url  Page URL.
	 * @param string $href The canonical link's href, or ''.
	 */
	private static function canonical_difference( string $url, string $href ): ?string {
		if ( '' === $href ) {
			return null;
		}
		$canonical = (string) WP_Http::make_absolute_url( $href, $url );
		return self::normalise( $canonical ) === self::normalise( $url ) ? null : $canonical;
	}

	/**
	 * Lower-case scheme and host; ignore one trailing slash on the path and the fragment.
	 *
	 * @param string $url A URL.
	 */
	private static function normalise( string $url ): string {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) ) {
			return $url;
		}
		$path = (string) ( $parts['path'] ?? '' );
		if ( str_ends_with( $path, '/' ) ) {
			$path = substr( $path, 0, -1 );
		}
		return strtolower( (string) ( $parts['scheme'] ?? '' ) ) . '://' . strtolower( (string) ( $parts['host'] ?? '' ) )
			. ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ) . $path
			. ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' );
	}
}

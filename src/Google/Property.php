<?php
/**
 * The Search Console property: match the site, store it, report the state (SPEC F7).
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus\Google;

use WP_Error;

/**
 * Requests are made only by refresh() and choose(), which only owner actions call.
 */
final class Property {

	/**
	 * Which of the listed properties fit the home URL.
	 *
	 * @param string   $home  home_url( '/' ).
	 * @param string[] $sites Property strings from Google.
	 * @return array{chosen: ?string, choices: list<string>}
	 */
	public static function match( string $home, array $sites ): array {
		$host    = strtolower( (string) wp_parse_url( $home, PHP_URL_HOST ) );
		$domains = array();
		$by_url  = array();
		foreach ( $sites as $site ) {
			if ( 0 === strpos( $site, 'sc-domain:' ) ) {
				$domain = strtolower( substr( $site, 10 ) );
				if ( '' !== $domain && ( $host === $domain || substr( $host, -strlen( $domain ) - 1 ) === '.' . $domain ) ) {
					$domains[ $site ] = strlen( $domain );
				}
			} elseif ( 0 === strpos( $home, $site ) ) {
				$by_url[] = $site;
			}
		}
		if ( $domains ) {
			arsort( $domains );
			return array(
				'chosen'  => (string) array_key_first( $domains ),
				'choices' => array(),
			);
		}
		$by_url = array_values( array_unique( $by_url ) );
		sort( $by_url, SORT_STRING );
		if ( 1 === count( $by_url ) ) {
			return array(
				'chosen'  => $by_url[0],
				'choices' => array(),
			);
		}
		return array(
			'chosen'  => null,
			'choices' => $by_url,
		);
	}

	/**
	 * Step 4 and Retry: list, match, store a single match. The key is kept in every case.
	 *
	 * @return array<string,mixed>|WP_Error
	 */
	public static function refresh() {
		$found = self::lookup();
		if ( is_wp_error( $found ) ) {
			return $found;
		}
		if ( null !== $found['chosen'] ) {
			update_option( Credentials::PROPERTY_OPTION, $found['chosen'], false );
			return array(
				'state'    => 'connected',
				'property' => $found['chosen'],
			);
		}
		if ( $found['choices'] ) {
			return array(
				'state'   => 'key_saved',
				'choices' => $found['choices'],
			);
		}
		return array(
			'state'   => 'key_saved',
			'message' => sprintf(
				"This key can't see a Search Console property for %s. In Search Console → Settings → Users and permissions, add %s.",
				home_url( '/' ),
				(string) Credentials::email()
			),
		);
	}

	/**
	 * Store the owner's pick, only if it is one of the matching properties.
	 *
	 * @param string $site_url The property picked.
	 * @return true|WP_Error
	 */
	public static function choose( string $site_url ) {
		$found = self::lookup();
		if ( is_wp_error( $found ) ) {
			return $found;
		}
		if ( ! in_array( $site_url, $found['choices'], true ) ) {
			return new WP_Error(
				'perfindex_not_a_choice',
				sprintf( 'That property is not one this key can use for %s.', home_url( '/' ) ),
				array( 'status' => 400 )
			);
		}
		update_option( Credentials::PROPERTY_OPTION, $site_url, false );
		return true;
	}

	/**
	 * Whether a URL is inside the property, decided here so no call is made for one outside (#113).
	 * A domain property covers its host and subdomains; a URL-prefix property covers URLs that begin with it,
	 * scheme and host compared in lower case. Google answers 403 for an outside URL, the same as for lost access,
	 * so the job cannot tell them apart from the answer.
	 *
	 * @param string $url  Page URL.
	 * @param string $site Property string.
	 * @return bool
	 */
	public static function covers( string $url, string $site ): bool {
		if ( 0 === strpos( $site, 'sc-domain:' ) ) {
			$domain = strtolower( substr( $site, 10 ) );
			$host   = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
			return '' !== $domain && ( $host === $domain || substr( $host, -strlen( $domain ) - 1 ) === '.' . $domain );
		}
		$prefix = wp_parse_url( $site );
		$page   = wp_parse_url( $url );
		if ( ! is_array( $prefix ) || ! is_array( $page ) ) {
			return false;
		}
		return strtolower( (string) ( $prefix['scheme'] ?? '' ) ) === strtolower( (string) ( $page['scheme'] ?? '' ) )
			&& strtolower( (string) ( $prefix['host'] ?? '' ) ) === strtolower( (string) ( $page['host'] ?? '' ) )
			&& ( $prefix['port'] ?? null ) === ( $page['port'] ?? null )
			&& 0 === strpos( (string) ( $page['path'] ?? '/' ), (string) ( $prefix['path'] ?? '/' ) );
	}

	/**
	 * The stored property.
	 */
	public static function get(): ?string {
		$value = get_option( Credentials::PROPERTY_OPTION, '' );
		return is_string( $value ) && '' !== $value ? $value : null;
	}

	/**
	 * One of none, key_saved, connected. No request.
	 */
	public static function state(): string {
		if ( ! Credentials::has_key() ) {
			return 'none';
		}
		return null === self::get() ? 'key_saved' : 'connected';
	}

	/**
	 * Token, list, match.
	 *
	 * @return array{chosen: ?string, choices: list<string>}|WP_Error
	 */
	private static function lookup() {
		$token = Token::get();
		if ( is_wp_error( $token ) ) {
			return $token;
		}
		$sites = Client::sites( $token );
		if ( is_wp_error( $sites ) ) {
			return $sites;
		}
		return self::match( home_url( '/' ), $sites );
	}
}

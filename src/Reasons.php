<?php
/**
 * Google's reasons for a page: the key for a coverageState, and the words shown for it (SPEC F6).
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus;

/**
 * No state: every method reads its arguments only.
 */
final class Reasons {

	const KEYS = array( 'crawled', 'discovered', 'noindex', 'robots', 'redirect', 'not-found', 'alternate', 'duplicate', 'refused', 'unknown-url', 'other' );

	/**
	 * Reason key => guide URL on performantweb.com. Empty until a guide exists (SPEC §15.4).
	 *
	 * @var array<string, string>
	 */
	const GUIDES = array();

	/**
	 * Search Console's words (as recorded, SPEC §15.1) => key. Exact match: an unknown string is `other` and shown verbatim.
	 */
	private const STATES = array(
		'Crawled - currently not indexed'           => 'crawled',
		'Discovered - currently not indexed'        => 'discovered',
		"Excluded by 'noindex' tag"                 => 'noindex',
		'Blocked by robots.txt'                     => 'robots',
		'Page with redirect'                        => 'redirect',
		'Not found (404)'                           => 'not-found',
		'Soft 404'                                  => 'not-found',
		'Alternate page with proper canonical tag'  => 'alternate',
		'Duplicate without user-selected canonical' => 'duplicate',
		'Duplicate, Google chose different canonical than user' => 'duplicate',
		'Server error (5xx)'                        => 'refused',
		'Blocked due to access forbidden (403)'     => 'refused',
		'Blocked due to unauthorized request (401)' => 'refused',
		'URL is unknown to Google'                  => 'unknown-url',
	);

	/**
	 * The reason key for Google's coverageState.
	 *
	 * @param string|null $coverage Google's words.
	 */
	public static function key( ?string $coverage ): string {
		return self::STATES[ trim( (string) $coverage ) ] ?? 'other';
	}

	/**
	 * The short name for filters and groups.
	 *
	 * @param string $key Reason key.
	 */
	public static function label( string $key ): string {
		return self::text( 'label' )[ $key ] ?? '';
	}

	/**
	 * What Google's reason means.
	 *
	 * @param string $key Reason key.
	 */
	public static function cause( string $key ): string {
		return self::text( 'cause' )[ $key ] ?? '';
	}

	/**
	 * What to do about it.
	 *
	 * @param string $key Reason key.
	 */
	public static function fix( string $key ): string {
		return self::text( 'fix' )[ $key ] ?? '';
	}

	/**
	 * The names of the three filter values that are not reasons.
	 *
	 * @param string $value indexed, not-checked or not-in-property.
	 */
	public static function filter_label( string $value ): string {
		$labels = array(
			'indexed'         => __( 'Indexed', 'performant-indexing-status' ),
			'not-checked'     => __( 'Not checked', 'performant-indexing-status' ),
			'not-in-property' => __( 'Not in the connected property', 'performant-indexing-status' ),
		);
		return $labels[ $value ] ?? '';
	}

	/**
	 * The guide map, typed so callers don't depend on it being empty today.
	 *
	 * @return array<string, string>
	 */
	private static function guides(): array {
		return self::GUIDES;
	}

	/**
	 * The guide for a reason, or null until one exists.
	 *
	 * @param string $key Reason key.
	 */
	public static function guide( string $key ): ?string {
		return self::guides()[ $key ] ?? null;
	}

	/**
	 * The line for a disagreement between Google and the local check, or null (the three of SPEC F6, no others).
	 *
	 * @param array<string, mixed> $row A row: google_verdict, google_reason, google_last_crawl, local_status.
	 */
	public static function disagreement( array $row ): ?string {
		$local  = (string) ( $row['local_status'] ?? '' );
		$reason = (string) ( $row['google_reason'] ?? '' );
		if ( 'pass' === ( $row['google_verdict'] ?? null ) && in_array( $local, array( 'noindex', 'robots' ), true ) ) {
			return __( 'Google will drop this page at its next visit.', 'performant-indexing-status' );
		}
		if ( 'indexable' !== $local || ! in_array( $reason, array( 'noindex', 'robots' ), true ) ) {
			return null;
		}
		$when = self::when( $row['google_last_crawl'] ?? null );
		if ( 'noindex' === $reason ) {
			/* translators: %s: a date, or "its last visit". */
			return sprintf( __( 'Google saw noindex on %s; the page has none now. Google will see the change at its next visit.', 'performant-indexing-status' ), $when );
		}
		/* translators: %s: a date, or "its last visit". */
		return sprintf( __( "Google was blocked by robots.txt on %s; the page isn't now. Google will see the change at its next visit.", 'performant-indexing-status' ), $when );
	}

	/**
	 * The last crawl date in the site's format; "its last visit" with no date.
	 *
	 * @param mixed $utc A UTC datetime, or null.
	 */
	private static function when( $utc ): string {
		$time = is_string( $utc ) && '' !== $utc ? strtotime( $utc . ' UTC' ) : false;
		if ( false === $time ) {
			return __( 'its last visit', 'performant-indexing-status' );
		}
		return (string) wp_date( (string) get_option( 'date_format' ), $time );
	}

	/**
	 * One of the three word tables, translated.
	 *
	 * @param string $part label, cause or fix.
	 * @return array<string, string>
	 */
	private static function text( string $part ): array {
		switch ( $part ) {
			case 'label':
				return array(
					'crawled'     => __( 'Crawled, not indexed', 'performant-indexing-status' ),
					'discovered'  => __( 'Discovered, not indexed', 'performant-indexing-status' ),
					'noindex'     => __( 'Excluded by noindex', 'performant-indexing-status' ),
					'robots'      => __( 'Blocked by robots.txt', 'performant-indexing-status' ),
					'redirect'    => __( 'Page with redirect', 'performant-indexing-status' ),
					'not-found'   => __( 'Not found (404)', 'performant-indexing-status' ),
					'alternate'   => __( 'Alternate page with canonical', 'performant-indexing-status' ),
					'duplicate'   => __( 'Duplicate page', 'performant-indexing-status' ),
					'refused'     => __( 'Google was refused', 'performant-indexing-status' ),
					'unknown-url' => __( 'Unknown to Google', 'performant-indexing-status' ),
					'other'       => __( 'Other reason', 'performant-indexing-status' ),
				);
			case 'cause':
				return array(
					'crawled'     => __( 'Google read the page and chose not to keep it. Nothing is blocking it.', 'performant-indexing-status' ),
					'discovered'  => __( "Google knows the address but hasn't fetched the page yet.", 'performant-indexing-status' ),
					'noindex'     => __( 'Google saw a noindex instruction on the page.', 'performant-indexing-status' ),
					'robots'      => __( 'Your robots.txt does not allow Google to fetch the page.', 'performant-indexing-status' ),
					'redirect'    => __( 'The address sends visitors to another page, so Google keeps the target, not this address.', 'performant-indexing-status' ),
					'not-found'   => __( 'Google was told the page is not there, or it looks empty.', 'performant-indexing-status' ),
					'alternate'   => __( 'The page points to another page as its canonical, and Google follows that.', 'performant-indexing-status' ),
					'duplicate'   => __( 'Google chose a different address as the main copy of this page.', 'performant-indexing-status' ),
					'refused'     => __( 'Your server answered Google with an error or refused it.', 'performant-indexing-status' ),
					'unknown-url' => __( "Google hasn't found this address yet.", 'performant-indexing-status' ),
					'other'       => __( "Google gave a reason this plugin doesn't know. Its words are shown as Google wrote them.", 'performant-indexing-status' ),
				);
			default:
				return array(
					'crawled'     => __( 'Improve or merge thin pages, and link to the page from pages that are indexed.', 'performant-indexing-status' ),
					'discovered'  => __( "Link to the page from your other pages and wait. Check that your server isn't slow.", 'performant-indexing-status' ),
					'noindex'     => __( 'Run the local check on the row: it shows where the noindex comes from. Remove it if it is not wanted.', 'performant-indexing-status' ),
					'robots'      => __( 'Run the local check on the row: it quotes the robots.txt rule. Change the rule if the page should be crawled.', 'performant-indexing-status' ),
					'redirect'    => __( 'This is expected for a redirected address. Link to the target instead.', 'performant-indexing-status' ),
					'not-found'   => __( 'Restore the page or redirect it, or leave it if you removed it on purpose.', 'performant-indexing-status' ),
					'alternate'   => __( 'This is expected: the canonical page is the one that counts.', 'performant-indexing-status' ),
					'duplicate'   => __( "Look at the address Google chose. Use it, or set this page's canonical to it.", 'performant-indexing-status' ),
					'refused'     => __( "Check your host's firewall and bot protection, and your server's error log.", 'performant-indexing-status' ),
					'unknown-url' => __( 'Link to the page from your other pages, and make sure it is in your sitemap.', 'performant-indexing-status' ),
					'other'       => __( "Read Google's words, and look the page up in Search Console.", 'performant-indexing-status' ),
				);
		}
	}
}

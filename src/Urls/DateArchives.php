<?php
/**
 * The months that have published posts, for the date-archive rows (SPEC F11).
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus\Urls;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- one grouped read per inventory run; nothing to cache.

/**
 * Reads the months. It writes nothing: Urls stays the table's one writer.
 */
final class DateArchives {

	/**
	 * Whether date archives are tracked (the filter perfindex_date_archives, default true).
	 */
	public static function enabled(): bool {
		/**
		 * Filters whether the monthly archives of posts are tracked.
		 *
		 * @param bool $enabled Default true.
		 */
		return (bool) apply_filters( 'perfindex_date_archives', true );
	}

	/**
	 * Months with at least one published post of type post, newest first, in one query.
	 *
	 * The month is the post's local date, as core's own monthly archives use.
	 *
	 * @return list<array{id:int,url:string,modified:string}>
	 */
	public static function months(): array {
		global $wpdb;
		$rows   = (array) $wpdb->get_results( "SELECT YEAR( post_date ) AS y, MONTH( post_date ) AS m, MAX( post_modified_gmt ) AS modified FROM {$wpdb->posts} WHERE post_type = 'post' AND post_status = 'publish' GROUP BY y, m ORDER BY y DESC, m DESC" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$months = array();
		foreach ( $rows as $r ) {
			$url = get_month_link( (int) $r->y, (int) $r->m );
			if ( '' === $url ) {
				continue;
			}
			$months[] = array(
				'id'       => (int) $r->y * 100 + (int) $r->m,
				'url'      => $url,
				'modified' => (string) $r->modified,
			);
		}
		return $months;
	}
}

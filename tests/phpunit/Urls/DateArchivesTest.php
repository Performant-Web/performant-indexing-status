<?php
/**
 * The month list (SPEC F11).
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus\Tests\Urls;

use Performant\IndexingStatus\Urls\DateArchives;
use WP_UnitTestCase;

/**
 * Covers Urls\DateArchives.
 */
class DateArchivesTest extends WP_UnitTestCase {

	/**
	 * Months with posts, newest first, in one query.
	 */
	public function test_months_newest_first_in_one_query(): void {
		foreach ( get_posts( array( 'post_type' => 'any', 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids' ) ) as $id ) { // phpcs:ignore
			wp_delete_post( $id, true );
		}
		$this->set_permalink_structure( '/%postname%/' );
		foreach ( array( '2026-09-10', '2026-12-10', '2026-12-20', '2026-11-10' ) as $d ) {
			self::factory()->post->create( array( 'post_date' => $d . ' 10:00:00', 'post_modified' => $d . ' 10:00:00' ) ); // phpcs:ignore
		}
		self::factory()->post->create( array( 'post_type' => 'page', 'post_date' => '2026-07-10 10:00:00' ) ); // phpcs:ignore
		global $wpdb;
		$count = 0;
		$spy   = function ( $sql ) use ( &$count ) {
			if ( false !== strpos( $sql, 'GROUP BY' ) ) {
				++$count;
			}
			return $sql;
		};
		add_filter( 'query', $spy );
		$months = DateArchives::months();
		remove_filter( 'query', $spy );
		$this->assertSame( 1, $count );
		$this->assertSame( array( 202612, 202611, 202609 ), wp_list_pluck( $months, 'id' ) );
		$this->assertSame( get_month_link( 2026, 12 ), $months[0]['url'] );
		$this->assertStringStartsWith( '2026-12-20', $months[0]['modified'] );
	}
}

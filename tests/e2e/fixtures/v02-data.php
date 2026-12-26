<?php
/**
 * Test-only: gives the site v0.2's data for tests/e2e/org (lifecycle, no-outbound, frontend-zero): saved
 * skip patterns, month archive rows, a ping log entry and a stored log error. Run with
 * `wp eval-file <this file>` while the plugin is active; with the argument `clear` it removes the patterns and
 * the archive rows again.
 *
 * @package Performant\IndexingStatus
 */

use Performant\IndexingStatus\Core\Events;
use Performant\IndexingStatus\SkipPatterns;
use Performant\IndexingStatus\Urls;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- a test-only script.

if ( 'clear' === ( $args[0] ?? '' ) ) {
	delete_option( SkipPatterns::OPTION );
	global $wpdb;
	$wpdb->query( 'DELETE FROM ' . \Performant\IndexingStatus\Lifecycle::table() . " WHERE object_type = 'archive'" ); // phpcs:ignore WordPress.DB
	echo 'ok';
	return;
}
SkipPatterns::save( "/cart/\n/checkout/*" );
foreach ( array( array( 2026, 11 ), array( 2026, 12 ) ) as $perfindex_month ) {
	Urls::insert(
		array(
			'url'            => get_month_link( $perfindex_month[0], $perfindex_month[1] ),
			'object_type'    => 'archive',
			'object_subtype' => 'month',
			'object_id'      => $perfindex_month[0] * 100 + $perfindex_month[1],
		)
	);
}
Events::record( 'indexnow', 'ok', 'Fixture ping', array(), 200 );
set_transient( 'perfindex_log_error', 'fixture', 600 );
echo 'ok';

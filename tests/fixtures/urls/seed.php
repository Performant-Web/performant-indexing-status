<?php
/**
 * The large-data fixture (SPEC §10, §12): rows straight into the URL table.
 *
 *   wp eval-file tests/fixtures/urls/seed.php [<rows>]   (default 20000; wp eval-file takes no --flags of its own)
 *
 * Empties the table first. A realistic mix: the home row, posts by `modified`
 * newest first, 5% terms, local statuses spread over the nine values, 10% with
 * a Google result, 2% queued for IndexNow. Post rows point at the newest real posts when there are any (title lookups). Posts are not created here: the
 * inventory measurement makes them with `wp post generate` (see bin/check).
 *
 * @package Performant\IndexingStatus
 */

use Performant\IndexingStatus\Lifecycle;
use Performant\IndexingStatus\Status;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.WP.GlobalVariablesOverride -- a dev script on our own table.

global $wpdb;
$perfindex_rows = max( 1, (int) ( $args[0] ?? 20000 ) );

$perfindex_table    = Lifecycle::table();
$perfindex_statuses = array( 'new', 'password', 'failed', 'redirect', 'error', 'robots', 'noindex', 'canonical', 'indexable' );
$perfindex_now      = time();

$wpdb->query( "TRUNCATE TABLE {$perfindex_table}" );

// Real objects for the rows the screen shows first, so title lookups cost what they do on a real site.
$perfindex_ids = array_map( 'intval', (array) $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'post' AND post_status = 'publish' ORDER BY post_date DESC LIMIT 200" ) );

$perfindex_values = array();
for ( $perfindex_i = 0; $perfindex_i < $perfindex_rows; $perfindex_i++ ) {
	$perfindex_home = 0 === $perfindex_i;
	$perfindex_term = ! $perfindex_home && 0 === $perfindex_i % 20; // 5%.
	if ( $perfindex_home ) {
		$perfindex_url = home_url( '/' );
		$perfindex_row = array( 'home', '' );
	} elseif ( $perfindex_term ) {
		$perfindex_url = home_url( "/category/fixture-$perfindex_i/" );
		$perfindex_row = array( 'term', 'category' );
	} else {
		$perfindex_url = home_url( "/fixture-post-$perfindex_i/" );
		$perfindex_row = array( 'post', 'post' );
	}
	$perfindex_values[] = $wpdb->prepare(
		'(%s, %s, %s, %s, %d, %s, %s, %s)',
		md5( $perfindex_url ),
		$perfindex_url,
		$perfindex_row[0],
		$perfindex_row[1],
		$perfindex_home ? 0 : ( $perfindex_term ? 1 : ( $perfindex_ids[ $perfindex_i % max( 1, count( $perfindex_ids ) ) ] ?? 2000000 + $perfindex_i ) ),
		gmdate( 'Y-m-d H:i:s', $perfindex_now - $perfindex_i * 60 ), // Newest first.
		$perfindex_home ? 'indexable' : $perfindex_statuses[ $perfindex_i % count( $perfindex_statuses ) ],
		0 === $perfindex_i % 50 && ! $perfindex_home ? 'queued' : 'none' // 2%.
	);
}
$perfindex_cols = '(url_hash, url, object_type, object_subtype, object_id, modified, local_status, indexnow_state)';
foreach ( array_chunk( $perfindex_values, 1000 ) as $perfindex_chunk ) {
	$wpdb->query( "INSERT INTO {$perfindex_table} {$perfindex_cols} VALUES " . implode( ',', $perfindex_chunk ) );
}
// 10% with a Google result.
$wpdb->query( "UPDATE {$perfindex_table} SET google_verdict = 'pass', google_reason = 'crawled', google_checked = modified WHERE id % 10 = 0" );

Status::forget_counts();
echo "Seeded {$perfindex_rows} rows.\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI.

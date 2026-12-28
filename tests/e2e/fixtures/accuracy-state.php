<?php
/**
 * The known state for tests/e2e/accuracy.spec.ts (#196): rows straight into the URL table, as tests/fixtures/urls/seed.php does.
 *
 *   wp eval-file .../accuracy-state.php up     builds it
 *   wp eval-file .../accuracy-state.php down   restores an empty table and removes the options it set
 *
 * 45 rows: local statuses 1 new, 2 password, 3 failed, 4 redirect, 5 error, 6 robots, 7 noindex, 8 canonical (the home row
 * is one), 9 indexable. Google results on 12 rows: 5 pass, 2 duplicate, 2 noindex, 3 crawled. 3 rows failed their IndexNow ping,
 * and one ping entry lists 25 URLs. The spec holds the expected numbers; nothing here is read back from our code.
 *
 * @package Performant\IndexingStatus
 */

use Performant\IndexingStatus\Core\Events;
use Performant\IndexingStatus\Lifecycle;
use Performant\IndexingStatus\Status;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.WP.GlobalVariablesOverride -- a test script on our own tables.

global $wpdb;
$perfindex_table = Lifecycle::table();
$perfindex_log   = Lifecycle::log_table();
$perfindex_opts  = array( 'perfindex_google_key', 'perfindex_google_property', 'perfindex_job_inspect', 'perfindex_indexnow_on', 'perfindex_indexnow_key', 'perfindex_state' );

$wpdb->query( "TRUNCATE TABLE {$perfindex_table}" );
$wpdb->query( "DELETE FROM {$perfindex_log} WHERE kind = 'indexnow'" );
foreach ( $perfindex_opts as $perfindex_opt ) {
	delete_option( $perfindex_opt );
}
delete_transient( 'perfindex_google_done' );

if ( 'up' === ( $args[0] ?? '' ) ) {
	// The home row (a canonical one) first, then the rest by status.
	$perfindex_counts   = array(
		'new'       => 1,
		'password'  => 2,
		'failed'    => 3,
		'redirect'  => 4,
		'error'     => 5,
		'robots'    => 6,
		'noindex'   => 7,
		'canonical' => 7,
		'indexable' => 9,
	);
	$perfindex_statuses = array( 'canonical' );
	foreach ( $perfindex_counts as $perfindex_status => $perfindex_n ) {
		$perfindex_statuses = array_merge( $perfindex_statuses, array_fill( 0, $perfindex_n, $perfindex_status ) );
	}
	// Google: rows 0-1 duplicate, 2-3 noindex, 4-6 crawled, 7-11 pass.
	$perfindex_google = array_merge( array_fill( 0, 2, 'duplicate' ), array_fill( 0, 2, 'noindex' ), array_fill( 0, 3, 'crawled' ), array_fill( 0, 5, 'pass' ) );
	$perfindex_now    = strtotime( '2026-03-04 12:00:00 UTC' );

	foreach ( $perfindex_statuses as $perfindex_i => $perfindex_status ) {
		$perfindex_url = 0 === $perfindex_i ? home_url( '/' ) : home_url( "/accuracy-$perfindex_i/" );
		$perfindex_row = array(
			'url_hash'       => md5( $perfindex_url ),
			'url'            => $perfindex_url,
			'object_type'    => 0 === $perfindex_i ? 'home' : 'post',
			'object_id'      => 0 === $perfindex_i ? 0 : 3000000 + $perfindex_i,
			'modified'       => gmdate( 'Y-m-d H:i:s', $perfindex_now - $perfindex_i * 60 ),
			'local_status'   => $perfindex_status,
			'local_checked'  => '2026-03-04 09:00:00',
			'indexnow_state' => 'none',
		);
		if ( isset( $perfindex_google[ $perfindex_i ] ) ) {
			$perfindex_result                     = $perfindex_google[ $perfindex_i ];
			$perfindex_row['google_verdict']      = 'pass' === $perfindex_result ? 'pass' : 'fail';
			$perfindex_row['google_reason']       = 'pass' === $perfindex_result ? null : $perfindex_result;
			$perfindex_row['google_checked']      = 0 === $perfindex_i ? '2026-03-04 09:15:00' : '2026-03-03 10:00:00';
			$perfindex_row['google_last_crawl']   = 0 === $perfindex_i ? '2026-02-10 18:30:45' : null;
			$perfindex_row['google_canonical']    = 0 === $perfindex_i ? 'https://example.org/google-chose/' : null;
			$perfindex_row['google_user_canonical'] = 0 === $perfindex_i ? '' : null;
		}
		// Three rows failed their last ping (422: not retried by itself).
		if ( $perfindex_i >= 20 && $perfindex_i < 23 ) {
			$perfindex_row['indexnow_state'] = 'failed';
			$perfindex_row['indexnow_code']  = 422;
		}
		$wpdb->insert( $perfindex_table, $perfindex_row );
	}

	$perfindex_urls = array();
	for ( $perfindex_u = 1; $perfindex_u <= 25; $perfindex_u++ ) {
		$perfindex_urls[] = home_url( "/accuracy-ping-$perfindex_u/" );
	}
	Events::record( 'indexnow', 'ok', 'Sent', array( 'urls' => $perfindex_urls, 'count' => 25 ), 200 );

	update_option( 'perfindex_indexnow_on', '1' );
	update_option( 'perfindex_indexnow_key', md5( 'accuracy' . home_url() ) );
	update_option( 'perfindex_google_key', wp_json_encode( array( 'client_email' => 'accuracy@example.iam.gserviceaccount.com', 'private_key' => 'unused-' . md5( home_url() ) ) ), false );
	update_option( 'perfindex_google_property', 'sc-domain:' . wp_parse_url( home_url(), PHP_URL_HOST ), false );
	// A finished Google run, seen within five minutes: the notice on the Pages tab reads its total (12 rows are checked).
	update_option(
		'perfindex_job_inspect',
		array(
			'progress' => array(
				'done'  => 12,
				'total' => 12,
			),
			'finished' => gmdate( 'Y-m-d H:i:s' ),
		),
		false
	);
	Status::update_state(
		array(
			'last_check' => '2026-03-04 09:00:00',
			'check_ran'  => true,
		)
	);
}

Status::forget_counts();
echo 'up' === ( $args[0] ?? '' ) ? "Accuracy state built.\n" : "Accuracy state removed.\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI.

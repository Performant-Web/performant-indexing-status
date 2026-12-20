<?php
/**
 * Test-only: the leftover scan of QUALITY §3.1 for tests/e2e/org/lifecycle.spec.ts. Run with
 * `wp eval-file <this file>`, with the plugin inactive or uninstalled: it uses no plugin code.
 *
 * Prints a JSON list of what still carries our prefix, each as `<where>:<name>`: options and network
 * options, user and post meta keys, cron hooks on any site, Action Scheduler groups, tables, and an
 * uploads folder.
 *
 * @package Performant\IndexingStatus
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.NamingConventions.PrefixAllGlobals -- a test-only scan.

global $wpdb;
$perfindex_like  = '%' . $wpdb->esc_like( 'perfindex' ) . '%';
$perfindex_found = array();
$perfindex_scan  = static function ( string $where, string $sql ) use ( $wpdb, &$perfindex_found ) {
	foreach ( (array) $wpdb->get_col( $sql ) as $name ) {
		$perfindex_found[] = $where . ':' . $name;
	}
};

$perfindex_sites = is_multisite() ? get_sites(
	array(
		'fields' => 'ids',
		'number' => 0,
	)
) : array( get_current_blog_id() );
foreach ( $perfindex_sites as $perfindex_site ) {
	if ( is_multisite() ) {
		switch_to_blog( (int) $perfindex_site );
	}
	$perfindex_scan( 'option', $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $perfindex_like ) );
	$perfindex_scan( 'postmeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $perfindex_like ) );
	wp_cache_delete( 'cron', 'options' );
	foreach ( (array) _get_cron_array() as $perfindex_hooks ) {
		foreach ( array_keys( (array) $perfindex_hooks ) as $perfindex_hook ) {
			if ( false !== strpos( (string) $perfindex_hook, 'perfindex' ) ) {
				$perfindex_found[] = 'cron:' . $perfindex_hook;
			}
		}
	}
	// Tables named with this site's prefix: the database also holds other installs' (Plugin Check's `wp_pc_`).
	$perfindex_scan( 'table', $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'perfindex' ) . '%' ) );
	$perfindex_groups = $wpdb->prefix . 'actionscheduler_groups';
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $perfindex_groups ) ) ) ) {
		$perfindex_scan( 'actionscheduler_group', $wpdb->prepare( "SELECT slug FROM {$perfindex_groups} WHERE slug LIKE %s", $perfindex_like ) );
	}
	if ( is_multisite() ) {
		restore_current_blog();
	}
}
if ( is_multisite() ) {
	$perfindex_scan( 'sitemeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s", $perfindex_like ) );
}
$perfindex_scan( 'usermeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->usermeta} WHERE meta_key LIKE %s", $perfindex_like ) );
foreach ( (array) glob( wp_upload_dir( null, false )['basedir'] . '/*perfindex*' ) as $perfindex_path ) {
	$perfindex_found[] = 'uploads:' . basename( (string) $perfindex_path );
}

$perfindex_found = array_values( array_unique( $perfindex_found ) );
sort( $perfindex_found );
echo wp_json_encode( $perfindex_found );

<?php
/**
 * Copy diagnostics and the Site Health section (CORE C8, SPEC F8).
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus\Tests\Core;

use Performant\IndexingStatus\Core\Diagnostics;
use Performant\IndexingStatus\Core\Events;
use Performant\IndexingStatus\Google\Credentials;
use Performant\IndexingStatus\Lifecycle;
use Performant\IndexingStatus\Status;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- our own tables in tests.

/**
 * Covers Core\Diagnostics and Status::diagnostics().
 */
class DiagnosticsTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		Lifecycle::create_tables();
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . Lifecycle::table() );
		$wpdb->query( 'DELETE FROM ' . Lifecycle::log_table() );
		delete_option( Status::STATE_OPTION );
		delete_option( Credentials::OPTION );
		delete_option( Credentials::PROPERTY_OPTION );
		Status::forget_counts();
	}

	public function test_block_has_each_field(): void {
		global $wpdb;
		$wpdb->query( 'INSERT INTO ' . Lifecycle::table() . " (url_hash, url, object_type, modified, local_status, google_verdict, google_reason, google_checked) VALUES ('a', 'x', 'home', '2020-01-01 00:00:00', 'indexable', 'pass', 'indexed', '2020-01-01 00:00:00'), ('b', 'y', 'post', '2020-01-01 00:00:00', 'noindex', 'neutral', 'crawled', '2020-01-01 00:00:00')" );
		Status::update_state(
			array(
				'total_urls'     => 7,
				'last_ping_code' => 200,
			)
		);
		update_option( 'active_plugins', array( 'performant-indexing-status/performant-indexing-status.php' ) );
		$text = Diagnostics::text();
		foreach ( array( 'WordPress:', 'PHP:', 'Database:', 'Web server:', 'Multisite:', 'Home:', 'Theme:', 'Active plugin 1:', 'DISABLE_WP_CRON:', 'Action Scheduler:', 'Drain next run UTC: not scheduled', 'Plugin version:', 'Database version:', 'Table present: yes', 'Tracked URLs: 2', 'Total URLs: 7', 'Local status: indexable 1, noindex 1', 'Google reasons: crawled 1, indexed 1', 'IndexNow: off', 'IndexNow last code: 200', 'Google: not connected', 'Keep data: off', 'Status header: ', '== Log ==', 'no entries' ) as $expected ) {
			$this->assertStringContainsString( $expected, $text );
		}
	}

	public function test_google_secrets_never_appear(): void {
		$key = openssl_pkey_new();
		openssl_pkey_export( $key, $pem );
		update_option(
			Credentials::OPTION,
			(string) wp_json_encode(
				array(
					'client_email' => 'robot@project.iam.gserviceaccount.com',
					'private_key'  => $pem,
				)
			)
		);
		update_option( Credentials::PROPERTY_OPTION, 'sc-domain:secret-property.example' );
		$all = Diagnostics::text() . wp_json_encode( Diagnostics::site_health( array() ) );
		$this->assertStringContainsString( 'Google: connected', Diagnostics::text() );
		foreach ( array( 'robot@', 'iam.gserviceaccount', 'secret-property', 'PRIVATE KEY', trim( explode( "\n", $pem )[1] ) ) as $secret ) {
			$this->assertStringNotContainsString( $secret, $all );
		}
	}

	public function test_log_lines_hold_no_url_and_newest_first(): void {
		for ( $i = 1; $i <= 25; $i++ ) {
			Events::record( 'ping', 'failed', 'Failed https://leak.example/page-' . $i, array( 'url' => 'https://leak.example/' ), 500 + $i );
		}
		$text = Diagnostics::text();
		$log  = explode( '== Log ==', $text )[1];
		$rows = array_values( array_filter( explode( "\n", $log ) ) );
		$this->assertCount( 20, $rows );
		$this->assertStringContainsString( ' ping 525 failed', $rows[0] );
		$this->assertStringContainsString( ' ping 506 failed', $rows[19] );
		$this->assertStringNotContainsString( 'leak.example', $text );
		$this->assertStringNotContainsString( 'http', $log );
		preg_match_all( '#https?://[^\s/]+#', $text, $hosts );
		$home = (array) wp_parse_url( home_url() ); // Diagnostics shows scheme and host, never the port.
		$this->assertSame( array( $home['scheme'] . '://' . $home['host'] ), array_values( array_unique( $hosts[0] ) ) );
	}

	public function test_missing_table(): void {
		global $wpdb;
		Status::update_state( array( 'table_error' => 'Cannot create https://x.example/ here' ) );
		$wpdb->query( 'DROP TABLE ' . Lifecycle::table() );
		Status::forget_counts();
		$text = Diagnostics::text();
		$this->assertStringContainsString( 'Table present: no', $text );
		$this->assertStringContainsString( 'Table error: Cannot create [address] here', $text );
		$this->assertStringNotContainsString( 'Tracked URLs', $text );
		Lifecycle::create_tables();
	}

	public function test_site_health_section(): void {
		$info = Diagnostics::site_health( array() );
		$this->assertSame( 'Performant Indexing Status', $info['performant-indexing-status']['label'] );
		$this->assertSame( 'off', $info['performant-indexing-status']['fields']['keep-data']['value'] );
	}

	public function test_local_status_counts_include_archive_rows(): void {
		global $wpdb;
		$wpdb->query( 'INSERT INTO ' . Lifecycle::table() . " (url_hash, url, object_type, object_subtype, object_id, modified, local_status) VALUES ('m', 'z', 'archive', 'month', 202612, '2020-01-01 00:00:00', 'noindex')" );
		Status::forget_counts();
		$this->assertStringContainsString( 'Local status: noindex 1', Diagnostics::text() );
	}
}

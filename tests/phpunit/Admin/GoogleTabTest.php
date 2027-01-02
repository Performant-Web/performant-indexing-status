<?php
/**
 * The Google tab: its three states, openssl missing, no key shown, the query budget, the capability (SPEC F7, F8).
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus\Tests\Admin;

use Performant\IndexingStatus\Admin\GoogleTab;
use Performant\IndexingStatus\Admin\Screen;
use Performant\IndexingStatus\Google\Credentials;
use Performant\IndexingStatus\Lifecycle;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- our own tables in tests.

/**
 * Covers Admin\GoogleTab.
 */
class GoogleTabTest extends WP_UnitTestCase {

	private const SECRET = 'SECRET-PRIVATE-KEY-BODY';

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		Lifecycle::create_tables();
		delete_option( Credentials::OPTION );
		delete_option( Credentials::PROPERTY_OPTION );
	}

	public function tear_down() {
		global $wpdb;
		Credentials::set_openssl_for_tests( null );
		delete_option( Credentials::OPTION );
		delete_option( Credentials::PROPERTY_OPTION );
		$wpdb->query( 'ROLLBACK' ); // DROP TABLE commits: undo this test's writes first, or they leak into later tests.
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Lifecycle::table() );
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Lifecycle::log_table() );
		delete_option( Lifecycle::VERSION_OPTION );
		unset( $_GET['tab'] );
		parent::tear_down();
	}

	private function html(): string {
		ob_start();
		( new GoogleTab() )->render();
		return (string) ob_get_clean();
	}

	private function save_key(): void {
		update_option( Credentials::OPTION, wp_json_encode( array( 'client_email' => 'lab@lab-project.iam.gserviceaccount.com', 'private_key' => self::SECRET ) ), false ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- short.
	}

	public function test_no_key_shows_steps_and_the_key_form(): void {
		$html = $this->html();
		$this->assertStringContainsString( '<ol class="perfindex-google-steps">', $html );
		$this->assertStringContainsString( '<textarea', $html );
		$this->assertStringContainsString( 'accept=".json,application/json"', $html );
	}

	public function test_steps_use_the_screen_names_and_permission_recorded_on_112(): void {
		$text  = html_entity_decode( wp_strip_all_tags( $this->html() ), ENT_QUOTES );
		$names = array( 'APIs & Services → Library', 'Google Search Console API', 'Enable', 'IAM & Admin → Service accounts', 'Create service account', 'Service account name', 'Create and continue', 'Keys', 'Add key → Create new key', 'JSON', 'Settings → Users and permissions → Add user', 'iam.disableServiceAccountKeyCreation' );
		foreach ( $names as $name ) {
			$this->assertStringContainsString( $name, $text );
		}
		$this->assertStringContainsString( 'choose the permission Full', $text );
		$this->assertStringNotContainsString( 'Restricted', $text );
	}

	public function test_without_openssl_there_is_no_box_and_no_upload(): void {
		Credentials::set_openssl_for_tests( false );
		$html = $this->html();
		$this->assertStringContainsString( 'PHP has no openssl extension', $html );
		$this->assertStringNotContainsString( '<textarea', $html );
		$this->assertStringNotContainsString( 'type="file"', $html );
	}

	public function test_key_saved_names_the_account_and_offers_retry(): void {
		$this->save_key();
		$html = $this->html();
		$this->assertStringContainsString( 'Key saved for lab@lab-project.iam.gserviceaccount.com.', $html );
		$this->assertStringContainsString( 'perfindex-google-retry', $html );
		$this->assertStringContainsString( 'perfindex-google-disconnect', $html );
		$this->assertStringNotContainsString( '<textarea', $html );
		$this->assertStringNotContainsString( self::SECRET, $html );
	}

	public function test_connected_shows_the_line_and_never_the_key(): void {
		$this->save_key();
		update_option( Credentials::PROPERTY_OPTION, 'sc-domain:example.org', false );
		$html = $this->html();
		$this->assertStringContainsString( 'Connected as lab@lab-project.iam.gserviceaccount.com to sc-domain:example.org', $html );
		$this->assertStringContainsString( 'Disconnect Google? The results already shown stay', $html );
		$this->assertStringNotContainsString( self::SECRET, $html );
	}

	public function test_query_budget_and_no_http_request(): void {
		$this->save_key();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_GET['tab'] = 'google';
		$count       = 0;
		$http        = 0;
		$counter     = static function ( $query ) use ( &$count ) {
			if ( str_contains( $query, 'perfindex_' ) ) {
				++$count;
			}
			return $query;
		};
		$blocker     = static function ( $pre ) use ( &$http ) {
			++$http;
			return $pre;
		};
		add_filter( 'query', $counter );
		add_filter( 'pre_http_request', $blocker );
		ob_start();
		Screen::render();
		$html = (string) ob_get_clean();
		remove_filter( 'query', $counter );
		remove_filter( 'pre_http_request', $blocker );
		$this->assertLessThanOrEqual( 8, $count );
		$this->assertSame( 0, $http );
		$this->assertStringContainsString( 'nav-tab nav-tab-active" href="' . esc_url( admin_url( 'tools.php?page=performant-indexing-status&tab=google' ) ) . '"', $html );
	}

	public function test_subscriber_is_refused(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		add_filter(
			'wp_die_handler',
			static function () {
				return static function ( $message, $title, $args ) {
					throw new \RuntimeException( (string) ( $args['response'] ?? 0 ) ); // phpcs:ignore WordPress.Security.EscapeOutput
				};
			}
		);
		$_GET['tab'] = 'google';
		$this->expectExceptionMessage( '403' );
		Screen::render();
	}
}

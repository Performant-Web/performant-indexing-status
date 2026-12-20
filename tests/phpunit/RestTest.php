<?php
/**
 * The check routes (SPEC §9, F8).
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus\Tests;

use Performant\IndexingStatus\Core\Jobs;
use Performant\IndexingStatus\Jobs\Drain;
use Performant\IndexingStatus\Lifecycle;
use Performant\IndexingStatus\Status;
use WP_REST_Request;
use WP_REST_Server;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- our own table in tests.

/**
 * Covers Rest and Core\Rest.
 */
class RestTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		Lifecycle::create_tables();
		delete_option( Status::STATE_OPTION );
		delete_option( Jobs::OPTION . 'inventory' );
		delete_option( Jobs::OPTION . 'local_check' );
		wp_clear_scheduled_hook( Drain::HOOK );
		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- core's global and hook.
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init', $wp_rest_server );
		// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down(): void {
		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- core's global.
		global $wp_rest_server;
		$wp_rest_server = null;
		// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals
		parent::tear_down();
	}

	/**
	 * Dispatch a request.
	 *
	 * @param string $method HTTP method.
	 * @param string $route  Route under the namespace.
	 */
	private function request( string $method, string $route ): \WP_REST_Response {
		return rest_do_request( new WP_REST_Request( $method, '/performant-indexing/v1' . $route ) );
	}

	public function test_check_starts_the_inventory_then_the_local_check(): void {
		$response = $this->request( 'POST', '/check' );
		$this->assertSame( 202, $response->get_status() );
		$this->assertSame( array( 'started' => true ), $response->get_data() );
		$this->assertTrue( Jobs::status( 'inventory' )['running'] );
		$this->assertSame( 'local_check', get_option( Jobs::OPTION . 'inventory' )['state']['then'] );
		$this->assertTrue( Status::state()['check_ran'] );
		$this->assertNotFalse( wp_next_scheduled( Drain::HOOK ) );
	}

	public function test_second_check_answers_409(): void {
		$this->request( 'POST', '/check' );
		$response = $this->request( 'POST', '/check' );
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'perfindex_busy', $response->get_data()['code'] );
	}

	public function test_cancel_stops_the_work_and_answers_200_when_idle(): void {
		$this->assertSame( array( 'cancelled' => false ), $this->request( 'POST', '/check/cancel' )->get_data() );
		$this->request( 'POST', '/check' );
		$response = $this->request( 'POST', '/check/cancel' );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'cancelled' => true ), $response->get_data() );
		$this->assertFalse( Jobs::run_batch( 'inventory' ) );
	}

	public function test_status_reports_progress_and_header(): void {
		$idle = $this->request( 'GET', '/status' );
		$this->assertSame( 200, $idle->get_status() );
		$this->assertNull( $idle->get_data()['running'] );
		$this->assertSame(
			array(
				'done'  => 0,
				'total' => 0,
			),
			$idle->get_data()['progress']
		);
		$this->request( 'POST', '/check' );
		$data = $this->request( 'GET', '/status' )->get_data();
		$this->assertSame( 'check', $data['running'] );
		$this->assertSame( 'inventory', $data['phase'] );
		$this->assertArrayHasKey( 'colour', $data['header'] );
	}

	/**
	 * The routes to try.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public function routes(): array {
		return array(
			'check'  => array( 'POST', '/check' ),
			'cancel' => array( 'POST', '/check/cancel' ),
			'status' => array( 'GET', '/status' ),
		);
	}

	/**
	 * Each route refuses other users.
	 *
	 * @dataProvider routes
	 * @param string $method HTTP method.
	 * @param string $route  Route.
	 */
	public function test_subscriber_gets_403_and_logged_out_gets_401( string $method, string $route ): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 403, $this->request( $method, $route )->get_status() );
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->request( $method, $route )->get_status() );
	}

	public function test_capability_filter_lets_an_editor_in(): void {
		add_filter(
			'perfindex_capability',
			static function () {
				return 'edit_posts';
			}
		);
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 202, $this->request( 'POST', '/check' )->get_status() );
	}

	public function test_missing_table_answers_500(): void {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Lifecycle::table() );
		delete_option( 'perfindex_db_version' );
		add_filter(
			'query',
			static function ( $sql ) {
				return 0 === stripos( ltrim( $sql ), 'CREATE TABLE' ) ? 'CREATE TABLE' : $sql;
			}
		);
		$response = $this->request( 'POST', '/check' );
		$this->assertSame( 500, $response->get_status() );
		$this->assertSame( 'perfindex_no_table', $response->get_data()['code'] );
		$this->assertFalse( Jobs::status( 'inventory' )['running'] );
	}
}

<?php
/**
 * The check routes (SPEC §9, F8).
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus\Tests;

use Performant\IndexingStatus\Core\Jobs;
use Performant\IndexingStatus\Google\Credentials;
use Performant\IndexingStatus\IndexNow\Key;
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
		delete_option( Key::SWITCH_OPTION );
		delete_option( Key::OPTION );
		delete_option( Credentials::OPTION );
		delete_option( Credentials::PROPERTY_OPTION );
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . Lifecycle::table() );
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
		unset( $GLOBALS['wp_rest_auth_cookie'] );
		// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals
		unset( $_SERVER['HTTP_X_WP_NONCE'] );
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
			'check'    => array( 'POST', '/check' ),
			'cancel'   => array( 'POST', '/check/cancel' ),
			'status'   => array( 'GET', '/status' ),
			'indexnow' => array( 'POST', '/indexnow' ),
			'ping'     => array( 'POST', '/urls/ping' ),
			'google'   => array( 'POST', '/check/google' ),
		);
	}

	/**
	 * Dispatch POST /indexnow with these body parameters.
	 *
	 * @param array<string, mixed> $params Body parameters.
	 */
	private function indexnow( array $params ): \WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/performant-indexing/v1/indexnow' );
		$request->set_body_params( $params );
		return rest_do_request( $request );
	}

	/**
	 * Count the HTTP requests made during the test; each one fails at once.
	 *
	 * @return \ArrayObject<int, int>
	 */
	private function spy_http(): \ArrayObject {
		$count = new \ArrayObject( array( 0 ) );
		add_filter(
			'pre_http_request',
			static function () use ( $count ) {
				$count[0]++;
				return new \WP_Error( 'spy', 'no requests in these tests' );
			}
		);
		return $count;
	}

	/**
	 * Insert a tracked row in the given IndexNow state.
	 *
	 * @param string $slug  Part of the row's URL.
	 * @param string $state indexnow_state value.
	 */
	private function insert_row( string $slug, string $state ): void {
		global $wpdb;
		$wpdb->insert(
			Lifecycle::table(),
			array(
				'url_hash'       => md5( $slug ),
				'url'            => home_url( "/$slug/" ),
				'modified'       => '2026-01-01 00:00:00',
				'indexnow_state' => $state,
			)
		);
	}

	public function test_switch_on_makes_a_key_stores_the_switch_and_schedules_the_drain(): void {
		$http     = $this->spy_http();
		$response = $this->indexnow( array( 'on' => true ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertNotNull( Key::get() );
		$this->assertSame(
			array(
				'on'           => true,
				'key_location' => Key::location(),
			),
			$response->get_data()
		);
		$this->assertSame( '1', get_option( Key::SWITCH_OPTION ) );
		global $wpdb;
		$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", Key::SWITCH_OPTION ) );
		$this->assertContains( $autoload, array( 'yes', 'on' ) );
		$this->assertNotFalse( wp_next_scheduled( Drain::HOOK ) );

		$key = Key::get();
		$this->indexnow( array( 'on' => true ) );
		$this->assertSame( $key, Key::get(), 'Switching on again keeps the key.' );
		$this->assertSame( 0, $http[0], 'Switching on makes no request.' );
	}

	public function test_switch_off_empties_the_queue_keeps_the_key_and_stops_serving_it(): void {
		$http = $this->spy_http();
		$this->indexnow( array( 'on' => true ) );
		$key = Key::get();
		$this->insert_row( 'queued-a', 'queued' );
		$this->insert_row( 'queued-b', 'queued' );
		$this->insert_row( 'waiting', 'waiting' );
		$this->insert_row( 'sent', 'sent' );
		Status::update_state( array( 'indexnow_403' => home_url( "/$key.txt" ) ) );

		$response = $this->indexnow( array( 'on' => false ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertFalse( $response->get_data()['on'] );
		global $wpdb;
		$this->assertSame(
			array( 'none', 'none', 'none', 'sent' ),
			$wpdb->get_col( 'SELECT indexnow_state FROM ' . Lifecycle::table() . ' ORDER BY id' )
		);
		$this->assertNull( Status::state()['indexnow_403'] );
		$this->assertSame( $key, Key::get(), 'Switching off keeps the key.' );
		$host = (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST );
		$this->assertFalse( Key::matches( $host, "/$key.txt" ), 'The key file stops being served.' );
		$this->assertFalse( wp_next_scheduled( Drain::HOOK ), 'Without a Check now the drain goes.' );
		$this->assertSame( 0, $http[0], 'Switching off makes no request.' );

		$this->indexnow( array( 'on' => true ) );
		$this->assertTrue( Key::matches( $host, "/$key.txt" ), 'Switching on again serves the same key.' );
	}

	public function test_new_key_replaces_the_key_and_the_old_address_stops_matching(): void {
		$this->indexnow( array( 'on' => true ) );
		$old      = Key::get();
		$response = $this->indexnow( array( 'new_key' => true ) );
		$new      = Key::get();

		$this->assertNotSame( $old, $new );
		$this->assertSame( Key::location(), $response->get_data()['key_location'] );
		$this->assertStringContainsString( (string) $new, (string) $response->get_data()['key_location'] );
		$host = (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST );
		$this->assertFalse( Key::matches( $host, "/$old.txt" ) );
		$this->assertTrue( Key::matches( $host, "/$new.txt" ) );
	}

	public function test_new_key_is_allowed_while_switched_off(): void {
		$this->indexnow( array( 'on' => true ) );
		$this->indexnow( array( 'on' => false ) );
		$old      = Key::get();
		$response = $this->indexnow( array( 'new_key' => true ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertFalse( $response->get_data()['on'] );
		$this->assertNotSame( $old, Key::get() );
	}

	/**
	 * Insert rows with an IndexNow state.
	 *
	 * @param string[] $states One state per row.
	 * @return int[] Row ids.
	 */
	private function rows( array $states ): array {
		global $wpdb;
		$ids = array();
		foreach ( $states as $i => $state ) {
			$url = home_url( "/ping-$i/" );
			$wpdb->insert(
				Lifecycle::table(),
				array(
					'url_hash'       => md5( $url ),
					'url'            => $url,
					'object_type'    => 'post',
					'object_subtype' => 'post',
					'object_id'      => 100 + $i,
					'modified'       => '2020-01-01 00:00:00',
					'indexnow_state' => $state,
				)
			);
			$ids[] = (int) $wpdb->insert_id;
		}
		return $ids;
	}

	/**
	 * Dispatch POST /urls/ping.
	 *
	 * @param array<string, mixed> $params Body parameters.
	 */
	private function ping( array $params ): \WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/performant-indexing/v1/urls/ping' );
		$request->set_body_params( $params );
		return rest_do_request( $request );
	}

	private function state( int $id ): string {
		global $wpdb;
		return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT indexnow_state FROM ' . Lifecycle::table() . ' WHERE id = %d', $id ) );
	}

	public function test_ping_answers_409_while_indexnow_is_off(): void {
		$response = $this->ping( array( 'ids' => array( 1 ) ) );
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'perfindex_indexnow_off', $response->get_data()['code'] );
	}

	public function test_ping_queues_only_tracked_rows(): void {
		update_option( Key::SWITCH_OPTION, '1' );
		list( $a, $b, $gone ) = $this->rows( array( 'none', 'sent', 'none' ) );
		global $wpdb;
		$wpdb->update( Lifecycle::table(), array( 'gone' => 1 ), array( 'id' => $gone ) );
		$response = $this->ping( array( 'ids' => array( $a, $b, $gone, 999999 ) ) );
		$this->assertSame( 202, $response->get_status() );
		$this->assertSame( array( 'queued' => 2 ), $response->get_data() );
		$this->assertSame( array( 'queued', 'queued', 'none' ), array( $this->state( $a ), $this->state( $b ), $this->state( $gone ) ) );
	}

	public function test_ping_failed_queues_exactly_the_failed_rows(): void {
		update_option( Key::SWITCH_OPTION, '1' );
		list( $failed, $sent, $none ) = $this->rows( array( 'failed', 'sent', 'none' ) );

		$response = $this->ping( array( 'failed' => true ) );
		$this->assertSame( 202, $response->get_status() );
		$this->assertSame( 1, $response->get_data()['queued'] );
		$this->assertSame( array( 'queued', 'sent', 'none' ), array( $this->state( $failed ), $this->state( $sent ), $this->state( $none ) ) );
	}

	public function test_ping_needs_ids_and_at_most_500(): void {
		update_option( Key::SWITCH_OPTION, '1' );
		$this->assertSame( 400, $this->ping( array() )->get_status() );
		$this->assertSame( 400, $this->ping( array( 'ids' => array() ) )->get_status() );
		$this->assertSame( 202, $this->ping( array( 'ids' => range( 1, 500 ) ) )->get_status() );
		$this->assertSame( 400, $this->ping( array( 'ids' => range( 1, 501 ) ) )->get_status() );
	}

	public function test_empty_body_answers_400(): void {
		$response = $this->indexnow( array() );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'perfindex_nothing_to_change', $response->get_data()['code'] );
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

	/**
	 * Run the cookie check a browser request gets before the route. rest_do_request() skips it, so the tests call core's filter.
	 *
	 * @param string|null $nonce The wp_rest nonce to send, or null to send none.
	 * @return mixed Core's result for rest_authentication_errors.
	 */
	private function as_cookie_request( ?string $nonce ) {
		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- core's global and hook.
		// Core's filter reads this global, not a login cookie in $_COOKIE, so the helper sets the flag the filter checks.
		$GLOBALS['wp_rest_auth_cookie'] = true;
		unset( $_REQUEST['_wpnonce'] );
		if ( null === $nonce ) {
			unset( $_SERVER['HTTP_X_WP_NONCE'] );
		} else {
			$_SERVER['HTTP_X_WP_NONCE'] = $nonce;
		}
		// A valid nonce makes core send a refreshed X-WP-Nonce header, which PHPUnit cannot send after its output.
		global $wp_rest_server;
		$server         = $wp_rest_server;
		$wp_rest_server = new class() extends WP_REST_Server {
			public function send_header( $key, $value ) {
				unset( $key, $value ); // Records nothing: the header cannot be sent under PHPUnit.
			}
		};
		try {
			return apply_filters( 'rest_authentication_errors', null );
		} finally {
			$wp_rest_server = $server; // The routes live on the original server.
		}
		// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals
	}

	public function test_cookie_request_without_a_nonce_answers_401_and_starts_nothing(): void {
		$this->as_cookie_request( null );
		$this->assertSame( 0, get_current_user_id(), 'Core logs the cookie user out when no REST nonce is sent.' );
		$this->assertSame( 401, $this->request( 'POST', '/check' )->get_status() );
		$this->assertFalse( Jobs::status( 'inventory' )['running'] );
	}

	public function test_cookie_request_with_a_valid_nonce_answers_202(): void {
		$admin = get_current_user_id();

		$result = $this->as_cookie_request( wp_create_nonce( 'wp_rest' ) );
		$this->assertTrue( $result, 'Core accepts a valid REST nonce; a bad one returns an error.' );
		$this->assertSame( $admin, get_current_user_id(), 'A valid nonce keeps the cookie user.' );
		$this->assertSame( 202, $this->request( 'POST', '/check' )->get_status() );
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

	/**
	 * Store a key file's client_email and a chosen property, as F7 leaves them. Starting a check makes no request.
	 *
	 * @param bool $with_property Whether the owner has picked a property.
	 */
	private function connect_google( bool $with_property = true ): void {
		$res = openssl_pkey_new( array( 'private_key_bits' => 2048 ) );
		$pem = '';
		openssl_pkey_export( $res, $pem );
		update_option(
			Credentials::OPTION,
			(string) wp_json_encode(
				array(
					'client_email' => 'svc@p.iam.gserviceaccount.com',
					'private_key'  => $pem,
				)
			),
			false
		);
		if ( $with_property ) {
			update_option( Credentials::PROPERTY_OPTION, 'sc-domain:example.org', false );
		}
	}

	/**
	 * Dispatch a POST with body parameters.
	 *
	 * @param string               $route  Route under the namespace.
	 * @param array<string, mixed> $params Body parameters.
	 */
	private function post_with( string $route, array $params ): \WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/performant-indexing/v1' . $route );
		$request->set_body_params( $params );
		return rest_do_request( $request );
	}

	public function test_check_google_starts_and_status_reports_google(): void {
		$this->connect_google();
		$response = $this->request( 'POST', '/check/google' );
		$this->assertSame( 202, $response->get_status() );
		$this->assertSame( array( 'started' => true ), $response->get_data() );
		$status = $this->request( 'GET', '/status' )->get_data();
		$this->assertSame( 'google', $status['running'] );
		$this->assertSame( 'google', $status['phase'] );
	}

	public function test_a_second_google_check_or_a_local_check_answers_409_busy(): void {
		$this->connect_google();
		$this->request( 'POST', '/check/google' );
		$again = $this->request( 'POST', '/check/google' );
		$this->assertSame( 409, $again->get_status() );
		$this->assertSame( 'perfindex_busy', $again->get_data()['code'] );
		$local = $this->request( 'POST', '/check' );
		$this->assertSame( 409, $local->get_status() );
		$this->assertSame( 'perfindex_busy', $local->get_data()['code'] );
	}

	public function test_google_check_without_a_key_or_a_property_answers_409_and_makes_no_request(): void {
		$http   = $this->spy_http();
		$no_key = $this->request( 'POST', '/check/google' );
		$this->assertSame( 409, $no_key->get_status() );
		$this->assertSame( 'perfindex_not_connected', $no_key->get_data()['code'] );
		$this->connect_google( false );
		$no_property = $this->request( 'POST', '/check/google' );
		$this->assertSame( 409, $no_property->get_status() );
		$this->assertSame( 'perfindex_not_connected', $no_property->get_data()['code'] );
		$this->assertSame( 0, $http[0] );
	}

	public function test_urls_inspect_inspects_only_that_row(): void {
		global $wpdb;
		$this->connect_google();
		$this->insert_row( 'other', 'new' );
		$this->insert_row( 'tracked', 'new' );
		$id       = (int) $wpdb->insert_id;
		$response = $this->post_with( '/urls/inspect', array( 'id' => $id ) );
		$this->assertSame( 202, $response->get_status() );
		$this->assertSame( array( 'started' => true ), $response->get_data() );
		$this->assertSame( array( $id ), get_option( Jobs::OPTION . 'inspect' )['state']['ids'] );
		$this->assertSame( 'google', $this->request( 'GET', '/status' )->get_data()['running'] );
	}

	public function test_urls_inspect_answers_404_for_an_unknown_or_gone_row(): void {
		global $wpdb;
		$this->connect_google();
		$unknown = $this->post_with( '/urls/inspect', array( 'id' => 999999 ) );
		$this->assertSame( 404, $unknown->get_status() );
		$this->assertSame( 'perfindex_no_row', $unknown->get_data()['code'] );
		$this->insert_row( 'gone', 'new' );
		$id = (int) $wpdb->insert_id;
		$wpdb->update( Lifecycle::table(), array( 'gone' => 1 ), array( 'id' => $id ) );
		$gone = $this->post_with( '/urls/inspect', array( 'id' => $id ) );
		$this->assertSame( 404, $gone->get_status() );
		$this->assertSame( 'perfindex_no_row', $gone->get_data()['code'] );
	}

	/**
	 * WordPress checks the id before the capability, so the access test sends a valid one.
	 */
	public function test_urls_inspect_is_403_for_a_subscriber_and_401_logged_out(): void {
		global $wpdb;
		$this->insert_row( 'access', 'new' );
		$id = (int) $wpdb->insert_id;
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 403, $this->post_with( '/urls/inspect', array( 'id' => $id ) )->get_status() );
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->post_with( '/urls/inspect', array( 'id' => $id ) )->get_status() );
	}

	public function test_urls_inspect_needs_an_id_of_at_least_one(): void {
		$this->connect_google();
		$this->assertSame( 400, $this->post_with( '/urls/inspect', array() )->get_status() );
		$this->assertSame( 400, $this->post_with( '/urls/inspect', array( 'id' => 0 ) )->get_status() );
	}

	public function test_settings_stores_keep_data_without_autoload(): void {
		$request = new WP_REST_Request( 'POST', '/performant-indexing/v1/settings' );
		$request->set_body_params( array( 'keep_data' => true ) );
		$response = rest_do_request( $request );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( true, $response->get_data()['keep_data'] );
		$this->assertSame( '1', get_option( 'perfindex_keep_data' ) );
		global $wpdb;
		$this->assertSame( 'off', $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", 'perfindex_keep_data' ) ) ); // phpcs:ignore WordPress.DB
		$request = new WP_REST_Request( 'POST', '/performant-indexing/v1/settings' );
		$request->set_body_params( array( 'keep_data' => false ) );
		$this->assertFalse( rest_do_request( $request )->get_data()['keep_data'] );
		$this->assertSame( '0', get_option( 'perfindex_keep_data' ) );
	}

	public function test_diagnostics_route_returns_the_block(): void {
		$response = $this->request( 'GET', '/diagnostics' );
		$this->assertSame( 200, $response->get_status() );
		$this->assertStringContainsString( '== Plugin ==', $response->get_data()['text'] );
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->request( 'GET', '/diagnostics' )->get_status() );
	}

	public function test_settings_needs_keep_data_and_a_capability(): void {
		$send = static function (): int {
			$request = new WP_REST_Request( 'POST', '/performant-indexing/v1/settings' );
			$request->set_body_params( array( 'keep_data' => true ) );
			return rest_do_request( $request )->get_status();
		};
		$this->assertSame( 400, $this->request( 'POST', '/settings' )->get_status() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 403, $send() );
		wp_set_current_user( 0 );
		$this->assertSame( 401, $send() );
	}

	private function save_patterns( string $text ): \WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/performant-indexing/v1/settings' );
		$request->set_body_params( array( 'skip_patterns' => $text ) );
		return rest_do_request( $request );
	}

	public function test_settings_saves_skip_patterns_alone_without_a_request(): void {
		delete_option( 'perfindex_skip_patterns' );
		$calls = 0;
		add_filter(
			'pre_http_request',
			static function ( $pre ) use ( &$calls ) {
				++$calls;
				return $pre;
			}
		);
		$response = $this->save_patterns( "# note\n/cart/\n" );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( "# note\n/cart/\n", $response->get_data()['skip_patterns'] );
		$this->assertSame( 'Saved. The next Check now applies this.', $response->get_data()['message'] );
		$this->assertSame( 0, $calls );
	}

	public function test_settings_refuses_a_bad_pattern_with_its_line(): void {
		update_option( 'perfindex_skip_patterns', '/old/', false );
		$response = $this->save_patterns( "/ok/\ncart" );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'perfindex_bad_pattern', $response->get_data()['code'] );
		$this->assertSame( 2, $response->get_data()['data']['line'] );
		$this->assertSame( '/old/', get_option( 'perfindex_skip_patterns' ) );
	}

	public function test_settings_skip_patterns_need_a_capability(): void {
		update_option( 'perfindex_skip_patterns', '/old/', false );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 403, $this->save_patterns( '/new/' )->get_status() );
		$this->assertSame( '/old/', get_option( 'perfindex_skip_patterns' ) );
	}

	/**
	 * Dispatch a POST with body parameters.
	 *
	 * @param string              $route  Route under the namespace.
	 * @param array<string,mixed> $params Body parameters.
	 */
	private function hostile( string $route, array $params ): \WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/performant-indexing/v1' . $route );
		$request->set_body_params( $params );
		return rest_do_request( $request );
	}

	/**
	 * A hostile answer is a 400 in C4's shape, and the markup is not echoed back as markup (#197).
	 *
	 * @param \WP_REST_Response $response The answer.
	 */
	private function assert_refused( \WP_REST_Response $response ): void {
		$this->assertSame( 400, $response->get_status() );
		$data = $response->get_data();
		$this->assertArrayHasKey( 'code', $data );
		$this->assertArrayHasKey( 'message', $data );
	}

	public function test_hostile_inspect_id_is_refused(): void {
		$this->assert_refused( $this->hostile( '/urls/inspect', array( 'id' => '<script>alert(1)</script>' ) ) );
		$this->assert_refused( $this->hostile( '/urls/inspect', array( 'id' => '1 OR 1=1' ) ) );
	}

	public function test_hostile_ping_ids_are_refused(): void {
		update_option( Key::SWITCH_OPTION, '1' );
		$this->assert_refused( $this->hostile( '/urls/ping', array( 'ids' => array( 1, '<img src=x onerror=1>' ) ) ) );
		$this->assert_refused( $this->hostile( '/urls/ping', array( 'ids' => '<b>' ) ) );
		// A boolean argument is sanitised to a boolean: the markup is never kept (here: no failed rows, so nothing queued).
		$this->assertSame( array( 'queued' => 0 ), $this->hostile( '/urls/ping', array( 'failed' => '<b>' ) )->get_data() );
	}

	public function test_hostile_indexnow_switch_is_sanitised_to_a_boolean(): void {
		// Sanitised to a boolean: the answer holds only booleans and the key's address, and the option only '0' or '1'.
		$answer = $this->hostile( '/indexnow', array( 'on' => '<script>' ) )->get_data();
		$this->assertTrue( $answer['on'] );
		$this->assertSame( '1', get_option( Key::SWITCH_OPTION ) );
		$this->assertStringNotContainsString( '<', (string) wp_json_encode( $this->hostile( '/indexnow', array( 'new_key' => '<script>' ) )->get_data() ) );
	}

	public function test_hostile_keep_data_is_stored_only_as_a_boolean(): void {
		update_option( Status::KEEP_OPTION, '0', false );
		// rest_sanitize_boolean( '<script>' ) is true (a non-empty string that is not "false" or "0"), so '1' is stored.
		$this->assertSame( 200, $this->hostile( '/settings', array( 'keep_data' => '<script>' ) )->get_status() );
		$this->assertSame( '1', get_option( Status::KEEP_OPTION ) );
	}

	public function test_skip_patterns_with_markup_are_refused_or_kept_only_as_text(): void {
		delete_option( 'perfindex_skip_patterns' );
		$this->assert_refused( $this->hostile( '/settings', array( 'skip_patterns' => '<script>alert(1)</script>' ) ) );
		$this->assertFalse( get_option( 'perfindex_skip_patterns' ) );
		// A line that starts with / is a legal pattern: it is stored as text and printed escaped.
		$this->assertSame( 200, $this->hostile( '/settings', array( 'skip_patterns' => '/<script>alert(1)</script>' ) )->get_status() );
		ob_start();
		\Performant\IndexingStatus\Admin\Screen::render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( '&lt;script&gt;alert(1)&lt;/script&gt;', $html );
		$this->assertStringNotContainsString( '<script>alert(1)', $html );
	}

	public function test_hostile_google_key_is_refused_and_stores_nothing(): void {
		$this->assert_refused( $this->hostile( '/google/key', array( 'key' => '<script>alert(1)</script>' ) ) );
		$this->assertFalse( Credentials::has_key() );
	}
}

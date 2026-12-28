<?php
/**
 * The Google routes (SPEC §9, F7, F8).
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus\Tests;

use Performant\IndexingStatus\Google\Credentials;
use Performant\IndexingStatus\Google\Token;
use WP_REST_Request;
use WP_REST_Server;
use WP_UnitTestCase;

/**
 * Covers the four Google routes in Rest.
 */
class RestGoogleTest extends WP_UnitTestCase {

	/**
	 * Requests Google was asked.
	 *
	 * @var string[]
	 */
	private array $asked = array();

	/**
	 * How Google answers: token status code, and the list response.
	 *
	 * @var array{token:int,list:array<string,mixed>}
	 */
	private array $google;

	/**
	 * The test key's PEM.
	 *
	 * @var string
	 */
	private string $pem = '';

	public function set_up(): void {
		parent::set_up();
		Credentials::disconnect();
		$this->asked  = array();
		$this->google = array(
			'token' => 200,
			'list'  => $this->listing( array( 'sc-domain:' . wp_parse_url( home_url(), PHP_URL_HOST ) ) ),
		);
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) {
				$this->asked[] = $url;
				if ( Token::TOKEN_URI === $url ) {
					return array(
						'response' => array( 'code' => $this->google['token'] ),
						'body'     => wp_json_encode( array( 'access_token' => 'secret-token' ) ),
					);
				}
				return $this->google['list'];
			},
			10,
			3
		);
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
	 * A Search Console list answer.
	 *
	 * @param string[] $sites Property strings.
	 * @return array<string,mixed>
	 */
	private function listing( array $sites ): array {
		return array(
			'response' => array( 'code' => 200 ),
			'body'     => wp_json_encode(
				array(
					'siteEntry' => array_map(
						static function ( $s ) {
							return array( 'siteUrl' => $s );
						},
						$sites
					),
				)
			),
		);
	}

	/**
	 * A service-account key file's text.
	 *
	 * @param string $token_uri The token_uri field.
	 */
	private function key_json( string $token_uri = Token::TOKEN_URI ): string {
		$res = openssl_pkey_new( array( 'private_key_bits' => 2048 ) );
		openssl_pkey_export( $res, $this->pem );
		return (string) wp_json_encode(
			array(
				'type'         => 'service_account',
				'client_email' => 'svc@p.iam.gserviceaccount.com',
				'private_key'  => $this->pem,
				'token_uri'    => $token_uri,
				'project_id'   => 'secret-project',
			)
		);
	}

	/**
	 * Dispatch a request.
	 *
	 * @param string               $method HTTP method.
	 * @param string               $route  Route under the namespace.
	 * @param array<string,string> $params Body parameters.
	 */
	private function request( string $method, string $route, array $params = array() ): \WP_REST_Response {
		$request = new WP_REST_Request( $method, '/performant-indexing/v1' . $route );
		$request->set_body_params( $params );
		return rest_do_request( $request );
	}

	private function store_key(): void {
		$this->assertSame( 200, $this->request( 'POST', '/google/key', array( 'key' => $this->key_json() ) )->get_status() );
		$this->asked = array();
	}

	public function test_valid_key_with_a_matching_property_connects(): void {
		$response = $this->request( 'POST', '/google/key', array( 'key' => $this->key_json() ) );
		$data     = $response->get_data();
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'connected', $data['state'] );
		$this->assertSame( 'svc@p.iam.gserviceaccount.com', $data['client_email'] );
		$this->assertStringStartsWith( 'sc-domain:', $data['property'] );
		$this->assertStringNotContainsString( 'secret-project', wp_json_encode( $data ) );
	}

	public function test_foreign_token_uri_is_400_with_no_request(): void {
		$response = $this->request( 'POST', '/google/key', array( 'key' => $this->key_json( 'https://evil.example/token' ) ) );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'perfindex_key_invalid', $response->get_data()['code'] );
		$this->assertSame( array(), $this->asked );
		$this->assertFalse( Credentials::has_key() );
	}

	public function test_refused_token_is_400_and_stores_nothing(): void {
		$this->google['token'] = 401;
		$response              = $this->request( 'POST', '/google/key', array( 'key' => $this->key_json() ) );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'perfindex_google_refused', $response->get_data()['code'] );
		$this->assertFalse( Credentials::has_key() );
	}

	public function test_no_matching_property_keeps_the_key(): void {
		$this->google['list'] = $this->listing( array( 'sc-domain:other.test' ) );
		$response             = $this->request( 'POST', '/google/key', array( 'key' => $this->key_json() ) );
		$data                 = $response->get_data();
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'key_saved', $data['state'] );
		$this->assertStringContainsString( "can't see", $data['message'] );
		$this->assertTrue( Credentials::has_key() );
	}

	public function test_properties_without_a_key_is_409(): void {
		$response = $this->request( 'GET', '/google/properties' );
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'perfindex_no_key', $response->get_data()['code'] );
		$this->assertSame( array(), $this->asked );
	}

	public function test_properties_failure_is_502_with_the_message(): void {
		$this->store_key();
		$this->google['list'] = array(
			'response' => array( 'code' => 403 ),
			'body'     => wp_json_encode( array( 'error' => array( 'errors' => array( array( 'reason' => 'accessNotConfigured' ) ) ) ) ),
		);
		$response             = $this->request( 'GET', '/google/properties' );
		$this->assertSame( 502, $response->get_status() );
		$this->assertStringContainsString( 'not switched on', $response->get_data()['message'] );
	}

	public function test_property_choice(): void {
		$this->google['list'] = $this->listing( array( 'https://example.org/', 'https://example.org/b/' ) );
		add_filter(
			'home_url',
			static function () {
				return 'https://example.org/b/';
			}
		);
		$this->store_key();
		$bad = $this->request( 'POST', '/google/property', array( 'siteUrl' => 'https://nope.test/' ) );
		$this->assertSame( 400, $bad->get_status() );
		$ok = $this->request( 'POST', '/google/property', array( 'siteUrl' => 'https://example.org/' ) );
		$this->assertSame( 200, $ok->get_status() );
		$this->assertSame( 'connected', $ok->get_data()['state'] );
		$this->assertSame( 'https://example.org/', $ok->get_data()['property'] );
	}

	public function test_hostile_site_url_is_refused_and_stores_nothing(): void {
		$this->store_key();
		$bad = $this->request( 'POST', '/google/property', array( 'siteUrl' => 'https://example.org/"><img src=x onerror=1>' ) );
		$this->assertSame( 400, $bad->get_status() );
		$this->assertArrayHasKey( 'code', $bad->get_data() );
		$this->assertArrayHasKey( 'message', $bad->get_data() );
		$this->assertSame( 'sc-domain:example.org', \Performant\IndexingStatus\Google\Property::get() );
	}

	public function test_property_without_a_key_is_409(): void {
		$this->assertSame( 409, $this->request( 'POST', '/google/property', array( 'siteUrl' => 'x' ) )->get_status() );
	}

	public function test_disconnect_removes_everything(): void {
		$this->store_key();
		$response = $this->request( 'DELETE', '/google/key' );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'state' => 'none' ), $response->get_data() );
		$this->assertFalse( get_option( Credentials::OPTION ) );
		$this->assertFalse( get_option( Credentials::PROPERTY_OPTION ) );
		$this->assertFalse( get_transient( Token::TRANSIENT ) );
		$this->assertSame( 409, $this->request( 'GET', '/google/properties' )->get_status() );
		$this->assertSame( array(), $this->asked );
	}

	public function test_access_is_401_logged_out_and_403_for_a_subscriber(): void {
		$calls = array(
			array( 'POST', '/google/key' ),
			array( 'GET', '/google/properties' ),
			array( 'POST', '/google/property' ),
			array( 'DELETE', '/google/key' ),
		);
		$body  = array(
			'key'     => 'x',
			'siteUrl' => 'x',
		);
		wp_set_current_user( 0 );
		foreach ( $calls as $call ) {
			$this->assertSame( 401, $this->request( $call[0], $call[1], $body )->get_status() );
		}
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		foreach ( $calls as $call ) {
			$this->assertSame( 403, $this->request( $call[0], $call[1], $body )->get_status() );
		}
	}

	public function test_no_response_carries_the_key_or_token(): void {
		$bodies   = array();
		$bodies[] = $this->request( 'POST', '/google/key', array( 'key' => $this->key_json() ) )->get_data();
		$bodies[] = $this->request( 'GET', '/google/properties' )->get_data();
		$bodies[] = $this->request( 'DELETE', '/google/key' )->get_data();
		$all      = wp_json_encode( $bodies );
		$this->assertStringNotContainsString( 'secret-token', $all );
		$this->assertStringNotContainsString( 'PRIVATE KEY', $all );
		$body = trim( preg_replace( '/-----[A-Z ]+-----/', '', $this->pem ) );
		$this->assertStringNotContainsString( substr( str_replace( "\n", '', $body ), 0, 40 ), $all );
	}
}

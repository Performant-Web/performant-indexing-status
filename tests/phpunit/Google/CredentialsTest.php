<?php
/**
 * Google\Credentials: checking, storing and removing the key (SPEC F7).
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus\Tests\Google;

use Performant\IndexingStatus\Google\Credentials;
use Performant\IndexingStatus\Google\Token;
use WP_UnitTestCase;

/**
 * Covers Google\Credentials.
 */
class CredentialsTest extends WP_UnitTestCase {

	/**
	 * Requests made.
	 *
	 * @var int
	 */
	private int $requests = 0;

	/**
	 * Fake response.
	 *
	 * @var mixed
	 */
	private $answer;

	/**
	 * A fake HTTP response.
	 *
	 * @param int    $code HTTP status.
	 * @param string $body Body.
	 * @return array<string,mixed>
	 */
	private static function reply( int $code, string $body ): array {
		return array(
			'response' => array( 'code' => $code ),
			'body'     => $body,
		);
	}

	public function set_up() {
		parent::set_up();
		Credentials::disconnect();
		Credentials::$openssl_override = null;
		$this->requests                = 0;
		$this->answer                  = self::reply( 200, '{"access_token":"tok-1"}' );
		add_filter(
			'pre_http_request',
			function () {
				++$this->requests;
				return $this->answer;
			}
		);
	}

	public function tear_down() {
		Credentials::$openssl_override = null;
		parent::tear_down();
	}

	private function file( array $override = array() ): string {
		list( $creds ) = TokenTest::make_key();
		return (string) wp_json_encode(
			array_merge(
				array(
					'type'         => 'service_account',
					'client_email' => $creds['client_email'],
					'private_key'  => $creds['private_key'],
					'token_uri'    => 'https://oauth2.googleapis.com/token',
					'project_id'   => 'p',
				),
				$override
			)
		);
	}

	public function test_refusals(): void {
		$not = "This isn't a Google service-account key. Create a key of type JSON for the service account in Google Cloud and upload that file.";
		$this->assertSame( "This file is larger than 16 KB, so it isn't a Google service-account key.", Credentials::parse( str_repeat( 'a', 16385 ) )->get_error_message() );
		foreach ( array( 'nope', '[]', $this->file( array( 'type' => 'user' ) ), $this->file( array( 'client_email' => '' ) ), $this->file( array( 'private_key' => 'junk' ) ) ) as $bad ) {
			$err = Credentials::parse( $bad );
			$this->assertSame( $not, $err->get_error_message() );
			$this->assertSame( 400, $err->get_error_data()['status'] );
		}
		$err = Credentials::connect( $this->file( array( 'token_uri' => 'https://evil.example/token' ) ) );
		$this->assertStringContainsString( 'https://evil.example/token', $err->get_error_message() );
		$this->assertStringContainsString( 'Only https://oauth2.googleapis.com/token is used.', $err->get_error_message() );
		$this->assertSame( 0, $this->requests );
		$this->assertFalse( Credentials::has_key() );
	}

	public function test_no_openssl(): void {
		Credentials::$openssl_override = false;
		$this->assertSame( 'perfindex_no_openssl', Credentials::connect( $this->file() )->get_error_code() );
		$this->assertSame( 0, $this->requests );
	}

	public function test_refused_token_stores_nothing_and_leaks_nothing(): void {
		$json         = $this->file();
		$this->answer = self::reply( 401, '{}' );
		$err          = Credentials::connect( $json );
		$this->assertSame( 'perfindex_google_refused', $err->get_error_code() );
		$this->assertFalse( get_option( Credentials::OPTION ) );
		$pem = trim( str_replace( array( '-----BEGIN PRIVATE KEY-----', '-----END PRIVATE KEY-----' ), '', json_decode( $json, true )['private_key'] ) );
		$this->assertStringNotContainsString( substr( $pem, 0, 40 ), $err->get_error_message() );
		$this->assertFalse( get_transient( Token::TRANSIENT ) );
	}

	public function test_connect_stores_and_disconnect_removes(): void {
		update_option( Credentials::PROPERTY_OPTION, 'sc-domain:example.com' );
		$result = Credentials::connect( $this->file() );
		$this->assertSame( array( 'client_email' => 'svc@example.iam.gserviceaccount.com' ), $result );
		$stored = json_decode( get_option( Credentials::OPTION ), true );
		$this->assertSame( array( 'client_email', 'private_key' ), array_keys( $stored ) );
		global $wpdb;
		$query    = $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", Credentials::OPTION );
		$autoload = $wpdb->get_var( $query ); // phpcs:ignore WordPress.DB -- test reads autoload.
		$this->assertContains( $autoload, array( 'no', 'off' ) );
		$this->assertFalse( get_option( Credentials::PROPERTY_OPTION ) );
		$this->assertSame( 'tok-1', get_transient( Token::TRANSIENT ) );
		$this->assertSame( 'svc@example.iam.gserviceaccount.com', Credentials::email() );

		Credentials::disconnect();
		$this->assertFalse( get_option( Credentials::OPTION ) );
		$this->assertFalse( get_transient( Token::TRANSIENT ) );
		$this->assertFalse( Credentials::has_key() );
	}
}

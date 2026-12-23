<?php
/**
 * Google\Token: signing, requesting, caching (SPEC F7).
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus\Tests\Google;

use Performant\IndexingStatus\Google\Credentials;
use Performant\IndexingStatus\Google\Token;
use WP_UnitTestCase;

/**
 * Covers Google\Token.
 */
class TokenTest extends WP_UnitTestCase {

	/**
	 * Requested URLs.
	 *
	 * @var string[]
	 */
	private array $requests = array();

	/**
	 * Fake response for the next request.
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
		$this->requests = array();
		$this->answer   = self::reply( 200, '{"access_token":"tok-1"}' );
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) {
				unset( $pre, $args );
				$this->requests[] = $url;
				return $this->answer;
			},
			10,
			3
		);
	}

	/**
	 * A fresh key pair made for the test.
	 *
	 * @return array{0:array<string,string>,1:string} Credentials and public PEM.
	 */
	public static function make_key(): array {
		$res = openssl_pkey_new( array( 'private_key_bits' => 2048 ) );
		openssl_pkey_export( $res, $private );
		$public = openssl_pkey_get_details( $res )['key'];
		return array(
			array(
				'client_email' => 'svc@example.iam.gserviceaccount.com',
				'private_key'  => $private,
			),
			$public,
		);
	}

	private static function decode( string $part ): array {
		return json_decode( base64_decode( strtr( $part, '-_', '+/' ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
	}

	public function test_sign_verifies_with_public_key_and_is_deterministic(): void {
		list( $creds, $public ) = self::make_key();
		$jwt                    = Token::sign( $creds, 1000 );
		$this->assertSame( $jwt, Token::sign( $creds, 1000 ) );
		list( $h, $c, $s ) = explode( '.', $jwt );
		$sig               = base64_decode( strtr( $s, '-_', '+/' ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		$this->assertSame( 1, openssl_verify( $h . '.' . $c, $sig, $public, OPENSSL_ALGO_SHA256 ) );
		$this->assertSame( 'RS256', self::decode( $h )['alg'] );
		$this->assertSame( 'JWT', self::decode( $h )['typ'] );
		$this->assertSame(
			array(
				'iss'   => 'svc@example.iam.gserviceaccount.com',
				'scope' => 'https://www.googleapis.com/auth/webmasters.readonly',
				'aud'   => 'https://oauth2.googleapis.com/token',
				'iat'   => 1000,
				'exp'   => 4600,
			),
			self::decode( $c )
		);
	}

	public function test_get_requests_once_and_caches(): void {
		list( $creds ) = self::make_key();
		update_option( Credentials::OPTION, wp_json_encode( $creds ), false );
		$this->assertSame( 'tok-1', Token::get() );
		$this->assertSame( 'tok-1', Token::get() );
		$this->assertCount( 1, $this->requests );
		$this->assertSame( 'oauth2.googleapis.com', wp_parse_url( $this->requests[0], PHP_URL_HOST ) );
		Token::forget();
		Token::get();
		$this->assertCount( 2, $this->requests );
	}

	public function test_get_without_key(): void {
		$this->assertSame( 'perfindex_no_key', Token::get()->get_error_code() );
		$this->assertCount( 0, $this->requests );
	}

	public function test_refused_and_unreachable(): void {
		list( $creds ) = self::make_key();
		$this->answer  = self::reply( 400, '{}' );
		$this->assertSame( 'Google rejected this key (it may have been deleted or disabled)', Token::request( $creds )->get_error_message() );
		$this->answer = self::reply( 500, '' );
		$this->assertSame( 'Could not reach Google: HTTP 500', Token::request( $creds )->get_error_message() );
		$this->answer = new \WP_Error( 'http_request_failed', 'timed out' );
		$this->assertSame( 'Could not reach Google: timed out', Token::request( $creds )->get_error_message() );
		$this->answer = self::reply( 200, '{}' );
		$this->assertSame( 'perfindex_google_unreachable', Token::request( $creds )->get_error_code() );
	}

	public function test_key_that_cannot_sign_is_reported_before_any_request(): void {
		$bad    = array(
			'client_email' => 'a@b.iam.gserviceaccount.com',
			'private_key'  => 'not a key',
		);
		$result = Token::request( $bad );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'perfindex_key_unusable', $result->get_error_code() );
		$this->assertSame( 400, $result->get_error_data()['status'] );
		$this->assertStringNotContainsString( 'not a key', $result->get_error_message() );
		$this->assertStringNotContainsString( 'PRIVATE KEY', $result->get_error_message() );
		$this->assertCount( 0, $this->requests );
		$this->assertFalse( get_option( Credentials::OPTION ) );
		$this->assertFalse( get_transient( Token::TRANSIENT ) );
	}
}

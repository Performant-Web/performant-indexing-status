<?php
/**
 * Google\Client: the properties call (SPEC F7).
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus\Tests\Google;

use Performant\IndexingStatus\Google\Client;
use WP_UnitTestCase;

/**
 * Covers Google\Client::sites().
 */
class ClientTest extends WP_UnitTestCase {

	/**
	 * Requests seen: url and args.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	private array $requests = array();

	/**
	 * Answer a request.
	 *
	 * @param int    $code HTTP status.
	 * @param string $body Body.
	 */
	private function answer( int $code, string $body ): void {
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) use ( $code, $body ) {
				unset( $pre );
				$this->requests[] = array(
					'url'  => $url,
					'args' => $args,
				);
				return array(
					'response' => array( 'code' => $code ),
					'body'     => $body,
				);
			},
			10,
			3
		);
	}

	public function test_lists_sites_with_bearer_token_to_google_only(): void {
		$this->answer( 200, '{"siteEntry":[{"siteUrl":"sc-domain:example.com"},{"siteUrl":"https://example.com/"}]}' );
		$this->assertSame( array( 'sc-domain:example.com', 'https://example.com/' ), Client::sites( 'tok' ) );
		$this->assertSame( 'https://www.googleapis.com/webmasters/v3/sites', $this->requests[0]['url'] );
		$this->assertSame( 'Bearer tok', $this->requests[0]['args']['headers']['Authorization'] );
	}

	public function test_no_entries_is_empty(): void {
		$this->answer( 200, '{}' );
		$this->assertSame( array(), Client::sites( 'tok' ) );
	}

	public function test_401_is_unreachable_with_code(): void {
		$this->answer( 401, '{}' );
		$error = Client::sites( 'tok' );
		$this->assertWPError( $error );
		$this->assertSame( 'Could not reach Google: HTTP 401', $error->get_error_message() );
	}

	public function test_api_disabled_both_shapes(): void {
		$this->answer( 403, '{"error":{"errors":[{"reason":"accessNotConfigured"}]}}' );
		$this->assertSame( 'perfindex_api_disabled', Client::sites( 'tok' )->get_error_code() );
		remove_all_filters( 'pre_http_request' );
		$this->answer( 403, '{"error":{"details":[{"reason":"SERVICE_DISABLED"}]}}' );
		$this->assertSame( 'perfindex_api_disabled', Client::sites( 'tok' )->get_error_code() );
	}

	public function test_other_403_is_unreachable(): void {
		$this->answer( 403, '{"error":{"errors":[{"reason":"forbidden"}]}}' );
		$this->assertSame( 'Could not reach Google: HTTP 403', Client::sites( 'tok' )->get_error_message() );
	}

	public function test_inspect_sends_bearer_json_and_ten_second_timeout(): void {
		$this->answer( 200, '{"a":1}' );
		$result = Client::inspect( 'tok', 'https://example.org/p/', 'sc-domain:example.org' );
		$this->assertSame(
			array(
				'code' => 200,
				'body' => array( 'a' => 1 ),
			),
			$result
		);
		$args = $this->requests[0]['args'];
		$this->assertSame( Client::INSPECT_URL, $this->requests[0]['url'] );
		$this->assertSame( 10, $args['timeout'] );
		$this->assertSame( 'Bearer tok', $args['headers']['Authorization'] );
		$this->assertSame(
			array(
				'inspectionUrl' => 'https://example.org/p/',
				'siteUrl'       => 'sc-domain:example.org',
				'languageCode'  => 'en-US',
			),
			json_decode( $args['body'], true )
		);
	}

	public function test_inspect_returns_a_transport_error_unchanged(): void {
		add_filter(
			'pre_http_request',
			static function () {
				return new \WP_Error( 'http_request_failed', 'nope' );
			}
		);
		$error = Client::inspect( 'tok', 'https://example.org/', 'x' );
		$this->assertWPError( $error );
		$this->assertSame( 'http_request_failed', $error->get_error_code() );
	}

	public function test_inspect_non_json_body_is_empty(): void {
		$this->answer( 502, '<html>' );
		$this->assertSame(
			array(
				'code' => 502,
				'body' => array(),
			),
			Client::inspect( 'tok', 'u', 's' )
		);
	}
}

<?php
/**
 * Google\Property: the F7 matching rules and states.
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus\Tests\Google;

use Performant\IndexingStatus\Google\Credentials;
use Performant\IndexingStatus\Google\Property;
use Performant\IndexingStatus\Google\Token;
use WP_Error;
use WP_UnitTestCase;

/**
 * Covers Google\Property.
 */
class PropertyTest extends WP_UnitTestCase {

	/**
	 * What Google answers: a response array or a WP_Error.
	 *
	 * @var mixed
	 */
	private $answer;

	public function set_up() {
		parent::set_up();
		Credentials::disconnect();
		update_option(
			Credentials::OPTION,
			wp_json_encode(
				array(
					'client_email' => 'svc@p.iam.gserviceaccount.com',
					'private_key'  => 'x',
				)
			),
			false
		);
		Token::cache( 'tok' );
		add_filter(
			'pre_http_request',
			function () {
				return $this->answer;
			}
		);
	}

	/**
	 * Make Google list these properties.
	 *
	 * @param string[] $sites Property strings.
	 */
	private function lists( array $sites ): void {
		$entries      = array_map(
			static function ( $s ) {
				return array( 'siteUrl' => $s );
			},
			$sites
		);
		$this->answer = array(
			'response' => array( 'code' => 200 ),
			'body'     => wp_json_encode( array( 'siteEntry' => $entries ) ),
		);
	}

	public function test_match_rules(): void {
		$m = array( Property::class, 'match' );
		$this->assertNull( $m( 'https://www.example.com/', array( 'https://example.com/' ) )['chosen'] );
		$this->assertSame( 'sc-domain:example.com', $m( 'https://www.example.com/', array( 'sc-domain:example.com' ) )['chosen'] );
		$this->assertNull( $m( 'http://example.com/', array( 'https://example.com/' ) )['chosen'] );
		$this->assertSame(
			'sc-domain:www.example.com',
			$m( 'https://www.example.com/', array( 'sc-domain:example.com', 'sc-domain:www.example.com', 'https://www.example.com/' ) )['chosen']
		);
		$this->assertNull( $m( 'https://example.com/', array( 'sc-domain:ample.com' ) )['chosen'] );
		$r = $m( 'https://example.com/blog/', array( 'https://example.com/blog/', 'https://example.com/' ) );
		$this->assertNull( $r['chosen'] );
		$this->assertSame( array( 'https://example.com/', 'https://example.com/blog/' ), $r['choices'] );
		$this->assertSame( 'https://example.com/', $m( 'https://example.com/', array( 'https://example.com/', 'https://other.com/' ) )['chosen'] );
	}

	public function test_single_match_is_stored_without_autoload(): void {
		$home = home_url( '/' );
		$this->lists( array( $home, 'https://other.test/' ) );
		$result = Property::refresh();
		$this->assertSame( 'connected', $result['state'] );
		$this->assertSame( $home, get_option( Credentials::PROPERTY_OPTION ) );
		$this->assertSame( 'connected', Property::state() );
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- reading the autoload flag.
		$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", Credentials::PROPERTY_OPTION ) );
		$this->assertContains( $autoload, array( 'no', 'off' ) );
	}

	public function test_two_prefix_matches_need_a_pick(): void {
		$a = home_url( '/' );
		$this->lists( array( $a, substr( $a, 0, -1 ) ) );
		$result = Property::refresh();
		$this->assertSame( 'key_saved', $result['state'] );
		$this->assertCount( 2, $result['choices'] );
		$this->assertSame( 'key_saved', Property::state() );

		$other = Property::choose( 'https://elsewhere.test/' );
		$this->assertWPError( $other );
		$this->assertSame( 400, $other->get_error_data()['status'] );
		$this->assertNull( Property::get() );

		$this->assertTrue( Property::choose( $result['choices'][0] ) );
		$this->assertSame( $result['choices'][0], Property::get() );
	}

	public function test_none_says_cant_see(): void {
		$this->lists( array( 'https://other.test/' ) );
		$result = Property::refresh();
		$this->assertStringContainsString( home_url( '/' ), $result['message'] );
		$this->assertStringContainsString( 'svc@p.iam.gserviceaccount.com', $result['message'] );
		$this->assertTrue( Credentials::has_key() );
	}

	public function test_google_failures_keep_the_key(): void {
		$this->answer = array(
			'response' => array( 'code' => 403 ),
			'body'     => '{"error":{"errors":[{"reason":"accessNotConfigured"}]}}',
		);
		$this->assertSame( 'The Search Console API is not switched on in your Google project', Property::refresh()->get_error_message() );
		$this->answer = new WP_Error( 'http_request_failed', 'timed out' );
		$this->assertSame( 'Could not reach Google: timed out', Property::refresh()->get_error_message() );
		$this->assertTrue( Credentials::has_key() );
		$this->assertSame( 'key_saved', Property::state() );
	}

	public function test_state_none_without_key(): void {
		Credentials::disconnect();
		$this->assertSame( 'none', Property::state() );
	}

	/**
	 * Decided on the site, before any call: a URL outside the property is never sent to Google (#113).
	 */
	public function test_covers_a_domain_property_by_host_and_subdomain(): void {
		$this->assertTrue( Property::covers( 'https://example.com/a', 'sc-domain:example.com' ) );
		$this->assertTrue( Property::covers( 'https://shop.example.com/a', 'sc-domain:example.com' ) );
		$this->assertTrue( Property::covers( 'https://EXAMPLE.com/a', 'sc-domain:example.com' ) );
		$this->assertFalse( Property::covers( 'https://example.org/a', 'sc-domain:example.com' ) );
		$this->assertFalse( Property::covers( 'https://notexample.com/a', 'sc-domain:example.com' ) );
	}

	public function test_covers_a_prefix_property_by_scheme_host_and_path_start(): void {
		$site = 'https://example.com/blog/';
		$this->assertTrue( Property::covers( 'https://example.com/blog/a', $site ) );
		$this->assertTrue( Property::covers( 'https://EXAMPLE.com/blog/a', $site ) );
		$this->assertFalse( Property::covers( 'https://example.com/shop', $site ) );
		$this->assertFalse( Property::covers( 'http://example.com/blog/a', $site ) );
		$this->assertFalse( Property::covers( 'https://www.example.com/blog/a', $site ) );
	}
}

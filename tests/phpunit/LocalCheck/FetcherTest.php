<?php
/**
 * The site's request to itself and robots.txt.
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus\Tests\LocalCheck;

use Performant\IndexingStatus\LocalCheck\Fetcher;
use WP_Error;
use WP_UnitTestCase;

/**
 * Covers Fetcher.
 */
class FetcherTest extends WP_UnitTestCase {

	/**
	 * Recorded requests: [ url, args ].
	 *
	 * @var array
	 */
	private array $calls = array();

	/**
	 * Answers by URL; a missing URL gets 404.
	 *
	 * @var array
	 */
	private array $answers = array();

	public function set_up(): void {
		parent::set_up();
		$this->calls   = array();
		$this->answers = array();
		delete_transient( 'perfindex_robots' );
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) {
				$this->calls[] = array( $url, $args );
				return $this->answers[ $url ] ?? self::answer( 404 );
			},
			10,
			3
		);
	}

	private static function answer( int $code, string $body = '', array $headers = array() ): array {
		return array(
			'headers'  => $headers,
			'body'     => $body,
			'response' => array(
				'code'    => $code,
				'message' => '',
			),
			'cookies'  => array(),
		);
	}

	private function robots_url( string $path = '/robots.txt' ): string {
		return untrailingslashit( home_url() ) . $path;
	}

	public function test_fetch_arguments_and_headers(): void {
		$url                   = home_url( '/page/' );
		$this->answers[ $url ] = self::answer(
			200,
			'hi',
			array(
				'X-Robots-Tag' => array( 'noindex', 'nofollow' ),
				'Content-Type' => 'text/html',
			)
		);
		$result                = ( new Fetcher( 0 ) )->fetch( $url );

		$args = $this->calls[0][1];
		$this->assertSame( 10, $args['timeout'] );
		$this->assertSame( 0, $args['redirection'] );
		$this->assertSame( 524288, $args['limit_response_size'] );
		$this->assertSame( 'PerformantIndexingStatus/' . PERFINDEX_VERSION, $args['user-agent'] );
		$this->assertEmpty( $args['cookies'] );
		$this->assertSame( 200, $result['code'] );
		$this->assertSame( 'hi', $result['body'] );
		$this->assertSame( array( 'noindex', 'nofollow' ), $result['headers']['x-robots-tag'] );
		$this->assertSame( 'text/html', $result['headers']['content-type'] );
	}

	public function test_wp_error_is_returned(): void {
		$url                   = home_url( '/x/' );
		$this->answers[ $url ] = new WP_Error( 'boom', 'down' );
		$result                = ( new Fetcher( 0 ) )->fetch( $url );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'boom', $result->get_error_code() );
	}

	public function test_foreign_host_makes_no_request(): void {
		$result = ( new Fetcher( 0 ) )->fetch( 'https://other.example/page/' );
		$this->assertSame( 'perfindex_foreign_host', $result->get_error_code() );
		$this->assertCount( 0, $this->calls );
	}

	public function test_robots_ok(): void {
		$this->answers[ $this->robots_url() ] = self::answer( 200, "User-agent: *\nDisallow: /private/\n" );
		$robots                               = ( new Fetcher( 0 ) )->robots();
		$this->assertSame( 'ok', $robots['state'] );
		$this->assertStringContainsString( 'Disallow', $robots['body'] );
	}

	public function test_robots_4xx_allows_all(): void {
		foreach ( array( 404, 403 ) as $code ) {
			delete_transient( 'perfindex_robots' );
			$this->answers[ $this->robots_url() ] = self::answer( $code );
			$this->assertSame( 'allow_all', ( new Fetcher( 0 ) )->robots()['state'] );
		}
	}

	public function test_robots_500_fails(): void {
		$this->answers[ $this->robots_url() ] = self::answer( 500 );
		$robots                               = ( new Fetcher( 0 ) )->robots();
		$this->assertSame( 'failed', $robots['state'] );
		$this->assertSame( 'robots.txt answered 500', $robots['error'] );
	}

	public function test_robots_same_host_redirect_followed(): void {
		$this->answers[ $this->robots_url() ]                     = self::answer( 301, '', array( 'Location' => '/robots-real.txt' ) );
		$this->answers[ $this->robots_url( '/robots-real.txt' ) ] = self::answer( 200, 'User-agent: *' );
		$this->assertSame( 'ok', ( new Fetcher( 0 ) )->robots()['state'] );
	}

	public function test_robots_six_redirects_fail(): void {
		$this->answers[ $this->robots_url() ] = self::answer( 301, '', array( 'Location' => '/r1' ) );
		for ( $i = 1; $i <= 6; $i++ ) {
			$this->answers[ $this->robots_url( '/r' . $i ) ] = self::answer( 301, '', array( 'Location' => '/r' . ( $i + 1 ) ) );
		}
		$this->assertSame( 'failed', ( new Fetcher( 0 ) )->robots()['state'] );
	}

	public function test_robots_redirect_to_other_host_fails(): void {
		$this->answers[ $this->robots_url() ] = self::answer( 301, '', array( 'Location' => 'https://other.example/robots.txt' ) );
		$robots                               = ( new Fetcher( 0 ) )->robots();
		$this->assertSame( 'failed', $robots['state'] );
		$this->assertSame( 'robots.txt redirects to other.example', $robots['error'] );
		$this->assertCount( 1, $this->calls );
	}

	public function test_robots_wp_error_fails(): void {
		$this->answers[ $this->robots_url() ] = new WP_Error( 'boom', 'timed out' );
		$robots                               = ( new Fetcher( 0 ) )->robots();
		$this->assertSame( 'failed', $robots['state'] );
		$this->assertSame( 'timed out', $robots['error'] );
	}

	public function test_robots_cached_until_forgotten(): void {
		$this->answers[ $this->robots_url() ] = self::answer( 200, '' );
		$fetcher                              = new Fetcher( 0 );
		$fetcher->robots();
		$fetcher->robots();
		$this->assertCount( 1, $this->calls );
		$fetcher->forget_robots();
		$fetcher->robots();
		$this->assertCount( 2, $this->calls );
	}

	public function test_robots_rule_with_query(): void {
		$this->answers[ $this->robots_url() ] = self::answer( 200, "User-agent: *\nDisallow: /*?s=\n" );
		$fetcher                              = new Fetcher( 0 );
		$this->assertSame( 'Disallow: /*?s=', $fetcher->robots_rule( home_url( '/search/?s=cat' ) ) );
		$this->assertNull( $fetcher->robots_rule( home_url( '/search/' ) ) );
	}

	public function test_rate_limit(): void {
		$url                   = home_url( '/p/' );
		$this->answers[ $url ] = self::answer( 200, '' );
		$fetcher               = new Fetcher( 0.2 );
		$start                 = microtime( true );
		$fetcher->fetch( $url );
		$fetcher->fetch( $url );
		$fetcher->fetch( $url );
		$this->assertGreaterThanOrEqual( 0.4, microtime( true ) - $start );
	}

	/**
	 * An `http` home URL is fetched as `http`: nothing upgrades the scheme (SPEC §12).
	 */
	public function test_an_http_home_url_is_fetched_as_http(): void {
		update_option( 'home', 'http://example.org' );
		update_option( 'siteurl', 'http://example.org' );
		$url = home_url( '/page/' );
		( new Fetcher( 0 ) )->fetch( $url );
		$this->assertCount( 1, $this->calls );
		$this->assertStringStartsWith( 'http://example.org/', $this->calls[0][0] );
	}
}

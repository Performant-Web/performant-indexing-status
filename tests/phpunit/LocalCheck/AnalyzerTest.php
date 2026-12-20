<?php
/**
 * Every line of the F2 table, in order.
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus\Tests\LocalCheck;

use Performant\IndexingStatus\LocalCheck\Analyzer;
use WP_Error;
use WP_UnitTestCase;

/**
 * Covers Analyzer.
 */
class AnalyzerTest extends WP_UnitTestCase {

	private const URL = 'https://example.com/page/';

	private static function page( string $head = '', array $headers = array(), int $code = 200, string $after = '' ): array {
		return array(
			'code'    => $code,
			'headers' => $headers,
			'body'    => '<html><head>' . $head . '</head><body>' . $after . '</body></html>',
		);
	}

	private static function page_raw( string $body ): array {
		return array(
			'code'    => 200,
			'headers' => array(),
			'body'    => $body,
		);
	}

	private static function run_case( $response, ?string $rule = null, bool $failed = false, string $err = '', bool $blog_public = true ): array {
		return Analyzer::analyze( self::URL, $response, $rule, $failed, $err, $blog_public );
	}

	public static function cases(): array {
		$meta = static fn( string $c, string $n = 'robots' ) => '<meta name="' . $n . '" content="' . $c . '">';
		return array(
			'wp_error'            => array( new WP_Error( 'x', 'cURL error 28' ), null, false, '', true, 'failed', 'cURL error 28' ),
			'401'                 => array( self::page( '', array(), 401 ), null, false, '', true, 'failed', '401' ),
			'407'                 => array( self::page( '', array(), 407 ), null, false, '', true, 'failed', '407' ),
			'robots failed'       => array( self::page(), null, true, 'HTTP 503', true, 'failed', 'robots.txt: HTTP 503' ),
			'301'                 => array( self::page( '', array( 'location' => '/new/' ), 301 ), null, false, '', true, 'redirect', 'https://example.com/new/' ),
			'302'                 => array( self::page( '', array( 'location' => '/new/' ), 302 ), null, false, '', true, 'redirect', 'https://example.com/new/' ),
			'303'                 => array( self::page( '', array( 'location' => '/new/' ), 303 ), null, false, '', true, 'redirect', 'https://example.com/new/' ),
			'307'                 => array( self::page( '', array( 'location' => '/new/' ), 307 ), null, false, '', true, 'redirect', 'https://example.com/new/' ),
			'308'                 => array( self::page( '', array( 'location' => '/new/' ), 308 ), null, false, '', true, 'redirect', 'https://example.com/new/' ),
			'404'                 => array( self::page( '', array(), 404 ), null, false, '', true, 'error', '404' ),
			'410'                 => array( self::page( '', array(), 410 ), null, false, '', true, 'error', '410' ),
			'500'                 => array( self::page( '', array(), 500 ), null, false, '', true, 'error', '500' ),
			'204'                 => array( self::page( '', array(), 204 ), null, false, '', true, 'error', '204' ),
			'robots rule'         => array( self::page(), 'Disallow: /page/', false, '', true, 'robots', 'Disallow: /page/' ),
			'meta noindex follow' => array( self::page( $meta( 'noindex, follow' ) ), null, false, '', true, 'noindex', 'meta' ),
			'meta googlebot'      => array( self::page( $meta( 'noindex', 'googlebot' ) ), null, false, '', true, 'noindex', 'meta' ),
			'meta none'           => array( self::page( $meta( 'none' ) ), null, false, '', true, 'noindex', 'meta' ),
			'meta NOINDEX'        => array( self::page( $meta( 'NOINDEX', 'ROBOTS' ) ), null, false, '', true, 'noindex', 'meta' ),
			'second meta'         => array( self::page( $meta( 'index' ) . $meta( 'noindex' ) ), null, false, '', true, 'noindex', 'meta' ),
			'header noindex'      => array( self::page( '', array( 'x-robots-tag' => 'noindex' ) ), null, false, '', true, 'noindex', 'header' ),
			'header googlebot'    => array( self::page( '', array( 'x-robots-tag' => 'googlebot: noindex' ) ), null, false, '', true, 'noindex', 'header' ),
			'two headers'         => array( self::page( '', array( 'x-robots-tag' => array( 'nofollow', 'noindex' ) ) ), null, false, '', true, 'noindex', 'header' ),
			'header bingbot'      => array( self::page( '', array( 'x-robots-tag' => 'bingbot: noindex' ) ), null, false, '', true, 'indexable', '' ),
			'meta and header'     => array( self::page( $meta( 'noindex' ), array( 'x-robots-tag' => 'noindex' ) ), null, false, '', true, 'noindex', 'meta' ),
			'blog_public off'     => array( self::page( $meta( 'noindex' ) ), null, false, '', false, 'noindex', 'setting' ),
			'canonical elsewhere' => array( self::page( '<link rel="canonical" href="https://example.com/other/">' ), null, false, '', true, 'canonical', 'https://example.com/other/' ),
			'canonical relative'  => array( self::page( '<link rel="Canonical" href="/other/">' ), null, false, '', true, 'canonical', 'https://example.com/other/' ),
			'canonical host case' => array( self::page( '<link rel="canonical" href="https://EXAMPLE.com/page/">' ), null, false, '', true, 'indexable', '' ),
			'canonical no slash'  => array( self::page( '<link rel="canonical" href="https://example.com/page">' ), null, false, '', true, 'indexable', '' ),
			'canonical empty'     => array( self::page( '<link rel="canonical" href="">' ), null, false, '', true, 'indexable', '' ),
			'meta only in body'   => array( self::page( '', array(), 200, $meta( 'noindex' ) ), null, false, '', true, 'indexable', '' ),
			'plain'               => array( self::page(), null, false, '', true, 'indexable', '' ),
			'not html'            => array( self::page_raw( '{"a":1}' ), null, false, '', true, 'indexable', '' ),
			'noindex beats canon' => array( self::page( $meta( 'noindex' ) . '<link rel="canonical" href="/o/">' ), null, false, '', true, 'noindex', 'meta' ),
			'noindex + robots'    => array( self::page( $meta( 'noindex' ) ), 'Disallow: /', false, '', true, 'robots', 'Disallow: /' ),
			'redirect + robots'   => array( self::page( '', array( 'location' => '/n/' ), 301 ), 'Disallow: /', false, '', true, 'redirect', 'https://example.com/n/' ),
			'401 + robots'        => array( self::page( '', array(), 401 ), 'Disallow: /', false, '', true, 'failed', '401' ),
		);
	}

	/**
	 * One F2 table case: status and detail for a response.
	 *
	 * @dataProvider cases
	 *
	 * @param mixed       $response   Fetch result.
	 * @param string|null $rule       Robots rule.
	 * @param bool        $failed     Robots failed.
	 * @param string      $err        Robots error.
	 * @param bool        $blog_public Search visibility.
	 * @param string      $status     Expected status.
	 * @param string      $detail     Expected detail.
	 */
	public function test_table( $response, ?string $rule, bool $failed, string $err, bool $blog_public, string $status, string $detail ) {
		$this->assertSame(
			array(
				'status' => $status,
				'detail' => $detail,
			),
			self::run_case( $response, $rule, $failed, $err, $blog_public )
		);
	}

	public function test_detail_is_cut_to_255() {
		$long   = 'https://example.com/' . str_repeat( 'a', 580 );
		$result = self::run_case( self::page( '<link rel="canonical" href="' . $long . '">' ) );
		$this->assertSame( 'canonical', $result['status'] );
		$this->assertSame( 255, mb_strlen( $result['detail'] ) );
	}

	public function test_password() {
		$this->assertSame(
			array(
				'status' => 'password',
				'detail' => '',
			),
			Analyzer::password()
		);
	}

	public function test_label_and_fix_for_every_status(): void {
		foreach ( Analyzer::statuses() as $status ) {
			$this->assertNotSame( '', Analyzer::label( $status ), $status );
			$this->assertNotSame( $status, Analyzer::label( $status ), $status );
		}
		$this->assertSame( 'Not checked', Analyzer::label( 'new' ) );
		foreach ( array( 'password', 'failed', 'redirect', 'error', 'robots', 'canonical' ) as $status ) {
			$this->assertNotSame( '', Analyzer::fix( $status, '' ), $status );
		}
		$fixes = array();
		foreach ( array( 'setting', 'meta', 'header' ) as $detail ) {
			$fixes[] = Analyzer::fix( 'noindex', $detail );
		}
		$this->assertCount( 3, array_unique( $fixes ) );
		$this->assertNotContains( '', $fixes );
		$this->assertSame( '', Analyzer::fix( 'indexable', '' ) );
		$this->assertSame( '', Analyzer::fix( 'new', '' ) );
	}
}

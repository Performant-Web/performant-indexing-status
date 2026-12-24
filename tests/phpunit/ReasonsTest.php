<?php
/**
 * The reason keys and their words (SPEC F6).
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus\Tests;

use Performant\IndexingStatus\Reasons;
use WP_UnitTestCase;

/**
 * Covers Reasons.
 */
class ReasonsTest extends WP_UnitTestCase {

	/**
	 * Each coverageState string and its key.
	 *
	 * @return array<string, array{string, string}>
	 */
	public function states(): array {
		return array(
			'crawled'     => array( 'Crawled - currently not indexed', 'crawled' ),
			'discovered'  => array( 'Discovered - currently not indexed', 'discovered' ),
			'noindex'     => array( "Excluded by 'noindex' tag", 'noindex' ),
			'robots'      => array( 'Blocked by robots.txt', 'robots' ),
			'redirect'    => array( 'Page with redirect', 'redirect' ),
			'404'         => array( 'Not found (404)', 'not-found' ),
			'soft 404'    => array( 'Soft 404', 'not-found' ),
			'alternate'   => array( 'Alternate page with proper canonical tag', 'alternate' ),
			'duplicate 1' => array( 'Duplicate without user-selected canonical', 'duplicate' ),
			'duplicate 2' => array( 'Duplicate, Google chose different canonical than user', 'duplicate' ),
			'5xx'         => array( 'Server error (5xx)', 'refused' ),
			'403'         => array( 'Blocked due to access forbidden (403)', 'refused' ),
			'401'         => array( 'Blocked due to unauthorized request (401)', 'refused' ),
			'unknown'     => array( 'URL is unknown to Google', 'unknown-url' ),
			'padded'      => array( "  Page with redirect\n", 'redirect' ),
			'new words'   => array( 'Some new words', 'other' ),
			'case'        => array( 'page with redirect', 'other' ),
			'empty'       => array( '', 'other' ),
		);
	}

	/**
	 * Each string gives its key.
	 *
	 * @dataProvider states
	 * @param string $state Google's words.
	 * @param string $key   Expected key.
	 */
	public function test_key( string $state, string $key ): void {
		$this->assertSame( $key, Reasons::key( $state ) );
	}

	public function test_null_is_other(): void {
		$this->assertSame( 'other', Reasons::key( null ) );
	}

	public function test_recorded_answers_map_to_their_keys(): void {
		$dir = dirname( __DIR__ ) . '/e2e/fixtures/google/';
		foreach ( array( 'discovered', 'redirect', 'unknown-url' ) as $key ) {
			$body = json_decode( (string) file_get_contents( $dir . $key . '.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			$this->assertSame( $key, Reasons::key( $body['inspectionResult']['indexStatusResult']['coverageState'] ) );
		}
	}

	public function test_every_key_has_words_and_none_promise_speed(): void {
		foreach ( Reasons::KEYS as $key ) {
			$this->assertNotSame( '', Reasons::label( $key ), $key );
			foreach ( array( Reasons::cause( $key ), Reasons::fix( $key ) ) as $text ) {
				$this->assertNotSame( '', $text, $key );
				$this->assertDoesNotMatchRegularExpression( '/instant|faster/i', $text );
			}
		}
		$this->assertSame( 'Other reason', Reasons::label( 'other' ) );
	}

	public function test_guides_are_ours(): void {
		foreach ( Reasons::GUIDES as $url ) {
			$this->assertStringStartsWith( 'https://performantweb.com/', $url );
		}
		$this->assertNull( Reasons::guide( 'crawled' ) );
	}

	public function test_filter_labels(): void {
		$this->assertSame( 'Indexed', Reasons::filter_label( 'indexed' ) );
		$this->assertSame( 'Not checked', Reasons::filter_label( 'not-checked' ) );
		$this->assertSame( 'Not in the connected property', Reasons::filter_label( 'not-in-property' ) );
	}

	public function test_the_three_disagreements_and_no_others(): void {
		update_option( 'date_format', 'Y-m-d' );
		$crawl = '2026-12-01 10:00:00';
		$this->assertSame(
			'Google saw noindex on 2026-12-01; the page has none now. Google will see the change at its next visit.',
			Reasons::disagreement( $this->row( 'neutral', 'noindex', 'indexable', $crawl ) )
		);
		$this->assertSame(
			"Google was blocked by robots.txt on 2026-12-01; the page isn't now. Google will see the change at its next visit.",
			Reasons::disagreement( $this->row( 'neutral', 'robots', 'indexable', $crawl ) )
		);
		$this->assertStringContainsString( 'on its last visit;', (string) Reasons::disagreement( $this->row( 'neutral', 'noindex', 'indexable', null ) ) );
		$drop = 'Google will drop this page at its next visit.';
		$this->assertSame( $drop, Reasons::disagreement( $this->row( 'pass', null, 'noindex', $crawl ) ) );
		$this->assertSame( $drop, Reasons::disagreement( $this->row( 'pass', null, 'robots', $crawl ) ) );

		$locals = array( 'new', 'password', 'failed', 'redirect', 'error', 'robots', 'noindex', 'canonical', 'indexable' );
		$cases  = 0;
		foreach ( array_merge( array( null ), Reasons::KEYS, array( 'not-in-property' ) ) as $reason ) {
			foreach ( $locals as $local ) {
				$verdict = null === $reason ? 'pass' : 'neutral';
				$want    = ( 'pass' === $verdict && in_array( $local, array( 'noindex', 'robots' ), true ) )
					|| ( in_array( $reason, array( 'noindex', 'robots' ), true ) && 'indexable' === $local );
				$line    = Reasons::disagreement( $this->row( $verdict, $reason, $local, $crawl ) );
				$this->assertSame( $want, is_string( $line ), "$reason / $local" );
				++$cases;
			}
		}
		$this->assertGreaterThan( 100, $cases );
	}

	/**
	 * A row with the columns disagreement() reads.
	 *
	 * @param string|null $verdict Verdict.
	 * @param string|null $reason  Reason key.
	 * @param string      $local   Local status.
	 * @param string|null $crawl   Last crawl.
	 * @return array<string, mixed>
	 */
	private function row( ?string $verdict, ?string $reason, string $local, ?string $crawl ): array {
		return array(
			'google_verdict'    => $verdict,
			'google_reason'     => $reason,
			'local_status'      => $local,
			'google_last_crawl' => $crawl,
		);
	}
}

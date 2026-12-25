<?php
/**
 * SkipPatterns: parse, validate, store, match (SPEC F9).
 *
 * @package Performant\IndexingStatus
 */

use Performant\IndexingStatus\SkipPatterns;

/**
 * Cases for SkipPatterns.
 */
class SkipPatternsTest extends WP_UnitTestCase {

	public function tear_down(): void {
		delete_option( 'perfindex_skip_patterns' );
		SkipPatterns::reset();
		parent::tear_down();
	}

	private function saved_matches( string $patterns, string $url ): bool {
		$this->assertTrue( SkipPatterns::save( $patterns ) );
		return SkipPatterns::matches( $url );
	}

	public function test_prefix_match_is_case_sensitive(): void {
		$this->assertTrue( $this->saved_matches( '/cart/', home_url( '/cart/' ) ) );
		$this->assertTrue( SkipPatterns::matches( home_url( '/cart/checkout/' ) ) );
		$this->assertFalse( SkipPatterns::matches( home_url( '/carts/' ) ) );
		$this->assertFalse( SkipPatterns::matches( home_url( '/Cart/' ) ) );
	}

	public function test_wildcard_and_end_anchor(): void {
		$this->assertTrue( $this->saved_matches( '/tag/*/feed/$', home_url( '/tag/news/feed/' ) ) );
		$this->assertFalse( SkipPatterns::matches( home_url( '/tag/news/' ) ) );
		$this->assertFalse( SkipPatterns::matches( home_url( '/tag/news/feed/x' ) ) );
	}

	public function test_dollar_not_last_is_literal(): void {
		$this->assertTrue( $this->saved_matches( '/a$b', home_url( '/a$b' ) ) );
		$this->assertTrue( SkipPatterns::matches( home_url( '/a$bc' ) ) );
	}

	public function test_query_string_is_ignored(): void {
		$this->assertTrue( $this->saved_matches( '/cart/', home_url( '/cart/?x=1' ) ) );
	}

	public function test_matches_below_the_home_path(): void {
		update_option( 'home', 'https://example.com/blog' );
		$this->assertTrue( $this->saved_matches( '/cart/', 'https://example.com/blog/cart/' ) );
		$this->assertFalse( SkipPatterns::matches( 'https://example.com/blog/shop/' ) );
	}

	public function test_home_page_patterns_are_refused_and_nothing_changes(): void {
		update_option( 'perfindex_skip_patterns', '/old/', false );
		foreach ( array( '/', '/*', '/$', '/*$' ) as $pattern ) {
			$result = SkipPatterns::save( "/ok/\n" . $pattern );
			$this->assertWPError( $result );
			$this->assertSame( 2, $result->get_error_data()['line'] );
			$this->assertStringContainsString( 'home page', $result->get_error_message() );
			$this->assertSame( '/old/', get_option( 'perfindex_skip_patterns' ) );
		}
	}

	public function test_bad_lines_are_refused(): void {
		update_option( 'perfindex_skip_patterns', '/old/', false );
		$this->assertSame( 'Line 1 must start with /', SkipPatterns::save( 'cart' )->get_error_message() );
		$this->assertWPError( SkipPatterns::save( '/' . str_repeat( 'a', 200 ) ) );
		$this->assertWPError( SkipPatterns::save( '# ' . str_repeat( 'a', 200 ) ) );
		$this->assertSame( '/old/', get_option( 'perfindex_skip_patterns' ) );
	}

	public function test_the_101st_pattern_is_refused_notes_and_blanks_do_not_count(): void {
		$lines = array( '# note', '' );
		for ( $i = 1; $i <= 100; $i++ ) {
			$lines[] = '/p' . $i . '/';
		}
		$this->assertTrue( SkipPatterns::save( implode( "\n", $lines ) ) );
		$this->assertCount( 100, SkipPatterns::patterns() );
		$lines[] = '/p101/';
		$result  = SkipPatterns::save( implode( "\n", $lines ) );
		$this->assertSame( 'Line 103 is pattern 101; the limit is 100', $result->get_error_message() );
	}

	public function test_text_is_stored_as_typed_without_autoload(): void {
		$text = "# why\n\n  /cart/  \n";
		$this->assertTrue( SkipPatterns::save( $text ) );
		$this->assertSame( $text, get_option( 'perfindex_skip_patterns' ) );
		$this->assertSame( array( '/cart/' ), SkipPatterns::patterns() );
		global $wpdb;
		$this->assertSame( 'off', $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", 'perfindex_skip_patterns' ) ) ); // phpcs:ignore WordPress.DB
	}
}

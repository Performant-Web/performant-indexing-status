<?php
/**
 * RFC 9309 matching cases for RobotsTxt.
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus\Tests;

use Performant\IndexingStatus\RobotsTxt;
use WP_UnitTestCase;

/**
 * Covers RobotsTxt.
 */
class RobotsTxtTest extends WP_UnitTestCase {

	private function robots( string $body ): RobotsTxt {
		return new RobotsTxt( $body );
	}

	public function test_spec_criterion_allow_inside_disallow() {
		$r = $this->robots( "User-agent: *\nDisallow: /private/\nAllow: /private/open/\n" );
		$this->assertSame( 'Disallow: /private/', $r->disallowed_by( '/private/a/' ) );
		$this->assertNull( $r->disallowed_by( '/private/open/b/' ) );
	}

	public function test_dollar_anchors_the_end() {
		$r = $this->robots( "User-agent: *\nDisallow: /*.pdf\$\n" );
		$this->assertSame( 'Disallow: /*.pdf$', $r->disallowed_by( '/file.pdf' ) );
		$this->assertNull( $r->disallowed_by( '/file.pdf?x=1' ) );
		$this->assertNull( $r->disallowed_by( '/file.pdfx' ) );
	}

	public function test_star_in_the_middle() {
		$r = $this->robots( "User-agent: *\nDisallow: /a*/b\n" );
		$this->assertNotNull( $r->disallowed_by( '/axyz/b/c' ) );
		$this->assertNull( $r->disallowed_by( '/a/c' ) );
	}

	public function test_googlebot_group_wins_over_star_case_insensitively() {
		$r = $this->robots( "User-agent: *\nDisallow: /\n\nUser-agent: GoogleBot\nDisallow: /g/\n" );
		$this->assertNull( $r->disallowed_by( '/other' ) );
		$this->assertSame( 'Disallow: /g/', $r->disallowed_by( '/g/x' ) );
	}

	public function test_two_user_agent_lines_share_one_group() {
		$r = $this->robots( "User-agent: bingbot\nUser-agent: *\nDisallow: /x/\n" );
		$this->assertNotNull( $r->disallowed_by( '/x/1' ) );
	}

	public function test_separate_star_groups_are_merged() {
		$r = $this->robots( "User-agent: *\nDisallow: /a/\n\nUser-agent: other\nDisallow: /z/\n\nUser-agent: *\nDisallow: /b/\n" );
		$this->assertNotNull( $r->disallowed_by( '/a/1' ) );
		$this->assertNotNull( $r->disallowed_by( '/b/1' ) );
		$this->assertNull( $r->disallowed_by( '/z/1' ) );
	}

	public function test_equal_length_allow_and_disallow_allows() {
		$r = $this->robots( "User-agent: *\nDisallow: /p/\nAllow: /p/\n" );
		$this->assertNull( $r->disallowed_by( '/p/1' ) );
	}

	public function test_empty_disallow_allows_everything() {
		$r = $this->robots( "User-agent: *\nDisallow:\n" );
		$this->assertNull( $r->disallowed_by( '/anything' ) );
	}

	public function test_comments_and_sitemap_are_ignored() {
		$r = $this->robots( "# hi\nSitemap: https://example.com/s.xml\nUser-agent: * # all\nCrawl-delay: 5\nDisallow: /c/ # note\n" );
		$this->assertSame( 'Disallow: /c/', $r->disallowed_by( '/c/1' ) );
		$this->assertNull( $r->disallowed_by( '/s.xml' ) );
	}

	public function test_directive_names_in_any_case_and_spacing() {
		$r = $this->robots( "USER-AGENT : *\nDISALLOW : /u/\ndisallow: /l/\n" );
		$this->assertSame( 'Disallow: /u/', $r->disallowed_by( '/u/1' ) );
		$this->assertSame( 'Disallow: /l/', $r->disallowed_by( '/l/1' ) );
	}

	public function test_crlf_and_cr_line_endings() {
		$r = $this->robots( "User-agent: *\r\nDisallow: /w/\r\nDisallow: /m/\r" );
		$this->assertNotNull( $r->disallowed_by( '/w/1' ) );
		$this->assertNotNull( $r->disallowed_by( '/m/1' ) );
	}

	public function test_non_ascii_rule_matches_encoded_path() {
		$r = $this->robots( "User-agent: *\nDisallow: /café/\n" );
		$this->assertSame( 'Disallow: /café/', $r->disallowed_by( '/caf%C3%A9/' ) );
		$this->assertNotNull( $r->disallowed_by( '/caf%c3%a9/' ) );
	}

	public function test_empty_body_allows_everything() {
		$this->assertNull( $this->robots( '' )->disallowed_by( '/x' ) );
	}

	public function test_rules_before_any_user_agent_are_ignored() {
		$this->assertNull( $this->robots( "Disallow: /\n" )->disallowed_by( '/x' ) );
	}

	public function test_robots_txt_is_always_allowed() {
		$r = $this->robots( "User-agent: *\nDisallow: /\n" );
		$this->assertNull( $r->disallowed_by( '/robots.txt' ) );
		$this->assertNotNull( $r->disallowed_by( '/other' ) );
	}

	public function test_matching_is_case_sensitive() {
		$r = $this->robots( "User-agent: *\nDisallow: /Private/\n" );
		$this->assertNull( $r->disallowed_by( '/private/' ) );
	}

	public function test_only_the_first_500_kib_is_parsed() {
		$body = "User-agent: *\nDisallow: /early/\n" . str_repeat( "# pad\n", 90000 ) . "Disallow: /late/\n";
		$this->assertGreaterThan( 512000, strlen( $body ) );
		$r = $this->robots( $body );
		$this->assertNotNull( $r->disallowed_by( '/early/' ) );
		$this->assertNull( $r->disallowed_by( '/late/' ) );
	}

	public function test_hostile_pattern_returns_quickly() {
		$r     = $this->robots( 'User-agent: *' . "\nDisallow: " . str_repeat( '*', 1000 ) . "x\$\n" );
		$start = microtime( true );
		$r->disallowed_by( '/' . str_repeat( 'a', 2000 ) );
		$this->assertLessThan( 0.05, microtime( true ) - $start );
	}
}

<?php
/**
 * Guards the wording the SPEC forbids (§6 Must never 1 and 2) in what ships.
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus\Tests;

use WP_UnitTestCase;

/**
 * Greps the shipped files for forbidden wording. A new file is covered without editing this test.
 */
class StringsTest extends WP_UnitTestCase {

	// Must never 1: no "instant indexing" wording in any letter case.
	private const INSTANT = '/instant/i';

	// Must never 2: no code path names the Indexing API host.
	private const API_HOST = '/indexing\.googleapis\.com/i';

	// Must never 1: wording that says a page gets indexed, or indexed faster.
	private const PROMISE = '/index faster|get indexed|gets a page indexed|indexed faster/i';

	/**
	 * The shipped text: the main file, the readme, and src/ and assets/ (sources, not minified builds).
	 *
	 * @return array<string, string> Path relative to the plugin root => contents.
	 */
	private function shipped_text(): array {
		$root  = dirname( __DIR__, 2 );
		$paths = array( 'performant-indexing-status.php', 'readme.txt' );
		foreach ( array( 'src', 'assets' ) as $dir ) {
			$tree = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root . '/' . $dir, \FilesystemIterator::SKIP_DOTS ) );
			foreach ( $tree as $file ) {
				if ( $file->isFile() && ! preg_match( '/\.min\.|\.map$/', $file->getFilename() ) ) {
					$paths[] = substr( $file->getPathname(), strlen( $root ) + 1 );
				}
			}
		}
		$text = array();
		foreach ( $paths as $path ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a test reads the shipped files from disk.
			$text[ $path ] = (string) file_get_contents( $root . '/' . $path );
		}
		return $text;
	}

	/**
	 * Every line that matches the pattern, as "path:line: text".
	 *
	 * @param string                $pattern A PCRE pattern.
	 * @param array<string, string> $text    Path => contents.
	 * @return string[]
	 */
	private function lines_matching( string $pattern, array $text ): array {
		$found = array();
		foreach ( $text as $path => $contents ) {
			foreach ( explode( "\n", $contents ) as $number => $line ) {
				if ( preg_match( $pattern, $line ) ) {
					$found[] = $path . ':' . ( $number + 1 ) . ': ' . trim( $line );
				}
			}
		}
		return $found;
	}

	public function test_no_instant_wording_in_any_case() {
		$this->assertSame( array(), $this->lines_matching( self::INSTANT, $this->shipped_text() ) );
	}

	public function test_no_indexing_api_host() {
		$this->assertSame( array(), $this->lines_matching( self::API_HOST, $this->shipped_text() ) );
	}

	public function test_no_promise_of_indexing_or_faster_indexing() {
		$this->assertSame( array(), $this->lines_matching( self::PROMISE, $this->shipped_text() ) );
	}

	/**
	 * The detector itself must catch planted wording, or the three tests above prove nothing.
	 */
	public function test_detector_catches_planted_wording() {
		$planted = array(
			'planted' => "ok line\nInstant indexing for every page\nThis gets a page indexed fast\nhttps://indexing.googleapis.com/v3/urlNotifications:publish\n",
		);

		$this->assertCount( 1, $this->lines_matching( self::INSTANT, $planted ) );
		$this->assertCount( 1, $this->lines_matching( self::PROMISE, $planted ) );
		$this->assertCount( 1, $this->lines_matching( self::API_HOST, $planted ) );
	}
}

<?php
/**
 * IndexNow\Key: generating the key, its address, and serving the key file (SPEC F3).
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus\Tests\IndexNow;

use Performant\IndexingStatus\IndexNow\Key;
use WP_UnitTestCase;

/**
 * Covers IndexNow\Key.
 */
class KeyTest extends WP_UnitTestCase {

	private const SWITCH = 'perfindex_indexnow_on';

	/**
	 * A fixed key-shaped value for the tests. Built here rather than written out, so no
	 * secret scanner reads a test fixture as a credential.
	 */
	private static function fixture_key(): string {
		return str_repeat( 'ab', 16 );
	}

	/**
	 * The request variables this test changes, as they were before it ran.
	 *
	 * @var array<string, string|null>
	 */
	private array $server_before = array();

	public function set_up() {
		parent::set_up();
		delete_option( Key::OPTION );
		delete_option( self::SWITCH );
		Key::$finish = static function (): void {
			throw new \RuntimeException( 'finish' );
		};
		// Other WordPress code reads REQUEST_URI unguarded, so put back what was there.
		foreach ( array( 'HTTP_HOST', 'REQUEST_URI', 'REQUEST_METHOD' ) as $name ) {
			// Saved and restored as they were, for the test's own requests only.
			$this->server_before[ $name ] = isset( $_SERVER[ $name ] ) ? wp_unslash( $_SERVER[ $name ] ) : null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		}
		$_SERVER['REQUEST_METHOD'] = 'GET';
	}

	public function tear_down() {
		Key::$finish = array( Key::class, 'exit_request' ); // Restore the production default.
		delete_option( Key::OPTION );
		delete_option( self::SWITCH );
		foreach ( $this->server_before as $name => $value ) {
			if ( null === $value ) {
				unset( $_SERVER[ $name ] );
			} else {
				$_SERVER[ $name ] = $value;
			}
		}
		parent::tear_down();
	}

	public function test_ensure_generates_a_32_hex_key_stored_autoloaded() {
		$key = Key::ensure();
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{32}$/', $key );
		$this->assertSame( $key, get_option( Key::OPTION ) );

		global $wpdb;
		// Read the column itself: get_option() can't show whether the row is autoloaded.
		$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", Key::OPTION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$this->assertContains( $autoload, array( 'yes', 'on' ), 'WordPress stores autoload as yes or on, depending on version.' );
	}

	public function test_ensure_returns_the_same_key_on_second_call() {
		$first = Key::ensure();
		$this->assertSame( $first, Key::ensure() );
	}

	public function test_get_rejects_a_damaged_value() {
		update_option( Key::OPTION, 'not-a-key' );
		$this->assertNull( Key::get() );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{32}$/', Key::ensure() );
	}

	public function test_rotate_stores_a_different_key_and_the_old_path_stops_matching() {
		update_option( self::SWITCH, 1 );
		$old = Key::ensure();
		$new = Key::rotate();

		$this->assertMatchesRegularExpression( '/^[0-9a-f]{32}$/', $new );
		$this->assertNotSame( $old, $new );
		$this->assertSame( $new, get_option( Key::OPTION ) );
		$this->assertFalse( Key::matches( 'example.org', '/' . $old . '.txt' ) );
		$this->assertTrue( Key::matches( 'example.org', '/' . $new . '.txt' ) );
	}

	public function test_matching_the_exact_path_on_the_host_with_the_switch_on() {
		update_option( self::SWITCH, 1 );
		update_option( Key::OPTION, self::fixture_key() );
		$this->go_home( 'http://example.org' );

		$this->assertTrue( Key::matches( 'example.org', '/' . self::fixture_key() . '.txt' ) );
		$this->assertTrue( Key::matches( 'EXAMPLE.org:80', '/' . self::fixture_key() . '.txt?x=1' ) );
		$this->assertFalse( Key::matches( 'example.org', '/' . self::fixture_key() . '.txt/' ) );
		$this->assertFalse( Key::matches( 'example.org', '/' . strtoupper( self::fixture_key() ) . '.txt' ) );
		$this->assertFalse( Key::matches( 'other.org', '/' . self::fixture_key() . '.txt' ) );
	}

	public function test_switch_off_keeps_the_key_but_matches_nothing() {
		update_option( Key::OPTION, self::fixture_key() );
		$this->go_home( 'http://example.org' );

		$this->assertFalse( Key::matches( 'example.org', '/' . self::fixture_key() . '.txt' ) );
		$this->assertSame( self::fixture_key(), Key::get() );
	}

	public function test_subdirectory_home_serves_under_the_home_path() {
		update_option( self::SWITCH, 1 );
		update_option( Key::OPTION, self::fixture_key() );
		$this->go_home( 'http://example.org/blog' );

		$this->assertSame( 'http://example.org/blog/' . self::fixture_key() . '.txt', Key::location() );
		$this->assertTrue( Key::matches( 'example.org', '/blog/' . self::fixture_key() . '.txt' ) );
		$this->assertFalse( Key::matches( 'example.org', '/' . self::fixture_key() . '.txt' ) );
	}

	public function test_serve_outputs_exactly_the_key_with_no_queries() {
		update_option( self::SWITCH, 1 );
		update_option( Key::OPTION, self::fixture_key() );
		$this->go_home( 'http://example.org' );
		$_SERVER['HTTP_HOST']   = 'example.org';
		$_SERVER['REQUEST_URI'] = '/' . self::fixture_key() . '.txt';

		$status = null;
		add_filter(
			'status_header',
			static function ( $header ) use ( &$status ) {
				$status = $header;
				return $header;
			}
		);

		global $wpdb;
		$queries = $wpdb->num_queries;
		ob_start();
		try {
			Key::serve();
			$this->fail( 'serve() should end the request through Key::$finish' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'finish', $e->getMessage() );
		} finally {
			$body = ob_get_clean();
		}

		$this->assertSame( self::fixture_key(), $body );
		$this->assertStringContainsString( '200', (string) $status );
		$this->assertSame( array( 'Content-Type: text/plain; charset=utf-8' ), Key::headers() );
		$this->assertSame( $queries, $wpdb->num_queries );
	}

	public function test_serve_does_nothing_for_other_paths() {
		update_option( self::SWITCH, 1 );
		update_option( Key::OPTION, self::fixture_key() );
		$this->go_home( 'http://example.org' );
		$_SERVER['HTTP_HOST']   = 'example.org';
		$_SERVER['REQUEST_URI'] = '/' . self::fixture_key() . '.txt/';

		global $wpdb;
		$queries = $wpdb->num_queries;
		ob_start();
		Key::serve();
		$body = ob_get_clean();

		$this->assertSame( '', $body );
		$this->assertSame( $queries, $wpdb->num_queries );
	}

	public function test_with_the_switch_off_the_key_path_is_a_404() {
		update_option( Key::OPTION, self::fixture_key() );
		// Pretty permalinks: with plain ones the path doesn't reach WordPress's 404 handling.
		$this->set_permalink_structure( '/%postname%/' );
		$this->go_to( '/' . self::fixture_key() . '.txt' );

		$this->assertTrue( is_404() );
	}

	/**
	 * Set the site's home URL for the test (the options are read per request).
	 *
	 * @param string $url Home URL, with an optional path.
	 */
	private function go_home( string $url ): void {
		update_option( 'home', $url );
		update_option( 'siteurl', $url );
	}
}

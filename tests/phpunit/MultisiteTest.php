<?php
/**
 * Two sites of one network keep nothing of ours in common (SPEC §11, §12, P3).
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus\Tests;

use Performant\IndexingStatus\Admin\Screen;
use Performant\IndexingStatus\Cli;
use Performant\IndexingStatus\Google\Credentials;
use Performant\IndexingStatus\IndexNow\Key;
use Performant\IndexingStatus\Lifecycle;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- table checks in tests.

/**
 * Covers the per-site promises of SPEC §11: each site has its own table, key, switch and Google connection.
 *
 * @group multisite
 */
class MultisiteTest extends WP_UnitTestCase {

	/**
	 * Sites this test created; deleted again in tear_down().
	 *
	 * @var int[]
	 */
	private $sites = array();

	public function set_up() {
		parent::set_up();
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		// Real tables, not the suite's temporary ones: SHOW TABLES can't see a temporary table.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
	}

	public function tear_down() {
		foreach ( $this->sites as $id ) {
			if ( get_site( $id ) ) {
				wp_delete_site( $id );
			}
		}
		parent::tear_down();
	}

	/**
	 * Switching IndexNow on for site A gives A a key and the switch; site B has neither and its key path is a 404.
	 */
	public function test_indexnow_on_one_site_leaves_the_other_without_a_key_or_switch() {
		$a   = $this->site();
		$b   = $this->site();
		$key = $this->on(
			$a,
			function () {
				update_option( Key::SWITCH_OPTION, 1, false );
				return Key::ensure();
			}
		);

		$this->on(
			$b,
			function () use ( $key ) {
				$this->assertFalse( get_option( Key::SWITCH_OPTION ) );
				$this->assertFalse( get_option( Key::OPTION ) );
				$this->assertNull( Key::get() );
				$this->assertNull( Key::location() );
				// The 404 is a weak check: any site without that file answers 404. The null checks above carry the isolation claim.
				$this->set_permalink_structure( '/%postname%/' );
				$this->go_to( home_url( '/' . $key . '.txt' ) );
				$this->assertTrue( is_404() );
			}
		);
	}

	/**
	 * A post published on A is in A's table only; B's table stays empty.
	 */
	public function test_rows_written_on_one_site_stay_in_its_table() {
		$a = $this->site();
		$b = $this->site();
		$this->on(
			$a,
			function () {
				self::factory()->post->create( array( 'post_status' => 'publish' ) );
			}
		);

		$this->assertNotNull( $this->table_on( $b, 'perfindex_urls' ) );
		$this->assertGreaterThan( 0, $this->rows( $a, 'perfindex_urls' ) );
		$this->assertSame( 0, $this->rows( $b, 'perfindex_urls' ) );
	}

	/**
	 * A Google key and property stored on A are absent on B.
	 */
	public function test_google_key_and_property_stored_on_one_site_are_absent_on_the_other() {
		$a = $this->site();
		$b = $this->site();
		$this->on(
			$a,
			function () {
				update_option( Credentials::OPTION, 'test-key', false );
				update_option( Credentials::PROPERTY_OPTION, 'https://example.org/', false );
			}
		);

		$this->on(
			$b,
			function () {
				$this->assertFalse( get_option( Credentials::OPTION ) );
				$this->assertFalse( get_option( Credentials::PROPERTY_OPTION ) );
			}
		);
		$this->on(
			$a,
			function () {
				$this->assertSame( 'test-key', get_option( Credentials::OPTION ) );
			}
		);
	}

	/**
	 * A new site gets its table and the current version on wp_initialize_site.
	 */
	public function test_a_new_site_gets_its_table_on_initialize() {
		$id = $this->site();

		$this->assertNotNull( $this->table_on( $id, 'perfindex_urls' ) );
		$this->assertNotNull( $this->table_on( $id, 'perfindex_log' ) );
		$this->on(
			$id,
			function () {
				$this->assertSame( Lifecycle::DB_VERSION, (int) get_option( Lifecycle::VERSION_OPTION ) );
			}
		);
	}

	/**
	 * An older site gets its table when the screen renders.
	 */
	public function test_an_older_site_gets_its_table_when_the_screen_renders() {
		$b = $this->site();
		$this->make_older( $b );

		$this->on(
			$b,
			function () {
				$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
				add_user_to_blog( get_current_blog_id(), $admin, 'administrator' );
				wp_set_current_user( $admin );
				ob_start();
				Screen::render();
				ob_end_clean();
			}
		);

		$this->assertNotNull( $this->table_on( $b, 'perfindex_urls' ) );
	}

	/**
	 * An older site gets its table from one of our WP-CLI commands.
	 */
	public function test_an_older_site_gets_its_table_from_a_cli_command() {
		$b = $this->site();
		$this->make_older( $b );

		$this->on(
			$b,
			function () {
				ob_start();
				( new Cli() )->list_( array(), array() );
				ob_end_clean();
			}
		);

		$this->assertNotNull( $this->table_on( $b, 'perfindex_urls' ) );
	}

	/**
	 * An older site gets its table when a post is published on it (the F1 hook).
	 */
	public function test_an_older_site_gets_its_table_when_a_post_is_published() {
		$b = $this->site();
		$this->make_older( $b );

		$this->on(
			$b,
			function () {
				self::factory()->post->create( array( 'post_status' => 'publish' ) );
			}
		);

		$this->assertNotNull( $this->table_on( $b, 'perfindex_urls' ) );
	}

	/**
	 * A front-end load of an older site creates no table and runs no query of ours.
	 */
	public function test_a_front_end_load_of_an_older_site_creates_nothing_and_runs_no_query_of_ours() {
		$b     = $this->site();
		$count = 0;
		$this->make_older( $b );

		$spy = function ( $sql ) use ( &$count ) {
			if ( false !== stripos( (string) $sql, 'perfindex' ) ) {
				++$count;
			}
			return $sql;
		};
		$this->on(
			$b,
			function () use ( $spy ) {
				add_filter( 'query', $spy );
				$this->go_to( home_url( '/' ) );
				remove_filter( 'query', $spy );
			}
		);

		$this->assertSame( 0, $count );
		$this->assertNull( $this->table_on( $b, 'perfindex_urls' ) );
	}

	/**
	 * Deleting site B drops its tables and runs our own cleanup for its options and transients; site A is untouched.
	 *
	 * Core drops B's options table too, so "the option is gone" alone would pass without our cleanup.
	 * The delete_option spy shows that Lifecycle::uninitialize_site() deleted each of our keys on B.
	 */
	public function test_deleting_a_site_leaves_none_of_ours_and_the_other_site_is_untouched() {
		global $wpdb;
		$a = $this->site();
		$b = $this->site();
		$this->on(
			$a,
			function () {
				update_option( Credentials::OPTION, 'test-key', false );
				self::factory()->post->create( array( 'post_status' => 'publish' ) );
			}
		);
		$rows_a = $this->rows( $a, 'perfindex_urls' );
		$this->on(
			$b,
			function () {
				update_option( Key::SWITCH_OPTION, 1, false );
				Key::ensure();
				update_option( Credentials::OPTION, 'test-key', false );
				update_option( 'perfindex_job_test', 'x', false );
				set_transient( 'perfindex_robots', 'x', HOUR_IN_SECONDS );
			}
		);

		$deleted = array();
		$spy     = function ( $option ) use ( &$deleted ) {
			$deleted[] = $option;
		};
		add_action( 'delete_option', $spy );
		wp_delete_site( $b );
		remove_action( 'delete_option', $spy );

		foreach ( array( Key::SWITCH_OPTION, Key::OPTION, Credentials::OPTION, 'perfindex_job_test', '_transient_perfindex_robots' ) as $ours ) {
			$this->assertContains( $ours, $deleted, "Our cleanup did not delete $ours on the deleted site." );
		}
		$this->assertNull( $this->table_on( $b, 'perfindex_urls' ) );
		$this->assertNull( $this->table_on( $b, 'perfindex_log' ) );
		$this->assertNull( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->get_blog_prefix( $b ) . 'options' ) ) ) );
		$this->assertSame( $rows_a, $this->rows( $a, 'perfindex_urls' ) );
		$this->on(
			$a,
			function () {
				$this->assertSame( 'test-key', get_option( Credentials::OPTION ) );
			}
		);
	}

	/**
	 * Create a site on the network, remembered for tear_down().
	 *
	 * @return int
	 */
	private function site(): int {
		$id = wp_insert_site(
			array(
				'domain' => 'example.org',
				'path'   => '/perfindex-' . wp_rand() . '/',
			)
		);
		$this->assertIsInt( $id );
		$this->sites[] = $id;
		return $id;
	}

	/**
	 * Run $work on site $id, then switch back.
	 *
	 * @param int      $id   The site.
	 * @param callable $work The work.
	 * @return mixed What $work returns.
	 */
	private function on( int $id, callable $work ) {
		switch_to_blog( $id );
		try {
			return $work();
		} finally {
			restore_current_blog();
		}
	}

	/**
	 * The name of a site's table when it exists, else null.
	 *
	 * @param int    $id   The site.
	 * @param string $name The table's name without the prefix.
	 * @return string|null
	 */
	private function table_on( int $id, string $name ): ?string {
		global $wpdb;
		$table = $wpdb->get_blog_prefix( $id ) . $name;
		return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}

	/**
	 * The number of rows in a site's table. The table must exist.
	 *
	 * @param int    $id   The site.
	 * @param string $name The table's name without the prefix.
	 * @return int
	 */
	private function rows( int $id, string $name ): int {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . $wpdb->get_blog_prefix( $id ) . $name );
	}

	/**
	 * Drop a site's tables and forget its version: a site from before network activation.
	 *
	 * @param int $id The site.
	 */
	private function make_older( int $id ): void {
		$this->on(
			$id,
			function () {
				global $wpdb;
				$wpdb->query( 'DROP TABLE IF EXISTS ' . Lifecycle::table() );
				$wpdb->query( 'DROP TABLE IF EXISTS ' . Lifecycle::log_table() );
				delete_option( Lifecycle::VERSION_OPTION );
			}
		);
		$this->assertNull( $this->table_on( $id, 'perfindex_urls' ) );
	}
}

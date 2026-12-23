<?php
/**
 * The WP-CLI commands: check, list and ping, and their exit codes (SPEC F8).
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus\Tests;

use Performant\IndexingStatus\Cli;
use Performant\IndexingStatus\Core\Jobs;
use Performant\IndexingStatus\IndexNow\Key;
use Performant\IndexingStatus\IndexNow\Sender;
use Performant\IndexingStatus\Jobs\Drain;
use Performant\IndexingStatus\Jobs\LocalCheckJob;
use Performant\IndexingStatus\Lifecycle;
use Performant\IndexingStatus\Status;
use Performant\IndexingStatus\Urls;
use WP_CLI;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- our own table in tests.

/**
 * Covers Cli, calling the command methods directly with the WP_CLI stand-in.
 */
class CliTest extends WP_UnitTestCase {

	/**
	 * What IndexNow answers.
	 *
	 * @var int
	 */
	private int $answer = 200;

	/**
	 * Whether the site can reach itself.
	 *
	 * @var bool
	 */
	private bool $reachable = true;

	public function set_up(): void {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		Lifecycle::create_tables();
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . Lifecycle::table() );
		$wpdb->query( 'DELETE FROM ' . Lifecycle::log_table() );
		delete_option( Status::STATE_OPTION );
		delete_option( Jobs::OPTION . 'inventory' );
		delete_option( Jobs::OPTION . 'local_check' );
		delete_transient( 'perfindex_robots' );
		wp_clear_scheduled_hook( Drain::HOOK );
		update_option( 'blog_public', '1' );
		delete_option( Key::SWITCH_OPTION );
		LocalCheckJob::$interval = 0.0;
		$this->answer            = 200;
		$this->reachable         = true;
		WP_CLI::reset();
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) {
				if ( Sender::ENDPOINT === $url ) {
					return $this->response( $this->answer, '' );
				}
				if ( ! $this->reachable ) {
					return new \WP_Error( 'http_request_failed', 'cURL error 7' );
				}
				return $this->response( 200, '<html><head></head><body>Hello</body></html>' );
			},
			10,
			3
		);
	}

	/**
	 * A canned HTTP answer.
	 *
	 * @param int    $code HTTP code.
	 * @param string $body Body.
	 * @return array<string, mixed>
	 */
	private function response( int $code, string $body ): array {
		return array(
			'headers'  => array(),
			'body'     => $body,
			'response' => array(
				'code'    => $code,
				'message' => '',
			),
			'cookies'  => array(),
		);
	}

	/**
	 * Run a command; its exit code.
	 *
	 * @param callable $command The command.
	 */
	private function exit_code( callable $command ): int {
		try {
			$command();
		} catch ( \Perfindex_Cli_Halt $e ) {
			return $e->getCode();
		}
		return 0;
	}

	/**
	 * Insert a tracked row.
	 *
	 * @param array<string, mixed> $row Columns.
	 */
	private function row( array $row ): int {
		return Urls::insert(
			array_merge(
				array(
					'object_type' => 'post',
					'url'         => home_url( '/' . wp_generate_password( 8, false ) . '/' ),
				),
				$row
			)
		);
	}

	/**
	 * What the last `list --format=csv` printed, parsed.
	 *
	 * @return array<int, array<int, string|null>>
	 */
	private function csv(): array {
		return array_map( 'str_getcsv', array_values( array_filter( explode( "\n", WP_CLI::$lines[0] ) ) ) );
	}

	public function test_check_runs_both_jobs_and_prints_the_counts(): void {
		self::factory()->post->create_many( 3 );
		$cli = new Cli();
		$this->assertSame( 0, $this->exit_code( fn() => $cli->check() ) );
		$this->assertMatchesRegularExpression( '/^Success: Checked \d+ pages: \d+ can be indexed, \d+ can\'t\.$/', (string) end( WP_CLI::$lines ) );
		$this->assertFalse( Jobs::status( 'inventory' )['running'] );
		$this->assertFalse( Jobs::status( 'local_check' )['running'] );
		$this->assertGreaterThanOrEqual( 3, (int) preg_replace( '/\D+(\d+) pages.*/', '$1', (string) end( WP_CLI::$lines ) ) );
	}

	public function test_a_second_check_while_one_runs_exits_1(): void {
		Jobs::start( 'inventory' );
		$this->assertSame( 1, $this->exit_code( fn() => ( new Cli() )->check() ) );
		$this->assertStringContainsString( 'A check is already running.', implode( "\n", WP_CLI::$lines ) );
	}

	public function test_a_site_that_cannot_reach_itself_exits_1(): void {
		self::factory()->post->create_many( 3 );
		$this->reachable = false;
		$this->assertSame( 1, $this->exit_code( fn() => ( new Cli() )->check() ) );
	}

	public function test_list_filters_by_local_status_and_prints_the_eight_columns_as_csv(): void {
		$this->row( array( 'local_status' => 'noindex' ) );
		$this->row( array( 'local_status' => 'noindex' ) );
		$this->row( array( 'local_status' => 'indexable' ) );
		$this->assertSame(
			0,
			$this->exit_code(
				fn() => ( new Cli() )->list_(
					array(),
					array(
						'local'  => 'noindex',
						'format' => 'csv',
					)
				)
			)
		);
		$rows = $this->csv();
		$this->assertSame( Cli::COLUMNS, $rows[0] );
		$this->assertCount( 3, $rows );
		$this->assertSame( 'noindex', $rows[1][2] );
		$this->assertSame( 'noindex', $rows[2][2] );
	}

	public function test_list_google_filters(): void {
		$this->row(
			array(
				'url'            => home_url( '/a/' ),
				'google_verdict' => 'pass',
				'google_checked' => '2026-01-01 00:00:00',
			)
		);
		$this->row(
			array(
				'url'            => home_url( '/b/' ),
				'google_reason'  => 'other',
				'google_checked' => '2026-01-01 00:00:00',
			)
		);
		$this->row( array( 'url' => home_url( '/c/' ) ) );
		$expect = array(
			'indexed'     => '/a/',
			'other'       => '/b/',
			'not-checked' => '/c/',
		);
		foreach ( $expect as $filter => $path ) {
			WP_CLI::reset();
			( new Cli() )->list_(
				array(),
				array(
					'google' => $filter,
					'format' => 'csv',
				)
			);
			$rows = $this->csv();
			$this->assertCount( 2, $rows, $filter );
			$this->assertSame( home_url( $path ), $rows[1][0], $filter );
		}
	}

	public function test_list_is_in_the_f1_rank(): void {
		$this->row(
			array(
				'url'            => home_url( '/term/' ),
				'object_type'    => 'term',
				'object_subtype' => 'category',
				'modified'       => '2026-03-01 00:00:00',
			)
		);
		$this->row(
			array(
				'url'            => home_url( '/old/' ),
				'object_subtype' => 'post',
				'modified'       => '2026-01-01 00:00:00',
			)
		);
		$this->row(
			array(
				'url'            => home_url( '/new/' ),
				'object_subtype' => 'post',
				'modified'       => '2026-02-01 00:00:00',
			)
		);
		$this->row(
			array(
				'url'         => home_url( '/' ),
				'object_type' => 'home',
				'modified'    => '2025-01-01 00:00:00',
			)
		);
		( new Cli() )->list_( array(), array( 'format' => 'csv' ) );
		$rows = $this->csv();
		$this->assertSame( array( 'home', 'post', 'post', 'category' ), array_column( array_slice( $rows, 1 ), 1 ) );
		$this->assertSame( home_url( '/new/' ), $rows[2][0] );
	}

	public function test_list_rejects_a_bad_local_value_with_2_and_an_empty_table_exits_0(): void {
		$this->assertSame( 2, $this->exit_code( fn() => ( new Cli() )->list_( array(), array( 'local' => 'bogus' ) ) ) );
		$this->assertSame( 2, $this->exit_code( fn() => ( new Cli() )->list_( array(), array( 'google' => 'bogus' ) ) ) );
		$this->assertSame( 2, $this->exit_code( fn() => ( new Cli() )->list_( array(), array( 'format' => 'xml' ) ) ) );
		WP_CLI::reset();
		$this->assertSame( 0, $this->exit_code( fn() => ( new Cli() )->list_( array(), array( 'format' => 'csv' ) ) ) );
		$this->assertCount( 1, $this->csv() );
	}

	public function test_cleanup_without_network_exits_2_and_changes_nothing(): void {
		update_option( 'perfindex_google_key', 'x', false );
		$this->assertSame( 2, $this->exit_code( fn() => ( new Cli() )->cleanup( array(), array() ) ) );
		if ( ! is_multisite() ) {
			$this->assertSame( 2, $this->exit_code( fn() => ( new Cli() )->cleanup( array(), array( 'network' => true ) ) ) );
		}
		$this->assertSame( 'x', get_option( 'perfindex_google_key' ) );
		$this->assertFalse( get_site_option( 'perfindex_cleaned', false ) );
	}

	/**
	 * Cleanup across three sites.
	 *
	 * @group multisite
	 */
	public function test_cleanup_network_removes_the_data_sets_the_option_and_exits_0(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		global $wpdb;
		$ids = array( get_current_blog_id() );
		for ( $i = 0; $i < 2; $i++ ) {
			$ids[] = wp_insert_site(
				array(
					'domain' => 'example.org',
					'path'   => '/perfindex-' . wp_rand() . '/',
				)
			);
		}
		foreach ( $ids as $id ) {
			switch_to_blog( $id );
			update_option( 'perfindex_google_key', 'x', false );
			restore_current_blog();
		}
		$this->assertSame( 0, $this->exit_code( fn() => ( new Cli() )->cleanup( array(), array( 'network' => true ) ) ) );
		$this->assertNotFalse( get_site_option( 'perfindex_cleaned', false ) );
		$this->assertStringContainsString( "Removed the plugin's data from 3 sites. You can now delete the plugin.", (string) end( WP_CLI::$lines ) );
		foreach ( $ids as $id ) {
			switch_to_blog( $id );
			$this->assertFalse( get_option( 'perfindex_google_key' ) );
			$this->assertNull( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->prefix . 'perfindex_urls' ) ) );
			restore_current_blog();
		}
	}

	public function test_ping_with_indexnow_off_exits_1(): void {
		$this->assertSame( 1, $this->exit_code( fn() => ( new Cli() )->ping( array( home_url( '/x/' ) ) ) ) );
		$this->assertStringContainsString( 'IndexNow is off.', implode( "\n", WP_CLI::$lines ) );
	}

	public function test_ping_with_an_untracked_url_exits_2_and_queues_nothing(): void {
		update_option( Key::SWITCH_OPTION, 1 );
		Key::ensure();
		$url = home_url( '/tracked/' );
		$id  = $this->row( array( 'url' => $url ) );
		$this->assertSame( 2, $this->exit_code( fn() => ( new Cli() )->ping( array( $url, home_url( '/nope/' ) ) ) ) );
		$this->assertSame( 'none', Urls::find( $id )['indexnow_state'] );
	}

	public function test_ping_sends_an_indexable_url(): void {
		update_option( Key::SWITCH_OPTION, 1 );
		Key::ensure();
		$url = home_url( '/tracked/' );
		$id  = $this->row( array( 'url' => $url ) );
		$this->assertSame( 0, $this->exit_code( fn() => ( new Cli() )->ping( array( $url ) ) ) );
		$this->assertSame( 'sent', Urls::find( $id )['indexnow_state'] );
		$this->assertStringContainsString( 'Sent 1 URLs to IndexNow.', implode( "\n", WP_CLI::$lines ) );
		$this->assertStringNotContainsString( Key::get(), implode( "\n", WP_CLI::$lines ) );
	}

	public function test_ping_names_a_url_sent_two_minutes_ago_as_waiting(): void {
		update_option( Key::SWITCH_OPTION, 1 );
		Key::ensure();
		$url = home_url( '/tracked/' );
		$id  = $this->row(
			array(
				'url'            => $url,
				'local_status'   => 'indexable',
				'indexnow_state' => 'sent',
				'indexnow_sent'  => gmdate( 'Y-m-d H:i:s', time() - 120 ),
			)
		);
		$this->assertSame( 0, $this->exit_code( fn() => ( new Cli() )->ping( array( $url ) ) ) );
		$this->assertContains( 'Warning: Still waiting (held 10 minutes after the last ping, or not checked yet): ' . $url, WP_CLI::$lines );
		$this->assertNotSame( 'failed', Urls::find( $id )['indexnow_state'] );
	}

	public function test_ping_with_a_422_exits_1(): void {
		update_option( Key::SWITCH_OPTION, 1 );
		Key::ensure();
		$this->answer = 422;
		$url          = home_url( '/tracked/' );
		$id           = $this->row( array( 'url' => $url ) );
		$this->assertSame( 1, $this->exit_code( fn() => ( new Cli() )->ping( array( $url ) ) ) );
		$this->assertSame( 'failed', Urls::find( $id )['indexnow_state'] );
		$this->assertStringNotContainsString( Key::get(), implode( "\n", WP_CLI::$lines ) );
	}
}

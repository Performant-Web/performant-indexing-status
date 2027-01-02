<?php
/**
 * The WP-CLI commands: check, list and ping, and their exit codes (SPEC F8).
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus\Tests;

use Performant\IndexingStatus\Cli;
use Performant\IndexingStatus\Core\Jobs;
use Performant\IndexingStatus\Google\Credentials;
use Performant\IndexingStatus\Google\Token;
use Performant\IndexingStatus\IndexNow\Key;
use Performant\IndexingStatus\IndexNow\Sender;
use Performant\IndexingStatus\Jobs\Drain;
use Performant\IndexingStatus\Jobs\InspectJob;
use Performant\IndexingStatus\Jobs\LocalCheckJob;
use Performant\IndexingStatus\Lifecycle;
use Performant\IndexingStatus\Status;
use Performant\IndexingStatus\Urls;
use Performant\IndexingStatus\Tests\Google\TokenTest;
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

	/**
	 * Google's answers to inspect calls, in order; the last repeats. Each a code and body.
	 *
	 * @var array<int, array{0: int, 1: string}>
	 */
	private array $google = array();

	/**
	 * The inspect calls made, by URL.
	 *
	 * @var string[]
	 */
	private array $inspected = array();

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
		InspectJob::$interval    = 0.0;
		$this->google            = array( array( 200, self::pass_body() ) );
		$this->inspected         = array();
		Token::forget();
		WP_CLI::reset();
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) {
				if ( Sender::ENDPOINT === $url ) {
					return $this->response( $this->answer, '' );
				}
				if ( 0 === strpos( $url, 'https://oauth2.googleapis.com/' ) ) {
					return $this->response( 200, '{"access_token":"tok"}' );
				}
				if ( 0 === strpos( $url, 'https://searchconsole.googleapis.com/' ) ) {
					$this->inspected[] = $url;
					$answer            = $this->google[ min( count( $this->inspected ), count( $this->google ) ) - 1 ];
					return $this->response( $answer[0], $answer[1] );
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
	 * Switch IndexNow on and store a key, so there is a key that must not show in any output.
	 *
	 * @return string The key.
	 */
	private function key_on(): string {
		update_option( Key::SWITCH_OPTION, 1 );
		return Key::ensure();
	}

	/**
	 * What the last `list --format=csv` printed, parsed.
	 *
	 * @return array<int, array<int, string|null>>
	 */
	private function csv(): array {
		return array_map( static fn( $line ) => str_getcsv( $line, ',', '"', '' ), array_values( array_filter( explode( "\n", WP_CLI::$lines[0] ) ) ) );
	}

	public function test_check_runs_both_jobs_and_prints_the_counts(): void {
		$key = $this->key_on();
		self::factory()->post->create_many( 3 );
		$cli = new Cli();
		$this->assertSame( 0, $this->exit_code( fn() => $cli->check() ) );
		$this->assertMatchesRegularExpression( '/^Success: Checked \d+ pages: \d+ can be indexed, \d+ can\'t\.$/', (string) end( WP_CLI::$lines ) );
		$this->assertFalse( Jobs::status( 'inventory' )['running'] );
		$this->assertFalse( Jobs::status( 'local_check' )['running'] );
		$this->assertGreaterThanOrEqual( 3, (int) preg_replace( '/\D+(\d+) pages.*/', '$1', (string) end( WP_CLI::$lines ) ) );
		$this->assertStringNotContainsString( $key, implode( "\n", WP_CLI::$lines ), 'check never prints the IndexNow key' );
	}

	public function test_a_clean_check_after_a_failed_one_exits_0(): void {
		self::factory()->post->create_many( 2 );
		// What a failed earlier run left behind: both jobs stopped on an error, neither running.
		foreach ( array( 'inventory', 'local_check' ) as $job ) {
			update_option(
				Jobs::OPTION . $job,
				array(
					'running'    => false,
					'last_error' => 'Stale error from the earlier run',
				),
				false
			);
		}
		$this->assertSame( 0, $this->exit_code( fn() => ( new Cli() )->check() ) );
		$this->assertStringNotContainsString( 'Stale error', implode( "\n", WP_CLI::$lines ) );
		$this->assertStringContainsString( 'Success: Checked', implode( "\n", WP_CLI::$lines ) );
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

	public function test_list_never_prints_the_key_in_any_format(): void {
		$key = $this->key_on();
		$this->row( array( 'local_status' => 'indexable' ) );
		foreach ( array( 'table', 'json', 'csv' ) as $format ) {
			WP_CLI::reset();
			$this->assertSame( 0, $this->exit_code( fn() => ( new Cli() )->list_( array(), array( 'format' => $format ) ) ), $format );
			$this->assertStringNotContainsString( $key, implode( "\n", WP_CLI::$lines ), $format );
		}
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

	/**
	 * `not-checked` means no verdict and no reason (#96, changed in #126), not "google_checked is NULL": a row Google
	 * was asked about, with neither a verdict nor a reason, is still not checked, and a row with a reason is not.
	 */
	public function test_list_google_not_checked_is_no_verdict_and_no_reason(): void {
		$this->row( array( 'url' => home_url( '/never/' ) ) );
		$this->row(
			array(
				'url'            => home_url( '/asked-no-answer/' ),
				'google_checked' => '2026-01-01 00:00:00',
			)
		);
		$this->row(
			array(
				'url'            => home_url( '/has-reason/' ),
				'google_reason'  => 'crawled',
				'google_checked' => '2026-01-01 00:00:00',
			)
		);
		WP_CLI::reset();
		( new Cli() )->list_(
			array(),
			array(
				'google' => 'not-checked',
				'format' => 'json',
			)
		);
		$listed = json_decode( implode( "\n", WP_CLI::$lines ), true );
		$urls   = array_column( (array) $listed, 'url' );
		sort( $urls );
		$this->assertSame( array( home_url( '/asked-no-answer/' ), home_url( '/never/' ) ), $urls );
	}

	/**
	 * `not-in-property` lists only the rows whose reason is that value (SPEC F8, the `list` filter).
	 */
	public function test_list_google_not_in_property_lists_only_those_rows(): void {
		$this->row(
			array(
				'url'           => home_url( '/gone-property/' ),
				'google_reason' => 'not-in-property',
			)
		);
		$this->row(
			array(
				'url'            => home_url( '/other/' ),
				'google_reason'  => 'crawled',
				'google_checked' => '2026-01-01 00:00:00',
			)
		);
		WP_CLI::reset();
		( new Cli() )->list_(
			array(),
			array(
				'google' => 'not-in-property',
				'format' => 'csv',
			)
		);
		$rows = $this->csv();
		$this->assertCount( 2, $rows );
		$this->assertSame( home_url( '/gone-property/' ), $rows[1][0] );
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

	/**
	 * Connect Google: a service account key and a property. Returns the key's columns.
	 *
	 * @return array<string, mixed>
	 */
	private function connect(): array {
		$credentials = TokenTest::make_key()[0];
		update_option( Credentials::OPTION, wp_json_encode( $credentials ), false );
		update_option( Credentials::PROPERTY_OPTION, 'sc-domain:' . wp_parse_url( home_url(), PHP_URL_HOST ), false ); // The site's own host: example.org in the dev image, localhost in wp-stack.
		return $credentials;
	}

	/**
	 * An inspection answer that says the page is indexed.
	 */
	private static function pass_body(): string {
		return (string) wp_json_encode(
			array(
				'inspectionResult' => array(
					'inspectionResultLink' => 'https://search.google.com/x',
					'indexStatusResult'    => array(
						'verdict'       => 'PASS',
						'coverageState' => 'Submitted and indexed',
						'lastCrawlTime' => '2026-01-02T03:04:05Z',
					),
				),
			)
		);
	}

	/**
	 * The ids of the rows Google has answered for.
	 *
	 * @return int[]
	 */
	private function checked_ids(): array {
		global $wpdb;
		return array_map( 'intval', (array) $wpdb->get_col( 'SELECT id FROM ' . Lifecycle::table() . ' WHERE google_checked IS NOT NULL ORDER BY id' ) );
	}

	/**
	 * Add $posts tracked posts with distinct modified dates, after the home row.
	 *
	 * @param int $posts How many.
	 */
	private function posts( int $posts ): void {
		for ( $i = 1; $i <= $posts; $i++ ) {
			$this->row( array( 'modified' => gmdate( 'Y-m-d H:i:s', 1700000000 + $i ) ) );
		}
	}

	public function test_check_google_inspects_the_first_200_rows_by_rank_and_exits_0(): void {
		$this->connect();
		$this->home();
		$this->posts( 250 );
		$cli = new Cli();
		$this->assertSame( 0, $this->exit_code( fn() => $cli->check( array(), array( 'google' => true ) ) ) );
		$expected = Urls::ranked_ids( 200 );
		sort( $expected );
		$this->assertSame( $expected, $this->checked_ids() );
		$this->assertCount( 200, $this->inspected );
		$this->assertSame( 'Success: Checked 200 pages with Google: 200 indexed, 0 not indexed, 0 not in the property', (string) end( WP_CLI::$lines ) );
	}

	public function test_check_google_limit_5_inspects_the_first_5_rows_by_rank(): void {
		$this->connect();
		$this->posts( 10 );
		$limit = array(
			'google' => true,
			'limit'  => '5',
		);
		$this->assertSame( 0, $this->exit_code( fn() => ( new Cli() )->check( array(), $limit ) ) );
		$expected = Urls::ranked_ids( 5 );
		sort( $expected );
		$this->assertSame( $expected, $this->checked_ids() );
	}

	public function test_bad_limits_and_limit_without_google_exit_2_and_make_no_request(): void {
		$this->connect();
		$this->posts( 1 );
		$cli = new Cli();
		$bad = array(
			array(
				'google' => true,
				'limit'  => '0',
			),
			array(
				'google' => true,
				'limit'  => '201',
			),
			array(
				'google' => true,
				'limit'  => 'abc',
			),
			array(
				'google' => true,
				'limit'  => true,
			),
			array(
				'limit' => '5',
			),
		);
		foreach ( $bad as $assoc ) {
			$this->assertSame( 2, $this->exit_code( fn() => $cli->check( array(), $assoc ) ) );
		}
		$this->assertSame( array(), $this->inspected );
	}

	public function test_check_google_when_not_connected_exits_1_and_makes_no_request(): void {
		$this->posts( 1 );
		$this->assertSame( 1, $this->exit_code( fn() => ( new Cli() )->check( array(), array( 'google' => true ) ) ) );
		$this->assertStringContainsString( 'Google is not connected.', implode( "\n", WP_CLI::$lines ) );
		$this->assertSame( array(), $this->inspected );
	}

	public function test_check_google_while_a_check_runs_exits_1(): void {
		$this->connect();
		$this->posts( 1 );
		Jobs::start( InspectJob::NAME );
		$this->assertSame( 1, $this->exit_code( fn() => ( new Cli() )->check( array(), array( 'google' => true ) ) ) );
		$this->assertStringContainsString( 'A check is already running.', implode( "\n", WP_CLI::$lines ) );
	}

	public function test_check_google_with_one_row_and_no_inventory_warns_then_runs(): void {
		$this->connect();
		$this->home();
		$this->assertSame( 0, $this->exit_code( fn() => ( new Cli() )->check( array(), array( 'google' => true ) ) ) );
		$this->assertStringContainsString( 'Press Check now first', implode( "\n", WP_CLI::$lines ) );
		$this->assertCount( 1, $this->inspected );
	}

	public function test_429_stops_with_the_status_text_and_keeps_the_rows_done(): void {
		$this->connect();
		$this->posts( 3 );
		$this->google = array( array( 200, self::pass_body() ), array( 200, self::pass_body() ), array( 429, '{}' ) );
		$this->assertSame( 1, $this->exit_code( fn() => ( new Cli() )->check( array(), array( 'google' => true ) ) ) );
		$this->assertStringContainsString( "Google's daily limit for this property is used up", implode( "\n", WP_CLI::$lines ) );
		$this->assertCount( 2, $this->checked_ids() );
	}

	public function test_a_500_once_then_200_finishes_and_exits_1_naming_one_page(): void {
		$this->connect();
		$this->posts( 2 );
		$this->google = array( array( 500, '{}' ), array( 200, self::pass_body() ) );
		$this->assertSame( 1, $this->exit_code( fn() => ( new Cli() )->check( array(), array( 'google' => true ) ) ) );
		$this->assertStringContainsString( '1 page could not be checked with Google', implode( "\n", WP_CLI::$lines ) );
		$this->assertCount( 1, $this->checked_ids() );
	}

	public function test_a_400_is_a_result_and_exits_0(): void {
		$this->connect();
		$this->home();
		$this->google = array( array( 400, '{}' ) );
		$this->assertSame( 0, $this->exit_code( fn() => ( new Cli() )->check( array(), array( 'google' => true ) ) ) );
		$this->assertSame( 'not-in-property', $this->reason_of( $this->checked_ids()[0] ) );
	}

	public function test_check_google_output_never_has_the_service_account_address(): void {
		$credentials = $this->connect();
		$this->posts( 1 );
		$this->google = array( array( 403, '{}' ) );
		$this->exit_code( fn() => ( new Cli() )->check( array(), array( 'google' => true ) ) );
		$this->assertStringNotContainsString( (string) $credentials['client_email'], implode( "\n", WP_CLI::$lines ) );
		$this->assertStringNotContainsString( (string) $credentials['private_key'], implode( "\n", WP_CLI::$lines ) );
	}

	/**
	 * A home row for the front page.
	 */
	private function home(): int {
		return $this->row(
			array(
				'object_type' => 'home',
				'url'         => home_url( '/' ),
			)
		);
	}

	/**
	 * The google_reason a row got.
	 *
	 * @param int $id Row id.
	 */
	private function reason_of( int $id ): string {
		global $wpdb;
		return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT google_reason FROM ' . Lifecycle::table() . ' WHERE id = %d', $id ) );
	}

	public function test_list_shows_month_in_the_type_column_for_an_archive_row(): void {
		$this->row(
			array(
				'object_type'    => 'archive',
				'object_subtype' => 'month',
				'object_id'      => 202612,
			)
		);
		$this->exit_code( fn() => ( new Cli() )->list_( array(), array( 'format' => 'csv' ) ) );
		$rows = $this->csv();
		$this->assertSame( 'month', $rows[1][1] );
	}
}

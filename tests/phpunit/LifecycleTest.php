<?php
/**
 * Activation, upgrade, deactivation, uninstall and per-site tables (SPEC §9, §11, §14).
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus\Tests;

use Performant\IndexingStatus\Lifecycle;
use Performant\IndexingStatus\Status;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- schema checks in tests.

/**
 * Covers Lifecycle.
 */
class LifecycleTest extends WP_UnitTestCase {

	const COLUMNS = array(
		'id',
		'url_hash',
		'url',
		'object_type',
		'object_subtype',
		'object_id',
		'modified',
		'gone',
		'local_status',
		'local_detail',
		'local_checked',
		'google_verdict',
		'google_reason',
		'google_coverage',
		'google_last_crawl',
		'google_canonical',
		'google_user_canonical',
		'google_link',
		'google_checked',
		'indexnow_state',
		'indexnow_code',
		'indexnow_detail',
		'recheck',
		'indexnow_queued',
		'indexnow_sent',
		'indexnow_next_try',
		'indexnow_attempts',
	);

	public function set_up() {
		parent::set_up();
		// Real tables, not the suite's temporary ones: SHOW TABLES can't see a temporary table.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop_table();
		delete_option( Lifecycle::VERSION_OPTION );
		delete_option( Status::STATE_OPTION );
	}

	public function tear_down() {
		global $wpdb;
		$wpdb->query( 'ROLLBACK' ); // DROP TABLE commits: undo this test's writes first, or they leak into later tests.
		$this->drop_table();
		delete_option( Lifecycle::VERSION_OPTION );
		delete_option( Status::STATE_OPTION );
		delete_option( 'perfindex_keep_data' );
		parent::tear_down();
	}

	public function test_activation_creates_the_table_with_every_column_and_index() {
		Lifecycle::activate();

		$this->assertSame( self::COLUMNS, $this->columns() );
		$this->assertSame(
			array(
				'PRIMARY'        => array( 'id' ),
				'gone'           => array( 'gone' ),
				'google_reason'  => array( 'google_reason' ),
				'indexnow'       => array( 'indexnow_state', 'indexnow_next_try' ),
				'local_checked'  => array( 'local_checked' ),
				'local_status'   => array( 'local_status' ),
				'modified'       => array( 'modified' ),
				'object'         => array( 'object_type', 'object_id' ),
				'object_subtype' => array( 'object_subtype' ),
				'recheck'        => array( 'recheck' ),
				'url_hash'       => array( 'url_hash' ),
			),
			$this->indexes()
		);
		$this->assertSame( '1', (string) get_option( Lifecycle::VERSION_OPTION ) );
		$this->assertTrue( Lifecycle::ensure_table() );
	}

	public function test_activation_creates_the_event_log_table() {
		global $wpdb;
		Lifecycle::activate();

		$log = $wpdb->prefix . 'perfindex_log';
		$this->assertSame( array( 'id', 'created', 'kind', 'result', 'code', 'message', 'data' ), $wpdb->get_col( 'DESCRIBE ' . $log ) );
		$indexes = array();
		foreach ( (array) $wpdb->get_results( 'SHOW INDEX FROM ' . $log, ARRAY_A ) as $row ) {
			$indexes[ $row['Key_name'] ][ (int) $row['Seq_in_index'] - 1 ] = $row['Column_name'];
		}
		ksort( $indexes );
		$this->assertSame(
			array(
				'PRIMARY' => array( 'id' ),
				'created' => array( 'created' ),
				'kind'    => array( 'kind', 'id' ),
			),
			$indexes
		);
	}

	public function test_uninstall_drops_the_event_log_unless_data_is_kept() {
		global $wpdb;
		$log = $wpdb->prefix . 'perfindex_log';
		Lifecycle::activate();
		update_option( 'perfindex_keep_data', '1', false );
		Lifecycle::uninstall();
		$this->assertSame( $log, $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $log ) ) );

		update_option( 'perfindex_keep_data', '', false );
		Lifecycle::uninstall();
		$this->assertNull( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $log ) ) );
	}

	public function test_running_activation_twice_changes_nothing() {
		Lifecycle::activate();
		$columns = $this->describe();
		$indexes = $this->indexes();

		Lifecycle::activate();

		$this->assertSame( $columns, $this->describe() );
		$this->assertSame( $indexes, $this->indexes() );
		$this->assertSame( '1', (string) get_option( Lifecycle::VERSION_OPTION ) );
	}

	public function test_a_failed_create_is_stored_and_never_fatal() {
		$table = $this->table();
		$break = static function ( $query ) use ( $table ) {
			return str_starts_with( $query, 'CREATE TABLE ' . $table ) ? str_replace( $table, $table . ' broken', $query ) : $query;
		};
		add_filter( 'query', $break );

		$this->assertFalse( Lifecycle::create_tables() );

		remove_filter( 'query', $break );
		$this->assertFalse( get_option( Lifecycle::VERSION_OPTION ) );
		$this->assertNotEmpty( Status::state()['table_error'] ?? '' );
	}

	public function test_success_clears_a_stored_table_error() {
		Status::update_state( array( 'table_error' => 'old' ) );
		$this->assertTrue( Lifecycle::create_tables() );
		$this->assertNull( Status::state()['table_error'] );
	}

	public function test_maybe_upgrade_creates_the_table_when_the_version_is_missing() {
		Lifecycle::maybe_upgrade();
		$this->assertSame( self::COLUMNS, $this->columns() );
		$this->assertSame( '1', (string) get_option( Lifecycle::VERSION_OPTION ) );
	}

	/**
	 * SPEC §14 and CORE C12: an upgrade that runs again on a site already at the current version changes no row and no option.
	 */
	public function test_running_the_upgrade_twice_on_a_seeded_table_changes_no_row_and_no_option() {
		Lifecycle::activate();
		global $wpdb;
		$table = $this->table();
		$wpdb->insert( // phpcs:ignore WordPress.DB
			$table,
			array(
				'url_hash'     => md5( home_url( '/idempotent/' ) ),
				'url'          => home_url( '/idempotent/' ),
				'object_type'  => 'post',
				'object_id'    => 7,
				'local_status' => 'indexable',
			)
		);
		update_option( 'perfindex_skip_patterns', 'x', false );
		$options = static fn() => $wpdb->get_results( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE 'perfindex%' ORDER BY option_name", ARRAY_A ); // phpcs:ignore WordPress.DB
		$rows    = static fn() => $wpdb->get_results( "SELECT * FROM {$table} ORDER BY id", ARRAY_A ); // phpcs:ignore WordPress.DB
		$before  = array( $rows(), $options() );

		Lifecycle::maybe_upgrade();
		Lifecycle::maybe_upgrade();

		$this->assertSame( $before, array( $rows(), $options() ) );
	}

	public function test_activation_makes_no_request_and_schedules_nothing() {
		$requests = 0;
		$spy      = static function ( $pre ) use ( &$requests ) {
			++$requests;
			return $pre;
		};
		add_filter( 'pre_http_request', $spy );
		$cron = _get_cron_array();

		Lifecycle::activate();

		remove_filter( 'pre_http_request', $spy );
		$this->assertSame( 0, $requests );
		$this->assertSame( $cron, _get_cron_array() );
	}

	public function test_deactivation_keeps_the_table_and_options() {
		Lifecycle::activate();
		update_option( 'perfindex_indexnow_on', '1' );

		Lifecycle::deactivate();

		$this->assertSame( self::COLUMNS, $this->columns() );
		$this->assertSame( '1', (string) get_option( Lifecycle::VERSION_OPTION ) );
		$this->assertSame( '1', get_option( 'perfindex_indexnow_on' ) );
		delete_option( 'perfindex_indexnow_on' );
	}

	/**
	 * `cleanup --network` only runs on a network, so a single site never reads the option: no query on admin loads (SPEC §10).
	 */
	public function test_a_single_site_is_never_cleaned_and_never_asks() {
		if ( is_multisite() ) {
			$this->markTestSkipped( 'Single site only.' );
		}
		global $wpdb;
		update_site_option( 'perfindex_cleaned', time() );
		wp_cache_flush();
		$before = $wpdb->num_queries;
		$this->assertFalse( Lifecycle::cleaned() );
		$this->assertSame( $before, $wpdb->num_queries );
		delete_site_option( 'perfindex_cleaned' );
	}

	public function test_uninstall_leaves_nothing_behind() {
		Lifecycle::activate();
		$this->store_everything();

		Lifecycle::uninstall();

		$this->assertSame( array(), $this->leftover_options() );
		$this->assertSame( array(), $this->leftover_cron() );
		$this->assertNull( $this->table_exists() );
	}

	/**
	 * Action Scheduler keeps a group's name in its own table after the actions go; the leftover scan sees it (QUALITY §3.1).
	 */
	public function test_uninstall_removes_our_action_scheduler_actions_and_group() {
		if ( ! function_exists( 'as_enqueue_async_action' ) ) {
			$this->markTestSkipped( 'Action Scheduler is not loaded (WOOCOMMERCE=on).' );
		}
		global $wpdb;
		Lifecycle::activate();
		as_enqueue_async_action( 'perfindex_job', array( 'x' ), 'perfindex' );
		as_schedule_single_action( time() + 3600, 'perfindex_job', array( 'y' ), 'perfindex' );
		$other = as_enqueue_async_action( 'some_other_hook', array(), 'some_other_group' );
		$slugs = "SELECT slug FROM {$wpdb->prefix}actionscheduler_groups WHERE slug = 'perfindex'";
		$this->assertSame( 'perfindex', $wpdb->get_var( $slugs ), 'The group exists before uninstall.' );

		Lifecycle::uninstall();

		$this->assertNull( $wpdb->get_var( $slugs ) );
		$this->assertSame( array(), as_get_scheduled_actions( array( 'group' => 'perfindex' ), 'ids' ) );
		$this->assertSame( array( $other ), array_values( as_get_scheduled_actions( array( 'group' => 'some_other_group' ), 'ids' ) ), 'Other plugins\' actions stay.' );
		as_unschedule_all_actions( '', array(), 'some_other_group' );
	}

	public function test_uninstall_with_keep_data_keeps_the_table_and_deletes_the_google_key() {
		Lifecycle::activate();
		$this->store_everything();
		update_option( 'perfindex_keep_data', '1', false );

		Lifecycle::uninstall();

		$this->assertSame( $this->table(), $this->table_exists() );
		$this->assertFalse( get_option( 'perfindex_google_key' ) );
	}

	/**
	 * Per-site tables on multisite (SPEC §11).
	 *
	 * @group multisite
	 */
	public function test_a_new_site_gets_its_own_table_and_a_deleted_site_keeps_nothing() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		global $wpdb;
		$site_id = wp_insert_site(
			array(
				'domain' => 'example.org',
				'path'   => '/perfindex-' . wp_rand() . '/',
			)
		);
		$this->assertIsInt( $site_id );
		$table = $wpdb->get_blog_prefix( $site_id ) . 'perfindex_urls';
		$this->assertSame( $table, $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) );

		switch_to_blog( $site_id );
		$this->store_everything();
		$options = $wpdb->options;
		restore_current_blog();

		wp_delete_site( $site_id );

		$this->assertNull( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) );
		$this->assertNull( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $options ) ) );
	}

	/**
	 * Three sites, one with "Keep data": a network uninstall cleans all (SPEC §14).
	 *
	 * @group multisite
	 */
	public function test_network_uninstall_walks_every_site_and_honours_keep_data() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		global $wpdb;
		$ids = $this->three_sites();
		switch_to_blog( $ids[1] );
		update_option( 'perfindex_keep_data', '1', false );
		restore_current_blog();

		Lifecycle::uninstall();

		foreach ( $ids as $i => $id ) {
			$table = $wpdb->get_blog_prefix( $id ) . 'perfindex_urls';
			$log   = $wpdb->get_blog_prefix( $id ) . 'perfindex_log';
			$kept  = 1 === $i;
			$this->assertSame( $kept ? $table : null, $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) );
			$this->assertSame( $kept ? $log : null, $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $log ) ) );
			switch_to_blog( $id );
			foreach ( array( 'perfindex_indexnow_on', 'perfindex_google_key', 'perfindex_job_inventory', 'perfindex_state' ) as $option ) {
				$this->assertFalse( get_option( $option ), $option );
			}
			$this->assertFalse( get_transient( 'perfindex_robots' ) );
			$this->assertFalse( wp_next_scheduled( 'perfindex_drain' ) );
			restore_current_blog();
		}
	}

	/**
	 * A network uninstall on a cleaned network or a later activation.
	 *
	 * @group multisite
	 */
	public function test_uninstall_walks_no_site_when_cleaned_and_deletes_the_option() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$ids = $this->three_sites();
		update_site_option( 'perfindex_cleaned', time() );

		Lifecycle::uninstall();

		switch_to_blog( $ids[0] );
		$this->assertSame( 'x', get_option( 'perfindex_google_key' ) );
		restore_current_blog();
		$this->assertFalse( get_site_option( 'perfindex_cleaned', false ) );
	}

	/**
	 * A network uninstall on a cleaned network or a later activation.
	 *
	 * @group multisite
	 */
	public function test_while_cleaned_no_table_is_made_and_activation_clears_it() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		global $wpdb;
		update_site_option( 'perfindex_cleaned', time() );
		$this->drop_table();
		delete_option( 'perfindex_db_version' );
		$this->assertFalse( Lifecycle::ensure_table() );
		$this->assertFalse( Lifecycle::create_tables() );
		$this->assertNull( $this->table_exists() );

		$site_id = wp_insert_site(
			array(
				'domain' => 'example.org',
				'path'   => '/perfindex-' . wp_rand() . '/',
			)
		);
		$this->assertNull( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->get_blog_prefix( $site_id ) . 'perfindex_urls' ) ) );

		Lifecycle::activate();
		$this->assertFalse( get_site_option( 'perfindex_cleaned', false ) );
		$this->assertSame( $this->table(), $this->table_exists() );
	}

	/**
	 * Create two more sites and store data on all three; their ids, the main site first.
	 *
	 * @return int[]
	 */
	private function three_sites(): array {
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
			$this->store_everything();
			restore_current_blog();
		}
		return $ids;
	}

	public function test_uninstall_deletes_the_skip_patterns() {
		Lifecycle::activate();
		add_option( 'perfindex_skip_patterns', '/cart/', '', false );
		global $wpdb;
		$this->assertSame( 'off', $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", 'perfindex_skip_patterns' ) ) ); // phpcs:ignore WordPress.DB
		Lifecycle::uninstall();
		$this->assertFalse( get_option( 'perfindex_skip_patterns' ) );
	}

	private function store_everything(): void {
		foreach ( array( 'perfindex_indexnow_on', 'perfindex_indexnow_key', 'perfindex_google_key', 'perfindex_google_property', 'perfindex_skip_patterns', 'perfindex_job_inventory' ) as $option ) {
			update_option( $option, 'x', false );
		}
		Status::update_state( array( 'checked' => true ) );
		set_transient( 'perfindex_google_token', 'x', 60 );
		set_transient( 'perfindex_google_done', 'x', 60 );
		set_transient( 'perfindex_robots', 'x', 60 );
		set_transient( 'perfindex_log_error', 'x', 60 );
		wp_schedule_single_event( time() + 60, 'perfindex_drain' );
	}

	private function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'perfindex_urls';
	}

	private function drop_table(): void {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . 'perfindex_log' );
		$wpdb->query( 'DROP TABLE IF EXISTS ' . $this->table() );
	}

	private function table_exists(): ?string {
		global $wpdb;
		return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $this->table() ) );
	}

	private function describe(): array {
		global $wpdb;
		return (array) $wpdb->get_results( 'DESCRIBE ' . $this->table(), ARRAY_A );
	}

	private function columns(): array {
		return array_column( $this->describe(), 'Field' );
	}

	private function indexes(): array {
		global $wpdb;
		$indexes = array();
		foreach ( (array) $wpdb->get_results( 'SHOW INDEX FROM ' . $this->table(), ARRAY_A ) as $row ) {
			$indexes[ $row['Key_name'] ][ (int) $row['Seq_in_index'] - 1 ] = $row['Column_name'];
		}
		ksort( $indexes );
		return $indexes;
	}

	private function leftover_options(): array {
		global $wpdb;
		wp_cache_flush();
		return $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", '%perfindex%' ) );
	}

	private function leftover_cron(): array {
		$hooks = array();
		foreach ( (array) _get_cron_array() as $events ) {
			$hooks = array_merge( $hooks, array_filter( array_keys( (array) $events ), static fn( $hook ) => str_starts_with( (string) $hook, 'perfindex_' ) ) );
		}
		return $hooks;
	}

	/**
	 * Upgrading from v0.1 keeps its promises: a v0.1 site upgrades with every row and result unchanged, gets no archive
	 * row, schedules nothing and makes no request; the archive rows come with the next inventory.
	 */
	public function test_an_upgrade_from_v0_1_keeps_every_row_and_adds_archives_only_at_the_next_inventory() {
		Lifecycle::activate();
		global $wpdb;
		$table = $this->table();
		$wpdb->query( "DELETE FROM {$table}" ); // phpcs:ignore WordPress.DB
		$rows = array(
			array( 'home', '', 0, 'indexable', 'pass', 'sent' ),
			array( 'post', 'post', 11, 'indexable', 'pass', 'queued' ),
			array( 'post', 'page', 12, 'noindex', null, 'none' ),
			array( 'term', 'category', 3, 'redirect', 'fail', 'failed' ),
		);
		foreach ( $rows as $n => $row ) {
			$url = home_url( "/v01-$n/" );
			$wpdb->insert( // phpcs:ignore WordPress.DB
				$table,
				array(
					'url_hash'       => md5( $url ),
					'url'            => $url,
					'object_type'    => $row[0],
					'object_subtype' => $row[1],
					'object_id'      => $row[2],
					'local_status'   => $row[3],
					'google_verdict' => $row[4],
					'indexnow_state' => $row[5],
				)
			);
		}
		$before = $wpdb->get_results( "SELECT * FROM {$table} ORDER BY id", ARRAY_A ); // phpcs:ignore WordPress.DB
		update_option( Lifecycle::VERSION_OPTION, 1 );
		delete_option( 'perfindex_skip_patterns' );

		$requests = 0;
		$spy      = static function ( $pre ) use ( &$requests ) {
			++$requests;
			return $pre;
		};
		add_filter( 'pre_http_request', $spy );
		$cron = _get_cron_array();
		Lifecycle::maybe_upgrade();

		$this->assertSame( '1', (string) get_option( Lifecycle::VERSION_OPTION ), 'DB_VERSION stays 1' );
		$this->assertSame( 1, Lifecycle::DB_VERSION );
		$this->assertSame( $before, $wpdb->get_results( "SELECT * FROM {$table} ORDER BY id", ARRAY_A ) ); // phpcs:ignore WordPress.DB
		$this->assertSame( 0, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE object_type = 'archive'" ) ); // phpcs:ignore WordPress.DB
		$this->assertSame( 0, $requests );
		$this->assertSame( $cron, _get_cron_array() );

		// SPEC §11: the upgrade is followed by an admin page load, which must leave every row and result as they were.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		ob_start();
		\Performant\IndexingStatus\Admin\Screen::render();
		ob_end_clean();
		remove_filter( 'pre_http_request', $spy );

		$this->assertSame( $before, $wpdb->get_results( "SELECT * FROM {$table} ORDER BY id", ARRAY_A ), 'The admin load changes no row or result.' ); // phpcs:ignore WordPress.DB
		$this->assertSame( 0, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE object_type = 'archive'" ), 'The admin load adds no archive row.' ); // phpcs:ignore WordPress.DB
		$this->assertSame( 0, $requests, 'The admin load makes no request.' );
		$this->assertSame( $cron, _get_cron_array(), 'The admin load schedules nothing.' );

		self::factory()->post->create( array( 'post_date' => '2026-12-05 10:00:00' ) );
		\Performant\IndexingStatus\Core\Jobs::register(
			'inventory',
			array(
				'callback'   => array( \Performant\IndexingStatus\Jobs\InventoryJob::class, 'batch' ),
				'time_limit' => 20,
			)
		);
		\Performant\IndexingStatus\Core\Jobs::start( 'inventory' );
		while ( \Performant\IndexingStatus\Core\Jobs::run_batch( 'inventory' ) ) {} // phpcs:ignore
		$this->assertGreaterThan( 0, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE object_type = 'archive'" ) ); // phpcs:ignore WordPress.DB
	}
}

<?php
/**
 * The five-minute drain: scheduling, the check step and the clean-up step (SPEC F4).
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus\Tests\Jobs;

use Performant\IndexingStatus\Core\Jobs;
use Performant\IndexingStatus\Jobs\Drain;
use Performant\IndexingStatus\Jobs\LocalCheckJob;
use Performant\IndexingStatus\Lifecycle;
use Performant\IndexingStatus\Status;
use Performant\IndexingStatus\Urls;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- our own table in tests.

/**
 * Covers Jobs\Drain.
 */
class DrainTest extends WP_UnitTestCase {

	/**
	 * Requested URLs.
	 *
	 * @var string[]
	 */
	private array $calls = array();

	public function set_up(): void {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		Lifecycle::create_tables();
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . Lifecycle::table() );
		$wpdb->query( 'DELETE FROM ' . Lifecycle::log_table() );
		delete_option( Status::STATE_OPTION );
		delete_option( 'perfindex_indexnow_on' );
		delete_option( Jobs::OPTION . 'local_check' );
		delete_option( Jobs::OPTION . 'inventory' );
		delete_transient( 'perfindex_robots' );
		wp_clear_scheduled_hook( Drain::HOOK );
		LocalCheckJob::$interval = 0.0;
		$this->calls             = array();
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) {
				$this->calls[] = $url;
				return array(
					'headers'  => array(),
					'body'     => '<html><head></head></html>',
					'response' => array(
						'code'    => 200,
						'message' => '',
					),
					'cookies'  => array(),
				);
			},
			10,
			3
		);
	}

	public function tear_down(): void {
		global $wpdb;
		$wpdb->query( 'ROLLBACK' ); // DROP TABLE commits: undo this test's writes first, or they leak into later tests.
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Lifecycle::table() );
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Lifecycle::log_table() );
		delete_option( Lifecycle::VERSION_OPTION );
		delete_option( 'perfindex_indexnow_on' );
		wp_clear_scheduled_hook( Drain::HOOK );
		LocalCheckJob::$interval = 1.0;
		parent::tear_down();
	}

	/**
	 * How many scheduled events the drain hook has.
	 */
	private function drain_events(): int {
		$n = 0;
		foreach ( (array) _get_cron_array() as $events ) {
			$n += count( (array) ( $events[ Drain::HOOK ] ?? array() ) );
		}
		return $n;
	}

	/**
	 * Add a row for /p<n>/.
	 *
	 * @param int   $n      Number.
	 * @param array $fields Extra columns.
	 */
	private function row( int $n, array $fields = array() ): int {
		return Urls::insert(
			array_merge(
				array(
					'url'         => home_url( "/p{$n}/" ),
					'object_type' => 'other',
				),
				$fields
			)
		);
	}

	public function test_activation_on_a_fresh_site_schedules_nothing(): void {
		Lifecycle::activate();
		$this->assertFalse( wp_next_scheduled( Drain::HOOK ) );
	}

	public function test_ensure_scheduled_schedules_once_after_a_check_ran(): void {
		Status::update_state( array( 'check_ran' => true ) );
		Drain::ensure_scheduled();
		Drain::ensure_scheduled();
		$this->assertSame( 1, $this->drain_events() );
	}

	public function test_ensure_scheduled_schedules_nothing_while_indexnow_and_check_are_off(): void {
		Drain::ensure_scheduled();
		$this->assertFalse( wp_next_scheduled( Drain::HOOK ) );
	}

	public function test_ensure_scheduled_schedules_when_indexnow_is_on(): void {
		update_option( 'perfindex_indexnow_on', 1 );
		Drain::ensure_scheduled();
		$this->assertNotFalse( wp_next_scheduled( Drain::HOOK ) );
	}

	public function test_deactivation_stops_it_and_activation_schedules_it_again(): void {
		Lifecycle::activate();
		Status::update_state( array( 'check_ran' => true ) );
		Drain::ensure_scheduled();
		Lifecycle::deactivate();
		$this->assertFalse( wp_next_scheduled( Drain::HOOK ) );
		Lifecycle::activate();
		$this->assertSame( 1, $this->drain_events() );
	}

	public function test_a_flagged_post_is_checked_and_its_row_cleared(): void {
		Status::update_state( array( 'check_ran' => true ) );
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$row     = Urls::find_by_object( 'post', $post_id );
		$this->assertSame( '1', (string) $row['recheck'] );

		Drain::run();

		$row = Urls::find( (int) $row['id'] );
		$this->assertNotNull( $row['local_checked'] );
		$this->assertSame( '0', (string) $row['recheck'] );
	}

	public function test_a_row_never_checked_and_not_flagged_is_left_alone(): void {
		$id = $this->row(
			1,
			array(
				'local_status' => 'new',
				'recheck'      => 0,
			)
		);

		Drain::run();

		$row = Urls::find( $id );
		$this->assertNull( $row['local_checked'] );
		$this->assertSame( array(), $this->calls );
	}

	public function test_nothing_is_checked_while_the_local_check_runs(): void {
		$id = $this->row( 1, array( 'recheck' => 1 ) );
		Jobs::register(
			'local_check',
			array(
				'callback'   => array( LocalCheckJob::class, 'batch' ),
				'time_limit' => 20,
			)
		);
		Jobs::start( 'local_check' );

		Drain::run();

		$this->assertSame( array(), $this->calls );
		$this->assertSame( '1', (string) Urls::find( $id )['recheck'] );
	}

	public function test_a_gone_row_is_deleted_by_the_next_run(): void {
		$id = $this->row( 1, array( 'gone' => 1 ) );

		Drain::run();

		$this->assertNull( Urls::find( $id ) );
	}

	public function test_the_tracked_rows_are_trimmed_to_the_cap(): void {
		add_filter( 'perfindex_max_urls', static fn() => 3 );
		for ( $n = 1; $n <= 5; $n++ ) {
			$this->row( $n );
		}

		Drain::run();

		global $wpdb;
		$this->assertSame( 3, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Lifecycle::table() . ' WHERE gone = 0' ) );
	}

	public function test_the_ping_step_fires_its_action_when_a_row_is_queued(): void {
		$fired = 0;
		add_action(
			'perfindex_drain_ping',
			static function () use ( &$fired ): void {
				++$fired;
			}
		);
		$this->row( 1, array( 'indexnow_state' => 'queued' ) );

		Drain::run();

		$this->assertSame( 1, $fired );
	}

	public function test_the_ping_step_fires_for_a_retry_that_is_due_and_not_before(): void {
		$fired = 0;
		add_action(
			'perfindex_drain_ping',
			static function () use ( &$fired ): void {
				++$fired;
			}
		);
		$id = $this->row(
			1,
			array(
				'indexnow_state'    => 'waiting',
				'indexnow_next_try' => gmdate( 'Y-m-d H:i:s', time() + 600 ),
			)
		);

		Drain::run();
		$this->assertSame( 0, $fired );

		Urls::update( $id, array( 'indexnow_next_try' => gmdate( 'Y-m-d H:i:s', time() - 1 ) ) );
		Drain::run();
		$this->assertSame( 1, $fired );
	}

	public function test_an_idle_run_with_indexnow_on_makes_at_most_two_queries_of_ours(): void {
		update_option( 'perfindex_indexnow_on', 1 );
		$this->row( 1, array( 'indexnow_state' => 'sent' ) );
		$this->row( 2 );
		$queries = 0;
		add_filter(
			'query',
			static function ( $sql ) use ( &$queries ) {
				if ( str_contains( $sql, Lifecycle::table() ) ) {
					++$queries;
				}
				return $sql;
			}
		);

		Drain::run();

		$this->assertLessThanOrEqual( 2, $queries );
		$this->assertSame( array(), $this->calls );
	}

	public function test_an_idle_run_makes_at_most_two_queries_of_ours(): void {
		$this->row( 1 );
		$this->row( 2 );
		$queries = 0;
		add_filter(
			'query',
			static function ( $sql ) use ( &$queries ) {
				if ( str_contains( $sql, Lifecycle::table() ) ) {
					++$queries;
				}
				return $sql;
			}
		);

		Drain::run();

		$this->assertLessThanOrEqual( 2, $queries );
	}
}

<?php
/**
 * The status header's lines, their order and their counts (SPEC F8, CORE C3).
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus\Tests;

use Performant\IndexingStatus\Google\Credentials;
use Performant\IndexingStatus\IndexNow\Log;
use Performant\IndexingStatus\Lifecycle;
use Performant\IndexingStatus\Status;
use Performant\IndexingStatus\Urls;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- reading our own table in tests.

/**
 * Covers Status::header() and Status::counts().
 */
class StatusTest extends WP_UnitTestCase {

	const LAST_CHECK = '2026-12-19 10:00:00';

	/**
	 * Start from an empty table and no state, with the cap at its default.
	 */
	public function set_up() {
		parent::set_up();
		// Real tables, not the suite's temporary ones: the counts query needs the real table.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		Lifecycle::create_tables();
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . Lifecycle::table() );
		delete_option( Status::STATE_OPTION );
		delete_option( Credentials::OPTION );
		update_option( 'blog_public', '1' );
		Status::forget_counts();
	}

	/**
	 * Drop the real table so no other test sees it.
	 */
	public function tear_down() {
		global $wpdb;
		remove_all_filters( 'perfindex_max_urls' );
		$wpdb->query( 'ROLLBACK' ); // DROP TABLE commits: undo this test's writes first, or they leak into later tests.
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Lifecycle::table() );
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Lifecycle::log_table() );
		delete_option( Lifecycle::VERSION_OPTION );
		parent::tear_down();
	}

	/**
	 * Insert a tracked row with a local status.
	 *
	 * @param string $status Local status.
	 * @param int    $gone   Whether the row is gone.
	 */
	private function row( string $status, int $gone = 0 ): void {
		Urls::insert(
			array(
				'url'          => 'https://example.org/' . uniqid( '', true ) . '/',
				'object_type'  => 'post',
				'object_id'    => 1,
				'local_status' => $status,
				'gone'         => $gone,
			)
		);
	}

	/**
	 * The text of a last check, as the header prints its date.
	 */
	private function last_check_date(): string {
		return wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) strtotime( self::LAST_CHECK . ' UTC' ) );
	}

	/**
	 * One line alone: given only its condition, the header shows its key, colour, text and fix.
	 *
	 * @return array<string, array{0: string, 1: array<string, mixed>, 2: string, 3: string, 4: string}>
	 */
	public function line_provider(): array {
		return array(
			'table_error'  => array( 'table_error', array( 'table_error' => 'Table is missing' ), 'red', "The plugin's table could not be created: Table is missing", 'Deactivate and activate the plugin again; if this message stays, ask your host whether the database user may create tables.' ),
			'blog_public'  => array( 'blog_public', array(), 'red', 'WordPress is asking search engines not to index this site', "Settings → Reading → untick 'Discourage search engines'" ),
			'indexnow_key' => array( 'indexnow_key', array( 'indexnow_403' => 'https://example.org/abc.txt' ), 'amber', 'IndexNow could not read the key file at https://example.org/abc.txt', Log::FIX_403 ),
			'unreachable'  => array( 'unreachable', array( 'self_unreachable' => 'cURL error 7' ), 'amber', 'This site could not reach itself: cURL error 7', 'Your host may block requests from the site to itself. See Site Health → Status → loopback requests.' ),
			'cap'          => array( 'cap', array( 'total_urls' => 27 ), 'amber', '20 of 27 URLs are tracked', 'Only the most recently changed pages are tracked. A developer can raise the limit with the `perfindex_max_urls` filter.' ),
			'checked'      => array( 'checked', array( 'last_check' => self::LAST_CHECK ), 'green', '', '' ),
			'empty'        => array( 'empty', array(), 'grey', 'Nothing checked yet. Check now reads each public page the way a search engine would. It contacts only this site.', '' ),
		);
	}

	/**
	 * Each line, given only its own condition.
	 *
	 * @dataProvider line_provider
	 *
	 * @param string               $key    The line's key.
	 * @param array<string, mixed> $state  Run state to set.
	 * @param string               $colour Expected colour.
	 * @param string               $text   Expected text ('' = not compared; see the checked case).
	 * @param string               $fix    Expected fix ('' when none).
	 */
	public function test_each_line_alone( string $key, array $state, string $colour, string $text, string $fix ): void {
		if ( 'cap' === $key ) {
			add_filter( 'perfindex_max_urls', fn() => 20 );
			for ( $i = 0; $i < 20; $i++ ) {
				$this->row( 'new' );
			}
		}
		if ( 'blog_public' === $key ) {
			update_option( 'blog_public', '0' );
		}
		if ( 'checked' === $key ) {
			$this->row( 'indexable' );
			$text = sprintf( 'Last check %s: 1 can be indexed, 0 can\'t', $this->last_check_date() );
		}
		Status::update_state( $state );

		$header = Status::header();

		$this->assertSame( $key, $header['key'] );
		$this->assertSame( $colour, $header['colour'] );
		$this->assertSame( $text, $header['text'] );
		$this->assertSame( $fix, $header['fix'] );
	}

	/**
	 * The red line after `cleanup --network`, which only runs on a network.
	 *
	 * @group multisite
	 */
	public function test_the_cleaned_line_is_first_and_red() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'cleanup --network only runs on a network; a single site never reads the option.' );
		}
		update_site_option( 'perfindex_cleaned', time() );
		Status::update_state( array( 'table_error' => 'x' ) );
		$header = Status::header();
		$this->assertSame( 'cleaned', $header['key'] );
		$this->assertSame( 'red', $header['colour'] );
		$this->assertSame( "The plugin's data was removed with `wp performant-indexing cleanup --network`. Delete the plugin, or deactivate and activate it again to start over.", $header['text'] );
		delete_site_option( 'perfindex_cleaned' );
	}

	public function test_table_error_wins_over_blog_public() {
		update_option( 'blog_public', '0' );
		Status::update_state( array( 'table_error' => 'x' ) );
		$this->assertSame( 'table_error', Status::header()['key'] );
	}

	public function test_blog_public_wins_over_unreachable() {
		update_option( 'blog_public', '0' );
		Status::update_state( array( 'self_unreachable' => 'x' ) );
		$this->assertSame( 'blog_public', Status::header()['key'] );
	}

	public function test_blog_public_wins_over_the_key_file_line() {
		update_option( 'blog_public', '0' );
		Status::update_state( array( 'indexnow_403' => 'https://example.org/abc.txt' ) );
		$this->assertSame( 'blog_public', Status::header()['key'] );
		$this->assertSame( 'red', Status::header()['colour'] );
	}

	public function test_the_key_file_line_wins_over_unreachable_and_the_next_line_applies_once_cleared() {
		Status::update_state(
			array(
				'indexnow_403'     => 'https://example.org/abc.txt',
				'self_unreachable' => 'x',
			)
		);
		$this->assertSame( 'indexnow_key', Status::header()['key'] );

		Status::update_state( array( 'indexnow_403' => null ) );

		$this->assertSame( 'unreachable', Status::header()['key'] );
	}

	public function test_unreachable_wins_over_cap() {
		add_filter( 'perfindex_max_urls', fn() => 1 );
		$this->row( 'new' );
		$this->row( 'new' );
		Status::update_state(
			array(
				'self_unreachable' => 'x',
				'total_urls'       => 5,
			)
		);
		$this->assertSame( 'unreachable', Status::header()['key'] );
	}

	public function test_cap_wins_over_checked() {
		add_filter( 'perfindex_max_urls', fn() => 1 );
		$this->row( 'indexable' );
		$this->row( 'new' );
		Status::update_state(
			array(
				'total_urls' => 5,
				'last_check' => self::LAST_CHECK,
			)
		);
		$this->assertSame( 'cap', Status::header()['key'] );
	}

	public function test_checked_counts_indexable_and_not_indexable() {
		$this->row( 'indexable' );
		$this->row( 'indexable' );
		$this->row( 'noindex' );
		$this->row( 'password' );
		$this->row( 'new' );
		$this->row( 'noindex', 1 );
		Status::update_state( array( 'last_check' => self::LAST_CHECK ) );

		$this->assertSame(
			sprintf( 'Last check %s: 2 can be indexed, 2 can\'t', $this->last_check_date() ),
			Status::header()['text']
		);
	}

	public function test_empty_line_when_table_is_missing_and_nothing_is_set() {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Lifecycle::table() );
		update_option( 'blog_public', '1' );
		$header = Status::header();
		$this->assertSame( 'empty', $header['key'] );
		$this->assertSame( array(), Status::counts() );
	}

	public function test_header_without_counting_line_makes_no_count_query() {
		global $wpdb;
		Status::update_state( array( 'self_unreachable' => 'x' ) );
		$before = $wpdb->num_queries;
		Status::header();
		$this->assertSame( $before, $wpdb->num_queries );
	}

	public function test_header_with_counting_line_makes_one_count_query() {
		global $wpdb;
		Status::update_state( array( 'last_check' => self::LAST_CHECK ) );
		$before = $wpdb->num_queries;
		Status::header();
		$this->assertSame( $before + 1, $wpdb->num_queries );
	}

	/**
	 * A stored key file, as F7 leaves it; only its client_email is read here.
	 */
	private function store_key(): void {
		$key = array(
			'client_email' => 'svc@p.iam.gserviceaccount.com',
			'private_key'  => 'unused',
		);
		update_option( Credentials::OPTION, (string) wp_json_encode( $key ), false );
	}

	/**
	 * Set a Google limit that Google's answer stored, the given number of seconds ago.
	 *
	 * @param string $kind        quota or unreachable.
	 * @param int    $seconds_ago How long ago the limit was stored.
	 */
	private function limited( string $kind, int $seconds_ago ): void {
		Status::update_state(
			array(
				'google_limited' => array(
					'kind' => $kind,
					'time' => gmdate( 'Y-m-d H:i:s', time() - $seconds_ago ),
				),
			)
		);
	}

	public function test_google_denied_with_a_key_is_red_and_names_the_address() {
		$this->store_key();
		Status::update_state( array( 'google_denied' => self::LAST_CHECK ) );
		$header = Status::header();
		$this->assertSame( 'google_denied', $header['key'] );
		$this->assertSame( 'red', $header['colour'] );
		$this->assertSame( 'The key no longer has access to this property', $header['text'] );
		$this->assertSame( 'In Search Console → Settings → Users and permissions, add svc@p.iam.gserviceaccount.com.', $header['fix'] );
	}

	public function test_google_denied_is_not_shown_once_the_key_is_gone() {
		Status::update_state( array( 'google_denied' => self::LAST_CHECK ) );
		$this->assertNotSame( 'google_denied', Status::header()['key'] );
	}

	public function test_blog_public_wins_over_google_denied() {
		$this->store_key();
		Status::update_state( array( 'google_denied' => self::LAST_CHECK ) );
		update_option( 'blog_public', '0' );
		$this->assertSame( 'blog_public', Status::header()['key'] );
	}

	public function test_google_denied_wins_over_the_cap_line() {
		$this->store_key();
		add_filter( 'perfindex_max_urls', fn() => 20 );
		Status::update_state(
			array(
				'google_denied' => self::LAST_CHECK,
				'total_urls'    => 27,
			)
		);
		$this->assertSame( 'google_denied', Status::header()['key'] );
	}

	public function test_google_quota_limit_is_amber_for_a_day() {
		$this->limited( 'quota', HOUR_IN_SECONDS );
		$header = Status::header();
		$this->assertSame( 'google_limited', $header['key'] );
		$this->assertSame( 'amber', $header['colour'] );
		$this->assertSame( "Google's daily limit for this property is used up (2,000 inspections a day, shared with every tool). Try again tomorrow.", $header['text'] );
		$this->assertSame( '', $header['fix'] );
	}

	public function test_google_quota_limit_is_not_shown_after_24_hours() {
		$this->limited( 'quota', 25 * HOUR_IN_SECONDS );
		$this->assertNotSame( 'google_limited', Status::header()['key'] );
	}

	public function test_google_unreachable_limit_says_google_is_not_answering() {
		$this->limited( 'unreachable', HOUR_IN_SECONDS );
		$header = Status::header();
		$this->assertSame( 'google_limited', $header['key'] );
		$this->assertSame( "Google isn't answering. Try again later.", $header['text'] );
	}

	public function test_google_limit_wins_over_the_cap_line() {
		add_filter( 'perfindex_max_urls', fn() => 20 );
		Status::update_state( array( 'total_urls' => 27 ) );
		$this->limited( 'quota', HOUR_IN_SECONDS );
		$this->assertSame( 'google_limited', Status::header()['key'] );
	}

	public function test_self_unreachable_wins_over_google_limit() {
		Status::update_state( array( 'self_unreachable' => 'cURL error 7' ) );
		$this->limited( 'quota', HOUR_IN_SECONDS );
		$this->assertSame( 'unreachable', Status::header()['key'] );
	}
}

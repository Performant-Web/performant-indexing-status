<?php
/**
 * IndexNow\Log: ping entries, their URLs, and the text and fix for each answer (SPEC F5).
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus\Tests\IndexNow;

use Performant\IndexingStatus\Core\Events;
use Performant\IndexingStatus\IndexNow\Log;
use Performant\IndexingStatus\Lifecycle;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders -- our own table in tests.

/**
 * Covers IndexNow\Log.
 */
class LogTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		// Real tables, not the suite's temporary ones.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Lifecycle::log_table() );
		Lifecycle::create_tables();
	}

	public function tear_down() {
		global $wpdb;
		$wpdb->query( 'ROLLBACK' ); // DROP TABLE commits: undo this test's writes first, or they leak into later tests.
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Lifecycle::log_table() );
		delete_option( Lifecycle::VERSION_OPTION );
		parent::tear_down();
	}

	/**
	 * A ping entry as the sender would write it: kind indexnow, the count and first URL in its data.
	 *
	 * @param int $code The response code.
	 * @return int The entry's id.
	 */
	private function ping( int $code ): int {
		return Events::record(
			Log::KIND,
			200 === $code ? 'ok' : 'failed',
			'POST api.indexnow.org: ' . $code,
			array(
				'count'     => 1,
				'first_url' => 'https://example.org/a/',
			),
			$code
		);
	}

	public function test_attach_adds_the_urls_and_entries_lists_them() {
		$id = Events::record(
			Log::KIND,
			'ok',
			'POST api.indexnow.org: 200',
			array(
				'count'     => 3,
				'first_url' => 'https://example.org/a/',
				'ms'        => 120,
			),
			200
		);

		Log::attach( $id, array( 'https://example.org/a/', 'https://example.org/b/', 'https://example.org/c/' ) );

		$entries = Log::entries();
		$this->assertCount( 1, $entries );
		$this->assertSame( $id, $entries[0]['id'] );
		$this->assertSame( 3, $entries[0]['count'] );
		$this->assertSame( 'https://example.org/a/', $entries[0]['first_url'] );
		$this->assertCount( 3, $entries[0]['urls'] );
		$this->assertSame( 'https://example.org/c/', $entries[0]['urls'][2] );
		$this->assertSame( 200, $entries[0]['code'] );
		$this->assertSame( 120, $entries[0]['ms'] );
		$this->assertSame( 'Sent', $entries[0]['text'] );
		$this->assertSame( '', $entries[0]['fix'] );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $entries[0]['time'] );
	}

	public function test_count_and_first_url_fall_back_to_the_urls_when_the_data_lacks_them() {
		$id = Events::record( Log::KIND, 'ok', 'POST api.indexnow.org: 200', array(), 200 );

		Log::attach( $id, array( 'https://example.org/a/', 'https://example.org/b/' ) );

		$this->assertSame( 2, Log::entries()[0]['count'] );
		$this->assertSame( 'https://example.org/a/', Log::entries()[0]['first_url'] );
	}

	public function test_entries_of_other_kinds_are_not_listed() {
		Events::record( 'check', 'ok', 'Checked 3', array(), null );
		$ping = $this->ping( 200 );

		$this->assertSame( array( $ping ), array_column( Log::entries(), 'id' ) );
		$this->assertSame( 1, Log::total() );
	}

	public function test_entries_are_newest_first_and_paged_twenty_a_page() {
		$ids = array();
		for ( $i = 0; $i < 25; $i++ ) {
			$ids[] = $this->ping( 200 );
		}

		$first_page = Log::entries();
		$this->assertCount( 20, $first_page );
		$this->assertSame( $ids[24], $first_page[0]['id'] );
		$this->assertSame( $ids[5], $first_page[19]['id'] );
		$this->assertCount( 5, Log::entries( 2 ) );
		$this->assertSame( $ids[4], Log::entries( 2 )[0]['id'] );
		$this->assertSame( 25, Log::total() );
	}

	public function test_the_cap_keeps_a_thousand_ping_entries_and_drops_the_oldest() {
		global $wpdb;
		$table = Lifecycle::log_table();
		$now   = gmdate( 'Y-m-d H:i:s' );
		$first = $this->ping( 200 );
		$wpdb->query( "INSERT INTO {$table} (created, kind, result, code, message) VALUES " . implode( ',', array_fill( 0, 999, "('{$now}','indexnow','ok',200,'filler')" ) ) );
		$this->assertSame( 1000, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ) );

		$this->ping( 200 );

		$this->assertSame( 1000, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ) );
		$this->assertNull( $wpdb->get_var( "SELECT id FROM {$table} WHERE id = {$first}" ) );
	}

	/**
	 * Every line of the F4 response table, with the text and fix the owner reads.
	 *
	 * @return array<string, array<int, mixed>>
	 */
	public static function answers(): array {
		return array(
			'200'                  => array( 200, '', null, false, 'Sent', '' ),
			'202'                  => array( 202, '', null, false, 'Sent; the engines are still verifying the key', '' ),
			'403 with the address' => array( 403, '', 'https://example.org/abc.txt', false, 'The key file could not be read at https://example.org/abc.txt', 'Open that address logged out; a security or caching plugin may be blocking `.txt` files' ),
			'422'                  => array( 422, '', null, false, 'The URL doesn\'t belong to this host, or the key doesn\'t match', '' ),
			'429'                  => array( 429, '', null, false, 'Waiting: 429', '' ),
			'500'                  => array( 500, '', null, false, 'Waiting: 500', '' ),
			'500 final'            => array( 500, '', null, true, 'Failed after three retries: 500', '' ),
			'null with an error'   => array( null, 'Operation timed out after 10000 milliseconds', null, false, 'Waiting: Operation timed out after 10000 milliseconds', '' ),
			'400 with its body'    => array( 400, '{"message":"bad"}', null, false, 'Failed: 400 {"message":"bad"}', '' ),
		);
	}

	/**
	 * Each answer's text and fix, as the owner reads them.
	 *
	 * @dataProvider answers
	 *
	 * @param ?int    $code        The response code.
	 * @param string  $detail      The body excerpt or error text.
	 * @param ?string $key_address Where the key file was asked for.
	 * @param bool    $exhausted       Whether the retries are used up.
	 * @param string  $text        Expected text.
	 * @param string  $fix         Expected fix.
	 */
	public function test_describe_gives_the_text_and_fix_for_each_answer( ?int $code, string $detail, ?string $key_address, bool $exhausted, string $text, string $fix ) {
		$this->assertSame(
			array(
				'text' => $text,
				'fix'  => $fix,
			),
			Log::describe( $code, $detail, $key_address, $exhausted )
		);
	}

	public function test_the_empty_state_text_is_the_spec_line() {
		$this->assertSame( 'No pings yet. Pages you publish or update are sent within a few minutes.', Log::empty_text() );
	}
}

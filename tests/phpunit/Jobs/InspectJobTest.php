<?php
/**
 * The Google check run (SPEC F6).
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus\Tests\Jobs;

use Performant\IndexingStatus\Core\Events;
use Performant\IndexingStatus\Core\Jobs;
use Performant\IndexingStatus\Google\Credentials;
use Performant\IndexingStatus\Google\Token;
use Performant\IndexingStatus\Jobs\Checks;
use Performant\IndexingStatus\Jobs\InspectJob;
use Performant\IndexingStatus\Lifecycle;
use Performant\IndexingStatus\Status;
use Performant\IndexingStatus\Tests\Google\TokenTest;
use Performant\IndexingStatus\Urls;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- our own table in tests.

/**
 * Covers Jobs\InspectJob.
 */
class InspectJobTest extends WP_UnitTestCase {

	/**
	 * Requests seen: url and decoded body.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	private array $requests = array();

	/**
	 * Inspect answers in order; the last repeats. Each a code and body, or 'error'.
	 *
	 * @var array<int,mixed>
	 */
	private array $answers = array();

	/**
	 * Private key PEM, to check it never reaches the log.
	 *
	 * @var string
	 */
	private string $pem = '';

	/**
	 * Token requests made.
	 *
	 * @var int
	 */
	private int $tokens = 0;

	/**
	 * Token endpoint answer code.
	 *
	 * @var int
	 */
	private int $token_code = 200;

	public function set_up(): void {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		Lifecycle::create_tables();
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . Lifecycle::table() );
		$wpdb->query( 'DELETE FROM ' . Lifecycle::log_table() );
		delete_option( Status::STATE_OPTION );
		delete_option( Jobs::OPTION . 'inspect' );
		Token::forget();
		InspectJob::$interval = 0.0;
		$pair                 = TokenTest::make_key();
		$credentials          = $pair[0];
		$this->pem            = $credentials['private_key'];
		update_option( Credentials::OPTION, wp_json_encode( $credentials ), false );
		update_option( Credentials::PROPERTY_OPTION, 'sc-domain:example.org', false );
		$this->requests   = array();
		$this->answers    = array( array( 200, self::pass() ) );
		$this->tokens     = 0;
		$this->token_code = 200;
		add_filter( 'pre_http_request', array( $this, 'fake' ), 10, 3 );
	}

	public function tear_down(): void {
		remove_filter( 'pre_http_request', array( $this, 'fake' ), 10 );
		parent::tear_down();
	}

	/**
	 * The fake Google.
	 *
	 * @param mixed  $pre  Unused.
	 * @param array  $args Request args.
	 * @param string $url  URL.
	 * @return mixed
	 */
	public function fake( $pre, $args, $url ) {
		unset( $pre );
		if ( 0 === strpos( $url, 'https://oauth2.googleapis.com/' ) ) {
			++$this->tokens;
			return array(
				'response' => array( 'code' => $this->token_code ),
				'body'     => '{"access_token":"tok-' . $this->tokens . '"}',
			);
		}
		$this->requests[] = array(
			'url'  => $url,
			'body' => json_decode( $args['body'], true ),
		);

		$answer = $this->answers[ min( count( $this->requests ), count( $this->answers ) ) - 1 ];
		if ( 'error' === $answer ) {
			return new \WP_Error( 'http_request_failed', 'timed out' );
		}
		return array(
			'response' => array( 'code' => $answer[0] ),
			'body'     => $answer[1],
		);
	}

	private static function pass(): string {
		return (string) wp_json_encode(
			array(
				'inspectionResult' => array(
					'inspectionResultLink' => 'https://search.google.com/x',
					'indexStatusResult'    => array(
						'verdict'         => 'PASS',
						'coverageState'   => 'Submitted and indexed',
						'lastCrawlTime'   => '2026-01-02T03:04:05Z',
						'googleCanonical' => 'https://example.org/g/',
						'userCanonical'   => 'https://example.org/u/',
					),
				),
			)
		);
	}

	/**
	 * Add rows.
	 *
	 * @param int $posts Posts.
	 * @param int $terms Terms.
	 * @return int[] Ids, home first.
	 */
	private function rows( int $posts, int $terms = 0 ): array {
		$ids   = array();
		$ids[] = Urls::insert(
			array(
				'url'         => 'https://example.org/',
				'object_type' => 'home',
				'modified'    => '2020-01-01 00:00:00',
			)
		);
		for ( $i = 1; $i <= $posts; $i++ ) {
			$ids[] = Urls::insert(
				array(
					'url'         => 'https://example.org/p' . $i . '/',
					'object_type' => 'post',
					'object_id'   => $i,
					'modified'    => gmdate( 'Y-m-d H:i:s', 1700000000 + $i ),
				)
			);
		}
		for ( $i = 1; $i <= $terms; $i++ ) {
			$ids[] = Urls::insert(
				array(
					'url'         => 'https://example.org/t' . $i . '/',
					'object_type' => 'term',
					'object_id'   => $i,
				)
			);
		}
		return $ids;
	}

	private function run_all(): void {
		$i = 0;
		while ( $i++ < 60 && Jobs::status( 'inspect' )['running'] ) {
			Jobs::run_batch( 'inspect' );
		}
	}

	private function row( int $id ): array {
		global $wpdb;
		return (array) $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Lifecycle::table() . ' WHERE id = %d', $id ), ARRAY_A );
	}

	/**
	 * Summary messages.
	 *
	 * @return string[]
	 */
	private function summaries(): array {
		return array_values( array_filter( array_column( Events::recent( 'google' ), 'message' ), static fn( $m ) => 0 !== strpos( $m, 'https://' ) ) );
	}

	public function test_inspects_home_and_199_newest_posts_in_rank_order_and_no_term(): void {
		$this->rows( 500, 3 );
		$this->assertSame( 'started', Checks::start_google() );
		$this->run_all();
		$this->assertCount( 200, $this->requests );
		$this->assertSame( 'https://example.org/', $this->requests[0]['body']['inspectionUrl'] );
		$this->assertSame( 'https://example.org/p500/', $this->requests[1]['body']['inspectionUrl'] );
		$this->assertSame( 'https://example.org/p302/', $this->requests[199]['body']['inspectionUrl'] );
		foreach ( $this->requests as $request ) {
			$this->assertStringStartsWith( 'https://searchconsole.googleapis.com/', $request['url'] );
			$this->assertSame( 'sc-domain:example.org', $request['body']['siteUrl'] );
			$this->assertSame( 'en-US', $request['body']['languageCode'] );
		}
		$this->assertSame( 1, $this->tokens );
	}

	public function test_a_200_pass_stores_every_field_and_fires_the_hook(): void {
		$ids   = $this->rows( 0 );
		$fired = array();
		add_action(
			'perfindex_url_checked',
			static function ( $id, $kind ) use ( &$fired ) {
				$fired[] = array( $id, $kind );
			},
			10,
			2
		);
		Checks::start_google();
		$this->run_all();
		$row = $this->row( $ids[0] );
		$this->assertSame( 'pass', $row['google_verdict'] );
		$this->assertNull( $row['google_reason'] );
		$this->assertSame( 'Submitted and indexed', $row['google_coverage'] );
		$this->assertSame( '2026-01-02 03:04:05', $row['google_last_crawl'] );
		$this->assertSame( 'https://example.org/g/', $row['google_canonical'] );
		$this->assertSame( 'https://example.org/u/', $row['google_user_canonical'] );
		$this->assertSame( 'https://search.google.com/x', $row['google_link'] );
		$this->assertNotNull( $row['google_checked'] );
		$this->assertSame( array( array( $ids[0], 'google' ) ), $fired );
		$this->assertSame( array( 'Checked 1 pages with Google: 1 indexed, 0 not indexed, 0 not in the property' ), $this->summaries() );
	}

	/**
	 * The recorded answers: each stores its key and Google's words.
	 *
	 * @return array<string, array{string}>
	 */
	public function recorded(): array {
		return array(
			'discovered'  => array( 'discovered' ),
			'redirect'    => array( 'redirect' ),
			'unknown-url' => array( 'unknown-url' ),
		);
	}

	/**
	 * A recorded answer gives its key.
	 *
	 * @dataProvider recorded
	 * @param string $key Reason key, also the fixture's name.
	 */
	public function test_a_recorded_answer_stores_its_key_and_googles_words( string $key ): void {
		$ids           = $this->rows( 0 );
		$file          = dirname( __DIR__, 2 ) . '/e2e/fixtures/google/' . $key . '.json';
		$body          = (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$words         = json_decode( $body, true )['inspectionResult']['indexStatusResult']['coverageState'];
		$this->answers = array( array( 200, $body ) );
		Checks::start_google();
		$this->run_all();
		$row = $this->row( $ids[0] );
		$this->assertSame( $key, $row['google_reason'] );
		$this->assertSame( $words, $row['google_coverage'] );
	}

	public function test_neutral_with_unknown_coverage_stores_other_verbatim(): void {
		$ids           = $this->rows( 0 );
		$this->answers = array( array( 200, '{"inspectionResult":{"indexStatusResult":{"verdict":"NEUTRAL","coverageState":"Some new words"}}}' ) );
		Checks::start_google();
		$this->run_all();
		$row = $this->row( $ids[0] );
		$this->assertSame( 'neutral', $row['google_verdict'] );
		$this->assertSame( 'other', $row['google_reason'] );
		$this->assertSame( 'Some new words', $row['google_coverage'] );
		$this->assertNull( $row['google_last_crawl'] );
		$this->assertNull( $row['google_link'] );
	}

	public function test_400_stores_not_in_property_and_continues(): void {
		$ids           = $this->rows( 2 );
		$this->answers = array( array( 400, '{}' ) );
		Checks::start_google();
		$this->run_all();
		foreach ( $ids as $id ) {
			$row = $this->row( $id );
			$this->assertSame( 'not-in-property', $row['google_reason'] );
			$this->assertNull( $row['google_verdict'] );
			$this->assertNotNull( $row['google_checked'] );
		}
		$this->assertStringContainsString( '3 not in the property', $this->summaries()[0] );
	}

	/**
	 * Add one post row for a URL, with its own object id.
	 *
	 * @param string $url       Page URL.
	 * @param int    $object_id Post id.
	 * @return int Row id.
	 */
	private function post_row( string $url, int $object_id ): int {
		return Urls::insert(
			array(
				'url'         => $url,
				'object_type' => 'post',
				'object_id'   => $object_id,
				'modified'    => gmdate( 'Y-m-d H:i:s', 1700000000 + $object_id ),
			)
		);
	}

	/**
	 * Inspected URLs, in the order sent.
	 *
	 * @return string[]
	 */
	private function inspected(): array {
		return array_column( array_column( $this->requests, 'body' ), 'inspectionUrl' );
	}

	public function test_a_url_outside_a_domain_property_is_not_sent_and_the_run_continues(): void {
		$home      = $this->rows( 0 )[0];
		$shop      = $this->post_row( 'https://shop.example.org/a', 901 );
		$other     = $this->post_row( 'https://example.net/a', 902 );
		$lookalike = $this->post_row( 'https://notexample.org/a', 903 );
		Checks::start_google();
		$this->run_all();
		$this->assertSame( array( 'https://example.org/', 'https://shop.example.org/a' ), $this->inspected() );
		foreach ( array( $other, $lookalike ) as $id ) {
			$this->assertSame( 'not-in-property', $this->row( $id )['google_reason'] );
			$this->assertNull( $this->row( $id )['google_verdict'] );
			$this->assertNotNull( $this->row( $id )['google_checked'] );
		}
		$this->assertSame( 'pass', $this->row( $home )['google_verdict'] );
		$this->assertSame( 'pass', $this->row( $shop )['google_verdict'] );
		$this->assertSame( array( 'Checked 4 pages with Google: 2 indexed, 0 not indexed, 2 not in the property' ), $this->summaries() );
	}

	public function test_a_url_outside_a_prefix_property_is_not_sent(): void {
		update_option( Credentials::PROPERTY_OPTION, 'https://example.org/blog/', false );
		$inside  = $this->post_row( 'https://example.org/blog/a', 911 );
		$outside = $this->post_row( 'https://example.org/shop', 912 );
		Checks::start_google();
		$this->run_all();
		$this->assertSame( array( 'https://example.org/blog/a' ), $this->inspected() );
		$this->assertSame( 'pass', $this->row( $inside )['google_verdict'] );
		$this->assertSame( 'not-in-property', $this->row( $outside )['google_reason'] );
	}

	public function test_a_403_for_a_url_inside_the_property_still_stops_the_run(): void {
		$this->answers = array( array( 403, '{"error":{"message":"You do not own this site, or the inspected URL is not part of this property."}}' ) );
		$inside        = $this->post_row( 'https://shop.example.org/a', 921 );
		Checks::start_google();
		$this->run_all();
		$this->assertNotNull( Status::state()['google_denied'] );
		$this->assertNull( $this->row( $inside )['google_checked'] );
	}

	public function test_401_then_200_requests_a_second_token_and_completes(): void {
		$ids           = $this->rows( 1 );
		$this->answers = array( array( 401, '{}' ), array( 200, self::pass() ), array( 200, self::pass() ) );
		Checks::start_google();
		$this->run_all();
		$this->assertSame( 2, $this->tokens );
		$this->assertSame( 'pass', $this->row( $ids[1] )['google_verdict'] );
		$this->assertCount( 0, Events::recent( 'google', 50 ) ? array_filter( Events::recent( 'google', 50 ), static fn( $e ) => 'error' === $e['result'] ) : array() );
	}

	public function test_401_twice_stops_with_denied(): void {
		$ids           = $this->rows( 1 );
		$this->answers = array( array( 401, '{}' ) );
		Checks::start_google();
		$this->run_all();
		$this->assertNotNull( Status::state()['google_denied'] );
		$this->assertNull( $this->row( $ids[0] )['google_checked'] );
		$this->assertCount( 2, $this->requests );
		$this->assertStringStartsWith( 'Stopped: ', $this->summaries()[0] );
	}

	public function test_403_stops_and_leaves_the_row(): void {
		$ids           = $this->rows( 2 );
		$this->answers = array( array( 403, '{}' ) );
		Checks::start_google();
		$this->run_all();
		$this->assertNotNull( Status::state()['google_denied'] );
		$this->assertCount( 1, $this->requests );
		$this->assertNull( $this->row( $ids[0] )['google_verdict'] );
		$this->assertNull( $this->row( $ids[0] )['google_checked'] );
	}

	public function test_429_after_two_rows_stops_with_quota_and_keeps_results(): void {
		$ids           = $this->rows( 4 );
		$this->answers = array( array( 200, self::pass() ), array( 200, self::pass() ), array( 429, '{}' ) );
		Checks::start_google();
		$this->run_all();
		$limited = Status::state()['google_limited'];
		$this->assertSame( 'quota', $limited['kind'] );
		$this->assertSame( 'pass', $this->row( $ids[0] )['google_verdict'] );
		$this->assertSame( 'pass', $this->row( $ids[4] )['google_verdict'] );
		$this->assertNull( $this->row( $ids[3] )['google_checked'] );
		$this->assertSame( 'Stopped: Checked 2 pages with Google: 2 indexed, 0 not indexed, 0 not in the property', $this->summaries()[0] );
	}

	public function test_three_5xx_in_a_row_stop_as_unreachable(): void {
		$this->rows( 5 );
		$this->answers = array( array( 500, '{}' ) );
		Checks::start_google();
		$this->run_all();
		$this->assertSame( 'unreachable', Status::state()['google_limited']['kind'] );
		$this->assertCount( 3, $this->requests );
	}

	public function test_500_200_500_500_does_not_stop(): void {
		$this->rows( 4 );
		$this->answers = array( array( 500, '{}' ), array( 200, self::pass() ), array( 500, '{}' ), array( 500, '{}' ), array( 200, self::pass() ) );
		Checks::start_google();
		$this->run_all();
		$this->assertCount( 5, $this->requests );
		$this->assertEmpty( Status::state()['google_limited'] ?? null );
	}

	public function test_a_transport_error_counts_like_a_5xx(): void {
		$this->rows( 5 );
		$this->answers = array( 'error' );
		Checks::start_google();
		$this->run_all();
		$this->assertSame( 'unreachable', Status::state()['google_limited']['kind'] );
	}

	public function test_a_refused_token_is_like_a_403(): void {
		$ids              = $this->rows( 1 );
		$this->token_code = 400;
		Checks::start_google();
		$this->run_all();
		$this->assertNotNull( Status::state()['google_denied'] );
		$this->assertCount( 0, $this->requests );
		$this->assertNull( $this->row( $ids[0] )['google_checked'] );
	}

	public function test_an_unreachable_token_address_counts_as_a_5xx(): void {
		$this->rows( 5 );
		$this->token_code = 503;
		Checks::start_google();
		$this->run_all();
		$this->assertSame( 'unreachable', Status::state()['google_limited']['kind'] );
		$this->assertCount( 0, $this->requests );
		$this->assertEmpty( Status::state()['google_denied'] ?? null );
	}

	public function test_a_success_clears_both_state_keys(): void {
		$this->rows( 1 );
		Status::update_state(
			array(
				'google_denied'  => '2026-01-01 00:00:00',
				'google_limited' => array(
					'kind' => 'quota',
					'time' => 'x',
				),
			)
		);
		Checks::start_google();
		$this->run_all();
		$this->assertNull( Status::state()['google_denied'] );
		$this->assertNull( Status::state()['google_limited'] );
	}

	public function test_one_failure_entry_per_failed_call_and_no_secrets(): void {
		$this->rows( 5 );
		$this->answers = array( array( 500, '{}' ) );
		Checks::start_google();
		$this->run_all();
		$entries = Events::recent( 'google', 50 );
		$this->assertCount( 4, $entries );
		$all = wp_json_encode( $entries );
		$this->assertStringNotContainsString( 'tok-1', $all );
		$this->assertStringNotContainsString( trim( explode( "\n", $this->pem )[1] ), $all );
		$this->assertStringNotContainsString( 'svc@example', $all );
	}

	public function test_cancel_writes_one_cancelled_summary_and_keeps_rows(): void {
		$ids = $this->rows( 30 );
		Checks::start_google();
		Jobs::run_batch( 'inspect' );
		$this->assertSame( 20, Checks::progress()['progress']['done'] );
		Checks::cancel();
		$this->assertNull( Checks::running() );
		$this->assertSame( 'pass', $this->row( $ids[0] )['google_verdict'] );
		$this->assertSame( array( 'Cancelled: Checked 20 pages with Google: 20 indexed, 0 not indexed, 0 not in the property' ), $this->summaries() );
	}

	public function test_the_summary_count_equals_the_rows_checked_in_the_table(): void {
		global $wpdb;
		$this->rows( 7 );
		Checks::start_google();
		$this->run_all();
		// The second source is the table itself, not the job's counter.
		$checked = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Lifecycle::table() . ' WHERE google_checked IS NOT NULL AND gone = 0' );
		$this->assertSame( 8, $checked );
		$this->assertSame( array( sprintf( 'Checked %d pages with Google: %d indexed, 0 not indexed, 0 not in the property', $checked, $checked ) ), $this->summaries() );
	}
}

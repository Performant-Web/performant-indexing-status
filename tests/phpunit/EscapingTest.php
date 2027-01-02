<?php
/**
 * Hostile values stored in a row or option are printed escaped by the real tab and table code (#197, STANDARDS §3).
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus\Tests;

use Performant\IndexingStatus\Admin\GoogleTab;
use Performant\IndexingStatus\Admin\PagesTable;
use Performant\IndexingStatus\Admin\Screen;
use Performant\IndexingStatus\Google\Credentials;
use Performant\IndexingStatus\IndexNow\Key;
use Performant\IndexingStatus\Lifecycle;
use Performant\IndexingStatus\Status;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- our own table in tests.

/**
 * Covers the output of Admin\PagesTable, Admin\GoogleTab and the query arguments of Admin\Screen.
 */
class EscapingTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		Lifecycle::create_tables();
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . Lifecycle::table() );
		delete_option( Status::STATE_OPTION );
		delete_option( Credentials::OPTION );
		delete_option( Credentials::PROPERTY_OPTION );
		update_option( Key::SWITCH_OPTION, '1' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down(): void {
		global $wpdb;
		$wpdb->query( 'ROLLBACK' ); // DROP TABLE commits: undo this test's writes first, or they leak into later tests.
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Lifecycle::table() );
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Lifecycle::log_table() );
		delete_option( Lifecycle::VERSION_OPTION );
		delete_option( Credentials::OPTION );
		delete_option( Credentials::PROPERTY_OPTION );
		delete_option( Key::SWITCH_OPTION );
		unset( $_GET['s'], $_GET['orderby'], $_GET['order'], $_GET['tab'] );
		Status::forget_counts();
		parent::tear_down();
	}

	/**
	 * One post row with the given columns, and the Pages tab's HTML.
	 *
	 * @param array<string,mixed>  $columns Columns to set on the row.
	 * @param array<string,string> $query   The screen's query arguments.
	 * @param int                  $post_id The row's post.
	 */
	private function pages_html( array $columns = array(), array $query = array(), int $post_id = 1 ): string {
		global $wpdb;
		$url = home_url( '/lab-1/' );
		$wpdb->insert(
			Lifecycle::table(),
			array(
				'url_hash'       => md5( $url ),
				'url'            => $url,
				'object_type'    => 'post',
				'object_subtype' => 'post',
				'object_id'      => $post_id,
				'modified'       => '2020-01-01 00:00:00',
				'local_status'   => 'indexable',
			) + $columns
		);
		Status::forget_counts();
		ob_start();
		( new PagesTable( $query ) )->render();
		return (string) ob_get_clean();
	}

	/**
	 * The markup is in the page only as text: no raw tag from the value, and its escaped form is there.
	 *
	 * @param string $html   The page.
	 * @param string $needle The raw hostile fragment.
	 * @param string $escape What it must read as.
	 */
	private function assert_escaped( string $html, string $needle, string $escape ): void {
		$this->assertStringNotContainsString( $needle, $html );
		$this->assertStringContainsString( $escape, $html );
	}

	private function connect(): void {
		update_option( Credentials::OPTION, wp_json_encode( array( 'client_email' => 'a@b.iam.gserviceaccount.com', 'private_key' => 'k' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
		update_option( Credentials::PROPERTY_OPTION, 'sc-domain:example.org' );
	}

	public function test_google_coverage_is_escaped(): void {
		$this->connect();
		$html = $this->pages_html(
			array(
				'google_verdict'  => 'fail',
				'google_reason'   => 'other', // Not a known key, so the page prints Google's own words (the coverage text).
				'google_coverage' => '<script>alert(1)</script>',
				'google_checked'  => '2024-01-01 00:00:00',
			)
		);
		$this->assert_escaped( $html, '<script>alert(1)', '&lt;script&gt;alert(1)&lt;/script&gt;' );
	}

	public function test_google_canonicals_are_escaped(): void {
		$this->connect();
		$html = $this->pages_html(
			array(
				'google_verdict'        => 'fail',
				'google_coverage'       => 'Duplicate',
				'google_canonical'      => 'https://example.com/"><img src=x onerror=1>',
				'google_user_canonical' => 'https://example.com/"><img src=x onerror=2>',
				'google_checked'        => '2024-01-01 00:00:00',
			)
		);
		$this->assertStringNotContainsString( '"><img', $html );
		$this->assertStringNotContainsString( '<img src=x', $html );
		$this->assertStringContainsString( 'Google chose https://example.com/&quot;&gt;&lt;img src=x onerror=1&gt;', $html );
	}

	public function test_local_detail_is_escaped(): void {
		$html = $this->pages_html(
			array(
				'local_status' => 'noindex',
				'local_detail' => '<b>bold</b> "quoted"',
			)
		);
		$this->assert_escaped( $html, '<b>bold</b>', '&lt;b&gt;bold&lt;/b&gt; &quot;quoted&quot;' );
	}

	public function test_indexnow_detail_is_escaped(): void {
		$html = $this->pages_html(
			array(
				'indexnow_state'  => 'skipped',
				'indexnow_detail' => '<a href=javascript:1>x</a>',
			)
		);
		$this->assert_escaped( $html, '<a href=javascript:1>', '&lt;a href=javascript:1&gt;x&lt;/a&gt;' );
	}

	public function test_post_title_is_escaped_on_the_pages_tab(): void {
		global $wpdb;
		$id = self::factory()->post->create();
		$wpdb->update( $wpdb->posts, array( 'post_title' => '<script>alert("t")</script> & co' ), array( 'ID' => $id ) );
		clean_post_cache( $id );
		$html = $this->pages_html( array(), array(), $id );
		$this->assert_escaped( $html, '<script>alert("t")', '&lt;script&gt;alert(&quot;t&quot;)&lt;/script&gt; &amp; co' );
	}

	public function test_search_and_orderby_arguments_are_sanitised_and_escaped(): void {
		$_GET['s']       = '"><script>alert(1)</script>';
		$_GET['orderby'] = '<img src=x onerror=1>';
		$_GET['order']   = '<b>';
		$query           = Screen::query();
		// The exact sanitised values, not only "no tag": sanitize_text_field() keeps the text outside the tags.
		$this->assertSame( '">', $query['s'] );
		$this->assertSame( '', $query['orderby'] ); // Not a sortable key, so the table uses its default order.
		$this->assertSame( '', $query['order'] );
		$html = $this->pages_html( array(), $query );
		$this->assertStringNotContainsString( '<script>alert(1)', $html );
		$this->assertStringNotContainsString( '<img src=x', $html );
	}

	public function test_hostile_filter_values_do_not_reach_the_markup(): void {
		$html = $this->pages_html( array(), array( 'local' => '"><script>1</script>', 'google' => '"><b>', 'subtype' => '"><i>' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
		$this->assertStringNotContainsString( '"><script>1', $html );
		$this->assertStringNotContainsString( '"><b>', $html );
		$this->assertStringNotContainsString( '"><i>', $html );
		// Positive: the three filter selects still render, and no option is selected for a value that is not in the list.
		$this->assertStringContainsString( 'name="local" id="perfindex-local"', $html );
		$this->assertStringContainsString( 'name="google" id="perfindex-google"', $html );
		$this->assertStringContainsString( 'name="subtype" id="perfindex-subtype"', $html );
		$this->assertStringNotContainsString( "selected='selected'", $html );
	}

	public function test_google_tab_prints_the_email_and_property_escaped(): void {
		update_option( Credentials::OPTION, wp_json_encode( array( 'client_email' => '<script>alert(1)</script>@x.test', 'private_key' => 'k' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
		update_option( Credentials::PROPERTY_OPTION, 'https://example.org/"><img src=x onerror=1>' );
		ob_start();
		( new GoogleTab() )->render();
		$html = (string) ob_get_clean();
		$this->assertStringNotContainsString( '<script>alert(1)', $html );
		$this->assertStringNotContainsString( '<img src=x', $html );
		$this->assertStringContainsString( '&lt;script&gt;alert(1)&lt;/script&gt;@x.test', $html );
		$this->assertStringContainsString( '&quot;&gt;&lt;img src=x onerror=1&gt;', $html );
	}

	public function test_google_tab_key_saved_state_prints_the_email_escaped(): void {
		update_option( Credentials::OPTION, wp_json_encode( array( 'client_email' => '<b>x</b>@x.test', 'private_key' => 'k' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
		ob_start();
		( new GoogleTab() )->render();
		$html = (string) ob_get_clean();
		$this->assert_escaped( $html, '<b>x</b>', '&lt;b&gt;x&lt;/b&gt;@x.test' );
	}
}

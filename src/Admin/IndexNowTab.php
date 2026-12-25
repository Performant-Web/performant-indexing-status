<?php
/**
 * The IndexNow tab (SPEC F8, F5): the switch, the key file, Retry all failed and the log.
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Performant\IndexingStatus\Core\Screen as Shell;
use Performant\IndexingStatus\IndexNow\Key;
use Performant\IndexingStatus\IndexNow\Log;
use Performant\IndexingStatus\IndexNow\LogExport;
use Performant\IndexingStatus\IndexNow\Queue;
use Performant\IndexingStatus\Lifecycle;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- our own table, named by us.

/**
 * Prints the tab. The buttons need JavaScript (screen.js enables them); the log does not.
 */
final class IndexNowTab {

	/**
	 * The log page asked for, from 1.
	 *
	 * @var int
	 */
	private int $page;

	/**
	 * Read the page number.
	 *
	 * @param int $page The log page, from 1.
	 */
	public function __construct( int $page = 1 ) {
		$this->page = max( 1, $page );
	}

	/**
	 * Print the controls and the log.
	 */
	public function render(): void {
		echo '<div class="perfindex-indexnow">';
		$this->render_controls();
		$this->render_log();
		echo '</div>';
	}

	/**
	 * The switch, the key file's address, New key and Retry all failed.
	 */
	private function render_controls(): void {
		$on = Queue::on();
		echo '<h2>' . esc_html__( 'IndexNow', 'performant-indexing-status' ) . '</h2>';
		echo '<p><label><input type="checkbox" class="perfindex-switch" disabled' . checked( $on, true, false ) . '> ' . esc_html__( 'Tell IndexNow engines when pages change', 'performant-indexing-status' ) . '</label></p>';
		echo '<p class="description">' . esc_html__( 'When on, the addresses of pages you publish, update or delete are sent to api.indexnow.org, which shares them with its participating search engines.', 'performant-indexing-status' ) . '</p>';
		echo '<p class="description">' . esc_html__( 'Sending an address tells the engines it changed; it does not get the page indexed.', 'performant-indexing-status' ) . '</p>';
		$location = Key::location();
		if ( null === $location ) {
			echo '<p>' . esc_html__( 'A key is made when you switch IndexNow on.', 'performant-indexing-status' ) . '</p>';
		} else {
			echo '<p>' . esc_html__( 'Key file:', 'performant-indexing-status' ) . ' <a href="' . esc_url( $location ) . '">' . esc_html( $location ) . '</a> ';
			echo '<button type="button" class="button perfindex-new-key" disabled data-confirm="' . esc_attr__( 'Search engines must verify the new key before they accept pages from this site again. Make a new key?', 'performant-indexing-status' ) . '">' . esc_html__( 'New key', 'performant-indexing-status' ) . '</button></p>';
		}
		$failed = $on ? $this->failed_count() : 0;
		if ( $failed > 0 ) {
			/* translators: %s: number of failed pages. */
			echo '<p><button type="button" class="button perfindex-retry-all" disabled>' . esc_html( sprintf( __( 'Retry all failed (%s)', 'performant-indexing-status' ), number_format_i18n( $failed ) ) ) . '</button></p>';
		}
		echo '<noscript><p>' . esc_html__( 'These buttons need JavaScript.', 'performant-indexing-status' ) . '</p></noscript>';
	}

	/**
	 * How many tracked rows failed their last ping.
	 */
	private function failed_count(): int {
		global $wpdb;
		$table      = esc_sql( Lifecycle::table() );
		$suppressed = $wpdb->suppress_errors( true );
		$count      = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE indexnow_state = 'failed' AND gone = 0" );
		$wpdb->suppress_errors( $suppressed );
		return $count;
	}

	/**
	 * The log: newest first, 20 a page, the addresses of each entry in a details element.
	 */
	private function render_log(): void {
		echo '<h2>' . esc_html__( 'Log', 'performant-indexing-status' ) . '</h2>';
		$this->render_log_error();
		$entries = Log::entries( $this->page );
		$this->render_download( (bool) $entries );
		if ( ! $entries ) {
			echo '<p>' . esc_html( Log::empty_text() ) . '</p>';
			return;
		}
		// A long address makes the table wider than a phone; scroll the table, not the page.
		echo '<div class="perfindex-log-scroll" style="overflow-x:auto"><table class="widefat striped perfindex-log"><thead><tr>';
		foreach ( array( __( 'Time', 'performant-indexing-status' ), __( 'Pages', 'performant-indexing-status' ), __( 'Result', 'performant-indexing-status' ), __( 'Code', 'performant-indexing-status' ), __( 'Time taken', 'performant-indexing-status' ) ) as $head ) {
			echo '<th scope="col">' . esc_html( $head ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		$format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		foreach ( $entries as $entry ) {
			$this->render_entry( $entry, $format );
		}
		echo '</tbody></table></div>';
		$this->render_pager( Log::total() );
	}

	/**
	 * The download: a plain link when there is something to download (it works without JavaScript), a disabled
	 * button when not, because a link cannot be disabled (SPEC F10).
	 *
	 * @param bool $has_entries Whether the log has any entries.
	 */
	private function render_download( bool $has_entries ): void {
		$label = __( 'Download log (CSV)', 'performant-indexing-status' );
		if ( $has_entries ) {
			echo '<p><a class="button" href="' . esc_url( LogExport::url() ) . '">' . esc_html( $label ) . '</a></p>';
			return;
		}
		echo '<p><button type="button" class="button" disabled>' . esc_html( $label ) . '</button></p>';
	}

	/**
	 * A failed download says why here, once: the message is kept for 60 seconds by LogExport.
	 */
	private function render_log_error(): void {
		$error = get_transient( LogExport::ERROR );
		if ( false === $error ) {
			return;
		}
		delete_transient( LogExport::ERROR );
		echo '<div class="notice notice-error inline"><p>' . esc_html( (string) $error ) . '</p></div>';
	}

	/**
	 * One log row.
	 *
	 * @param array<string, mixed> $entry  From Log::entries().
	 * @param string               $format The date and time format.
	 */
	private function render_entry( array $entry, string $format ): void {
		$when = (string) wp_date( $format, (int) strtotime( $entry['time'] . ' UTC' ) );
		echo '<tr class="perfindex-log-entry"><td>' . esc_html( $when ) . '</td><td>';
		echo esc_html( $entry['first_url'] );
		if ( $entry['count'] > 1 ) {
			/* translators: %s: how many more addresses. */
			echo ' ' . esc_html( sprintf( __( 'and %s more', 'performant-indexing-status' ), number_format_i18n( $entry['count'] - 1 ) ) );
		}
		if ( $entry['urls'] ) {
			/* translators: %s: number of addresses. */
			echo '<details><summary>' . esc_html( sprintf( _n( 'Show the %s address', 'Show the %s addresses', count( $entry['urls'] ), 'performant-indexing-status' ), number_format_i18n( count( $entry['urls'] ) ) ) ) . '</summary><ul>';
			foreach ( $entry['urls'] as $url ) {
				echo '<li>' . esc_html( (string) $url ) . '</li>';
			}
			echo '</ul></details>';
		}
		echo '</td><td>' . esc_html( $entry['text'] );
		echo '' === $entry['fix'] ? '' : '<br><em>' . esc_html( $entry['fix'] ) . '</em>';
		echo '</td><td>' . esc_html( null === $entry['code'] ? '—' : (string) $entry['code'] ) . '</td>';
		echo '<td>' . esc_html( null === $entry['ms'] ? '—' : $entry['ms'] . ' ms' ) . '</td></tr>';
	}

	/**
	 * Page links, when there is more than one page.
	 *
	 * @param int $total Entries in all.
	 */
	private function render_pager( int $total ): void {
		$pages = (int) ceil( $total / Log::PER_PAGE );
		if ( $pages < 2 ) {
			return;
		}
		$links = paginate_links(
			array(
				'base'      => add_query_arg(
					array(
						'page'     => Shell::SLUG,
						'tab'      => 'indexnow',
						'log_page' => '%#%',
					),
					admin_url( 'tools.php' )
				),
				'format'    => '',
				'current'   => $this->page,
				'total'     => $pages,
				'prev_text' => '‹',
				'next_text' => '›',
			)
		);
		echo '<div class="tablenav"><div class="tablenav-pages">' . wp_kses_post( (string) $links ) . '</div></div>';
	}
}

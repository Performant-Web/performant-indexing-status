<?php
/**
 * The Pages tab's table (SPEC F8): 50 rows a page, filters, search, sort.
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Performant\IndexingStatus\Core\Screen as Shell;
use Performant\IndexingStatus\Google\Property;
use Performant\IndexingStatus\IndexNow\Log;
use Performant\IndexingStatus\IndexNow\Queue;
use Performant\IndexingStatus\Jobs\Checks;
use Performant\IndexingStatus\Lifecycle;
use Performant\IndexingStatus\LocalCheck\Analyzer;
use Performant\IndexingStatus\Reasons;
use Performant\IndexingStatus\Status;
use Performant\IndexingStatus\Urls\DateArchives;
use WP_List_Table;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- our own table, named by us; every value is prepared.

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Reads one page of rows (plus a total) and the titles of the posts and terms on it.
 */
final class PagesTable extends WP_List_Table {

	const PER_PAGE = 50;

	/**
	 * Query arguments: paged, local, google, subtype, s, orderby, order.
	 *
	 * @var array<string, string>
	 */
	private array $query;

	/**
	 * Titles by "type:id".
	 *
	 * @var array<string, string>
	 */
	private array $titles = array();

	/**
	 * Read the page's query arguments.
	 *
	 * @param array<string, string> $query The page's query arguments.
	 */
	public function __construct( array $query ) {
		parent::__construct(
			array(
				'plural'   => 'pages',
				'singular' => 'page',
				'ajax'     => false,
				'screen'   => 'tools_page_' . Shell::SLUG,
			)
		);
		$this->query = $query + array(
			'paged'   => '',
			'local'   => '',
			'google'  => '',
			'subtype' => '',
			's'       => '',
			'orderby' => '',
			'order'   => '',
		);
	}

	/**
	 * Print the filter form and the table.
	 */
	public function render(): void {
		$this->prepare_items();
		$this->render_left_out();
		echo '<form method="get"><input type="hidden" name="page" value="' . esc_attr( Shell::SLUG ) . '"><input type="hidden" name="tab" value="pages">';
		$this->search_box( __( 'Search URLs', 'performant-indexing-status' ), 'perfindex-search' );
		$this->display();
		echo '</form>';
	}

	/**
	 * "N pages are left out by your patterns", from the last run's state; nothing when 0 (SPEC F9).
	 */
	private function render_left_out(): void {
		$left = (int) ( Status::state()['left_out_by_patterns'] ?? 0 );
		if ( $left < 1 ) {
			return;
		}
		/* translators: %s: number of pages. */
		echo '<p class="perfindex-left-out">' . esc_html( sprintf( _n( '%s page is left out by your patterns', '%s pages are left out by your patterns', $left, 'performant-indexing-status' ), number_format_i18n( $left ) ) ) . '</p>';
	}

	/**
	 * Columns: SPEC F8.
	 *
	 * @return array<string, string>
	 */
	public function get_columns() {
		$cb = Queue::on() ? array( 'cb' => '<input type="checkbox">' ) : array();
		return $cb + array(
			'page'     => __( 'Page', 'performant-indexing-status' ),
			'local'    => __( 'Local', 'performant-indexing-status' ),
			'google'   => __( 'Google', 'performant-indexing-status' ),
			'indexnow' => __( 'IndexNow', 'performant-indexing-status' ),
			'checked'  => __( 'Checked', 'performant-indexing-status' ),
		);
	}

	/**
	 * Only the check time sorts.
	 *
	 * @return array<string, array{0: string, 1: bool}>
	 */
	protected function get_sortable_columns() {
		return array( 'checked' => array( 'checked', true ) );
	}

	/**
	 * Read the rows, the total and the titles.
	 */
	public function prepare_items(): void {
		global $wpdb;
		$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns(), 'page' );

		$table    = esc_sql( Lifecycle::table() );
		$where    = $this->where();
		$paged    = max( 1, (int) $this->query['paged'] );
		$offset   = ( $paged - 1 ) * self::PER_PAGE;
		$order_by = $this->order_by();

		$suppressed = $wpdb->suppress_errors( true );
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- $where comes from where(): fixed SQL plus values passed through prepare(); $table is esc_sql().
		$this->items = (array) $wpdb->get_results(
			$wpdb->prepare( "SELECT id, url, object_type, object_subtype, object_id, local_status, local_detail, local_checked, google_verdict, google_reason, google_coverage, google_last_crawl, google_canonical, google_user_canonical, google_link, google_checked, indexnow_state, indexnow_code, indexnow_detail, indexnow_sent, indexnow_next_try FROM {$table} WHERE {$where} ORDER BY {$order_by} LIMIT %d OFFSET %d", self::PER_PAGE, $offset ),
			ARRAY_A
		);
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- the same $where from where() as the query above.
		$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE {$where}" );
		$wpdb->suppress_errors( $suppressed );

		$this->set_pagination_args(
			array(
				'total_items' => $total,
				'per_page'    => self::PER_PAGE,
			)
		);
		$this->load_titles();
	}

	/**
	 * The WHERE clause, prepared. Gone rows are never listed.
	 */
	private function where(): string {
		global $wpdb;
		$where = 'gone = 0';
		if ( in_array( $this->query['local'], Analyzer::statuses(), true ) ) {
			$where .= $wpdb->prepare( ' AND local_status = %s', $this->query['local'] );
		}
		if ( in_array( $this->query['google'], self::google_values(), true ) ) {
			$where .= ' AND ' . self::google_where( $this->query['google'] );
		}
		if ( '' !== $this->query['subtype'] ) {
			$where .= 'home' === $this->query['subtype']
				? " AND object_type = 'home'"
				: ( 'month' === $this->query['subtype']
					? " AND object_type = 'archive' AND object_subtype = 'month'"
					: $wpdb->prepare( ' AND object_subtype = %s', $this->query['subtype'] ) );
		}
		if ( '' !== $this->query['s'] ) {
			$where .= $wpdb->prepare( ' AND url LIKE %s', '%' . $wpdb->esc_like( $this->query['s'] ) . '%' );
		}
		return $where;
	}

	/**
	 * The values of the Google filter, in the order the select shows them (SPEC F6).
	 *
	 * @return array<int, string>
	 */
	public static function google_values(): array {
		return array_merge( array( 'indexed', 'not-checked', 'not-in-property' ), Reasons::KEYS );
	}

	/**
	 * The WHERE fragment for one Google filter value (the screen and `list --google` share it). Callers pass a value from google_values().
	 *
	 * @param string $value indexed, not-checked, not-in-property or a reason key.
	 */
	public static function google_where( string $value ): string {
		global $wpdb;
		if ( 'indexed' === $value ) {
			return "google_verdict = 'pass'";
		}
		if ( 'not-checked' === $value ) {
			return 'google_verdict IS NULL AND google_reason IS NULL';
		}
		return $wpdb->prepare( 'google_reason = %s', $value );
	}

	/**
	 * Tracked rows per Google filter value, from one grouped query.
	 *
	 * @return array<string, int>
	 */
	public static function google_counts(): array {
		global $wpdb;
		$table      = esc_sql( Lifecycle::table() );
		$suppressed = $wpdb->suppress_errors( true );
		$rows       = (array) $wpdb->get_results( "SELECT google_verdict = 'pass' AS pass, google_reason, COUNT(*) AS n FROM {$table} WHERE gone = 0 GROUP BY google_verdict = 'pass', google_reason", ARRAY_A );
		$wpdb->suppress_errors( $suppressed );
		$counts = array_fill_keys( self::google_values(), 0 );
		foreach ( $rows as $row ) {
			$reason = (string) $row['google_reason'];
			$n      = (int) $row['n'];
			if ( '1' === (string) $row['pass'] ) {
				$counts['indexed'] += $n;
			} elseif ( null === $row['pass'] && '' === $reason ) {
				$counts['not-checked'] += $n;
			}
			if ( isset( $counts[ $reason ] ) && 'indexed' !== $reason && 'not-checked' !== $reason ) {
				$counts[ $reason ] += $n;
			}
		}
		return $counts;
	}

	/**
	 * The F1 rank, or the check time when asked.
	 */
	private function order_by(): string {
		if ( 'checked' === $this->query['orderby'] ) {
			return 'local_checked ' . ( 'asc' === strtolower( $this->query['order'] ) ? 'ASC' : 'DESC' ) . ', id DESC';
		}
		return "FIELD( object_type, 'home', 'post', 'term', 'archive' ), modified DESC, id DESC";
	}

	/**
	 * Titles of the posts and terms on this page: one query each, none when there are none.
	 */
	private function load_titles(): void {
		$post_ids = array();
		$term_ids = array();
		foreach ( $this->items as $row ) {
			if ( 'post' === $row['object_type'] ) {
				$post_ids[] = (int) $row['object_id'];
			} elseif ( 'term' === $row['object_type'] ) {
				$term_ids[] = (int) $row['object_id'];
			}
		}
		if ( $post_ids ) {
			_prime_post_caches( $post_ids, false, false );
			foreach ( $post_ids as $id ) {
				$post = get_post( $id );
				if ( $post ) {
					$this->titles[ 'post:' . $id ] = $post->post_title;
				}
			}
		}
		if ( $term_ids ) {
			foreach ( (array) get_terms(
				array(
					'include'    => $term_ids,
					'hide_empty' => false,
					'taxonomy'   => get_taxonomies(),
				)
			) as $term ) {
				$this->titles[ 'term:' . $term->term_id ] = $term->name;
			}
		}
	}

	/**
	 * Local status and type filters, above the table.
	 *
	 * @param string $which top or bottom.
	 */
	protected function extra_tablenav( $which ): void {
		if ( 'top' !== $which ) {
			return;
		}
		$counts = Status::counts();
		echo '<div class="alignleft actions perfindex-filters"><label class="screen-reader-text" for="perfindex-local">' . esc_html__( 'Local status', 'performant-indexing-status' ) . '</label><select name="local" id="perfindex-local"><option value="">' . esc_html__( 'All local statuses', 'performant-indexing-status' ) . '</option>';
		foreach ( Analyzer::statuses() as $status ) {
			printf( '<option value="%s"%s>%s (%s)</option>', esc_attr( $status ), selected( $this->query['local'], $status, false ), esc_html( Analyzer::label( $status ) ), esc_html( number_format_i18n( $counts[ $status ] ?? 0 ) ) );
		}
		echo '</select><label class="screen-reader-text" for="perfindex-google">' . esc_html__( 'Google result', 'performant-indexing-status' ) . '</label><select name="google" id="perfindex-google"><option value="">' . esc_html__( 'All Google results', 'performant-indexing-status' ) . '</option>';
		foreach ( self::google_counts() as $value => $count ) {
			$label = Reasons::filter_label( $value ) ?: Reasons::label( $value ); // phpcs:ignore Universal.Operators.DisallowShortTernary -- empty means "not a filter value".
			printf( '<option value="%s"%s>%s (%s)</option>', esc_attr( $value ), selected( $this->query['google'], $value, false ), esc_html( $label ), esc_html( number_format_i18n( $count ) ) );
		}
		echo '</select><label class="screen-reader-text" for="perfindex-subtype">' . esc_html__( 'Type', 'performant-indexing-status' ) . '</label><select name="subtype" id="perfindex-subtype"><option value="">' . esc_html__( 'All types', 'performant-indexing-status' ) . '</option>';
		foreach ( $this->subtypes() as $slug => $name ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $slug ), selected( $this->query['subtype'], $slug, false ), esc_html( $name ) );
		}
		echo '</select>';
		submit_button( __( 'Filter', 'performant-indexing-status' ), '', 'filter_action', false );
		echo '</div>';
	}

	/**
	 * Types the filter offers: Home page, the public post types and taxonomies (from registration, so no query).
	 *
	 * @return array<string, string>
	 */
	private function subtypes(): array {
		$out = array( 'home' => __( 'Home page', 'performant-indexing-status' ) );
		foreach ( array_merge( get_post_types( array( 'public' => true ), 'objects' ), get_taxonomies( array( 'public' => true ), 'objects' ) ) as $type ) {
			$out[ $type->name ] = $type->labels->name;
		}
		if ( DateArchives::enabled() ) {
			$out['month'] = __( 'Month archive', 'performant-indexing-status' );
		}
		return $out;
	}

	/**
	 * The empty state.
	 */
	public function no_items(): void {
		if ( '' !== $this->query['local'] || '' !== $this->query['google'] || '' !== $this->query['subtype'] || '' !== $this->query['s'] ) {
			esc_html_e( 'No pages match these filters.', 'performant-indexing-status' );
			return;
		}
		esc_html_e( 'No pages tracked yet. Check now lists them.', 'performant-indexing-status' );
	}

	/**
	 * Title as a link, the URL below it.
	 *
	 * @param array<string, mixed> $item A row.
	 */
	protected function column_page( $item ): string {
		$title = 'home' === $item['object_type']
			? __( 'Home page', 'performant-indexing-status' )
			: ( 'archive' === $item['object_type']
				? $this->month_title( (int) $item['object_id'] )
				: ( $this->titles[ $item['object_type'] . ':' . $item['object_id'] ] ?? '' ) );
		if ( '' === $title ) {
			$title = __( '(no title)', 'performant-indexing-status' );
		}
		return '<a href="' . esc_url( $item['url'] ) . '"><strong>' . esc_html( $title ) . '</strong></a><br><span class="perfindex-url">' . esc_html( $item['url'] ) . '</span>' . $this->row_actions_for( $item );
	}

	/**
	 * The month as WordPress names it, from the row's id (year * 100 + month); no query.
	 *
	 * @param int $id For example 202612.
	 */
	private function month_title( int $id ): string {
		$stamp = (int) gmmktime( 0, 0, 0, $id % 100, 1, intdiv( $id, 100 ) );
		return (string) wp_date( 'F Y', $stamp, new \DateTimeZone( 'UTC' ) );
	}

	/**
	 * Label, detail and fix, in plain text.
	 *
	 * @param array<string, mixed> $item A row.
	 */
	protected function column_local( $item ): string {
		$out = '<strong>' . esc_html( Analyzer::label( $item['local_status'] ) ) . '</strong>';
		if ( '' !== $item['local_detail'] ) {
			$out .= '<br>' . esc_html( $item['local_detail'] );
		}
		$fix = Analyzer::fix( $item['local_status'], $item['local_detail'] );
		return $out . ( '' === $fix ? '' : '<br><em>' . esc_html( $fix ) . '</em>' );
	}

	/**
	 * Google's answer for the row, in its own words (SPEC F6); never our own claim.
	 *
	 * @param array<string, mixed> $item A row.
	 */
	protected function column_google( $item ): string {
		if ( 'not-in-property' === $item['google_reason'] ) {
			return esc_html__( "Not checked: Google says this URL isn't part of the connected property", 'performant-indexing-status' );
		}
		if ( null !== $item['google_verdict'] ) {
			return $this->google_result( $item );
		}
		if ( 'connected' !== Property::state() ) {
			return esc_html__( 'Not connected', 'performant-indexing-status' ) . ' <a href="' . esc_url( add_query_arg( array( 'page' => Shell::SLUG, 'tab' => 'google' ), admin_url( 'tools.php' ) ) ) . '">' . esc_html__( 'Connect Google', 'performant-indexing-status' ) . '</a>'; // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- short.
		}
		return esc_html__( 'Not checked', 'performant-indexing-status' );
	}

	/**
	 * Indexed, or Not indexed with Google's coverage text, then the dates.
	 *
	 * @param array<string, mixed> $item A row with a verdict.
	 */
	private function google_result( array $item ): string {
		$pass = 'pass' === $item['google_verdict'];
		$out  = '<strong>' . ( $pass ? esc_html__( 'Indexed', 'performant-indexing-status' ) : esc_html__( 'Not indexed', 'performant-indexing-status' ) ) . '</strong>';
		if ( ! $pass ) {
			$out .= $this->google_reason_lines( $item );
		}
		if ( ! empty( $item['google_checked'] ) ) {
			/* translators: %s: date and time. */
			$out .= '<br>' . esc_html( sprintf( __( 'Checked %s', 'performant-indexing-status' ), $this->date( $item['google_checked'] ) ) );
		}
		if ( ! empty( $item['google_last_crawl'] ) ) {
			/* translators: %s: date and time. */
			$out .= '<br>' . esc_html( sprintf( __( 'Last crawled %s', 'performant-indexing-status' ), $this->date( $item['google_last_crawl'] ) ) );
		}
		if ( ! $pass && ! empty( $item['google_canonical'] ) && $item['google_canonical'] !== $item['google_user_canonical'] ) {
			/* translators: %s: a URL. */
			$out .= '<br>' . esc_html( sprintf( __( 'Google chose %s', 'performant-indexing-status' ), $item['google_canonical'] ) );
		}
		$line = Reasons::disagreement( $item );
		return $out . ( null === $line ? '' : '<br>' . esc_html( $line ) );
	}

	/**
	 * The reason's name (Google's own words for `other`), then its cause, fix and guide.
	 *
	 * @param array<string, mixed> $item A not-indexed row.
	 */
	private function google_reason_lines( array $item ): string {
		$key   = (string) ( $item['google_reason'] ?? '' );
		$key   = in_array( $key, Reasons::KEYS, true ) ? $key : Reasons::key( $item['google_coverage'] ?? null );
		$words = 'other' === $key ? (string) ( $item['google_coverage'] ?? '' ) : Reasons::label( $key );
		$out   = '' === $words ? '' : '<br>' . esc_html( $words );
		$out  .= '<br>' . esc_html( Reasons::cause( $key ) ) . '<br><em>' . esc_html( Reasons::fix( $key ) ) . '</em>';
		$guide = Reasons::guide( $key );
		if ( null !== $guide ) {
			$out .= ' <a href="' . esc_url( $guide ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Learn more', 'performant-indexing-status' ) . '</a>';
		}
		return $out;
	}

	/**
	 * A stored UTC time in the site's format.
	 *
	 * @param string $utc Stored value.
	 */
	private function date( string $utc ): string {
		return (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) strtotime( $utc . ' UTC' ) );
	}

	/**
	 * IndexNow: "Off" while the switch is off, else the row's state in words (F4).
	 *
	 * @param array<string, mixed> $item A row.
	 */
	protected function column_indexnow( $item ): string {
		if ( ! Queue::on() ) {
			return esc_html__( 'Off', 'performant-indexing-status' );
		}
		$cell = Log::cell( $item );
		return esc_html( $cell['text'] ) . ( '' === $cell['fix'] ? '' : '<br><em>' . esc_html( $cell['fix'] ) . '</em>' );
	}

	/**
	 * The tick box for the bulk action.
	 *
	 * @param array<string, mixed> $item A row.
	 */
	protected function column_cb( $item ): string {
		$id = esc_attr( (string) $item['id'] );
		/* translators: %s: the page's address. */
		$label = sprintf( __( 'Select %s', 'performant-indexing-status' ), (string) $item['url'] );
		return '<label class="screen-reader-text" for="perfindex-cb-' . $id . '">' . esc_html( $label ) . '</label><input type="checkbox" id="perfindex-cb-' . $id . '" name="perfindex_ids[]" value="' . $id . '">';
	}

	/**
	 * Send to IndexNow, Retry, Check this URL and Open in Search Console. The buttons stay hidden until screen.js runs.
	 *
	 * @param array<string, mixed> $item A row.
	 */
	private function row_actions_for( array $item ): string {
		$button  = static function ( string $label, string $css ) use ( $item ): string {
			return '<button type="button" class="button-link ' . esc_attr( $css ) . '" data-id="' . esc_attr( (string) $item['id'] ) . '">' . esc_html( $label ) . '</button>';
		};
		$actions = array();
		if ( Queue::on() ) {
			$actions['send'] = $button( __( 'Send to IndexNow', 'performant-indexing-status' ), 'perfindex-send' );
			if ( 'failed' === $item['indexnow_state'] ) {
				$actions['retry'] = $button( __( 'Retry', 'performant-indexing-status' ), 'perfindex-send' );
			}
		}
		if ( 'connected' === Property::state() && null === Checks::running() ) {
			$actions['inspect'] = $button( __( 'Check this URL', 'performant-indexing-status' ), 'perfindex-inspect' );
		}
		$out = $actions ? '<div class="perfindex-actions" hidden>' . $this->row_actions( $actions ) . '</div>' : '';
		if ( ! empty( $item['google_link'] ) ) {
			$link = '<a href="' . esc_url( $item['google_link'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Open in Search Console', 'performant-indexing-status' ) . '</a>';
			$out .= $this->row_actions( array( 'console' => $link ) );
		}
		return $out;
	}

	/**
	 * Bulk actions, only while IndexNow is on.
	 *
	 * @return array<string, string>
	 */
	protected function get_bulk_actions() {
		return Queue::on() ? array( 'perfindex_send' => __( 'Send to IndexNow', 'performant-indexing-status' ) ) : array();
	}

	/**
	 * The bulk controls, hidden until screen.js runs: they need JavaScript.
	 *
	 * @param 'top'|'bottom' $which top or bottom.
	 */
	protected function bulk_actions( $which = 'top' ) {
		echo '<div class="perfindex-bulk alignleft" hidden>';
		parent::bulk_actions( $which );
		echo '</div>';
	}

	/**
	 * The local check's time in the site's format, or a dash.
	 *
	 * @param array<string, mixed> $item A row.
	 */
	protected function column_checked( $item ): string {
		return empty( $item['local_checked'] ) ? '—' : esc_html( $this->date( $item['local_checked'] ) );
	}
}

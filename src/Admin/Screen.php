<?php
/**
 * Tools → Indexing Status: the header, Check now and the tabs (SPEC F8).
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus\Admin;

use Performant\IndexingStatus\Core\Rest;
use Performant\IndexingStatus\Core\Screen as Shell;
use Performant\IndexingStatus\Core\Jobs;
use Performant\IndexingStatus\Google\Credentials;
use Performant\IndexingStatus\Google\Property;
use Performant\IndexingStatus\Jobs\Checks;
use Performant\IndexingStatus\Jobs\InspectJob;
use Performant\IndexingStatus\Jobs\LocalCheckJob;
use Performant\IndexingStatus\Jobs\InventoryJob;
use Performant\IndexingStatus\Lifecycle;
use Performant\IndexingStatus\SkipPatterns;
use Performant\IndexingStatus\Status;

/**
 * Renders the page. Tabs are rendered by the server and reloaded after an action (SPEC §9).
 */
final class Screen {

	/**
	 * Render the page; WordPress refuses users without the capability.
	 */
	public static function render(): void {
		if ( ! current_user_can( Rest::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'performant-indexing-status' ), '', array( 'response' => 403 ) );
		}
		$has_table = Lifecycle::ensure_table();
		self::prime_options();
		echo '<div class="wrap"><h1>' . esc_html__( 'Indexing Status', 'performant-indexing-status' ) . '</h1>';
		Shell::render_header( Status::header() );
		if ( $has_table ) {
			self::render_check_controls();
			self::render_tabs();
			if ( 'reasons' === self::tab() ) {
				( new ReasonsTab() )->render();
			} elseif ( 'indexnow' === self::tab() ) {
				( new IndexNowTab( self::log_page() ) )->render();
			} elseif ( 'google' === self::tab() ) {
				( new GoogleTab() )->render();
			} else {
				( new PagesTable( self::query() ) )->render();
			}
		}
		self::render_foot();
		echo '</div>';
	}

	/**
	 * Read the screen's options that are not autoloaded in one query instead of one each, to stay within SPEC §10's budget.
	 */
	private static function prime_options(): void {
		wp_prime_option_caches(
			array(
				SkipPatterns::OPTION,
				Status::KEEP_OPTION,
				Credentials::OPTION,
				Jobs::OPTION . InspectJob::NAME,
				Jobs::OPTION . LocalCheckJob::NAME,
				Jobs::OPTION . InventoryJob::NAME,
			)
		);
	}

	/**
	 * The page's query arguments, as strings (each is validated where it is used).
	 *
	 * @return array<string, string>
	 */
	public static function query(): array {
		$query = array();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- reading filters from the address of a read-only view.
		foreach ( array( 'paged', 'local', 'google', 'subtype', 's', 'orderby', 'order' ) as $key ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$query[ $key ] = isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) : '';
		}
		return $query;
	}

	/**
	 * The tab asked for: pages, reasons, indexnow or google.
	 */
	public static function tab(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- reading the tab from the address of a read-only view.
		$tab = isset( $_GET['tab'] ) && is_string( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';
		return in_array( $tab, array( 'reasons', 'indexnow', 'google' ), true ) ? $tab : 'pages';
	}

	/**
	 * The IndexNow log page asked for, from 1.
	 */
	private static function log_page(): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return isset( $_GET['log_page'] ) && is_string( $_GET['log_page'] ) ? max( 1, (int) $_GET['log_page'] ) : 1;
	}

	/**
	 * The Check now button, Cancel, and the progress region that screen.js fills.
	 */
	private static function render_check_controls(): void {
		$running = Checks::progress();
		echo '<div class="perfindex-check" data-running="' . esc_attr( null === $running['running'] ? '0' : '1' ) . '" data-phase="' . esc_attr( (string) $running['phase'] ) . '" data-done="' . esc_attr( (string) $running['progress']['done'] ) . '" data-total="' . esc_attr( (string) $running['progress']['total'] ) . '" style="margin:1em 0">';
		echo '<button type="button" class="button button-primary perfindex-check-now" hidden>' . esc_html__( 'Check now', 'performant-indexing-status' ) . '</button> ';
		$connected = 'connected' === Property::state();
		if ( $connected ) {
			echo '<button type="button" class="button perfindex-check-google" hidden>' . esc_html__( 'Check with Google', 'performant-indexing-status' ) . '</button> ';
		}
		echo '<button type="button" class="button perfindex-cancel" hidden>' . esc_html__( 'Cancel', 'performant-indexing-status' ) . '</button> ';
		echo '<progress class="perfindex-progress" hidden></progress> ';
		echo '<span class="perfindex-progress-text" aria-live="polite"></span>';
		echo '<span class="perfindex-error" aria-live="polite"></span>';
		if ( $connected && empty( Status::state()['check_ran'] ) ) {
			echo '<p class="perfindex-press-first">' . esc_html__( 'Press Check now first: until then only the home page is listed, so Check with Google inspects only that.', 'performant-indexing-status' ) . '</p>';
		}
		$done = self::google_done_text();
		echo '<p class="notice notice-success inline perfindex-notice" role="status"' . ( '' === $done ? ' hidden' : '' ) . '>' . esc_html( $done ) . '</p>';
		echo '<noscript>' . esc_html__( 'Check now needs JavaScript.', 'performant-indexing-status' ) . '</noscript>';
		echo '</div>';
	}

	/**
	 * What a Google run that finished in the last 5 minutes checked, for the first render after it; else ''.
	 */
	private static function google_done_text(): string {
		$job = Jobs::status( InspectJob::NAME );
		$at  = empty( $job['finished'] ) ? 0 : (int) strtotime( $job['finished'] . ' UTC' );
		if ( $job['running'] || $job['cancelled'] || ! $at || time() - $at > 5 * MINUTE_IN_SECONDS ) {
			return '';
		}
		$total = (int) ( $job['progress']['total'] ?? 0 );
		if ( get_transient( 'perfindex_google_done' ) === (string) $at ) {
			return '';
		}
		set_transient( 'perfindex_google_done', (string) $at, 5 * MINUTE_IN_SECONDS );
		if ( 200 === $total ) {
			return __( 'Checked the 200 most recently changed pages', 'performant-indexing-status' );
		}
		/* translators: %s: number of pages. */
		return $total > 1 ? sprintf( __( 'Checked all %s pages with Google', 'performant-indexing-status' ), number_format_i18n( $total ) ) : '';
	}

	/**
	 * The foot of every tab: the Keep data box and Copy diagnostics (SPEC F8, CORE C8).
	 */
	private static function render_foot(): void {
		echo '<div class="perfindex-foot" style="margin-top:2em">';
		self::render_skip_patterns();
		echo '<p><label><input type="checkbox" class="perfindex-keep-data" disabled' . checked( '1', (string) get_option( Status::KEEP_OPTION, '0' ), false ) . '> ' . esc_html__( 'Keep data when the plugin is deleted', 'performant-indexing-status' ) . '</label> ';
		echo '<span class="perfindex-keep-saved" aria-live="polite"></span><span class="perfindex-error" aria-live="polite"></span><br>';
		echo '<span class="description">' . esc_html__( 'The list of pages and the log stay in the database. The Google key is always deleted.', 'performant-indexing-status' ) . '</span>';
		echo '<noscript> ' . esc_html__( 'This box needs JavaScript.', 'performant-indexing-status' ) . '</noscript></p>';
		echo '<details class="perfindex-diagnostics"><summary>' . esc_html__( 'Copy diagnostics', 'performant-indexing-status' ) . '</summary>';
		echo '<p><textarea readonly rows="14" class="large-text code" aria-label="' . esc_attr__( 'Diagnostics', 'performant-indexing-status' ) . '"></textarea></p>';
		echo '<noscript><p>' . esc_html__( 'Without JavaScript, the same details are in Tools → Site Health → Info.', 'performant-indexing-status' ) . '</p></noscript>';
		echo '<p><button type="button" class="button perfindex-copy" hidden>' . esc_html__( 'Copy', 'performant-indexing-status' ) . '</button> <span class="perfindex-copied" aria-live="polite"></span></p>';
		echo '</details></div>';
	}

	/**
	 * The closed "Pages to leave out" section: one pattern a line, saved through the settings route (SPEC F9).
	 */
	private static function render_skip_patterns(): void {
		echo '<details class="perfindex-skip"><summary>' . esc_html__( 'Pages to leave out', 'performant-indexing-status' ) . '</summary>';
		echo '<p><label for="perfindex-skip-text">' . esc_html__( 'One path pattern a line. * matches anything; $ at the end matches the end. A line starting with # is a note.', 'performant-indexing-status' ) . '</label><br>';
		echo '<textarea id="perfindex-skip-text" class="large-text code" rows="6" readonly placeholder="' . esc_attr( "/cart/\n/tag/*/feed/$" ) . '">' . esc_textarea( SkipPatterns::text() ) . '</textarea></p>';
		echo '<noscript><p>' . esc_html__( 'This box needs JavaScript.', 'performant-indexing-status' ) . '</p></noscript>';
		echo '<p><button type="button" class="button perfindex-skip-save" disabled>' . esc_html__( 'Save patterns', 'performant-indexing-status' ) . '</button> ';
		echo '<span class="perfindex-skip-result" aria-live="polite"></span></p></details>';
	}

	/**
	 * The tabs that exist: Pages, Reasons, IndexNow and Google.
	 */
	private static function render_tabs(): void {
		$current = self::tab();
		echo '<nav class="nav-tab-wrapper">';
		foreach ( array(
			'pages'    => __( 'Pages', 'performant-indexing-status' ),
			'reasons'  => __( 'Reasons', 'performant-indexing-status' ),
			'indexnow' => __( 'IndexNow', 'performant-indexing-status' ),
			'google'   => __( 'Google', 'performant-indexing-status' ),
		) as $slug => $label ) {
			printf(
				'<a class="nav-tab%1$s" href="%2$s">%3$s</a>',
				$slug === $current ? ' nav-tab-active' : '',
				esc_url( add_query_arg( array( 'page' => Shell::SLUG, 'tab' => $slug ), admin_url( 'tools.php' ) ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- short.
				esc_html( $label )
			);
		}
		echo '</nav>';
	}
}

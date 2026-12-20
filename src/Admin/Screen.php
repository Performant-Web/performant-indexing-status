<?php
/**
 * Tools → Indexing Status: the header, Check now and the tabs (SPEC F8).
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus\Admin;

use Performant\IndexingStatus\Core\Rest;
use Performant\IndexingStatus\Core\Screen as Shell;
use Performant\IndexingStatus\Jobs\Checks;
use Performant\IndexingStatus\Lifecycle;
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
		echo '<div class="wrap"><h1>' . esc_html__( 'Indexing Status', 'performant-indexing-status' ) . '</h1>';
		Shell::render_header( Status::header() );
		if ( $has_table ) {
			self::render_check_controls();
			self::render_tabs();
			( new PagesTable( self::query() ) )->render();
		}
		echo '</div>';
	}

	/**
	 * The page's query arguments, as strings (each is validated where it is used).
	 *
	 * @return array<string, string>
	 */
	public static function query(): array {
		$query = array();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- reading filters from the address of a read-only view.
		foreach ( array( 'paged', 'local', 'subtype', 's', 'orderby', 'order' ) as $key ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$query[ $key ] = isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) : '';
		}
		return $query;
	}

	/**
	 * The Check now button, Cancel, and the progress region that screen.js fills.
	 */
	private static function render_check_controls(): void {
		$running = Checks::progress();
		echo '<div class="perfindex-check" data-running="' . esc_attr( null === $running['running'] ? '0' : '1' ) . '" data-phase="' . esc_attr( (string) $running['phase'] ) . '" data-done="' . esc_attr( (string) $running['progress']['done'] ) . '" data-total="' . esc_attr( (string) $running['progress']['total'] ) . '" style="margin:1em 0">';
		echo '<button type="button" class="button button-primary perfindex-check-now" hidden>' . esc_html__( 'Check now', 'performant-indexing-status' ) . '</button> ';
		echo '<button type="button" class="button perfindex-cancel" hidden>' . esc_html__( 'Cancel', 'performant-indexing-status' ) . '</button> ';
		echo '<progress class="perfindex-progress" hidden></progress> ';
		echo '<span class="perfindex-progress-text" aria-live="polite"></span>';
		echo '<span class="perfindex-error" aria-live="polite"></span>';
		echo '<p class="notice notice-success inline perfindex-notice" role="status" hidden></p>';
		echo '<noscript>' . esc_html__( 'Check now needs JavaScript.', 'performant-indexing-status' ) . '</noscript>';
		echo '</div>';
	}

	/**
	 * The tabs that exist: Pages only, for now.
	 */
	private static function render_tabs(): void {
		echo '<nav class="nav-tab-wrapper"><a class="nav-tab nav-tab-active" href="' . esc_url( add_query_arg( array( 'page' => Shell::SLUG, 'tab' => 'pages' ), admin_url( 'tools.php' ) ) ) . '">' . esc_html__( 'Pages', 'performant-indexing-status' ) . '</a></nav>'; // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- short.
	}
}

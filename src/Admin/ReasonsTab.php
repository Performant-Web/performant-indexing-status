<?php
/**
 * The Reasons tab (SPEC F8, F6): Google's reasons and the local statuses, grouped with counts, each linking to the filtered Pages tab.
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Performant\IndexingStatus\Core\Screen as Shell;
use Performant\IndexingStatus\Google\Property;
use Performant\IndexingStatus\LocalCheck\Analyzer;
use Performant\IndexingStatus\Reasons;
use Performant\IndexingStatus\Status;

/**
 * Prints two lists from two grouped queries over tracked rows. Zero-count lines are left out.
 */
final class ReasonsTab {

	/**
	 * Print the tab.
	 */
	public function render(): void {
		echo '<div class="perfindex-reasons">';
		echo '<h2>' . esc_html__( 'Reasons', 'performant-indexing-status' ) . '</h2>';
		$local = Status::counts();
		if ( 0 === array_sum( $local ) ) {
			echo '<p class="perfindex-reasons-empty">' . esc_html__( 'No pages tracked yet. Check now lists them.', 'performant-indexing-status' ) . '</p>';
		} else {
			$this->render_google( PagesTable::google_counts() );
			$this->render_local( $local );
		}
		echo '</div>';
	}

	/**
	 * The Google group, or the sentence that says why it is empty.
	 *
	 * @param array<string, int> $counts Filter value => tracked rows.
	 */
	private function render_google( array $counts ): void {
		echo '<h3>' . esc_html__( 'Google', 'performant-indexing-status' ) . '</h3>';
		$answered = array_sum( $counts ) - $counts['not-checked'];
		if ( 0 === $answered ) {
			if ( 'connected' !== Property::state() ) {
				echo '<p class="perfindex-reasons-google-empty">' . esc_html__( 'Not connected', 'performant-indexing-status' ) . ' <a href="' . esc_url( add_query_arg( array( 'page' => Shell::SLUG, 'tab' => 'google' ), admin_url( 'tools.php' ) ) ) . '">' . esc_html__( 'Connect Google', 'performant-indexing-status' ) . '</a></p>'; // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- short.
			} else {
				echo '<p class="perfindex-reasons-google-empty">' . esc_html__( 'Not checked with Google yet.', 'performant-indexing-status' ) . '</p>';
			}
			return;
		}
		// The order: indexed, the reasons, not in the property, not checked.
		$order = array_merge( array( 'indexed' ), Reasons::KEYS, array( 'not-in-property', 'not-checked' ) );
		echo '<ul class="perfindex-reasons-google">';
		foreach ( $order as $value ) {
			if ( empty( $counts[ $value ] ) ) {
				continue;
			}
			$label = Reasons::filter_label( $value ) ?: Reasons::label( $value ); // phpcs:ignore Universal.Operators.DisallowShortTernary -- empty means "not a filter value".
			$this->render_line( 'google', $value, $label, $counts[ $value ], Reasons::cause( $value ), Reasons::fix( $value ) );
		}
		echo '</ul>';
	}

	/**
	 * The local statuses group.
	 *
	 * @param array<string, int> $counts Local status => tracked rows.
	 */
	private function render_local( array $counts ): void {
		echo '<h3>' . esc_html__( 'On this site', 'performant-indexing-status' ) . '</h3><ul class="perfindex-reasons-local">';
		foreach ( Analyzer::statuses() as $status ) {
			if ( empty( $counts[ $status ] ) ) {
				continue;
			}
			$this->render_line( 'local', $status, Analyzer::label( $status ), $counts[ $status ], '', Analyzer::fix( $status, '' ) );
		}
		echo '</ul>';
	}

	/**
	 * One line: the name as a link to the Pages tab with its filter, the count, then the cause and the fix.
	 *
	 * @param string $arg   google or local.
	 * @param string $value The filter value.
	 * @param string $label The words shown.
	 * @param int    $count Tracked rows.
	 * @param string $cause What it means, or ''.
	 * @param string $fix   What to do, or ''.
	 */
	private function render_line( string $arg, string $value, string $label, int $count, string $cause, string $fix ): void {
		$url = add_query_arg( array( 'page' => Shell::SLUG, 'tab' => 'pages', $arg => $value ), admin_url( 'tools.php' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- short.
		echo '<li class="perfindex-reasons-line"><a href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a> <strong>' . esc_html( number_format_i18n( $count ) ) . '</strong>';
		foreach ( array_filter( array( $cause, $fix ) ) as $text ) {
			echo '<br><span class="description">' . esc_html( $text ) . '</span>';
		}
		echo '</li>';
	}
}

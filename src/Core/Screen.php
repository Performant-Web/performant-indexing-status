<?php
/**
 * The admin screen's shell (CORE C3): one Tools submenu, the status header, our assets only on our page.
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus\Core;

use Performant\IndexingStatus\Admin\Screen as Page;

/**
 * Registers the menu entry under the plugin's capability and renders the status header inline,
 * never through admin_notices (SPEC §9: no notice outside our screen).
 */
final class Screen {

	const SLUG = 'performant-indexing-status';

	/**
	 * The hook suffix WordPress gave our page; '' until the menu is added.
	 *
	 * @var string
	 */
	private static string $hook = '';

	/**
	 * Hook the menu and the assets.
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'add_menu' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
	}

	/**
	 * Add Tools → Indexing Status.
	 */
	public static function add_menu(): void {
		add_management_page(
			__( 'Indexing Status', 'performant-indexing-status' ),
			__( 'Indexing Status', 'performant-indexing-status' ),
			Rest::capability(),
			self::SLUG,
			array( Page::class, 'render' )
		);
		// Read the suffix WordPress uses for our page; add_management_page() doesn't return it everywhere.
		self::$hook = (string) get_plugin_page_hookname( self::SLUG, 'tools.php' );
	}

	/**
	 * Load the script on our page only.
	 *
	 * @param string $hook_suffix The current admin page.
	 */
	public static function enqueue( string $hook_suffix ): void {
		if ( '' === self::$hook || self::$hook !== $hook_suffix ) {
			return;
		}
		// A phone-width rule for the Pages tab's filter row; it loads here only, so it can't reach other screens.
		wp_enqueue_style(
			'perfindex-screen-css',
			plugins_url( 'assets/css/screen.css', PERFINDEX_FILE ),
			array( 'common', 'list-tables' ),
			PERFINDEX_VERSION
		);
		wp_enqueue_script(
			'perfindex-screen',
			plugins_url( 'assets/js/screen.js', PERFINDEX_FILE ),
			array( 'wp-api-fetch' ),
			PERFINDEX_VERSION,
			array( 'in_footer' => true )
		);
		wp_localize_script(
			'perfindex-screen',
			'perfindexScreen',
			array(
				'listing'       => __( 'Listing pages…', 'performant-indexing-status' ),
				/* translators: 1: pages checked, 2: pages in total. */
				'checked'       => __( 'Checked %1$s of %2$s', 'performant-indexing-status' ),
				/* translators: 1: pages checked, 2: pages in total. */
				'googleChecked' => __( 'Checked with Google: %1$s of %2$s', 'performant-indexing-status' ),
				'busy'          => __( 'A check is already running.', 'performant-indexing-status' ),
				/* translators: %s: number of pages. */
				'queued'        => __( 'Queued %s pages. They are checked and sent within a few minutes.', 'performant-indexing-status' ),
				'queued1'       => __( 'Queued 1 page. It is checked and sent within a few minutes.', 'performant-indexing-status' ),
				'none'          => __( 'Tick at least one page first.', 'performant-indexing-status' ),
				'tooBig'        => __( "This file is larger than 16 KB, so it isn't a Google service-account key.", 'performant-indexing-status' ),
				'pick'          => __( 'Pick the Search Console property for this site:', 'performant-indexing-status' ),
				'saved'         => __( 'Saved.', 'performant-indexing-status' ),
				'copied'        => __( 'Copied.', 'performant-indexing-status' ),
				'usePick'       => __( 'Use this property', 'performant-indexing-status' ),
			)
		);
	}

	/**
	 * The status header: a notice-styled box in our own screen (red, amber, green, grey).
	 *
	 * @param array{colour: string, text: string, fix: string} $header From Status::header().
	 */
	public static function render_header( array $header ): void {
		$classes = array(
			'red'   => 'notice-error',
			'amber' => 'notice-warning',
			'green' => 'notice-success',
			'grey'  => 'notice-info',
		);
		printf(
			'<div class="notice %1$s inline perfindex-header"><p>%2$s</p>%3$s</div>',
			esc_attr( $classes[ $header['colour'] ] ?? 'notice-info' ),
			esc_html( $header['text'] ),
			'' === $header['fix'] ? '' : '<p>' . esc_html( $header['fix'] ) . '</p>'
		);
	}
}

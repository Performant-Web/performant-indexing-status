<?php
/**
 * The admin screen's assets (CORE C3): loaded on our page only, never elsewhere.
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus\Tests\Core;

use Performant\IndexingStatus\Core\Screen;
use WP_UnitTestCase;

/**
 * Covers Core\Screen::enqueue(): the script and the phone stylesheet go out on Tools → Indexing Status only.
 */
class ScreenEnqueueTest extends WP_UnitTestCase {

	const STYLE  = 'perfindex-screen-css';
	const SCRIPT = 'perfindex-screen';

	/**
	 * The hook suffix WordPress gives our page once the menu is added.
	 *
	 * @var string
	 */
	private string $our_hook = '';

	public function set_up() {
		parent::set_up();
		Screen::add_menu();
		$this->our_hook = (string) get_plugin_page_hookname( Screen::SLUG, 'tools.php' );
		wp_dequeue_style( self::STYLE );
		wp_dequeue_script( self::SCRIPT );
	}

	public function tear_down() {
		wp_dequeue_style( self::STYLE );
		wp_dequeue_script( self::SCRIPT );
		parent::tear_down();
	}

	public function test_our_page_enqueues_the_screen_stylesheet() {
		Screen::enqueue( $this->our_hook );

		$this->assertTrue( wp_style_is( self::STYLE, 'enqueued' ) );
		$this->assertStringEndsWith( 'assets/css/screen.css', wp_styles()->registered[ self::STYLE ]->src );
	}

	public function test_our_page_still_enqueues_the_script() {
		Screen::enqueue( $this->our_hook );

		$this->assertTrue( wp_script_is( self::SCRIPT, 'enqueued' ) );
	}

	public function test_other_pages_enqueue_neither_the_style_nor_the_script() {
		Screen::enqueue( 'edit.php' );

		$this->assertFalse( wp_style_is( self::STYLE, 'enqueued' ) );
		$this->assertFalse( wp_script_is( self::SCRIPT, 'enqueued' ) );
	}
}

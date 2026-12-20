<?php
/**
 * Plugin Name:       Performant Indexing Status
 * Description:       See which pages search engines can index, which ones Google has indexed, and why the rest aren't. IndexNow included. No account.
 * Version:           0.1.0
 * Requires at least: 6.8
 * Requires PHP:      8.0
 * Author:            Performant
 * Author URI:        https://performantweb.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       performant-indexing-status
 *
 * @package Performant\IndexingStatus
 */

// This file must parse on old PHP so the requirement check can run: no PHP 8 syntax here.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'PERFINDEX_VERSION', '0.1.0' );
define( 'PERFINDEX_FILE', __FILE__ );
define( 'PERFINDEX_DIR', __DIR__ );

require_once __DIR__ . '/src/Requirements.php';

if ( ! Performant\IndexingStatus\Requirements::are_met( PHP_VERSION, get_bloginfo( 'version' ) ) ) {
	// The message is translated at display time (translations can't load this early), on the Plugins screen only.
	add_action( 'admin_notices', array( 'Performant\\IndexingStatus\\Requirements', 'render_notice' ) );
	return;
}

require_once __DIR__ . '/src/Autoloader.php';
Performant\IndexingStatus\Autoloader::register( __DIR__ . '/src' );

register_activation_hook( __FILE__, array( Performant\IndexingStatus\Lifecycle::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( Performant\IndexingStatus\Lifecycle::class, 'deactivate' ) );
add_action( 'plugins_loaded', array( Performant\IndexingStatus\Plugin::class, 'boot' ) );

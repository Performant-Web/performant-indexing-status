<?php
/**
 * Constants PHPStan can't see (defined by WordPress at runtime).
 *
 * @package Performant\IndexingStatus
 */

define( 'WP_UNINSTALL_PLUGIN', 'performant-indexing-status/performant-indexing-status.php' );

require __DIR__ . '/stubs/wp-cli.php';

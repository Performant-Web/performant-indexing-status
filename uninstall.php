<?php
/**
 * Uninstall: removes this site's data, as Lifecycle::uninstall() lists it (SPEC §14).
 *
 * @package Performant\IndexingStatus
 */

// This file must parse on old PHP, as the bootstrap does: no PHP 8 syntax here.

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/src/Requirements.php';

// On a PHP or WordPress too old for the plugin, its classes can't load; it never stored anything there either.
if ( Performant\IndexingStatus\Requirements::are_met( PHP_VERSION, get_bloginfo( 'version' ) ) ) {
	require_once __DIR__ . '/src/Autoloader.php';
	Performant\IndexingStatus\Autoloader::register( __DIR__ . '/src' );
	Performant\IndexingStatus\Lifecycle::uninstall();
}

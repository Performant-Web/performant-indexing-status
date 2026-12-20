<?php
/**
 * Plugin entry point.
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus;

/**
 * Wires the components together on plugins_loaded. Components are added as they're built (SPEC §9, ROADMAP).
 */
final class Plugin {

	/**
	 * Whether boot() has run.
	 *
	 * @var bool
	 */
	private static bool $booted = false;

	/**
	 * Hook everything up, once.
	 */
	public static function boot(): void {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;

		Lifecycle::register();
		Core\Jobs::register_hooks();
		Urls::register();

		/**
		 * Fires once the plugin has booted.
		 */
		do_action( 'perfindex_loaded' );
	}
}

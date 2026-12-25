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
		Rest::register();
		IndexNow\LogExport::register();
		// Before the main query: the key-file request is answered without any query of ours (SPEC §10).
		add_action( 'init', array( IndexNow\Key::class, 'serve' ), 0 );
		if ( is_admin() ) {
			Core\Screen::register();
			Core\Diagnostics::register();
		}
		Core\Jobs::register(
			'inventory',
			array(
				'callback'   => array( Jobs\InventoryJob::class, 'batch' ),
				'time_limit' => 20,
			)
		);

		Core\Jobs::register(
			'local_check',
			array(
				'callback'   => array( Jobs\LocalCheckJob::class, 'batch' ),
				'time_limit' => 20,
			)
		);

		Core\Jobs::register(
			'inspect',
			array(
				'callback'   => array( Jobs\InspectJob::class, 'batch' ),
				'time_limit' => 20,
			)
		);

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'performant-indexing', Cli::class );
		}

		add_action( Jobs\Drain::HOOK, array( Jobs\Drain::class, 'run' ) );
		add_action(
			'perfindex_drain_ping',
			static function (): void {
				Jobs\PingJob::batch();
			}
		);

		/**
		 * Fires once the plugin has booted.
		 */
		do_action( 'perfindex_loaded' );
	}
}

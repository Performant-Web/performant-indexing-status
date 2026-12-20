<?php
/**
 * The REST routes under performant-indexing/v1 (SPEC §9).
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus;

use Performant\IndexingStatus\Core\Rest as Base;
use Performant\IndexingStatus\Jobs\Checks;
use WP_Error;
use WP_REST_Response;
use WP_REST_Server;

/**
 * The check routes: start, cancel, status.
 */
final class Rest {

	const NAMESPACE = 'performant-indexing/v1';

	/**
	 * Hook route registration.
	 */
	public static function register(): void {
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
	}

	/**
	 * Register the routes.
	 */
	public static function routes(): void {
		Base::route(
			self::NAMESPACE,
			'/check',
			array(
				'methods'  => WP_REST_Server::CREATABLE,
				'callback' => array( self::class, 'check' ),
			)
		);
		Base::route(
			self::NAMESPACE,
			'/check/cancel',
			array(
				'methods'  => WP_REST_Server::CREATABLE,
				'callback' => array( self::class, 'cancel' ),
			)
		);
		Base::route(
			self::NAMESPACE,
			'/status',
			array(
				'methods'  => WP_REST_Server::READABLE,
				'callback' => array( self::class, 'status' ),
			)
		);
	}

	/**
	 * POST /check: 202 when started, 409 when a check runs, 500 when the table can't exist.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public static function check() {
		if ( ! Lifecycle::ensure_table() ) {
			$message = (string) ( Status::state()['table_error'] ?? '' );
			return Base::error( 'perfindex_no_table', '' !== $message ? $message : __( 'The plugin\'s table could not be created.', 'performant-indexing-status' ), 500 );
		}
		if ( ! Checks::start_local() ) {
			return Base::error( 'perfindex_busy', __( 'A check is already running.', 'performant-indexing-status' ), 409 );
		}
		return new WP_REST_Response( array( 'started' => true ), 202 );
	}

	/**
	 * POST /check/cancel: always 200.
	 */
	public static function cancel(): WP_REST_Response {
		$was_running = null !== Checks::running();
		Checks::cancel();
		return new WP_REST_Response( array( 'cancelled' => $was_running ), 200 );
	}

	/**
	 * GET /status: the running job's progress and the status header.
	 */
	public static function status(): WP_REST_Response {
		return new WP_REST_Response( Checks::progress() + array( 'header' => Status::header() ), 200 );
	}
}

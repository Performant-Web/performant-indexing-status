<?php
/**
 * The REST routes under performant-indexing/v1 (SPEC §9).
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus;

use Performant\IndexingStatus\Core\Rest as Base;
use Performant\IndexingStatus\IndexNow\Key;
use Performant\IndexingStatus\IndexNow\Queue;
use Performant\IndexingStatus\Jobs\Checks;
use Performant\IndexingStatus\Jobs\Drain;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * The check routes (start, cancel, status) and the IndexNow switch and New key (SPEC §9).
 */
final class Rest {

	const NAMESPACE = 'performant-indexing/v1';

	/**
	 * Most ids one ping call takes.
	 */
	const MAX_PING_IDS = 500;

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
		Base::route(
			self::NAMESPACE,
			'/indexnow',
			array(
				'methods'  => WP_REST_Server::CREATABLE,
				'callback' => array( self::class, 'indexnow' ),
				'args'     => array(
					'on'      => array(
						'type'              => 'boolean',
						'sanitize_callback' => 'rest_sanitize_boolean',
					),
					'new_key' => array(
						'type'              => 'boolean',
						'sanitize_callback' => 'rest_sanitize_boolean',
					),
				),
			)
		);
		Base::route(
			self::NAMESPACE,
			'/urls/ping',
			array(
				'methods'  => WP_REST_Server::CREATABLE,
				'callback' => array( self::class, 'ping' ),
				'args'     => array(
					'ids'    => array(
						'type'     => 'array',
						'maxItems' => self::MAX_PING_IDS,
						'items'    => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
					),
					'failed' => array(
						'type'              => 'boolean',
						'sanitize_callback' => 'rest_sanitize_boolean',
					),
				),
			)
		);
	}

	/**
	 * POST /urls/ping: queue rows (`ids`) or every failed row (`failed`) for IndexNow. 409 while it is off; 202 with the count.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function ping( WP_REST_Request $request ) {
		$ids    = $request->get_param( 'ids' );
		$failed = true === $request->get_param( 'failed' );
		if ( ! $failed && ( ! is_array( $ids ) || ! $ids ) ) {
			return Base::error( 'perfindex_nothing_to_ping', __( 'Send ids, or failed: true.', 'performant-indexing-status' ), 400 );
		}
		if ( ! Queue::on() ) {
			return Base::error( 'perfindex_indexnow_off', __( 'IndexNow is off. Switch it on on the IndexNow tab.', 'performant-indexing-status' ), 409 );
		}
		$queued = $failed ? Queue::failed() : Queue::rows( array_map( 'intval', (array) $ids ) );
		return new WP_REST_Response( array( 'queued' => $queued ), 202 );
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

	/**
	 * POST /indexnow: the switch (`on`) and New key (`new_key`), `on` applied first. 400 when neither is given.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function indexnow( WP_REST_Request $request ) {
		$on      = $request->get_param( 'on' );
		$new_key = $request->get_param( 'new_key' );
		if ( null === $on && null === $new_key ) {
			return Base::error( 'perfindex_nothing_to_change', __( 'Nothing to change.', 'performant-indexing-status' ), 400 );
		}
		if ( null !== $on ) {
			self::set_switch( (bool) $on );
		}
		if ( true === $new_key ) {
			Key::rotate();
		}
		return new WP_REST_Response(
			array(
				'on'           => Queue::on(),
				'key_location' => Key::location(),
			),
			200
		);
	}

	/**
	 * Turn IndexNow on or off. Sends nothing: pings happen only in the drain (Must never 4).
	 *
	 * Every step is idempotent, so asking for the state the switch is already in changes nothing.
	 * Off keeps the key (F3): Key::matches() reads the switch, so the key file stops being served.
	 *
	 * @param bool $on Whether IndexNow should be on.
	 */
	private static function set_switch( bool $on ): void {
		if ( ! $on ) {
			update_option( Key::SWITCH_OPTION, '0', true );
			Queue::stop();
			Status::update_state( array( 'indexnow_403' => null ) );
			if ( empty( Status::state()['check_ran'] ) ) {
				Drain::unschedule();
			}
			return;
		}
		Key::ensure();
		update_option( Key::SWITCH_OPTION, '1', true );
		Drain::ensure_scheduled();
	}
}

<?php
/**
 * The REST routes under performant-indexing/v1 (SPEC §9).
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus;

use Performant\IndexingStatus\Core\Diagnostics;
use Performant\IndexingStatus\Core\Rest as Base;
use Performant\IndexingStatus\Google\Credentials;
use Performant\IndexingStatus\Google\Property;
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
			'/check/google',
			array(
				'methods'  => WP_REST_Server::CREATABLE,
				'callback' => array( self::class, 'check_google' ),
			)
		);
		Base::route(
			self::NAMESPACE,
			'/urls/inspect',
			array(
				'methods'  => WP_REST_Server::CREATABLE,
				'callback' => array( self::class, 'inspect_url' ),
				'args'     => array(
					'id' => array(
						'type'     => 'integer',
						'minimum'  => 1,
						'required' => true,
					),
				),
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
		Base::route(
			self::NAMESPACE,
			'/settings',
			array(
				'methods'  => WP_REST_Server::CREATABLE,
				'callback' => array( self::class, 'settings' ),
				'args'     => array(
					'keep_data'     => array(
						'type'              => 'boolean',
						'sanitize_callback' => 'rest_sanitize_boolean',
					),
					'skip_patterns' => array( 'type' => 'string' ),
				),
			)
		);
		Base::route(
			self::NAMESPACE,
			'/diagnostics',
			array(
				'methods'  => WP_REST_Server::READABLE,
				'callback' => array( self::class, 'diagnostics' ),
			)
		);
		Base::route(
			self::NAMESPACE,
			'/google/key',
			array(
				'methods'  => WP_REST_Server::CREATABLE,
				'callback' => array( self::class, 'google_key' ),
				'args'     => array(
					'key' => array(
						'type'     => 'string',
						'required' => true,
					),
				),
			)
		);
		Base::route(
			self::NAMESPACE,
			'/google/key',
			array(
				'methods'  => WP_REST_Server::DELETABLE,
				'callback' => array( self::class, 'google_disconnect' ),
			)
		);
		Base::route(
			self::NAMESPACE,
			'/google/properties',
			array(
				'methods'  => WP_REST_Server::READABLE,
				'callback' => array( self::class, 'google_properties' ),
			)
		);
		Base::route(
			self::NAMESPACE,
			'/google/property',
			array(
				'methods'  => WP_REST_Server::CREATABLE,
				'callback' => array( self::class, 'google_property' ),
				'args'     => array(
					'siteUrl' => array(
						'type'     => 'string',
						'required' => true,
					),
				),
			)
		);
	}

	/**
	 * GET /diagnostics: the Copy diagnostics block, built when the box is opened so the screen stays in its query budget (SPEC §10).
	 */
	public static function diagnostics(): WP_REST_Response {
		return new WP_REST_Response( array( 'text' => Diagnostics::text() ), 200 );
	}

	/**
	 * POST /settings: the Keep data box (F8) and the skip patterns (F9), either alone. Makes no request and touches no row.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function settings( WP_REST_Request $request ) {
		$keep     = $request->get_param( 'keep_data' );
		$patterns = $request->get_param( 'skip_patterns' );
		if ( null === $keep && null === $patterns ) {
			return Base::error( 'rest_missing_callback_param', __( 'Send keep_data or skip_patterns.', 'performant-indexing-status' ), 400 );
		}
		if ( null !== $patterns ) {
			$saved = SkipPatterns::save( (string) $patterns );
			if ( is_wp_error( $saved ) ) {
				return new WP_Error( 'perfindex_bad_pattern', $saved->get_error_message(), array( 'status' => 400 ) + (array) $saved->get_error_data() );
			}
		}
		if ( null !== $keep ) {
			update_option( Status::KEEP_OPTION, (bool) $keep ? '1' : '0', false );
		}
		return new WP_REST_Response(
			array(
				'keep_data'     => '1' === (string) get_option( Status::KEEP_OPTION, '0' ),
				'skip_patterns' => SkipPatterns::text(),
				'message'       => __( 'Saved. The next Check now applies this.', 'performant-indexing-status' ),
			),
			200
		);
	}

	/**
	 * POST /google/key: F7 steps 1 to 4. 400 with the reason for steps 1 to 3; a step 4 failure is a 200 with `message`, the key is kept.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function google_key( WP_REST_Request $request ) {
		$connected = Credentials::connect( (string) $request->get_param( 'key' ) );
		if ( is_wp_error( $connected ) ) {
			return Base::error( (string) $connected->get_error_code(), $connected->get_error_message(), 400 );
		}
		$result = Property::refresh();
		if ( is_wp_error( $result ) ) {
			$result = array(
				'state'   => 'key_saved',
				'message' => $result->get_error_message(),
			);
		}
		return self::google_answer( $result );
	}

	/**
	 * GET /google/properties: F7 step 4 again (Retry). 409 without a key, 502 when Google fails.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public static function google_properties() {
		if ( ! Credentials::has_key() ) {
			return self::no_key();
		}
		$result = Property::refresh();
		return is_wp_error( $result ) ? self::bad_gateway( $result ) : self::google_answer( $result );
	}

	/**
	 * POST /google/property: store the owner's pick if it is among the matching properties.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function google_property( WP_REST_Request $request ) {
		if ( ! Credentials::has_key() ) {
			return self::no_key();
		}
		$chosen = Property::choose( (string) $request->get_param( 'siteUrl' ) );
		if ( is_wp_error( $chosen ) ) {
			return 'perfindex_not_a_choice' === (string) $chosen->get_error_code()
				? Base::error( (string) $chosen->get_error_code(), $chosen->get_error_message(), 400 )
				: self::bad_gateway( $chosen );
		}
		return self::google_answer( array( 'state' => 'connected' ) );
	}

	/**
	 * DELETE /google/key: Disconnect. Results on the rows stay.
	 */
	public static function google_disconnect(): WP_REST_Response {
		Credentials::disconnect();
		return new WP_REST_Response( array( 'state' => 'none' ), 200 );
	}

	/**
	 * A 200 body: the state, the account's address and what Property reported. Never the key.
	 *
	 * @param array<string,mixed> $result State, and property, choices or message.
	 */
	private static function google_answer( array $result ): WP_REST_Response {
		$result['client_email'] = Credentials::email();
		$result['property']     = $result['property'] ?? Property::get();
		return new WP_REST_Response( array_filter( $result, static fn( $v ) => null !== $v ), 200 );
	}

	/**
	 * The 409 for a route that needs a key.
	 */
	private static function no_key(): WP_Error {
		return Base::error( 'perfindex_no_key', __( 'No Google key is connected.', 'performant-indexing-status' ), 409 );
	}

	/**
	 * Google's failure as a 502 with its own code and message.
	 *
	 * @param WP_Error $error What Google\Property returned.
	 */
	private static function bad_gateway( WP_Error $error ): WP_Error {
		return Base::error( (string) $error->get_error_code(), $error->get_error_message(), 502 );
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
			return self::no_table();
		}
		if ( ! Checks::start_local() ) {
			return Base::error( 'perfindex_busy', __( 'A check is already running.', 'performant-indexing-status' ), 409 );
		}
		return new WP_REST_Response( array( 'started' => true ), 202 );
	}

	/**
	 * POST /check/google: 202 when started, 409 when a check runs or Google isn't connected, 500 when the table can't exist.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public static function check_google() {
		return self::start_google( null );
	}

	/**
	 * POST /urls/inspect: one tracked row through Google. Same answers as /check/google; 404 for an unknown or gone row.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function inspect_url( WP_REST_Request $request ) {
		return self::start_google( (int) $request->get_param( 'id' ) );
	}

	/**
	 * Start the Google check, or one row of it, and answer as SPEC §9 says. The result shows in GET /status and the rows.
	 *
	 * @param int|null $row_id One row, or null for the first rows by rank.
	 * @return WP_REST_Response|WP_Error
	 */
	private static function start_google( ?int $row_id ) {
		if ( ! Lifecycle::ensure_table() ) {
			return self::no_table();
		}
		$result = Checks::start_google( $row_id );
		if ( 'started' === $result ) {
			return new WP_REST_Response( array( 'started' => true ), 202 );
		}
		if ( 'busy' === $result ) {
			return Base::error( 'perfindex_busy', __( 'A check is already running.', 'performant-indexing-status' ), 409 );
		}
		if ( 'not_connected' === $result ) {
			return Base::error( 'perfindex_not_connected', __( 'Connect Google on the Google tab first.', 'performant-indexing-status' ), 409 );
		}
		return Base::error( 'perfindex_no_row', __( "That URL isn't tracked.", 'performant-indexing-status' ), 404 );
	}

	/**
	 * The 500 for a check route when the table can't be created; the message is the one the status header shows.
	 */
	private static function no_table(): WP_Error {
		$message = (string) ( Status::state()['table_error'] ?? '' );
		return Base::error( 'perfindex_no_table', '' !== $message ? $message : __( 'The plugin\'s table could not be created.', 'performant-indexing-status' ), 500 );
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

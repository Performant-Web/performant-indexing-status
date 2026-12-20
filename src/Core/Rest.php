<?php
/**
 * The REST base (CORE C4): one capability, one error shape.
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus\Core;

use WP_Error;

/**
 * Every route goes through route(), so none can be registered without a permission check.
 * Cookie requests need the REST nonce; WordPress core enforces that before the permission callback runs.
 */
final class Rest {

	/**
	 * The capability every route needs.
	 */
	public static function capability(): string {
		return (string) apply_filters( 'perfindex_capability', 'manage_options' );
	}

	/**
	 * Register a route with the capability check added.
	 *
	 * @param non-falsy-string     $route_namespace REST namespace.
	 * @param non-falsy-string     $path            Route path.
	 * @param array<string, mixed> $args            register_rest_route() arguments, without permission_callback.
	 */
	public static function route( string $route_namespace, string $path, array $args ): void {
		$args['permission_callback'] = array( self::class, 'permit' );
		register_rest_route( $route_namespace, $path, $args );
	}

	/**
	 * Whether the current user may use the routes. A logged-out request gets 401, a user without the capability 403.
	 *
	 * @return bool|WP_Error
	 */
	public static function permit() {
		if ( current_user_can( self::capability() ) ) {
			return true;
		}
		return self::error(
			'rest_forbidden',
			__( 'Sorry, you are not allowed to do that.', 'performant-indexing-status' ),
			is_user_logged_in() ? 403 : 401
		);
	}

	/**
	 * An error in WordPress's own shape: code, message, data.status.
	 *
	 * @param string $code    Machine code.
	 * @param string $message Human message.
	 * @param int    $status  HTTP status.
	 */
	public static function error( string $code, string $message, int $status ): WP_Error {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}
}

<?php
/**
 * The IndexNow key: generated once, served from the site at <home>/<key>.txt (SPEC F3).
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus\IndexNow;

/**
 * Generates and stores the key, gives its address, and answers the key-file request on init.
 */
final class Key {

	/**
	 * Autoloaded option holding the 32-character lowercase hex key.
	 */
	public const OPTION = 'perfindex_indexnow_key';

	/**
	 * Option that is truthy while IndexNow is on (set by the switch, F4).
	 */
	public const SWITCH_OPTION = 'perfindex_indexnow_on';

	/**
	 * Ends the request after the key is printed. Tests replace it; production exits.
	 *
	 * @var callable
	 */
	public static $finish = 'Performant\IndexingStatus\IndexNow\Key::exit_request';

	/**
	 * The stored key, or null when it is missing or damaged.
	 */
	public static function get(): ?string {
		$key = get_option( self::OPTION );
		return is_string( $key ) && 1 === preg_match( '/^[0-9a-f]{32}$/', $key ) ? $key : null;
	}

	/**
	 * The stored key, generating and storing one when there is none.
	 */
	public static function ensure(): string {
		$key = self::get();
		if ( null === $key ) {
			$key = self::generate();
			update_option( self::OPTION, $key, true );
		}
		return $key;
	}

	/**
	 * Replace the key with a new one that differs from the old one.
	 */
	public static function rotate(): string {
		$old = self::get();
		do {
			$key = self::generate();
		} while ( $key === $old );
		update_option( self::OPTION, $key, true );
		return $key;
	}

	/**
	 * The public address of the key file, sent as keyLocation. Null without a key.
	 */
	public static function location(): ?string {
		$key = self::get();
		return null === $key ? null : home_url( '/' . $key . '.txt' );
	}

	/**
	 * Whether a request for this host and path is the key file, while IndexNow is on.
	 *
	 * The host is compared without its port and case-insensitively; the path is exact,
	 * and any query string is ignored (engines may add cache-busting parameters).
	 *
	 * @param string $host The request's Host header.
	 * @param string $path The request URI, path plus any query string.
	 */
	public static function matches( string $host, string $path ): bool {
		if ( ! get_option( self::SWITCH_OPTION ) ) {
			return false;
		}
		$key = self::get();
		if ( null === $key ) {
			return false;
		}
		$home_host = strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );
		$host      = strtolower( (string) preg_replace( '/:\d+$/', '', $host ) );
		if ( $host !== $home_host ) {
			return false;
		}
		$request_path = (string) wp_parse_url( $path, PHP_URL_PATH );
		$home_path    = (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH );
		return $request_path === $home_path . $key . '.txt';
	}

	/**
	 * Answer the key-file request on init, before the main query. Anything else returns at once.
	 */
	public static function serve(): void {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';
		if ( ! in_array( $method, array( 'GET', 'HEAD' ), true ) ) {
			return;
		}
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		// Checked before any option is read: an option that doesn't exist costs a query on every request.
		if ( ! str_ends_with( (string) wp_parse_url( $uri, PHP_URL_PATH ), '.txt' ) ) {
			return;
		}
		$host = isset( $_SERVER['HTTP_HOST'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) ) : '';
		if ( ! self::matches( $host, $uri ) ) {
			return;
		}

		// Static key: no nocache headers. The key is hex, so echoing it needs no escaping.
		// Headers can only be sent before any output; init runs before any, so this is the normal path.
		status_header( 200 );
		if ( ! headers_sent() ) {
			foreach ( self::headers() as $header ) {
				header( $header );
			}
		}
		if ( 'HEAD' !== $method ) {
			echo self::get(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		( self::$finish )();
	}

	/**
	 * Headers sent with the key file.
	 *
	 * @return array<int, string>
	 */
	public static function headers(): array {
		return array( 'Content-Type: text/plain; charset=utf-8' );
	}

	/**
	 * Default end of the request: stop here so WordPress doesn't add a page.
	 */
	public static function exit_request(): void {
		exit;
	}

	/**
	 * A random 32-character lowercase hex string.
	 */
	private static function generate(): string {
		return bin2hex( random_bytes( 16 ) );
	}
}

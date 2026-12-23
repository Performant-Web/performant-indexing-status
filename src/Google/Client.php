<?php
/**
 * The Search Console API calls (SPEC F6, F7).
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus\Google;

use WP_Error;

/**
 * Talks to Google at fixed addresses, with the bearer token, no retries. The inspect call comes with F6.
 */
final class Client {

	/**
	 * The properties list. A constant: no filter can change it (SPEC §9).
	 */
	public const SITES_URL = 'https://www.googleapis.com/webmasters/v3/sites';

	/**
	 * The URL Inspection call. A constant: no filter can change it (SPEC §9).
	 */
	public const INSPECT_URL = 'https://searchconsole.googleapis.com/v1/urlInspection/index:inspect';

	/**
	 * Inspect one URL. No retries.
	 *
	 * @param string $token Access token.
	 * @param string $url   The page's URL.
	 * @param string $site  The stored property.
	 * @return array{code: int, body: array<mixed>}|WP_Error A transport error as is; any HTTP answer as code and body.
	 */
	public static function inspect( string $token, string $url, string $site ) {
		$response = wp_safe_remote_post(
			self::INSPECT_URL,
			array(
				'timeout'     => 10,
				'redirection' => 0,
				'headers'     => array(
					'Authorization' => 'Bearer ' . $token,
					'Content-Type'  => 'application/json',
				),
				'body'        => (string) wp_json_encode(
					array(
						'inspectionUrl' => $url,
						'siteUrl'       => $site,
						'languageCode'  => 'en-US',
					)
				),
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		return array(
			'code' => (int) wp_remote_retrieve_response_code( $response ),
			'body' => is_array( $body ) ? $body : array(),
		);
	}

	/**
	 * List the properties this key can see.
	 *
	 * @param string $token Access token.
	 * @return string[]|WP_Error The siteUrl of each property.
	 */
	public static function sites( string $token ) {
		$response = wp_safe_remote_get(
			self::SITES_URL,
			array(
				'timeout'     => 10,
				'redirection' => 0,
				'headers'     => array( 'Authorization' => 'Bearer ' . $token ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'perfindex_google_unreachable', 'Could not reach Google: ' . $response->get_error_message() );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		$body = is_array( $body ) ? $body : array();
		if ( 200 === $code ) {
			$sites = array();
			foreach ( (array) ( $body['siteEntry'] ?? array() ) as $entry ) {
				if ( is_array( $entry ) && is_string( $entry['siteUrl'] ?? null ) ) {
					$sites[] = $entry['siteUrl'];
				}
			}
			return $sites;
		}
		if ( 403 === $code && self::api_disabled( $body ) ) {
			return new WP_Error( 'perfindex_api_disabled', 'The Search Console API is not switched on in your Google project' );
		}
		return new WP_Error( 'perfindex_google_unreachable', 'Could not reach Google: HTTP ' . $code );
	}

	/**
	 * Whether a Google error body says the API is switched off.
	 *
	 * @param array<mixed> $body Decoded body.
	 */
	private static function api_disabled( array $body ): bool {
		$error = is_array( $body['error'] ?? null ) ? $body['error'] : array();
		foreach ( (array) ( $error['errors'] ?? array() ) as $item ) {
			if ( is_array( $item ) && 'accessNotConfigured' === ( $item['reason'] ?? null ) ) {
				return true;
			}
		}
		foreach ( (array) ( $error['details'] ?? array() ) as $item ) {
			if ( is_array( $item ) && 'SERVICE_DISABLED' === ( $item['reason'] ?? null ) ) {
				return true;
			}
		}
		return false;
	}
}

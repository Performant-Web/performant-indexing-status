<?php
/**
 * The Google access token: signed request, fetch, cache (SPEC F6, F7).
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus\Google;

use WP_Error;

/**
 * Builds the RS256 JWT with openssl, trades it for a token at a fixed address, and caches the token.
 */
final class Token {

	/**
	 * Google's token address. A constant: no filter and no uploaded file can change it (SPEC §9).
	 */
	public const TOKEN_URI = 'https://oauth2.googleapis.com/token';

	/**
	 * The one scope asked for.
	 */
	public const SCOPE = 'https://www.googleapis.com/auth/webmasters.readonly';

	/**
	 * Transient holding the token.
	 */
	public const TRANSIENT = 'perfindex_google_token';

	/**
	 * Base64url without padding.
	 *
	 * @param string $data Raw bytes.
	 */
	private static function b64( string $data ): string {
		return rtrim( strtr( base64_encode( $data ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- JWT encoding, not obfuscation.
	}

	/**
	 * The signed JWT for these credentials at this time. Deterministic for a given input.
	 *
	 * @param array<string,string> $credentials client_email and private_key.
	 * @param int                  $now         Issue time, Unix seconds.
	 */
	public static function sign( array $credentials, int $now ): string {
		$claims = (string) wp_json_encode(
			array(
				'iss'   => $credentials['client_email'],
				'scope' => self::SCOPE,
				'aud'   => self::TOKEN_URI,
				'iat'   => $now,
				'exp'   => $now + 3600,
			)
		);
		$input  = self::b64( '{"alg":"RS256","typ":"JWT"}' ) . '.' . self::b64( $claims );

		// Load the key first: a key that won't load would make openssl_sign() raise a PHP warning.
		$key = openssl_pkey_get_private( $credentials['private_key'] );
		if ( false === $key ) {
			return '';
		}
		$signature = '';
		if ( ! openssl_sign( $input, $signature, $key, OPENSSL_ALGO_SHA256 ) ) {
			return '';
		}
		return $input . '.' . self::b64( $signature );
	}

	/**
	 * Ask Google for a token. Refused (4xx) and unreachable (anything else) are told apart.
	 *
	 * @param array<string,string> $credentials client_email and private_key.
	 * @return string|WP_Error
	 */
	public static function request( array $credentials ) {
		$jwt = self::sign( $credentials, time() );
		if ( '' === $jwt ) {
			// Google was never asked, so this is not a refusal by Google. Say what happened on this server.
			return new WP_Error( 'perfindex_key_unusable', 'This key could not be used to sign in to Google on this server. Create a new JSON key for the service account in Google Cloud and upload it.', array( 'status' => 400 ) );
		}
		$response = wp_safe_remote_post(
			self::TOKEN_URI,
			array(
				'timeout'     => 10,
				'redirection' => 0,
				'body'        => array(
					'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
					'assertion'  => $jwt,
				),
			)
		);
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'perfindex_google_unreachable', 'Could not reach Google: ' . $response->get_error_message() );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code >= 400 && $code < 500 ) {
			return new WP_Error( 'perfindex_google_refused', 'Google rejected this key (it may have been deleted or disabled)' );
		}
		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( 200 === $code && is_array( $body ) && is_string( $body['access_token'] ?? null ) && '' !== $body['access_token'] ) {
			return $body['access_token'];
		}
		return new WP_Error( 'perfindex_google_unreachable', 'Could not reach Google: HTTP ' . $code );
	}

	/**
	 * Cache a token for 55 minutes.
	 *
	 * @param string $token The access token.
	 */
	public static function cache( string $token ): void {
		set_transient( self::TRANSIENT, $token, 55 * MINUTE_IN_SECONDS );
	}

	/**
	 * The cached token, or a new one from the stored key.
	 *
	 * @return string|WP_Error
	 */
	public static function get() {
		$cached = get_transient( self::TRANSIENT );
		if ( is_string( $cached ) && '' !== $cached ) {
			return $cached;
		}
		$credentials = Credentials::stored();
		if ( null === $credentials ) {
			return new WP_Error( 'perfindex_no_key', 'No Google key is connected.' );
		}
		$token = self::request( $credentials );
		if ( is_string( $token ) ) {
			self::cache( $token );
		}
		return $token;
	}

	/**
	 * Drop the cached token (a 401 from Google).
	 */
	public static function forget(): void {
		delete_transient( self::TRANSIENT );
	}
}

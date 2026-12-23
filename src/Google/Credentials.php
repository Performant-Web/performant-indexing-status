<?php
/**
 * The Google service-account key: check, store, mask, remove (SPEC F7).
 *
 * @package Performant\IndexingStatus
 */

namespace Performant\IndexingStatus\Google;

use WP_Error;

/**
 * Validates an uploaded key file and keeps only the two fields we use. Never returns the private key to a screen.
 */
final class Credentials {

	/**
	 * Option holding the key (JSON of client_email and private_key), autoload off.
	 */
	public const OPTION = 'perfindex_google_key';

	/**
	 * Option holding the chosen property (set by a later issue; removed with the key).
	 */
	public const PROPERTY_OPTION = 'perfindex_google_property';

	/**
	 * Largest accepted file, in bytes.
	 */
	public const MAX_BYTES = 16384;

	/**
	 * Test seam: null means ask PHP; a bool overrides. Private so product code cannot change it.
	 *
	 * @var bool|null
	 */
	private static ?bool $openssl_override = null;

	/**
	 * Tests only: force or clear the openssl check. Not for product code.
	 *
	 * @internal
	 * @param bool|null $on True or false forces the answer; null asks PHP.
	 */
	public static function set_openssl_for_tests( ?bool $on ): void {
		self::$openssl_override = $on;
	}

	/**
	 * Whether PHP can sign.
	 */
	public static function available(): bool {
		return self::$openssl_override ?? function_exists( 'openssl_sign' );
	}

	/**
	 * Check an uploaded file. No request, nothing stored.
	 *
	 * @param string $json The file's contents.
	 * @return array<string,string>|WP_Error client_email and private_key.
	 */
	public static function parse( string $json ) {
		if ( ! self::available() ) {
			return new WP_Error( 'perfindex_no_openssl', "This server's PHP has no openssl extension, so the plugin can't sign in to Google. Everything else works. Ask your host to switch openssl on.", array( 'status' => 400 ) );
		}
		if ( strlen( $json ) > self::MAX_BYTES ) {
			return self::invalid( "This file is larger than 16 KB, so it isn't a Google service-account key." );
		}
		$data = json_decode( $json, true );
		$not  = "This isn't a Google service-account key. Create a key of type JSON for the service account in Google Cloud and upload that file.";
		if ( ! is_array( $data ) || 'service_account' !== ( $data['type'] ?? null )
			|| ! is_string( $data['client_email'] ?? null ) || '' === $data['client_email']
			|| ! is_string( $data['private_key'] ?? null ) || '' === $data['private_key'] ) {
			return self::invalid( $not );
		}
		if ( false === openssl_pkey_get_private( $data['private_key'] ) ) {
			return self::invalid( $not );
		}
		$uri = $data['token_uri'] ?? null;
		if ( Token::TOKEN_URI !== $uri ) {
			$shown = is_string( $uri ) ? esc_html( substr( $uri, 0, 200 ) ) : '';
			return self::invalid( 'This key names a different token address (' . $shown . '), so it was refused. Only ' . Token::TOKEN_URI . ' is used.' );
		}
		return array(
			'client_email' => $data['client_email'],
			'private_key'  => $data['private_key'],
		);
	}

	/**
	 * Steps 1 to 3 of F7: check, ask Google for a token, then store the key and cache the token.
	 *
	 * @param string $json The file's contents.
	 * @return array<string,string>|WP_Error client_email only.
	 */
	public static function connect( string $json ) {
		$credentials = self::parse( $json );
		if ( is_wp_error( $credentials ) ) {
			return $credentials;
		}
		$token = Token::request( $credentials );
		if ( is_wp_error( $token ) ) {
			return $token;
		}
		update_option(
			self::OPTION,
			wp_json_encode(
				array(
					'client_email' => $credentials['client_email'],
					'private_key'  => $credentials['private_key'],
				)
			),
			false
		);
		delete_option( self::PROPERTY_OPTION );
		Token::cache( $token );
		return array( 'client_email' => $credentials['client_email'] );
	}

	/**
	 * The stored key, for Token only.
	 *
	 * @return array<string,string>|null
	 */
	public static function stored(): ?array {
		$data = json_decode( (string) get_option( self::OPTION, '' ), true );
		if ( is_array( $data ) && is_string( $data['client_email'] ?? null ) && is_string( $data['private_key'] ?? null ) ) {
			return array(
				'client_email' => $data['client_email'],
				'private_key'  => $data['private_key'],
			);
		}
		return null;
	}

	/**
	 * The service account's address, the only part shown.
	 */
	public static function email(): ?string {
		$stored = self::stored();
		return null === $stored ? null : $stored['client_email'];
	}

	/**
	 * Whether a key is stored.
	 */
	public static function has_key(): bool {
		return null !== self::stored();
	}

	/**
	 * Remove the key, the property and the token. Google results on rows stay (F7).
	 */
	public static function disconnect(): void {
		delete_option( self::OPTION );
		delete_option( self::PROPERTY_OPTION );
		Token::forget();
	}

	/**
	 * A refusal.
	 *
	 * @param string $message Reason shown to the owner.
	 */
	private static function invalid( string $message ): WP_Error {
		return new WP_Error( 'perfindex_key_invalid', $message, array( 'status' => 400 ) );
	}
}

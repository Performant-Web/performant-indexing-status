<?php
/**
 * Test-only Google answers for the indexing lab (SPEC §12, §16). tests/e2e/utils/lab.ts copies this file into the
 * tests site's mu-plugins beside indexing-lab.php. tests/ never ships (.distignore).
 *
 * It answers the token endpoint, the sites list and index:inspect through `pre_http_request`, with `pass` and the errors by hand, and the
 * recorded per-reason answers (tests/e2e/fixtures/google/, one inspect mode per file). Every other host passes through.
 * Each request is recorded in `perfindex_lab_google_seen`, the last 50, so a test can read what the plugin sent.
 *
 * @package Performant\IndexingStatus
 */

add_filter(
	'pre_http_request',
	static function ( $preempt, $args, $url ) {
		$to   = wp_parse_url( (string) $url );
		$host = is_array( $to ) ? (string) ( $to['host'] ?? '' ) : '';
		if ( false !== $preempt || ! in_array( $host, array( 'oauth2.googleapis.com', 'www.googleapis.com', 'searchconsole.googleapis.com' ), true ) ) {
			return $preempt;
		}
		perfindex_lab_google_record( (array) $args, (string) $url );
		if ( 'oauth2.googleapis.com' === $host ) {
			return perfindex_lab_google_token();
		}
		if ( 'www.googleapis.com' === $host ) {
			return perfindex_lab_google_sites();
		}
		return perfindex_lab_google_inspect( (array) $args );
	},
	5,
	3
);

/** Append the request (method, URL, decoded body: JSON, or form fields for the token) to the recording, dropping the oldest beyond 50. */
function perfindex_lab_google_record( array $args, string $url ): void {
	$raw     = $args['body'] ?? '';
	$decoded = is_array( $raw ) ? $raw : json_decode( (string) $raw, true );
	if ( ! is_array( $decoded ) ) {
		$decoded = array();
		parse_str( (string) $raw, $decoded );
	}
	$seen   = (array) get_option( 'perfindex_lab_google_seen', array() );
	$seen[] = array(
		'time'   => time(),
		'method' => (string) ( $args['method'] ?? 'GET' ),
		'url'    => $url,
		'body'   => $decoded,
	);
	update_option( 'perfindex_lab_google_seen', array_slice( $seen, -50 ), false );
}

/** The token endpoint: `issued` gives `lab-token-<n>` (n counts the tokens issued), `refused` a 400, `timeout` no answer. */
function perfindex_lab_google_token() {
	$mode = (string) get_option( 'perfindex_lab_google_token', 'issued' );
	if ( 'timeout' === $mode ) {
		return perfindex_lab_google_timeout();
	}
	if ( 'refused' === $mode ) {
		return perfindex_lab_google_reply(
			400,
			array(
				'error'             => 'invalid_grant',
				'error_description' => 'Invalid JWT Signature.',
			)
		);
	}
	$count = (int) get_option( 'perfindex_lab_google_token_count', 0 ) + 1;
	update_option( 'perfindex_lab_google_token_count', $count, false );
	return perfindex_lab_google_reply(
		200,
		array(
			'access_token' => 'lab-token-' . $count,
			'expires_in'   => 3599,
			'token_type'   => 'Bearer',
		)
	);
}

/**
 * The sites list, built from the home URL. Any unknown mode (and `none`) answers an empty object: no siteEntry.
 */
function perfindex_lab_google_sites() {
	$mode = (string) get_option( 'perfindex_lab_google_sites', 'domain' );
	if ( 'timeout' === $mode ) {
		return perfindex_lab_google_timeout();
	}
	if ( 'api-disabled' === $mode ) {
		return perfindex_lab_google_reply(
			403,
			array(
				'error' => array(
					'code'    => 403,
					'message' => 'Google Search Console API has not been used in project 0 before or it is disabled.',
					'status'  => 'PERMISSION_DENIED',
					'errors'  => array( array( 'reason' => 'accessNotConfigured' ) ),
				),
			)
		);
	}
	if ( '401' === $mode ) {
		return perfindex_lab_google_reply(
			401,
			array(
				'error' => array(
					'code'    => 401,
					'message' => 'Request had invalid authentication credentials.',
					'status'  => 'UNAUTHENTICATED',
				),
			)
		);
	}
	$home   = home_url( '/' );
	$scheme = (string) wp_parse_url( $home, PHP_URL_SCHEME );
	$host   = (string) wp_parse_url( $home, PHP_URL_HOST );
	// The port stays: a prefix without it does not start the home (http://localhost:8888/), so the plugin would never see two.
	$port   = wp_parse_url( $home, PHP_URL_PORT );
	$prefix = $scheme . '://' . $host . ( $port ? ':' . $port : '' ) . '/';
	$sites  = array(
		'domain'       => array( 'sc-domain:' . $host ),
		'prefix'       => array( $prefix ),
		// The home without its slash is a second prefix of a root home. It is not a real Search Console property (those end in
		// a slash); a home in a subdirectory would be realistic, but the REST API then 404s on this site, so the owner's choice is not reachable.
		'two-prefixes' => array( $prefix, rtrim( $home, '/' ) ),
	);
	if ( ! isset( $sites[ $mode ] ) ) {
		return perfindex_lab_google_reply( 200, (object) array() );
	}
	$entries = array_map(
		static fn ( string $site ): array => array(
			'siteUrl'         => $site,
			'permissionLevel' => 'siteFullUser',
		),
		$sites[ $mode ]
	);
	return perfindex_lab_google_reply( 200, array( 'siteEntry' => $entries ) );
}

/** index:inspect: `pass` answers PASS for the inspected URL; `401-once` refuses the first call only (the counter resets with the modes). */
function perfindex_lab_google_inspect( array $args ) {
	$mode  = (string) get_option( 'perfindex_lab_google_inspect', 'pass' );
	$count = (int) get_option( 'perfindex_lab_google_inspect_count', 0 );
	update_option( 'perfindex_lab_google_inspect_count', $count + 1, false );
	if ( 'timeout' === $mode ) {
		return perfindex_lab_google_timeout();
	}
	if ( '401-once' === $mode ) {
		$mode = 0 === $count ? '401' : 'pass';
	}
	$errors = array(
		'400' => array( 400, 'INVALID_ARGUMENT', 'Request contains an invalid argument.' ),
		'401' => array( 401, 'UNAUTHENTICATED', 'Request had invalid authentication credentials.' ),
		'403' => array( 403, 'PERMISSION_DENIED', 'User does not have sufficient permission for this site.' ),
		// Recorded 2026-12-24 (#56): what Google answers for a URL outside the property (#113).
		'403-outside' => array( 403, 'PERMISSION_DENIED', 'You do not own this site, or the inspected URL is not part of this property.' ),
		'429' => array( 429, 'RESOURCE_EXHAUSTED', 'Quota exceeded for quota metric.' ),
		'500' => array( 500, 'INTERNAL', 'Internal error encountered.' ),
	);
	if ( isset( $errors[ $mode ] ) ) {
		list( $code, $status, $message ) = $errors[ $mode ];
		return perfindex_lab_google_reply(
			$code,
			array(
				'error' => array(
					'code'    => $code,
					'message' => $message,
					'status'  => $status,
				),
			)
		);
	}
	// A mode named for a recorded answer (lab.ts copies the files beside this one): reply with that file, as recorded.
	$recorded = __DIR__ . '/perfindex-lab-google/' . $mode . '.json';
	if ( preg_match( '/^[a-z-]+$/', $mode ) && is_readable( $recorded ) ) {
		return perfindex_lab_google_reply( 200, json_decode( (string) file_get_contents( $recorded ), true ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	}
	$body = json_decode( (string) ( $args['body'] ?? '' ), true );
	$url  = is_array( $body ) ? (string) ( $body['inspectionUrl'] ?? '' ) : '';
	return perfindex_lab_google_reply(
		200,
		array(
			'inspectionResult' => array(
				'inspectionResultLink' => 'https://search.google.com/search-console/inspect?resource_id=lab',
				'indexStatusResult'    => array(
					'verdict'         => 'PASS',
					'coverageState'   => 'Submitted and indexed',
					'lastCrawlTime'   => '2026-12-01T10:00:00Z',
					'googleCanonical' => $url,
					'userCanonical'   => $url,
				),
			),
		)
	);
}

/** The shape wp_remote_request() returns, with a JSON body. */
function perfindex_lab_google_reply( int $code, $body ): array {
	return array(
		'headers'  => array( 'content-type' => 'application/json; charset=UTF-8' ),
		'body'     => (string) wp_json_encode( $body ),
		'response' => array(
			'code'    => $code,
			'message' => get_status_header_desc( $code ),
		),
		'cookies'  => array(),
		'filename' => null,
	);
}

/** The same error the IndexNow lab gives a timeout (#37). */
function perfindex_lab_google_timeout(): WP_Error {
	return new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 10001 milliseconds' );
}

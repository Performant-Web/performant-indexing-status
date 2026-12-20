<?php
/**
 * Test-only indexing lab (SPEC §12, QUALITY §4). tests/ never ships (.distignore).
 *
 * tests/e2e/utils/lab.ts copies this file into the tests site's wp-content/mu-plugins and removes it
 * afterwards. The sandbox has no network, so the site itself plays every page the local check meets:
 * a published post whose meta `_perfindex_lab` holds a case key is answered here, with that case's
 * status, headers and a minimal HTML document; /robots.txt follows the option `perfindex_lab_robots`.
 * Recorded answers for IndexNow and Google are added by the milestone 2 and 3 issues, in this file.
 *
 * @package Performant\IndexingStatus
 */

/**
 * The cases: key => status, extra headers, head tags. 'canonical' is filled in per request.
 *
 * @param string $permalink The post's permalink.
 * @return array<string, array{status:int, headers:string[], head:string}>
 */
function perfindex_lab_cases( string $permalink ): array {
	$own    = '<link rel="canonical" href="' . esc_url( $permalink ) . '">';
	$robots = static fn ( string $name, string $content ): string => '<meta name="' . $name . '" content="' . $content . '">' . $own;
	$to     = home_url( '/lab-target/' );
	$cases  = array(
		'ok'                       => array( 200, array(), $own ),
		'auth-401'                 => array( 401, array(), '' ),
		'auth-407'                 => array( 407, array(), '' ),
		'error-404'                => array( 404, array(), '' ),
		'error-500'                => array( 500, array(), '' ),
		'error-410'                => array( 410, array(), '' ),
		'noindex-meta'             => array( 200, array(), $robots( 'robots', 'noindex, follow' ) ),
		'noindex-googlebot'        => array( 200, array(), $robots( 'googlebot', 'noindex' ) ),
		'noindex-none'             => array( 200, array(), $robots( 'robots', 'none' ) ),
		'noindex-upper'            => array( 200, array(), $robots( 'robots', 'NOINDEX' ) ),
		'noindex-two-tags'         => array( 200, array(), $robots( 'robots', 'index' ) . '<meta name="googlebot" content="noindex">' ),
		'noindex-header'           => array( 200, array( 'X-Robots-Tag: noindex' ), $own ),
		'noindex-header-googlebot' => array( 200, array( 'X-Robots-Tag: googlebot: noindex' ), $own ),
		'noindex-header-otherbot'  => array( 200, array( 'X-Robots-Tag: bingbot: noindex' ), $own ),
		'noindex-both'             => array( 200, array( 'X-Robots-Tag: noindex' ), $robots( 'robots', 'noindex' ) ),
		'canonical-elsewhere'      => array( 200, array(), '<link rel="canonical" href="' . esc_url( home_url( '/lab-other/' ) ) . '">' ),
		'canonical-case'           => array( 200, array(), '<link rel="canonical" href="' . esc_url( perfindex_lab_shout( $permalink ) ) . '">' ),
		'big'                      => array( 200, array(), $own ),
	);
	foreach ( array( 301, 302, 303, 307, 308 ) as $code ) {
		$cases[ 'redirect-' . $code ] = array( $code, array( 'Location: ' . $to ), '' );
	}
	return $cases;
}

/** The same URL with an upper-case host and without the trailing slash (it must still count as its own canonical). */
function perfindex_lab_shout( string $url ): string {
	$parts = wp_parse_url( $url );
	$port  = isset( $parts['port'] ) ? ':' . $parts['port'] : '';
	return $parts['scheme'] . '://' . strtoupper( $parts['host'] ) . $port . untrailingslashit( $parts['path'] ?? '' );
}

add_action(
	'template_redirect',
	static function (): void {
		if ( is_robots() ) {
			perfindex_lab_robots_answer();
			return;
		}
		if ( ! is_singular() ) {
			return;
		}
		$case  = (string) get_post_meta( (int) get_queried_object_id(), '_perfindex_lab', true );
		$cases = perfindex_lab_cases( (string) get_permalink() );
		if ( ! isset( $cases[ $case ] ) ) {
			return;
		}
		list( $status, $headers, $head ) = $cases[ $case ];
		status_header( $status );
		header( 'Content-Type: text/html; charset=utf-8' );
		foreach ( $headers as $header ) {
			header( $header, false );
		}
		$before = '<!doctype html><html><head><title>' . esc_html( get_the_title() ) . '</title>' . $head . '</head><body>';
		$after  = '</body></html>';
		$body   = '<p>Lab page ' . esc_html( $case ) . '</p>';
		if ( 'big' === $case ) {
			// 4 MB in all, with the noindex tag after the first 512 KB (SPEC §12): the check must not see it.
			$body .= str_repeat( ' ', 600 * 1024 ) . '<meta name="robots" content="noindex">';
			$body .= str_repeat( ' ', max( 0, 4 * 1024 * 1024 - strlen( $before . $body . $after ) ) );
		}
		echo $before . $body . $after; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the parts are escaped or fixed above.
		exit;
	},
	0
);

/** The RFC 9309 rules of the `rules` mode. */
function perfindex_lab_rules(): string {
	$rules = "User-agent: *\nDisallow: /private/\nAllow: /private/open/\nDisallow: /*.pdf$\nDisallow: /lab-blocked\n";
	if ( get_option( 'perfindex_lab_robots_googlebot' ) ) {
		$rules .= "\nUser-agent: googlebot\nDisallow: /googlebot-only/\n";
	}
	return $rules;
}

/** Answer /robots.txt by the mode in `perfindex_lab_robots`; `rules` is left to core's do_robots and our filter. */
function perfindex_lab_robots_answer(): void {
	$mode = (string) get_option( 'perfindex_lab_robots', 'rules' );
	if ( in_array( $mode, array( '404', '403', '500' ), true ) ) {
		status_header( (int) $mode );
		header( 'Content-Type: text/plain; charset=utf-8' );
		exit;
	}
	if ( 'redirect-same' === $mode ) {
		header( 'Location: ' . home_url( '/lab-robots.txt' ), true, 301 );
		exit;
	}
	if ( 'redirect-other' === $mode ) {
		header( 'Location: https://other.example/robots.txt', true, 301 );
		exit;
	}
}

add_filter(
	'robots_txt',
	static fn () => perfindex_lab_rules(),
	PHP_INT_MAX
);

// The redirect-same target is not a WordPress route: serve it before routing.
add_action(
	'init',
	static function (): void {
		$path = wp_parse_url( (string) ( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compared, never output.
		if ( '/lab-robots.txt' === $path ) {
			header( 'Content-Type: text/plain; charset=utf-8' );
			echo perfindex_lab_rules(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- plain text.
			exit;
		}
	}
);

/*
 * Loopback in the dev stack: the home URL's port is published on the host, but the web server listens
 * on 80. When a request to the home URL's host fails with a connection error, ask again once on
 * 127.0.0.1:80 with the original Host header, so the plugin's fetcher code is unchanged.
 */
add_filter(
	'pre_http_request',
	static function ( $preempt, $args, $url ) {
		static $busy = false;
		$home = wp_parse_url( home_url() );
		$to   = wp_parse_url( (string) $url );
		if ( $busy || false !== $preempt || ! is_array( $to ) || ( $to['host'] ?? '' ) !== ( $home['host'] ?? null ) || 'http' !== ( $to['scheme'] ?? '' ) ) {
			return $preempt;
		}
		$port = $to['port'] ?? 80;
		if ( 80 === $port ) {
			return $preempt;
		}
		$busy  = true;
		$reply = wp_remote_request( $url, $args );
		if ( is_wp_error( $reply ) && 'http_request_failed' === $reply->get_error_code() ) {
			$args['headers']         = (array) ( $args['headers'] ?? array() );
			$args['headers']['Host'] = $to['host'] . ':' . $port;
			// The hop goes to a private address on purpose; the original URL was already validated.
			$args['reject_unsafe_urls'] = false;
			$local                   = 'http://127.0.0.1:80' . ( $to['path'] ?? '/' ) . ( isset( $to['query'] ) ? '?' . $to['query'] : '' );
			$reply                   = wp_remote_request( $local, $args );
		}
		$busy = false;
		return $reply;
	},
	10,
	3
);

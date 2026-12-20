import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import type { APIRequestContext } from '@playwright/test';
import { testsCli } from './utils/debug-log';
import { lab, labGoogle, labGoogleKey, labGoogleSeen, labIndexNow, labIndexNowSeen, labRobots, seedLab, unseedLab } from './utils/lab';

// The indexing lab's own smoke spec (SPEC §12): each case answers as listed, logged out.
test.describe( 'Indexing lab', () => {
	test.describe.configure( { timeout: 300_000 } );

	let links: Record< string, string > = {};
	let visitor: APIRequestContext;

	test.beforeAll( async ( { playwright, baseURL, requestUtils } ) => {
		lab( 'on' );
		links = await seedLab( requestUtils );
		visitor = await playwright.request.newContext( { baseURL, storageState: { cookies: [], origins: [] } } );
	} );

	test.afterAll( async () => {
		await visitor.dispose();
		lab( 'off' );
		unseedLab();
	} );

	const get = ( url: string ) => visitor.get( url, { maxRedirects: 0 } );

	test( 'pages answer with their status and headers', async () => {
		const statuses: Record< string, number > = {
			ok: 200,
			'auth-401': 401,
			'auth-407': 407,
			'redirect-301': 301,
			'redirect-302': 302,
			'redirect-303': 303,
			'redirect-307': 307,
			'redirect-308': 308,
			'error-404': 404,
			'error-500': 500,
			'error-410': 410,
			'noindex-header': 200,
			'canonical-elsewhere': 200,
		};
		for ( const [ key, status ] of Object.entries( statuses ) ) {
			expect( ( await get( links[ key ] ) ).status(), key ).toBe( status );
		}
		const redirect = await get( links[ 'redirect-301' ] );
		expect( redirect.headers().location ).toMatch( /\/lab-target\/$/ );
		expect( ( await get( links[ 'noindex-header' ] ) ).headers()[ 'x-robots-tag' ] ).toBe( 'noindex' );
		expect( ( await get( links[ 'noindex-header-googlebot' ] ) ).headers()[ 'x-robots-tag' ] ).toBe( 'googlebot: noindex' );
		expect( ( await get( links[ 'noindex-header-otherbot' ] ) ).headers()[ 'x-robots-tag' ] ).toBe( 'bingbot: noindex' );
		const both = await get( links[ 'noindex-both' ] );
		expect( both.headers()[ 'x-robots-tag' ] ).toBe( 'noindex' );
		expect( await both.text() ).toContain( '<meta name="robots" content="noindex">' );
		expect( await ( await get( links[ 'canonical-elsewhere' ] ) ).text() ).toContain( '/lab-other/' );
	} );

	test( 'noindex bodies carry their tags, and the big page is 4 MB', async () => {
		expect( await ( await get( links[ 'noindex-meta' ] ) ).text() ).toContain( '<meta name="robots" content="noindex, follow">' );
		expect( await ( await get( links[ 'noindex-googlebot' ] ) ).text() ).toContain( '<meta name="googlebot" content="noindex">' );
		expect( await ( await get( links[ 'noindex-none' ] ) ).text() ).toContain( 'content="none"' );
		expect( await ( await get( links[ 'noindex-upper' ] ) ).text() ).toContain( 'content="NOINDEX"' );
		const two = await ( await get( links[ 'noindex-two-tags' ] ) ).text();
		expect( two ).toContain( '<meta name="robots" content="index">' );
		expect( two ).toContain( '<meta name="googlebot" content="noindex">' );

		const big = await ( await get( links.big ) ).body();
		expect( big.length ).toBe( 4 * 1024 * 1024 );
		expect( big.indexOf( 'noindex' ) ).toBeGreaterThan( 512 * 1024 );
	} );

	test( 'robots.txt follows its mode', async () => {
		labRobots( 'rules' );
		const rules = await get( '/robots.txt' );
		expect( rules.status() ).toBe( 200 );
		expect( await rules.text() ).toBe( 'User-agent: *\nDisallow: /private/\nAllow: /private/open/\nDisallow: /*.pdf$\nDisallow: /lab-blocked\n' );

		labRobots( 'rules', true );
		expect( await ( await get( '/robots.txt' ) ).text() ).toContain( 'User-agent: googlebot\nDisallow: /googlebot-only/' );

		for ( const status of [ 404, 403, 500 ] ) {
			labRobots( String( status ) as '404' );
			expect( ( await get( '/robots.txt' ) ).status() ).toBe( status );
		}
		labRobots( 'redirect-same' );
		const same = await get( '/robots.txt' );
		expect( same.status() ).toBe( 301 );
		expect( same.headers().location ).toMatch( /\/lab-robots\.txt$/ );
		expect( await ( await get( '/lab-robots.txt' ) ).text() ).toContain( 'Disallow: /private/' );
		labRobots( 'redirect-other' );
		const other = await get( '/robots.txt' );
		expect( other.status() ).toBe( 301 );
		expect( other.headers().location ).toBe( 'https://other.example/robots.txt' );
		labRobots( 'rules' );
	} );

	// One POST to api.indexnow.org from inside the site, as the plugin would send it; prints the code or the error.
	const indexNowPost = ( url: string ): string =>
		testsCli(
			`wp eval '$b = wp_json_encode( array( "host" => "example.test", "urlList" => array( "${ url }" ) ) ); ` +
				`$r = wp_remote_post( "https://api.indexnow.org/indexnow", array( "headers" => array( "Content-Type" => "application/json" ), "body" => $b ) ); ` +
				`echo is_wp_error( $r ) ? $r->get_error_message() : wp_remote_retrieve_response_code( $r );'`
		).trim();

	test( 'IndexNow answers follow the mode, and each POST is recorded', async () => {
		labIndexNow( '429-then-200' );
		expect( indexNowPost( 'https://example.test/lab-ok/' ) ).toBe( '429' );
		expect( indexNowPost( 'https://example.test/lab-noindex/' ) ).toBe( '200' );
		const seen = await labIndexNowSeen();
		expect( seen.slice( -2 ).map( ( entry ) => entry.body.urlList ) ).toEqual( [
			[ 'https://example.test/lab-ok/' ],
			[ 'https://example.test/lab-noindex/' ],
		] );
		expect( seen.slice( -1 )[ 0 ].body.host ).toBe( 'example.test' );

		labIndexNow( 'timeout' );
		expect( indexNowPost( 'https://example.test/lab-ok/' ) ).toBe( 'cURL error 28: Operation timed out after 10001 milliseconds' );
		labIndexNow( '200' );
	} );

	test( 'the site can fetch its own home URL from inside the stack', () => {
		const code = testsCli( `wp eval 'echo wp_remote_retrieve_response_code( wp_safe_remote_get( home_url( "/" ) ) );'` );
		expect( code.trim() ).toBe( '200' );
	} );

	// One request from inside the site to a Google host, as the plugin would send it: prints the code and body, or the error.
	const googleCall = ( method: string, url: string, body = '' ): string =>
		testsCli(
			`wp eval '$r = wp_remote_request( "${ url }", array( "method" => "${ method }", "body" => "${ body }" ) ); ` +
				`echo is_wp_error( $r ) ? $r->get_error_message() : wp_remote_retrieve_response_code( $r ) . " " . wp_remote_retrieve_body( $r );'`
		).trim();
	// A JSON body, escaped for the double-quoted PHP string above.
	const jsonBody = ( value: unknown ): string => JSON.stringify( value ).replace( /"/g, '\\"' );
	const TOKEN = 'https://oauth2.googleapis.com/token';
	const SITES = 'https://www.googleapis.com/webmasters/v3/sites';
	const INSPECT = 'https://searchconsole.googleapis.com/v1/urlInspection/index:inspect';
	const FORM = 'grant_type=urn%3Aietf%3Aparams%3Aoauth%3Agrant-type%3Ajwt-bearer&assertion=lab.jwt.assertion';

	test( 'Google answers follow their modes, and each request is recorded', () => {
		labGoogle( { token: 'issued' } );
		expect( googleCall( 'POST', TOKEN, FORM ) ).toMatch( /^200 .*"access_token":"lab-token-1"/ );
		labGoogle( { token: 'refused' } );
		expect( googleCall( 'POST', TOKEN, FORM ) ).toMatch( /^400 .*"invalid_grant"/ );
		labGoogle( { token: 'timeout' } );
		expect( googleCall( 'POST', TOKEN, FORM ) ).toBe( 'cURL error 28: Operation timed out after 10001 milliseconds' );

		labGoogle( { sites: 'domain' } );
		const domain = JSON.parse( googleCall( 'GET', SITES ).replace( /^200 /, '' ) );
		expect( domain.siteEntry ).toHaveLength( 1 );
		expect( domain.siteEntry[ 0 ].siteUrl ).toMatch( /^sc-domain:/ );
		labGoogle( { sites: 'api-disabled' } );
		expect( googleCall( 'GET', SITES ) ).toMatch( /^403 .*accessNotConfigured/ );

		labGoogle( { inspect: '401-once' } );
		const url = links.ok;
		expect( googleCall( 'POST', INSPECT, jsonBody( { inspectionUrl: url, siteUrl: 'sc-domain:example.test' } ) ) ).toMatch( /^401 / );
		const second = googleCall( 'POST', INSPECT, jsonBody( { inspectionUrl: url, siteUrl: 'sc-domain:example.test' } ) );
		expect( second ).toMatch( /^200 / );
		expect( second ).toContain( '"verdict":"PASS"' );

		const seen = labGoogleSeen();
		expect( seen.slice( -2 ).map( ( entry ) => entry.url ) ).toEqual( [ INSPECT, INSPECT ] );
		expect( seen.slice( -1 )[ 0 ].method ).toBe( 'POST' );
		expect( seen.slice( -1 )[ 0 ].body.inspectionUrl ).toBe( url );
		expect( seen.some( ( entry ) => entry.url === TOKEN && entry.body.grant_type !== undefined ) ).toBe( true );

		const key = JSON.parse( labGoogleKey() );
		expect( key.type ).toBe( 'service_account' );
		expect( key.token_uri ).toBe( TOKEN );
		expect( key.private_key ).toContain( 'BEGIN PRIVATE KEY' );
		labGoogle( { token: 'issued', sites: 'domain', inspect: 'pass' } );
	} );

	test( 'with the lab off, a seeded post is a normal post', async () => {
		lab( 'off' );
		const response = await get( links[ 'error-500' ] );
		expect( response.status() ).toBe( 200 );
		lab( 'on' );
	} );
} );

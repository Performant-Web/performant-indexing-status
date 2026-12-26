import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import type { APIRequestContext } from '@playwright/test';
import { securityProbe, wpCli } from '../utils/debug-log';
import { setPluginStatus } from '../utils/main-flow';
import { submitLoginForm } from '../utils/login';

// Org pain suite, security (QUALITY §3, SPEC §13): every entry point of ours refuses anonymous users,
// subscribers and requests without a valid nonce, and nothing changes. The PR that adds one (a REST
// route, an admin-ajax or admin-post action) lists it here and adds its refusals: anonymous, a
// subscriber with their own valid nonce, and the administrator with a missing or wrong one.
// tests/e2e/fixtures/security-probe.php lists our hooks and routes, and gives a user's own nonce for
// an action (`nonce_for`).
//
// The namespace index (`/performant-indexing/v1`) is core's own listing of the routes, public by design;
// the routes below it are ours; CALLS lists the method each takes.
const INDEX = '/performant-indexing/v1';
type Method = 'GET' | 'POST' | 'DELETE';
// The route and the method each one answers; /google/key has two. The Google routes arrived with #82,
// /check/google and /urls/inspect with #86, /settings and /diagnostics with #94.
const CALLS: Array< [ string, Method ] > = [
	[ '/performant-indexing/v1/check', 'POST' ],
	[ '/performant-indexing/v1/check/cancel', 'POST' ],
	[ '/performant-indexing/v1/check/google', 'POST' ],
	[ '/performant-indexing/v1/status', 'GET' ],
	[ '/performant-indexing/v1/indexnow', 'POST' ],
	[ '/performant-indexing/v1/urls/ping', 'POST' ],
	[ '/performant-indexing/v1/urls/inspect', 'POST' ],
	[ '/performant-indexing/v1/settings', 'POST' ],
	[ '/performant-indexing/v1/diagnostics', 'GET' ],
	[ '/performant-indexing/v1/google/key', 'POST' ],
	[ '/performant-indexing/v1/google/key', 'DELETE' ],
	[ '/performant-indexing/v1/google/properties', 'GET' ],
	[ '/performant-indexing/v1/google/property', 'POST' ],
];
const REST: string[] = [ INDEX, ...new Set( CALLS.map( ( [ route ] ) => route ) ) ].sort();
const AJAX: string[] = [];
// The admin-post.php actions of ours, as the probe lists their hooks: the IndexNow log download (#170, F10),
// with a hook for logged-in users and one for logged-out requests.
const DOWNLOAD = 'perfindex_download_log';
const ADMIN_POST: string[] = [ `admin_post_nopriv_${ DOWNLOAD }`, `admin_post_${ DOWNLOAD }` ];

const SUBSCRIBER = 'perfindex-e2e-subscriber';
const SUBSCRIBER_PASSWORD = 'perfindex-e2e-password';

type Probe = { ajax: string[]; admin_post: string[]; rest: string[]; nonce: string };

// A body that would change something if the request got through: the switch on, a ping of row 1, the
// arguments each route requires (core checks them before the permission, so they must be valid).
const BODY = { on: true, new_key: true, ids: [ 1 ], failed: true, keep_data: true, id: 1, key: 'x', siteUrl: 'sc-domain:example.org' };

/** What a refused request must leave unchanged: the switch, the key and whether a check is running. */
function snapshot(): string {
	return [
		wpCli( 'option get perfindex_indexnow_on' ),
		wpCli( 'option get perfindex_indexnow_key' ),
		wpCli( 'option get perfindex_keep_data' ),
		wpCli( 'option get perfindex_google_key' ),
		wpCli( 'option get perfindex_google_property' ),
		wpCli( "option list --search='perfindex_job_*' --field=option_name" ),
	].join( '|' );
}

/** A request to our admin-post.php action; a refusal is a 403 and never a CSV. */
async function download( context: APIRequestContext, nonce?: string ) {
	const query = nonce === undefined ? '' : `&_wpnonce=${ nonce }`;
	return context.get( `/wp-admin/admin-post.php?action=${ DOWNLOAD }${ query }`, { maxRedirects: 0 } );
}

async function expectRefused( response: Awaited< ReturnType< typeof download > >, who: string ) {
	expect( response.status(), who ).toBe( 403 );
	expect( response.headers()[ 'content-type' ] ?? '', `${ who }: no file` ).not.toContain( 'text/csv' );
	expect( response.headers()[ 'content-disposition' ] ?? '', `${ who }: no attachment` ).toBe( '' );
}

async function send( context: APIRequestContext, route: string, method: Method, nonce?: string ) {
	const url = `/?rest_route=${ route }`;
	const headers = nonce === undefined ? {} : { 'X-WP-Nonce': nonce };
	if ( method === 'GET' ) {
		return context.get( url, { headers } );
	}
	return method === 'DELETE' ? context.delete( url, { headers } ) : context.post( url, { headers, data: BODY } );
}

test.describe( 'Org pain suite: our entry points', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		securityProbe( 'on' );
		wpCli( `user create ${ SUBSCRIBER } ${ SUBSCRIBER }@example.com --role=subscriber --user_pass=${ SUBSCRIBER_PASSWORD }` );
	} );

	test.afterAll( () => {
		securityProbe( 'off' );
		wpCli( `user delete ${ SUBSCRIBER } --yes` );
	} );

	test( 'are the ones this spec checks', async ( { page } ) => {
		const response = await page.request.get( '/wp-admin/admin-ajax.php?action=e2e_security_probe' );
		expect( response.status(), 'the security probe answers' ).toBe( 200 );
		const found = ( await response.json() ) as Probe;
		expect( [ ...found.rest ].sort(), 'REST routes of ours (add them to this spec)' ).toEqual( REST );
		expect( found.ajax, 'admin-ajax actions of ours (add them to this spec)' ).toEqual( AJAX );
		expect( found.admin_post, 'admin-post actions of ours (add them to this spec)' ).toEqual( ADMIN_POST );
	} );

	test( 'REST routes refuse anonymous users, subscribers and a missing or wrong nonce, and change nothing', async ( { page, browser, playwright, baseURL } ) => {
		const before = snapshot();

		// Anonymous: no cookies, so no nonce to send either.
		const anonymous = await playwright.request.newContext( { baseURL, storageState: { cookies: [], origins: [] } } );
		for ( const [ route, method ] of CALLS ) {
			expect( ( await send( anonymous, route, method ) ).status(), `anonymous ${ method } ${ route }` ).toBe( 401 );
		}
		await anonymous.dispose();

		// A subscriber, with a valid REST nonce of their own.
		const subscriberContext = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
		await submitLoginForm( await subscriberContext.newPage(), SUBSCRIBER, SUBSCRIBER_PASSWORD );
		const own = await subscriberContext.request.get( '/wp-admin/admin-ajax.php?action=e2e_security_probe&nonce_for=wp_rest' );
		const nonce = ( ( await own.json() ) as Probe ).nonce;
		expect( nonce, "the subscriber's own wp_rest nonce" ).not.toBe( '' );
		for ( const [ route, method ] of CALLS ) {
			expect( ( await send( subscriberContext.request, route, method, nonce ) ).status(), `subscriber ${ method } ${ route }` ).toBe( 403 );
		}
		await subscriberContext.close();

		// The administrator's cookie with no nonce, and with a wrong one: core drops the user, then refuses.
		for ( const [ route, method ] of CALLS ) {
			for ( const wrong of [ undefined, 'wrong-nonce' ] ) {
				const status = ( await send( page.request, route, method, wrong ) ).status();
				expect( [ 401, 403 ], `administrator without a valid nonce, ${ method } ${ route }` ).toContain( status );
			}
		}

		expect( snapshot(), 'the refused requests changed nothing' ).toBe( before );
	} );

	test( 'the log download refuses anonymous users, subscribers and a missing or wrong nonce', async ( { page, browser, playwright, baseURL } ) => {
		const before = snapshot();

		// Anonymous: the nopriv hook answers 403, with or without a nonce.
		const anonymous = await playwright.request.newContext( { baseURL, storageState: { cookies: [], origins: [] } } );
		await expectRefused( await download( anonymous ), 'anonymous, no nonce' );
		await expectRefused( await download( anonymous, 'wrong-nonce' ), 'anonymous, wrong nonce' );
		await anonymous.dispose();

		// A subscriber, with a valid nonce for this action of their own.
		const subscriberContext = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
		await submitLoginForm( await subscriberContext.newPage(), SUBSCRIBER, SUBSCRIBER_PASSWORD );
		const own = await subscriberContext.request.get( `/wp-admin/admin-ajax.php?action=e2e_security_probe&nonce_for=${ DOWNLOAD }` );
		const nonce = ( ( await own.json() ) as Probe ).nonce;
		expect( nonce, "the subscriber's own nonce for the download" ).not.toBe( '' );
		await expectRefused( await download( subscriberContext.request, nonce ), 'subscriber with a valid nonce' );
		await subscriberContext.close();

		// The administrator with no nonce, and with a wrong one.
		await expectRefused( await download( page.request ), 'administrator, no nonce' );
		await expectRefused( await download( page.request, 'wrong-nonce' ), 'administrator, wrong nonce' );

		expect( snapshot(), 'the refused requests changed nothing' ).toBe( before );
	} );
} );

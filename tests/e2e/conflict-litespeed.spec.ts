import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { lab, seedLab, unseedLab } from './utils/lab';
import { testsCli } from './utils/debug-log';
import { activatePlugin, checkNow, deactivatePlugin, pluginInstalled, resetChecks, rowOf } from './utils/conflict';

// SPEC F3 and §11: with LiteSpeed Cache active and page caching on, the key file still answers, and Check now still reads a 200.
// LiteSpeed's page cache needs a LiteSpeed server. The stack's server doesn't serve from that cache, so this spec
// activates the plugin and runs both checks; the full cache is on the release checklist (QUALITY §7).
const SLUG = 'litespeed-cache';

test.describe( '@conflict LiteSpeed Cache', () => {
	test.describe.configure( { timeout: 300_000 } );

	test.beforeAll( async ( { requestUtils } ) => {
		test.skip( ! pluginInstalled( SLUG ), 'the nightly stack did not install LiteSpeed Cache' );
		resetChecks();
		lab( 'on' );
		await seedLab( requestUtils );
		activatePlugin( SLUG );
		testsCli( 'wp option update litespeed.conf.cache 1 >/dev/null 2>&1; true' );
	} );

	test.afterAll( () => {
		deactivatePlugin( SLUG );
		lab( 'off' );
		unseedLab();
	} );

	test( 'the key file answers and Check now gets 200 for a cached page', async ( { page, requestUtils, request } ) => {
		await requestUtils.rest( { path: '/performant-indexing/v1/indexnow', method: 'POST', data: { on: true } } );
		const key = testsCli( 'wp option get perfindex_indexnow_key' ).trim();
		expect( key ).not.toBe( '' );
		const response = await request.get( `/${ key }.txt` );
		expect( response.status() ).toBe( 200 );
		expect( response.headers()[ 'content-type' ] ).toContain( 'text/plain' );
		expect( ( await response.text() ).trim() ).toBe( key );

		await checkNow( page );
		await expect( rowOf( page, 'lab-ok' ) ).toContainText( 'Can be indexed' );
	} );
} );

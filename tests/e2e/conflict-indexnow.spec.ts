import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { lab, labIndexNow, labIndexNowSeen, seedLab, unseedLab } from './utils/lab';
import { clearDebugLog, ourLogLines, readDebugLog, testsCli } from './utils/debug-log';
import { activatePlugin, checkNow, deactivatePlugin, pluginInstalled, resetChecks, rowOf } from './utils/conflict';

// SPEC §11: the IndexNow Plugin beside ours. Neither detects the other; ours pings only through its own queue.
const SLUG = 'indexnow';

test.describe( '@conflict The IndexNow Plugin', () => {
	test.describe.configure( { timeout: 300_000 } );

	test.beforeAll( async ( { requestUtils } ) => {
		test.skip( ! pluginInstalled( SLUG ), 'the nightly stack did not install The IndexNow Plugin' );
		resetChecks();
		lab( 'on' );
		labIndexNow( '200' );
		await seedLab( requestUtils );
		activatePlugin( SLUG );
		clearDebugLog();
	} );

	test.afterAll( () => {
		testsCli( 'wp eval "update_option( \'perfindex_indexnow_on\', \'0\' );"; true' );
		deactivatePlugin( SLUG );
		lab( 'off' );
		unseedLab();
	} );

	test( 'our POST carries our key and nothing from our files is logged', async ( { page, requestUtils } ) => {
		await requestUtils.rest( { path: '/performant-indexing/v1/indexnow', method: 'POST', data: { on: true } } );
		const key = testsCli( 'wp option get perfindex_indexnow_key' ).trim();
		await checkNow( page );
		await rowOf( page, 'lab-ok' ).locator( 'input[type=checkbox]' ).check();
		await page.locator( '#bulk-action-selector-top' ).selectOption( 'perfindex_send' );
		await page.locator( '#doaction' ).click();
		await expect( page.locator( '.perfindex-notice' ) ).toContainText( 'Queued 1 page.' );
		testsCli( `wp eval "do_action( 'perfindex_drain' );"` );
		await page.reload();
		await expect( rowOf( page, 'lab-ok' ).locator( 'td.column-indexnow' ) ).toContainText( 'Sent' );

		const ours = ( await labIndexNowSeen() ).filter( ( s ) => s.body.key === key );
		expect( ours.length ).toBeGreaterThan( 0 );
		expect( ours.flatMap( ( s ) => s.body.urlList ).some( ( u ) => u.includes( 'lab-ok' ) ) ).toBe( true );
		expect( ourLogLines( readDebugLog() ) ).toEqual( [] );
	} );
} );

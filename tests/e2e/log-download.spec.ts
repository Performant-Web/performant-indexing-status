import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { readFileSync } from 'fs';
import { lab, unseedLab } from './utils/lab';
import { testsCli } from './utils/debug-log';

// SPEC §8b F10: the IndexNow log's "Download log (CSV)" button, and its empty state.
const TAB = '/wp-admin/tools.php?page=performant-indexing-status&tab=indexnow';
const CLEAR_LOG = 'wp db query "DELETE FROM $(wp db prefix)perfindex_log" 2>/dev/null; true';

test.describe( 'IndexNow log download', () => {
	test.describe.configure( { mode: 'serial' } );

	test.beforeAll( () => {
		testsCli( CLEAR_LOG );
		lab( 'on' );
		testsCli( 'wp eval "perfindex_lab_seed_log();"' );
	} );

	test.afterAll( () => {
		testsCli( CLEAR_LOG );
		lab( 'off' );
		unseedLab();
	} );

	test( 'the button downloads the log as CSV, newest entry first', async ( { page, baseURL } ) => {
		await page.goto( TAB );
		const button = page.getByRole( 'link', { name: 'Download log (CSV)' } );
		await expect( button ).toBeVisible();

		const [ download ] = await Promise.all( [ page.waitForEvent( 'download' ), button.click() ] );
		const day = new Date().toISOString().slice( 0, 10 );
		const host = new URL( baseURL as string ).hostname;
		expect( download.suggestedFilename() ).toBe( `performant-indexing-log-${ host }-${ day }.csv` );

		const lines = readFileSync( ( await download.path() ) as string, 'utf8' ).trim().split( '\n' );
		expect( lines[ 0 ] ).toBe( 'time_utc,code,result,milliseconds,url,detail' );
		expect( lines ).toHaveLength( 5 );
		// The 400 entry was recorded last, so it is the first line; its detail is kept as text, not a formula.
		expect( lines[ 1 ] ).toContain( 'https://lab.test/log-d/' );
		expect( lines[ 1 ] ).toContain( 'Failed: 400 =1+1' );
		expect( lines[ 1 ] ).not.toMatch( /,'=/ );
	} );

	test( 'with no entries the button is disabled and the empty text shows', async ( { page } ) => {
		testsCli( CLEAR_LOG );
		await page.goto( TAB );
		await expect( page.locator( 'button', { hasText: 'Download log (CSV)' } ) ).toBeDisabled();
		await expect( page.getByText( 'No pings yet.' ) ).toBeVisible();
	} );
} );

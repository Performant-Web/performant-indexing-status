import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { lab, labIndexNow, seedLab, unseedLab } from './utils/lab';
import { testsCli } from './utils/debug-log';

// SPEC §12 P1: the IndexNow tab's main flow.
const TAB = '/wp-admin/tools.php?page=performant-indexing-status&tab=indexnow';
const SCREEN = '/wp-admin/tools.php?page=performant-indexing-status';
const drain = () => testsCli( `wp eval "do_action( 'perfindex_drain' );"` );

test.describe( 'IndexNow tab', () => {
	test.describe.configure( { timeout: 400_000, mode: 'serial' } );

	test.beforeAll( async ( { requestUtils } ) => {
		testsCli( 'wp option delete perfindex_state; wp option delete perfindex_indexnow_key; wp option update perfindex_indexnow_on 0; wp db query "DELETE FROM $(wp db prefix)perfindex_urls" 2>/dev/null; wp db query "DELETE FROM $(wp db prefix)perfindex_log" 2>/dev/null; true' );
		lab( 'on' );
		labIndexNow( '200' );
		await seedLab( requestUtils );
	} );

	test.afterAll( () => {
		testsCli( 'wp eval "update_option( \'perfindex_indexnow_on\', \'0\' );"; true' );
		lab( 'off' );
		unseedLab();
	} );

	test( 'switch, key file, send, fail, retry, new key, off', async ( { page, requestUtils, browser, baseURL } ) => {
		await page.goto( TAB );
		await expect( page.locator( '.perfindex-switch' ) ).not.toBeChecked();
		await expect( page.getByText( 'No pings yet.' ) ).toBeVisible();

		await page.locator( '.perfindex-switch' ).check();
		const keyLink = page.locator( '.perfindex-indexnow a[href$=".txt"]' );
		await expect( keyLink ).toBeVisible();
		const keyUrl = ( await keyLink.getAttribute( 'href' ) ) as string;

		const anon = await browser.newContext( { baseURL } );
		const fetchKey = async ( url: string ) => anon.request.get( url, { failOnStatusCode: false } );
		const first = await fetchKey( keyUrl );
		expect( first.status() ).toBe( 200 );
		expect( first.headers()[ 'content-type' ] ).toContain( 'text/plain' );
		expect( ( await first.text() ).trim() ).toBe( keyUrl.split( '/' ).pop()!.replace( '.txt', '' ) );

		const post = await requestUtils.createPost( { title: 'IndexNow tab post', status: 'publish' } );
		await page.goto( SCREEN );
		await page.getByRole( 'button', { name: 'Check now' } ).click();
		await expect( page.locator( '.perfindex-header' ) ).toContainText( 'Last check', { timeout: 240_000 } );
		drain();
		await page.goto( TAB );
		await expect( page.locator( '.perfindex-log-entry' ) ).toHaveCount( 1 );
		await expect( page.locator( '.perfindex-log-entry' ) ).toContainText( 'Sent' );
		await page.locator( '.perfindex-log-entry summary' ).click();
		await expect( page.locator( '.perfindex-log-entry li' ) ).toContainText( post.link );

		// A page sent in the last 10 minutes waits (SPEC F4), so make the first send older.
		testsCli( 'wp db query "UPDATE $(wp db prefix)perfindex_urls SET indexnow_sent = indexnow_sent - INTERVAL 1 HOUR WHERE indexnow_state = \'sent\'"' );
		labIndexNow( '403' );
		await requestUtils.rest( { path: `/wp/v2/posts/${ post.id }`, method: 'POST', data: { title: 'IndexNow tab post, updated' } } );
		drain();
		drain();
		await page.goto( TAB );
		await expect( page.locator( '.perfindex-header.notice-warning' ) ).toContainText( keyUrl );
		await expect( page.locator( '.perfindex-log-entry' ).first() ).toContainText( 'The key file could not be read' );
		await expect( page.locator( '.perfindex-log-entry' ).first() ).toContainText( 'a security or caching plugin' );
		await expect( page.getByRole( 'button', { name: 'Retry all failed (1)' } ) ).toBeVisible();

		labIndexNow( '200' );
		await page.getByRole( 'button', { name: 'Retry all failed (1)' } ).click();
		await expect( page.locator( '.perfindex-notice' ) ).toContainText( 'Queued 1 page' );
		drain();
		await page.goto( TAB );
		await expect( page.locator( '.perfindex-header.notice-warning' ) ).toHaveCount( 0 );
		await expect( page.getByRole( 'button', { name: /Retry all failed/ } ) ).toHaveCount( 0 );

		page.once( 'dialog', ( dialog ) => dialog.accept() );
		await page.getByRole( 'button', { name: 'New key' } ).click();
		await expect( keyLink ).not.toHaveAttribute( 'href', keyUrl );
		expect( ( await fetchKey( keyUrl ) ).status() ).toBe( 404 );
		const newUrl = ( await keyLink.getAttribute( 'href' ) ) as string;
		expect( ( await fetchKey( newUrl ) ).status() ).toBe( 200 );

		const switched = page.waitForResponse( ( r ) => r.url().includes( 'indexnow' ) && 'POST' === r.request().method() );
		await page.locator( '.perfindex-switch' ).uncheck();
		await switched;
		await page.waitForLoadState( 'load' );
		expect( ( await fetchKey( newUrl ) ).status() ).toBe( 404 );
		await anon.close();
	} );
} );

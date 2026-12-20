import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { lab, labIndexNow, labIndexNowSeen, seedLab, unseedLab } from './utils/lab';
import { testsCli } from './utils/debug-log';

// SPEC §12 P2: a noindex page sent by hand is refused, and the page that can be indexed is sent.
const SCREEN = '/wp-admin/tools.php?page=performant-indexing-status';

test.describe( 'IndexNow: a noindex page is never sent', () => {
	test.describe.configure( { timeout: 300_000 } );

	test.beforeAll( async ( { requestUtils } ) => {
		testsCli( 'wp option delete perfindex_state; wp db query "DELETE FROM $(wp db prefix)perfindex_urls" 2>/dev/null; true' );
		lab( 'on' );
		labIndexNow( '200' );
		await seedLab( requestUtils );
	} );

	test.afterAll( () => {
		testsCli( 'wp eval "update_option( \'perfindex_indexnow_on\', \'0\' );"; true' );
		lab( 'off' );
		unseedLab();
	} );

	test( 'Send to IndexNow on a noindex row says Not sent', async ( { page, requestUtils } ) => {
		await requestUtils.rest( { path: '/performant-indexing/v1/indexnow', method: 'POST', data: { on: true } } );
		await page.goto( SCREEN );
		await page.getByRole( 'button', { name: 'Check now' } ).click();
		await expect( page.locator( '.perfindex-header.notice-success' ) ).toContainText( 'Last check', { timeout: 240_000 } );

		const row = ( slug: string ) => page.locator( 'tbody tr', { hasText: `/${ slug }/` } ).first();
		await row( 'lab-noindex-meta' ).locator( 'input[type=checkbox]' ).check();
		await row( 'lab-ok' ).locator( 'input[type=checkbox]' ).check();
		await page.locator( '#bulk-action-selector-top' ).selectOption( 'perfindex_send' );
		await page.locator( '#doaction' ).click();
		await expect( page.locator( '.perfindex-notice' ) ).toContainText( 'Queued 2 pages.' );

		testsCli( `wp eval "do_action( 'perfindex_drain' );"` );
		await page.reload();
		await expect( row( 'lab-ok' ).locator( 'td.column-indexnow' ) ).toContainText( 'Sent' );
		await expect( row( 'lab-noindex-meta' ).locator( 'td.column-indexnow' ) ).toContainText( 'Not sent: Noindex' );

		const seen = await labIndexNowSeen();
		const sent = seen.flatMap( ( s ) => s.body.urlList );
		expect( sent.some( ( u ) => u.includes( 'lab-noindex-meta' ) ) ).toBe( false );
		expect( sent.some( ( u ) => u.includes( 'lab-ok' ) ) ).toBe( true );
	} );
} );

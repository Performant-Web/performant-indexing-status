import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { lab, labGoogle, labGoogleKey, labGoogleSeen, seedLab, unseedLab } from './utils/lab';
import { testsCli } from './utils/debug-log';

// SPEC §12 P5, F6, F8: Check with Google from the Pages tab, against the lab's recorded Google answers.
const SCREEN = '/wp-admin/tools.php?page=performant-indexing-status';

test.describe( 'Google status on the Pages tab', () => {
	test.describe.configure( { timeout: 300_000, mode: 'serial' } );

	test.beforeAll( async ( { requestUtils } ) => {
		testsCli( 'wp option delete perfindex_state perfindex_google_key perfindex_google_property; wp db query "DELETE FROM $(wp db prefix)perfindex_urls" 2>/dev/null; true' );
		lab( 'on' );
		labGoogle( { token: 'issued', sites: 'domain', inspect: 'pass' } );
		await seedLab( requestUtils );
	} );

	test.afterAll( () => {
		testsCli( 'wp option delete perfindex_google_key perfindex_google_property; true' );
		lab( 'off' );
		unseedLab();
	} );

	test( 'Check with Google fills the column; a 400 reads not in the property', async ( { page } ) => {
		await page.goto( SCREEN );
		await page.getByRole( 'button', { name: 'Check now' } ).click();
		await expect( page.locator( '.perfindex-header.notice-success' ) ).toContainText( 'Last check', { timeout: 240_000 } );

		await page.goto( SCREEN + '&tab=google' );
		await page.locator( '.perfindex-google-text' ).fill( labGoogleKey() );
		await page.getByRole( 'button', { name: 'Save key' } ).click();
		await expect( page.locator( '.perfindex-google-connected' ) ).toBeVisible();

		await page.goto( SCREEN );
		await page.getByRole( 'button', { name: 'Check with Google' } ).click();
		await expect( page.locator( '.perfindex-notice' ) ).toContainText( /Checked all \d+ pages with Google/, { timeout: 240_000 } );
		const rows = page.locator( 'table.wp-list-table tbody tr' );
		const count = await rows.count();
		for ( let i = 0; i < count; i++ ) {
			await expect( rows.nth( i ).locator( 'td.column-google' ) ).toContainText( 'Indexed' );
			await expect( rows.nth( i ).getByRole( 'link', { name: 'Open in Search Console' } ) ).toBeVisible();
		}

		labGoogle( { inspect: '400' } );
		const first = rows.first();
		await first.hover();
		await first.getByRole( 'button', { name: 'Check this URL' } ).click();
		await expect( rows.first().locator( 'td.column-google' ) ).toContainText( "Not checked: Google says this URL isn't part of the connected property", { timeout: 120_000 } );

		// Reasons tab: the groups with counts, and a line opens the filtered Pages tab.
		await page.getByRole( 'link', { name: 'Reasons', exact: true } ).click();
		// Exact link names: a substring match would also hit "Crawled, not indexed" and "Discovered, not indexed".
		const googleLines = page.locator( '.perfindex-reasons-google li' );
		const indexed = googleLines.filter( { has: page.getByRole( 'link', { name: 'Indexed', exact: true } ) } );
		await expect( indexed ).toHaveCount( 1 );
		await expect( indexed ).toContainText( /\d+/ );
		const notInProperty = googleLines.filter( { has: page.getByRole( 'link', { name: 'Not in the connected property', exact: true } ) } );
		await expect( notInProperty ).toHaveCount( 1 );
		await expect( notInProperty ).toContainText( '1' );
		await indexed.getByRole( 'link', { name: 'Indexed', exact: true } ).click();
		await expect( page.locator( 'table.wp-list-table tbody tr td.column-google' ).first() ).toContainText( 'Indexed' );
		await expect( page.locator( 'table.wp-list-table tbody tr td.column-google', { hasText: 'Not checked' } ) ).toHaveCount( 0 );

		expect( ( await page.locator( '.wrap' ).innerText() ).toLowerCase() ).not.toContain( 'instant' );
		expect( JSON.stringify( labGoogleSeen() ) ).not.toContain( 'indexing.googleapis.com' );
	} );
} );

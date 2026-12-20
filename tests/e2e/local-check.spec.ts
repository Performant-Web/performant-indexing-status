import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { lab, seedLab, unseedLab } from './utils/lab';
import { testsCli } from './utils/debug-log';

// SPEC F2 and F8 main flow: Check now on the lab, then each row's label and detail on the Pages tab.
const SCREEN = '/wp-admin/tools.php?page=performant-indexing-status';

test.describe( 'Local check on the Pages tab', () => {
	test.describe.configure( { timeout: 300_000 } );

	test.beforeAll( async ( { requestUtils } ) => {
		testsCli( 'wp option delete perfindex_state; wp db query "DELETE FROM $(wp db prefix)perfindex_urls" 2>/dev/null; true' );
		lab( 'on' );
		await seedLab( requestUtils );
	} );

	test.afterAll( () => {
		lab( 'off' );
		unseedLab();
	} );

	test( 'Check now fills the table', async ( { page } ) => {
		await page.goto( SCREEN );
		await expect( page.locator( '.perfindex-header.notice-info' ) ).toContainText( 'Nothing checked yet. Check now reads each public page the way a search engine would. It contacts only this site.' );
		await page.getByRole( 'button', { name: 'Check now' } ).click();
		await expect( page.locator( '.perfindex-header.notice-success' ) ).toContainText( 'Last check', { timeout: 240_000 } );

		const row = ( slug: string ) => page.locator( 'tbody tr', { hasText: `/${ slug }/` } ).first();
		await expect( row( 'lab-ok' ) ).toContainText( 'Can be indexed' );
		await expect( row( 'lab-redirect-301' ) ).toContainText( 'Redirects' );
		await expect( row( 'lab-error-404' ) ).toContainText( 'Error' );
		await expect( row( 'lab-error-404' ) ).toContainText( '404' );
		await expect( row( 'lab-blocked' ) ).toContainText( 'Blocked by robots.txt' );
		await expect( row( 'lab-blocked-noindex' ) ).toContainText( 'Blocked by robots.txt' );
		await expect( row( 'lab-blocked-redirect' ) ).toContainText( 'Redirects' );
		await expect( row( 'lab-noindex-meta' ) ).toContainText( 'Noindex' );
		await expect( row( 'lab-noindex-meta' ) ).toContainText( 'meta' );
		await expect( row( 'lab-noindex-header' ) ).toContainText( 'header' );
		await expect( row( 'lab-canonical-elsewhere' ) ).toContainText( 'Canonical points elsewhere' );
	} );

	test( 'filtering by Noindex lists only noindex rows', async ( { page } ) => {
		await page.goto( `${ SCREEN }&local=noindex` );
		const rows = page.locator( 'tbody tr .perfindex-url' );
		expect( await rows.count() ).toBeGreaterThan( 0 );
		for ( const url of await rows.allTextContents() ) {
			expect( url ).toMatch( /\/lab-noindex-/ );
		}
	} );
} );

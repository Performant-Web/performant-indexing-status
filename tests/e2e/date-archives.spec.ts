import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { lab } from './utils/lab';
import { testsCli } from './utils/debug-log';

// SPEC §8b F11 main flow: Check now, then the Pages tab's "Month archive" filter lists one row per month with posts.
const SCREEN = '/wp-admin/tools.php?page=performant-indexing-status';

test.describe( 'Month archives on the Pages tab', () => {
	test.describe.configure( { timeout: 400_000 } );

	test.beforeAll( () => {
		testsCli( 'wp option delete perfindex_state; wp db query "DELETE FROM $(wp db prefix)perfindex_urls" 2>/dev/null; true' );
		lab( 'on' );
		testsCli( 'wp rewrite structure "/%postname%/" --hard && wp rewrite flush --hard && wp eval "perfindex_lab_seed_months();"' );
	} );

	test.afterAll( () => {
		testsCli( 'wp eval "perfindex_lab_unseed_months();"; wp option delete perfindex_state; true' );
		lab( 'off' );
	} );

	test( 'the Month archive filter lists the three months with their local status', async ( { page } ) => {
		await page.goto( SCREEN );
		await page.getByRole( 'button', { name: 'Check now' } ).click();
		await expect( page.locator( '.perfindex-header' ) ).toContainText( 'Last check', { timeout: 240_000 } );

		await page.goto( `${ SCREEN }&subtype=month` );
		await expect( page.locator( '#perfindex-subtype' ) ).toHaveValue( 'month' );
		const rows = page.locator( '.wp-list-table tbody tr' );
		await expect( rows ).toHaveCount( 3 );
		for ( const month of [ 'November 2026', 'October 2026', 'September 2026' ] ) {
			const row = page.locator( '.wp-list-table tbody tr', { hasText: month } );
			await expect( row ).toHaveCount( 1 );
			await expect( row ).toContainText( /Can be indexed|Noindex|Redirects|Error|Could not check/ );
		}
	} );
} );

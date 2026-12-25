import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { lab } from './utils/lab';
import { testsCli } from './utils/debug-log';

// SPEC §8b F9: the "Pages to leave out" box and the left-out line on the Pages tab.
const SCREEN = '/wp-admin/tools.php?page=performant-indexing-status';

test.describe( 'Pages to leave out', () => {
	test.describe.configure( { timeout: 400_000 } );

	test.beforeAll( () => {
		testsCli( 'wp option delete perfindex_state perfindex_skip_patterns; wp db query "DELETE FROM $(wp db prefix)perfindex_urls" 2>/dev/null; true' );
		lab( 'on' );
		testsCli( 'wp eval "perfindex_lab_seed_f9();"' );
	} );

	test.afterAll( () => {
		testsCli( 'wp option delete perfindex_skip_patterns perfindex_state; true' );
		lab( 'off' );
	} );

	test( 'save patterns, check, left-out line; a bad line is refused', async ( { page } ) => {
		await page.goto( SCREEN );
		const box = page.locator( 'details.perfindex-skip' );
		await expect( box ).not.toHaveAttribute( 'open', '' );
		await box.locator( 'summary' ).click();
		await box.locator( 'textarea' ).fill( '/cart/\n/tag/*/feed/$' );
		await box.getByRole( 'button', { name: 'Save patterns' } ).click();
		await expect( box ).toContainText( 'Saved. The next Check now applies this.' );

		await page.getByRole( 'button', { name: 'Check now' } ).click();
		await expect( page.locator( '.perfindex-header' ) ).toContainText( 'Last check', { timeout: 240_000 } );
		await page.goto( SCREEN );
		const table = page.locator( '.wp-list-table' );
		await expect( table ).toContainText( '/tag/news/' );
		await expect( table ).not.toContainText( '/cart/' );
		await expect( table ).not.toContainText( '/cart/checkout/' );
		await expect( page.locator( '.perfindex-left-out' ) ).toHaveText( '2 pages are left out by your patterns' );

		await page.locator( 'details.perfindex-skip summary' ).click();
		await box.locator( 'textarea' ).fill( 'cart' );
		await box.getByRole( 'button', { name: 'Save patterns' } ).click();
		await expect( box ).toContainText( 'Line 1 must start with /' );
		await expect( box.locator( 'textarea' ) ).toHaveValue( 'cart' );
		await page.goto( SCREEN );
		await page.locator( 'details.perfindex-skip summary' ).click();
		await expect( page.locator( 'details.perfindex-skip textarea' ) ).toHaveValue( '/cart/\n/tag/*/feed/$' );
	} );
} );

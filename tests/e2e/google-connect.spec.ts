import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { lab, labGoogle, labGoogleKey, labGoogleSeen } from './utils/lab';
import { testsCli } from './utils/debug-log';

// SPEC §12 F7: the Google tab's main flow, against the lab's recorded Google answers.
const TAB = '/wp-admin/tools.php?page=performant-indexing-status&tab=google';

test.describe( 'Google tab', () => {
	test.describe.configure( { timeout: 200_000, mode: 'serial' } );

	test.beforeAll( () => {
		testsCli( 'wp option delete perfindex_google_key perfindex_google_property; true' );
		lab( 'on' );
		labGoogle( { token: 'issued', sites: 'domain' } );
	} );

	test.afterAll( () => {
		testsCli( 'wp option delete perfindex_google_key perfindex_google_property; true' );
		lab( 'off' );
	} );

	test( 'refuse a foreign token address, connect, never show the key, disconnect', async ( { page } ) => {
		const bodies: string[] = [];
		page.on( 'response', async ( response ) => {
			if ( response.url().includes( 'performant-indexing' ) ) {
				bodies.push( await response.text().catch( () => '' ) );
			}
		} );
		await page.goto( TAB );
		await expect( page.locator( '.perfindex-google-steps li' ).first() ).toBeVisible();

		const key = JSON.parse( labGoogleKey() );
		const body = page.locator( '.perfindex-google-text' );
		const before = labGoogleSeen().length;
		await body.fill( JSON.stringify( { ...key, token_uri: 'https://evil.example/token' } ) );
		await page.getByRole( 'button', { name: 'Save key' } ).click();
		await expect( page.locator( '.perfindex-google-error' ) ).toContainText( 'different token address' );
		await expect( body ).not.toHaveValue( '' );
		expect( labGoogleSeen().length ).toBe( before );

		await body.fill( JSON.stringify( key ) );
		await page.getByRole( 'button', { name: 'Save key' } ).click();
		await expect( page.locator( '.perfindex-google-connected' ) ).toContainText( /^Connected as lab@lab-project.iam.gserviceaccount.com to sc-domain:/ );

		const secret = ( key.private_key as string ).split( '\n' ).filter( ( l: string ) => l.length > 20 )[ 0 ];
		expect( await page.content() ).not.toContain( secret );
		for ( const text of bodies ) {
			expect( text ).not.toContain( secret );
		}

		page.once( 'dialog', ( dialog ) => dialog.accept() );
		await page.getByRole( 'button', { name: 'Disconnect' } ).click();
		await expect( page.locator( '.perfindex-google-steps' ) ).toBeVisible();
		await expect( page.locator( '.perfindex-google-text' ) ).toBeVisible();
	} );
} );

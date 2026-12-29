import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { labGoogle, labGoogleKey, lab } from '../utils/lab';
import { mailCalls, mailRecorder, runDueCron, testsCli } from '../utils/debug-log';
import { mainFlow, OUR_SCREEN, setPluginStatus } from '../utils/main-flow';
import { resetViews, tabUrl } from '../utils/views';

// Org pain suite, no-email (QUALITY §3): SPEC names no email and src/ has no wp_mail() call. Activating
// the plugin, the main flow (log in, edit a page, open our screen), switching IndexNow on and off, saving
// and disconnecting the lab's Google key, and the due cron events make no wp_mail() call. The test-only
// mu-plugin tests/e2e/fixtures/mail-recorder.php short-circuits every wp_mail() on pre_wp_mail and notes
// each call with its call stack. None of these flows makes core send mail either, so the whole record must
// stay empty: a mail core sends because of us is caught too.
const OURS = 'plugins/performant-indexing-status/';

test.describe( 'Org pain suite: no email', () => {
	test.describe.configure( { timeout: 300_000 } );

	test.beforeAll( () => {
		resetViews();
		lab( 'on' );
		labGoogle( { token: 'issued', sites: 'domain' } );
		mailRecorder( 'on' );
	} );

	test.afterAll( async ( { requestUtils } ) => {
		mailRecorder( 'off' );
		lab( 'off' );
		resetViews();
		testsCli( 'wp option delete perfindex_state; true' );
		await setPluginStatus( requestUtils, 'active' );
		await requestUtils.deleteAllPages();
	} );

	test( 'activation, the main flow, IndexNow on and off, the Google key and cron send no email', async ( { browser, page, admin, editor, requestUtils } ) => {
		await setPluginStatus( requestUtils, 'inactive' );
		mailCalls();

		await setPluginStatus( requestUtils, 'active' );
		await mainFlow( { browser, page, admin, editor, requestUtils } );
		await expect( page.getByRole( 'heading', { name: 'Indexing Status', exact: true } ) ).toBeVisible();

		await page.goto( tabUrl( 'indexnow' ) );
		const toggle = page.locator( '.perfindex-switch' );
		await expect( toggle ).toBeEnabled();
		const on = page.waitForResponse( ( r ) => r.url().includes( 'indexnow' ) && 'POST' === r.request().method() );
		await toggle.check();
		await on;
		await page.waitForLoadState( 'load' );
		const off = page.waitForResponse( ( r ) => r.url().includes( 'indexnow' ) && 'POST' === r.request().method() );
		await page.locator( '.perfindex-switch' ).uncheck();
		await off;
		await page.waitForLoadState( 'load' );

		await page.goto( tabUrl( 'google' ) );
		await page.locator( '.perfindex-google-text' ).fill( labGoogleKey() );
		await page.getByRole( 'button', { name: 'Save key' } ).click();
		await expect( page.locator( '.perfindex-google-connected' ) ).toBeVisible();
		page.once( 'dialog', ( dialog ) => dialog.accept() );
		await page.getByRole( 'button', { name: 'Disconnect' } ).click();
		await expect( page.locator( '.perfindex-google-steps' ) ).toBeVisible();

		runDueCron();

		const calls = mailCalls();
		console.table( calls.map( ( call ) => ( { subject: call.subject, recipients: call.recipients } ) ) );
		const ours = calls.filter( ( call ) => call.callers.some( ( file ) => file.startsWith( OURS ) ) );
		expect( ours, 'wp_mail() calls made from our files (SPEC names none)' ).toEqual( [] );
		expect( calls, 'wp_mail() calls during flows where core sends none either' ).toEqual( [] );
	} );
} );

import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, ourLogLines, readDebugLog, testsCli, wpCli } from '../utils/debug-log';
import { mainFlow, setPluginStatus } from '../utils/main-flow';

// Org pain suite, lifecycle (QUALITY §3 and §3.1, SPEC §14): activate → the main flow → deactivate →
// uninstall, with nothing of ours in debug.log and, after uninstall, nothing with our prefix left
// (tests/e2e/fixtures/leftovers.php). Uninstall runs uninstall.php through WP-CLI with --skip-delete:
// the plugin's folder is this checkout, which deleting would remove. When the plugin can keep its
// data on uninstall, the PR that adds the choice adds a second run with it ticked.
const FIXTURES = 'wp-content/plugins/performant-indexing-status/tests/e2e/fixtures';

/** v0.2's data: skip patterns, archive rows, a ping log entry. Needs the plugin active. */
function seedV02Data(): void {
	expect( testsCli( `wp eval-file ${ FIXTURES }/v02-data.php` ) ).toContain( 'ok' );
}

function leftovers(): string[] {
	return JSON.parse( testsCli( 'wp eval-file wp-content/plugins/performant-indexing-status/tests/e2e/fixtures/leftovers.php' ) );
}

test.describe( 'Org pain suite: lifecycle', () => {
	test.describe.configure( { timeout: 300_000 } );

	test.afterAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		await requestUtils.deleteAllPages();
	} );

	test( 'activate, use, deactivate and uninstall leaves nothing behind', async ( { browser, page, admin, editor, requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		clearDebugLog();
		await mainFlow( { browser, page, admin, editor, requestUtils } );

		await setPluginStatus( requestUtils, 'inactive' );
		expect( wpCli( 'plugin uninstall performant-indexing-status --skip-delete' ) ).toContain( 'Success' );

		expect( ourLogLines( readDebugLog() ), 'debug.log lines from our files' ).toEqual( [] );
		expect( leftovers(), 'nothing with our prefix after uninstall (QUALITY §3.1)' ).toEqual( [] );
	} );
	test( 'uninstall with v0.2 data (patterns, archive rows, a ping log) leaves nothing behind', async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		seedV02Data();
		expect( wpCli( 'option get perfindex_skip_patterns' ), 'patterns saved' ).toContain( '/cart/' );

		await setPluginStatus( requestUtils, 'inactive' );
		expect( wpCli( 'plugin uninstall performant-indexing-status --skip-delete' ) ).toContain( 'Success' );

		const left = leftovers();
		expect( left, 'perfindex_skip_patterns and perfindex_log_error are gone' ).toEqual( [] );
	} );

	test( 'uninstall with Keep data ticked keeps the table and the log, and deletes the Google key', async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		seedV02Data();
		wpCli( 'option update perfindex_google_key fixture-not-a-key' );
		wpCli( 'option update perfindex_keep_data 1' );
		// Without this, the check below would pass even if the key was never stored.
		expect( wpCli( 'option get perfindex_google_key' ), 'the Google key is stored before uninstall' ).toContain( 'fixture-not-a-key' );

		await setPluginStatus( requestUtils, 'inactive' );
		expect( wpCli( 'plugin uninstall performant-indexing-status --skip-delete' ) ).toContain( 'Success' );

		const left = leftovers();
		expect( left.filter( ( item ) => item.startsWith( 'table:' ) ).length, 'the URL table and the log stay' ).toBe( 2 );
		expect( wpCli( 'option get perfindex_google_key' ), 'the Google key is gone after uninstall' ).not.toContain( 'fixture-not-a-key' );

		// Clean up: untick Keep data and uninstall again.
		wpCli( 'option delete perfindex_keep_data' );
		wpCli( 'plugin uninstall performant-indexing-status --skip-delete' );
		expect( leftovers(), 'nothing left after the second uninstall' ).toEqual( [] );
	} );
} );

import { test, expect, type Page } from '@wordpress/e2e-test-utils-playwright';
import { setPluginStatus } from './utils/main-flow';
import { testsCli } from './utils/debug-log';
import { filledViews, resetViews, tabUrl, TABS } from './utils/views';

// Org pain suite, visual regression (QUALITY §3): the four filled tabs of Tools → Indexing Status,
// left-to-right and right-to-left. Baselines are made in the dev image by visual-baselines.yml (label
// `update-baselines` on the PR); this spec never writes them by hand.
//
// Right-to-left without a language pack: tests/e2e/fixtures/rtl.php, copied into mu-plugins, turns the
// locale rtl while the option perfindex_e2e_rtl is 1. The site timezone is UTC for the spec.
const MU_PLUGIN = 'wp-content/mu-plugins/perfindex-e2e-rtl.php';
const SHOT = { maxDiffPixelRatio: 0.01, threshold: 0.05, animations: 'disabled' } as const;

function option( name: string ): string {
	return testsCli( `wp option get ${ name } 2>/dev/null || true` ).trim();
}

function rtl( on: boolean ): void {
	testsCli( on ? 'wp option update perfindex_e2e_rtl 1 --autoload=no >/dev/null' : 'wp option delete perfindex_e2e_rtl >/dev/null 2>&1 || true' );
}

/** Times, the key file's address and the diagnostics change with every run: masked. */
async function shoot( page: Page, name: string ): Promise< void > {
	await page.addStyleTag( { content: '.wrap .notice:not(.perfindex-notice):not(.perfindex-header) { display: none !important; }' } );
	await page.mouse.move( ( page.viewportSize()?.width ?? 1280 ) / 2, 4 );
	await page.evaluate( () => ( document.activeElement as HTMLElement | null )?.blur() );
	await page.evaluate( () => document.fonts.ready );
	await expect( page.locator( '.wrap' ) ).toHaveScreenshot( name, {
		...SHOT,
		mask: [
			page.locator( '.perfindex-header' ),
			page.locator( 'td.column-checked' ),
			page.locator( 'td.column-google' ),
			page.locator( '.perfindex-log-entry' ),
			page.locator( '.perfindex-indexnow a[href$=".txt"]' ),
			page.locator( '.perfindex-foot textarea' ),
		],
	} );
}

test.describe( 'Org pain suite: admin screens, visual', () => {
	test.describe.configure( { timeout: 120_000 } );
	let timezone = '';
	let offset = '';

	test.beforeAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		timezone = option( 'timezone_string' );
		offset = option( 'gmt_offset' );
		testsCli( 'wp option update timezone_string UTC >/dev/null' );
		testsCli( `mkdir -p wp-content/mu-plugins && cp wp-content/plugins/performant-indexing-status/tests/e2e/fixtures/rtl.php ${ MU_PLUGIN }` );
		filledViews();
	} );

	test.afterEach( () => rtl( false ) );

	test.afterAll( () => {
		rtl( false );
		testsCli( `rm -f ${ MU_PLUGIN }` );
		testsCli( `wp option update timezone_string '${ timezone.replace( /'/g, '' ) }' >/dev/null` );
		resetViews();
		expect( option( 'perfindex_e2e_rtl' ) ).toBe( '' );
		expect( testsCli( `test -e ${ MU_PLUGIN } && echo yes || echo no` ).trim() ).toBe( 'no' );
		expect( option( 'gmt_offset' ) ).toBe( offset );
	} );

	for ( const tab of TABS ) {
		for ( const dir of [ 'ltr', 'rtl' ] as const ) {
			test( `the ${ tab } tab, ${ 'ltr' === dir ? 'left-to-right' : 'right-to-left' }`, async ( { page } ) => {
				rtl( 'rtl' === dir );
				await page.goto( tabUrl( tab ) );
				if ( 'rtl' === dir ) {
					await expect( page.locator( 'html' ) ).toHaveAttribute( 'dir', 'rtl' );
				} else {
					await expect( page.locator( 'html' ) ).not.toHaveAttribute( 'dir', 'rtl' );
				}
				await expect( page.getByRole( 'heading', { level: 1, name: 'Indexing Status' } ) ).toBeVisible();
				await shoot( page, `${ tab }-${ dir }.png` );
			} );
		}
	}
} );

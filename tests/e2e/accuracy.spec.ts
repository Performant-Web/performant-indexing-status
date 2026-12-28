import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli } from './utils/debug-log';

// #196, QUALITY §9: every number and date the screens state about the site matches its source of truth.
// The expected values are constants written from tests/e2e/fixtures/accuracy-state.php, never read from our
// code; the second source is a direct SQL count. (`wp performant-indexing list` is our own code, so it is not used.)
const SCREEN = '/wp-admin/tools.php?page=performant-indexing-status';
const FIXTURE = 'wp-content/plugins/performant-indexing-status/tests/e2e/fixtures/accuracy-state.php';

const LOCAL = { new: 1, password: 2, failed: 3, redirect: 4, error: 5, robots: 6, noindex: 7, canonical: 8, indexable: 9 };
const GOOGLE = { indexed: 5, crawled: 3, noindex: 2, duplicate: 2, 'not-checked': 33, 'not-in-property': 0 };
const TOTAL = 45;
const GOOGLE_CHECKED = 12;
const INDEXNOW_FAILED = 3;

function sql( where: string ): number {
	const out = testsCli( `wp db query "SELECT COUNT(*) FROM $(wp db prefix)perfindex_urls WHERE gone = 0 AND ${ where }" --skip-column-names` );
	return parseInt( out.trim(), 10 );
}

function option( name: string ): string {
	return testsCli( `wp option get ${ name }` ).trim();
}

const MONTHS = [ 'January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December' ];

/** A UTC "Y-m-d H:i:s" in a PHP date format (only the tokens WordPress's default formats use). */
function phpDate( format: string, utc: string ): string {
	const [ y, m, d, h, i ] = utc.split( /[- :]/ ).map( Number );
	const pad = ( n: number ) => String( n ).padStart( 2, '0' );
	const h12 = h % 12 === 0 ? 12 : h % 12;
	const map: Record< string, string > = {
		d: pad( d ), j: String( d ), m: pad( m ), n: String( m ), F: MONTHS[ m - 1 ], M: MONTHS[ m - 1 ].slice( 0, 3 ),
		Y: String( y ), y: pad( y % 100 ), H: pad( h ), G: String( h ), g: String( h12 ), h: pad( h12 ), i: pad( i ),
		a: h < 12 ? 'am' : 'pm', A: h < 12 ? 'AM' : 'PM',
	};
	return format.replace( /\\?(.)/g, ( all, ch ) => {
		if ( all.startsWith( '\\' ) ) {
			return ch;
		}
		return ch in map ? map[ ch ] : /[a-zA-Z]/.test( ch ) ? ( () => { throw new Error( `phpDate: unsupported token ${ ch }` ); } )() : ch;
	} );
}

function when( utc: string ): string {
	return phpDate( `${ option( 'date_format' ) } ${ option( 'time_format' ) }`, utc );
}

function count( text: string | null ): number {
	return parseInt( ( text ?? '' ).match( /\((\d+)\)\s*$/ )?.[ 1 ] ?? 'NaN', 10 );
}

test.describe( 'Counts and dates match their source', () => {
	test.describe.configure( { timeout: 120_000, mode: 'serial' } );

	test.beforeAll( () => {
		testsCli( `wp eval-file ${ FIXTURE } up` );
	} );

	test.afterAll( () => {
		testsCli( `wp eval-file ${ FIXTURE } down` );
		expect( sql( '1 = 1' ) ).toBe( 0 );
		for ( const name of [ 'perfindex_google_key', 'perfindex_google_property' ] ) {
			expect( testsCli( `wp option get ${ name } 2>/dev/null || echo none` ).trim() ).toBe( 'none' );
		}
	} );

	test( 'the fixture is what the spec says it is (direct queries)', () => {
		expect( sql( '1 = 1' ) ).toBe( TOTAL );
		expect( sql( 'google_checked IS NOT NULL' ) ).toBe( GOOGLE_CHECKED );
	} );

	test( 'Pages tab: filter counts, the Google notice and the first row', async ( { page } ) => {
		// First load of the tab: the notice is shown once per finished run.
		await page.goto( SCREEN );
		await expect( page.locator( '.perfindex-notice' ) ).toHaveText( `Checked all ${ sql( 'google_checked IS NOT NULL' ) } pages with Google` );
		await expect( page.locator( '.perfindex-notice' ) ).toHaveText( `Checked all ${ GOOGLE_CHECKED } pages with Google` );

		for ( const [ status, expected ] of Object.entries( LOCAL ) ) {
			const shown = count( await page.locator( `#perfindex-local option[value="${ status }"]` ).textContent() );
			expect( shown, `local ${ status } on screen` ).toBe( expected );
			expect( sql( `local_status = '${ status }'` ), `local ${ status } in the table` ).toBe( expected );
		}
		const sqlGoogle: Record< string, string > = {
			indexed: "google_verdict = 'pass'",
			'not-checked': 'google_verdict IS NULL AND google_reason IS NULL',
			'not-in-property': "google_reason = 'not-in-property'",
			crawled: "google_reason = 'crawled'",
			noindex: "google_reason = 'noindex'",
			duplicate: "google_reason = 'duplicate'",
		};
		for ( const [ value, expected ] of Object.entries( GOOGLE ) ) {
			const shown = count( await page.locator( `#perfindex-google option[value="${ value }"]` ).textContent() );
			expect( shown, `google ${ value } on screen` ).toBe( expected );
			expect( sql( sqlGoogle[ value ] ), `google ${ value } in the table` ).toBe( expected );
		}

		// Row one is the home page (F1 rank), with the seeded dates.
		const first = page.locator( 'table.wp-list-table tbody tr' ).first();
		await expect( first.locator( '.column-page .perfindex-url' ) ).toHaveText( /\/$/ );
		const google = first.locator( 'td.column-google' );
		await expect( google ).toContainText( `Checked ${ when( '2026-03-04 09:15:00' ) }` );
		await expect( google ).toContainText( `Last crawled ${ when( '2026-02-10 18:30:45' ) }` );
		await expect( google ).toContainText( 'Google chose https://example.org/google-chose/' );
	} );

	test( 'Status header counts', async ( { page } ) => {
		await page.goto( SCREEN );
		const indexable = sql( "local_status = 'indexable'" );
		const cantBe = sql( "local_status <> 'indexable' AND local_status <> 'new'" );
		expect( [ indexable, cantBe ] ).toEqual( [ LOCAL.indexable, TOTAL - LOCAL.indexable - LOCAL.new ] );
		await expect( page.locator( '.perfindex-header.notice-success' ) ).toContainText(
			`Last check ${ when( '2026-03-04 09:00:00' ) }: ${ indexable } can be indexed, ${ cantBe } can't`
		);
	} );

	test( 'Reasons tab: the count on every line', async ( { page } ) => {
		await page.goto( SCREEN + '&tab=reasons' );
		for ( const [ value, expected ] of Object.entries( GOOGLE ) ) {
			const line = page.locator( `.perfindex-reasons-google li:has(a[href*="google=${ value }"]) strong` );
			if ( 0 === expected ) {
				await expect( line ).toHaveCount( 0 );
				continue;
			}
			await expect( line ).toHaveText( String( expected ) );
		}
		for ( const [ status, expected ] of Object.entries( LOCAL ) ) {
			await expect( page.locator( `.perfindex-reasons-local li:has(a[href*="local=${ status }"]) strong` ) ).toHaveText( String( expected ) );
		}
	} );

	test( 'IndexNow tab: retry count and the ping entry', async ( { page } ) => {
		await page.goto( SCREEN + '&tab=indexnow' );
		expect( sql( "indexnow_state = 'failed'" ) ).toBe( INDEXNOW_FAILED );
		await expect( page.locator( '.perfindex-retry-all' ) ).toHaveText( `Retry all failed (${ INDEXNOW_FAILED })` );

		const urls = parseInt( testsCli( `wp db query "SELECT JSON_LENGTH(data, '\\$.urls') FROM $(wp db prefix)perfindex_log WHERE kind = 'indexnow'" --skip-column-names` ).trim(), 10 );
		expect( urls ).toBe( 25 );
		const entry = page.locator( '.perfindex-log-entry' );
		await expect( entry ).toHaveCount( 1 );
		await expect( entry.locator( 'summary' ) ).toHaveText( `Show the ${ urls } addresses` );
		await expect( entry ).toContainText( `and ${ urls - 1 } more` );
		await expect( entry.locator( 'li' ) ).toHaveCount( urls );
	} );

	test( 'Google tab: connected as the stored key to the stored property', async ( { page } ) => {
		await page.goto( SCREEN + '&tab=google' );
		const host = new URL( option( 'home' ) ).hostname;
		await expect( page.locator( '.perfindex-google-connected' ) ).toHaveText(
			`Connected as accuracy@example.iam.gserviceaccount.com to sc-domain:${ host }`
		);
		expect( option( 'perfindex_google_property' ) ).toBe( `sc-domain:${ host }` );
	} );
} );

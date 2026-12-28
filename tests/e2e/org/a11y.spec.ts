import type { Page } from '@playwright/test';
import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { setPluginStatus } from '../utils/main-flow';
import { emptyViews, filledViews, resetViews, tabUrl, TABS, type Tab } from '../utils/views';

// Org pain suite, accessibility (QUALITY §3): axe-core on each of our screens, the four tabs of Tools →
// Indexing Status, empty and filled (eight views), failing on any violation of impact serious or critical.
// Moderate and minor ones are attached to the test's report, not failed on.
//
// axe-core is injected from node_modules (the copy @wordpress/scripts brings), not through
// @axe-core/playwright: calling axe.run() ourselves is all the wrapper would do here.
//
// Only our part of the page is checked: #wpbody-content, without WordPress core's chrome around it
// (admin bar, admin menu, footer), which isn't ours to fix.
const AXE = require.resolve( 'axe-core/axe.min.js' );
const TAGS = [ 'wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa' ];
const FAIL_ON = [ 'serious', 'critical' ];

type Violation = { id: string; impact: string | null; help: string; nodes: string[] };

async function axeViolations( page: Page ): Promise< Violation[] > {
	await page.addScriptTag( { path: AXE } );
	return page.evaluate( async ( tags ) => {
		// @ts-expect-error axe is the global the injected script defines.
		const results = await window.axe.run( { include: [ [ '#wpbody-content' ] ] }, { runOnly: { type: 'tag', values: tags } } );
		return results.violations.map( ( v: { id: string; impact: string | null; help: string; nodes: { target: string[] }[] } ) => ( {
			id: v.id,
			impact: v.impact,
			help: v.help,
			nodes: v.nodes.map( ( node ) => node.target.join( ' ' ) ),
		} ) );
	}, TAGS );
}

const READY: Record< Tab, ( page: Page ) => Promise< void > > = {
	pages: async ( page ) => expect( page.locator( 'table.wp-list-table, p:has-text("No pages tracked yet")' ).first() ).toBeVisible(),
	reasons: async ( page ) => expect( page.getByRole( 'heading', { name: 'Reasons', exact: true } ) ).toBeVisible(),
	indexnow: async ( page ) => expect( page.locator( '.perfindex-switch' ) ).toBeEnabled(),
	google: async ( page ) => expect( page.locator( '.perfindex-google-steps, .perfindex-google-connected' ).first() ).toBeVisible(),
};

test.describe( 'Org pain suite: accessibility', () => {
	test.describe.configure( { timeout: 120_000 } );

	test.beforeAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
	} );

	test.afterAll( () => resetViews() );

	for ( const [ state, seed ] of [ [ 'empty', emptyViews ], [ 'filled', filledViews ] ] as const ) {
		for ( const tab of TABS ) {
			test( `the ${ tab } tab, ${ state }`, async ( { page } ) => {
				seed();
				await page.goto( tabUrl( tab ) );
				await READY[ tab ]( page );
				const violations = await axeViolations( page );
				await test.info().attach( `axe-${ tab }-${ state }`, { body: JSON.stringify( violations, null, '\t' ), contentType: 'application/json' } );
				const blocking = violations.filter( ( v ) => FAIL_ON.includes( v.impact ?? '' ) );
				expect( blocking, `serious or critical axe violations on the ${ tab } tab, ${ state }` ).toEqual( [] );
			} );
		}
	}
} );

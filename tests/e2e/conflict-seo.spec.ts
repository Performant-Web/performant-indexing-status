import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { lab, seedLab, unseedLab } from './utils/lab';
import { activatePlugin, checkNow, deactivatePlugin, deletePosts, makePost, pluginInstalled, resetChecks, rowOf } from './utils/conflict';

// SPEC §11 / F2 criterion 4: an SEO plugin's own noindex and canonical are read from the rendered page.
const SUITES = [
	{
		slug: 'wordpress-seo',
		name: 'Yoast SEO',
		post: 'conflict-yoast-noindex',
		php: 'update_post_meta( $id, "_yoast_wpseo_meta-robots-noindex", "1" );',
		expect: [ 'Noindex', 'meta' ],
	},
	{
		slug: 'seo-by-rank-math',
		name: 'Rank Math',
		post: 'conflict-rankmath-noindex',
		php: 'update_post_meta( $id, "rank_math_robots", array( "noindex" ) );',
		expect: [ 'Noindex', 'meta' ],
	},
	{
		slug: 'seo-by-rank-math',
		name: 'Rank Math canonical',
		post: 'conflict-rankmath-canonical',
		php: 'update_post_meta( $id, "rank_math_canonical_url", "https://example.com/elsewhere/" );',
		expect: [ 'Canonical points elsewhere' ],
	},
];

for ( const suite of SUITES ) {
	test.describe( `@conflict ${ suite.name }`, () => {
		test.describe.configure( { timeout: 300_000 } );

		test.beforeAll( async ( { requestUtils } ) => {
			test.skip( ! pluginInstalled( suite.slug ), `the nightly stack did not install ${ suite.name }` );
			resetChecks();
			lab( 'on' );
			await seedLab( requestUtils );
			activatePlugin( suite.slug );
			makePost( suite.post, suite.php );
		} );

		test.afterAll( () => {
			deactivatePlugin( suite.slug );
			deletePosts( [ suite.post ] );
			lab( 'off' );
			unseedLab();
		} );

		test( `${ suite.name }: the row says what the page says`, async ( { page } ) => {
			await checkNow( page );
			for ( const text of suite.expect ) {
				await expect( rowOf( page, suite.post ) ).toContainText( text );
			}
			await expect( rowOf( page, 'lab-ok' ) ).toContainText( 'Can be indexed' );
		} );
	} );
}

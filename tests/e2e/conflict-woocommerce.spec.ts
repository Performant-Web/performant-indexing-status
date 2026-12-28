import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli } from './utils/debug-log';
import { activatePlugin, checkNow, deactivatePlugin, deletePosts, makePost, pluginInstalled, resetChecks, rowOf } from './utils/conflict';

// SPEC §11 and §12's last edge case: with WooCommerce active, products are tracked like posts and the jobs run on Action Scheduler.
const SLUG = 'woocommerce';
const PRODUCTS = [ 'conflict-product-a', 'conflict-product-b' ];

test.describe( '@conflict WooCommerce', () => {
	test.describe.configure( { timeout: 300_000 } );

	test.beforeAll( () => {
		test.skip( ! pluginInstalled( SLUG ), 'the nightly stack did not install WooCommerce' );
		resetChecks();
		activatePlugin( SLUG );
		PRODUCTS.forEach( ( slug ) => makePost( slug, '', 'product' ) );
	} );

	test.afterAll( () => {
		deletePosts( PRODUCTS, 'product' );
		deactivatePlugin( SLUG );
	} );

	test( 'one row per published product, and the jobs ran on Action Scheduler', async ( { page } ) => {
		await checkNow( page );
		for ( const slug of PRODUCTS ) {
			await expect( rowOf( page, slug ) ).toHaveCount( 1 );
		}
		const done = testsCli(
			`wp eval 'echo function_exists( "as_get_scheduled_actions" ) ? count( as_get_scheduled_actions( array( "hook" => "perfindex_job", "group" => "perfindex", "status" => ActionScheduler_Store::STATUS_COMPLETE ), "ids" ) ) : -1;'`
		).trim();
		expect( Number( done ) ).toBeGreaterThan( 0 );
	} );
} );

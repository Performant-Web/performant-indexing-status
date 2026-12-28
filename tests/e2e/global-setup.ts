import { request, type FullConfig } from '@playwright/test';
import { RequestUtils } from '@wordpress/e2e-test-utils-playwright';
import { testsCli } from './utils/debug-log';

// Log in once as the administrator (wp-stack's account in CI, see playwright.config.ts;
// admin / password in plain wp-env) and save the session for every test.
export default async function globalSetup( config: FullConfig ) {
	// PHPUnit reinstalls the tests site's database, which leaves our plugin inactive (wp-stack runs
	// PHPUnit, then these specs, on the same site). Activate it again; a no-op when it is active.
	testsCli( 'wp plugin is-active performant-indexing-status || wp plugin activate performant-indexing-status' );
	const { storageState, baseURL } = config.projects[ 0 ].use;
	const requestContext = await request.newContext( { baseURL } );
	const requestUtils = new RequestUtils( requestContext, {
		storageStatePath: typeof storageState === 'string' ? storageState : undefined,
	} );
	await requestUtils.setupRest();
	await requestContext.dispose();
}

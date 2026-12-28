import { expect, type Page } from '@playwright/test';
import { testsCli } from './debug-log';

// Helpers for the conflict specs (SPEC §11, QUALITY §6): another plugin is active beside ours, and our
// main flow still gives the same answers. bin/check --full installs the plugins (install_conflict_plugins);
// a spec skips only when its plugin is missing, which is an environment choice, so the nightly must run it.
export const SCREEN = '/wp-admin/tools.php?page=performant-indexing-status';

export function pluginInstalled( slug: string ): boolean {
	return testsCli( `wp plugin is-installed ${ slug } && echo yes || echo no` ).trim() === 'yes';
}

export function activatePlugin( slug: string ): void {
	testsCli( `wp plugin activate ${ slug } >/dev/null 2>&1; true` );
}

export function deactivatePlugin( slug: string ): void {
	testsCli( `wp plugin deactivate ${ slug } >/dev/null 2>&1; true` );
}

/** Forget earlier checks, so the table holds only what this spec's Check now finds. */
export function resetChecks(): void {
	testsCli( 'wp option delete perfindex_state; wp db query "DELETE FROM $(wp db prefix)perfindex_urls" 2>/dev/null; true' );
}

/** A published post (or other type) with this slug; `php` runs with `$id` set, for the other plugin's meta. */
export function makePost( slug: string, php = '', type = 'post' ): void {
	testsCli(
		`wp post list --post_type=${ type } --name=${ slug } --post_status=any --format=ids | xargs -r wp post delete --force >/dev/null; ` +
			`id=$(wp post create --porcelain --post_type=${ type } --post_status=publish --post_title=${ slug } --post_name=${ slug }); ` +
			( php ? `ID=$id wp eval '$id = (int) getenv( "ID" ); ${ php }'` : 'true' )
	);
}

export function deletePosts( slugs: string[], type = 'post' ): void {
	for ( const slug of slugs ) {
		testsCli( `wp post list --post_type=${ type } --name=${ slug } --post_status=any --format=ids | xargs -r wp post delete --force >/dev/null; true` );
	}
}

/** Press Check now and wait for the result. */
export async function checkNow( page: Page ): Promise< void > {
	await page.goto( SCREEN );
	await page.getByRole( 'button', { name: 'Check now' } ).click();
	await expect( page.locator( '.perfindex-header.notice-success' ) ).toContainText( 'Last check', { timeout: 240_000 } );
}

export const rowOf = ( page: Page, slug: string ) => page.locator( 'tbody tr', { hasText: `/${ slug }/` } ).first();

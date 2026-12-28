import { testsCli } from './debug-log';

// The eight views of Tools → Indexing Status the org specs (a11y, org-admin-visual) look at: each of the four
// tabs, empty and filled. Seeded through WP-CLI and the options, so no request leaves the site.
export const SCREEN = '/wp-admin/tools.php?page=performant-indexing-status';
export const TABS = [ 'pages', 'reasons', 'indexnow', 'google' ] as const;
export type Tab = ( typeof TABS )[ number ];

const SEED = 'wp-content/plugins/performant-indexing-status/tests/fixtures/urls/seed.php';
const DB = '$(wp db prefix)';
const OPTIONS = 'perfindex_state perfindex_indexnow_key perfindex_google_key perfindex_google_property';

export function tabUrl( tab: Tab ): string {
	return 'pages' === tab ? SCREEN : `${ SCREEN }&tab=${ tab }`;
}

/** Nothing tracked, no pings, IndexNow off, no Google key: the empty states (F2, F5, no key). */
export function emptyViews(): void {
	testsCli(
		`wp option delete ${ OPTIONS }; wp option update perfindex_indexnow_on 0; wp db query "TRUNCATE TABLE ${ DB }perfindex_urls" 2>/dev/null; wp db query "TRUNCATE TABLE ${ DB }perfindex_log" 2>/dev/null; true`
	);
}

/** 50 tracked pages, IndexNow on with one ping entry, and a connected Google key (the lab's address, no secret). */
export function filledViews(): void {
	emptyViews();
	const key = JSON.stringify( { client_email: 'lab@lab-project.iam.gserviceaccount.com', private_key: 'not-a-real-key' } );
	testsCli(
		[
			`wp eval-file ${ SEED } 50`,
			'wp option update perfindex_indexnow_on 1',
			'wp option update perfindex_indexnow_key 0123456789abcdef0123456789abcdef',
			`wp option update perfindex_google_key '${ key }' --autoload=no`,
			'wp option update perfindex_google_property sc-domain:example.com --autoload=no',
			`wp eval '\\Performant\\IndexingStatus\\Core\\Events::record( "indexnow", "ok", "Sent 2 pages", array( "count" => 2, "first_url" => home_url( "/a/" ), "urls" => array( home_url( "/a/" ), home_url( "/b/" ) ) ), 200 );'`,
			'true',
		].join( ' && ' )
	);
}

/** Put the site back: the same as the empty views. */
export const resetViews = emptyViews;

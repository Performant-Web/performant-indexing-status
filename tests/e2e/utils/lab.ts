import { generateKeyPairSync } from 'crypto';
import { testsCli } from './debug-log';

// The indexing lab (SPEC §12, tests/e2e/fixtures/indexing-lab.php): a dev-only mu-plugin that answers
// lab pages and /robots.txt, so the local check has every case to meet without a network.
const PLUGINS = 'wp-content/plugins/performant-indexing-status';
const FIXTURES = `${ PLUGINS }/tests/e2e/fixtures`;

export const LAB_CASES = [
	'ok',
	'auth-401',
	'auth-407',
	'redirect-301',
	'redirect-302',
	'redirect-303',
	'redirect-307',
	'redirect-308',
	'error-404',
	'error-500',
	'error-410',
	'noindex-meta',
	'noindex-googlebot',
	'noindex-none',
	'noindex-upper',
	'noindex-two-tags',
	'noindex-header',
	'noindex-header-googlebot',
	'noindex-header-otherbot',
	'noindex-both',
	'canonical-elsewhere',
	'canonical-case',
	'big',
];

export type RobotsMode = 'rules' | '404' | '403' | '500' | 'redirect-same' | 'redirect-other';

/** `on` copies the lab into the tests site's mu-plugins; `off` removes it and resets its options. */
export function lab( action: 'on' | 'off' ): void {
	testsCli(
		action === 'on'
			? `mkdir -p wp-content/mu-plugins && cp ${ FIXTURES }/indexing-lab.php wp-content/mu-plugins/perfindex-lab.php && cp ${ FIXTURES }/indexing-lab-google.php wp-content/mu-plugins/perfindex-lab-google.php && rm -rf wp-content/mu-plugins/perfindex-lab-google && cp -r ${ FIXTURES }/google wp-content/mu-plugins/perfindex-lab-google && { wp option delete perfindex_lab_robots perfindex_lab_robots_googlebot >/dev/null 2>&1; true; }`
			: 'rm -rf wp-content/mu-plugins/perfindex-lab.php wp-content/mu-plugins/perfindex-lab-google.php wp-content/mu-plugins/perfindex-lab-google; wp option delete perfindex_lab_robots perfindex_lab_robots_googlebot perfindex_lab_indexnow perfindex_lab_indexnow_count perfindex_lab_indexnow_seen perfindex_lab_google_token perfindex_lab_google_token_count perfindex_lab_google_sites perfindex_lab_google_inspect perfindex_lab_google_inspect_count perfindex_lab_google_seen >/dev/null 2>&1; true'
	);
}

export function labRobots( mode: RobotsMode, googlebotGroup = false ): void {
	testsCli( `wp option update perfindex_lab_robots ${ mode } && wp option update perfindex_lab_robots_googlebot ${ googlebotGroup ? 1 : 0 }` );
}

export type IndexNowMode = '200' | '202' | '400' | '403' | '422' | '429-then-200' | '500' | 'timeout';

/** One POST the lab answered for api.indexnow.org: when, and the decoded JSON body. */
export type IndexNowSeen = {
	time: number;
	body: { host: string; key: string; keyLocation: string; urlList: string[] };
};

/** Set how api.indexnow.org answers, and restart the 429-then-200 counter. */
export function labIndexNow( mode: IndexNowMode ): void {
	testsCli( `wp option update perfindex_lab_indexnow ${ mode } && wp option delete perfindex_lab_indexnow_count >/dev/null 2>&1; true` );
}

/** What the lab recorded: every POST it answered, oldest first (the last 50). */
export async function labIndexNowSeen(): Promise< IndexNowSeen[] > {
	const json = testsCli( 'wp option get perfindex_lab_indexnow_seen --format=json 2>/dev/null || echo "[]"' );
	return JSON.parse( json.trim() || '[]' );
}

export type GoogleTokenMode = 'issued' | 'refused' | 'timeout';
export type GoogleSitesMode = 'domain' | 'prefix' | 'two-prefixes' | 'none' | 'api-disabled' | '401' | 'timeout';
export type GoogleInspectMode = 'pass' | '400' | '401' | '401-once' | '403' | '429' | '500' | 'timeout';

/** How the lab answers Google's token endpoint, the sites list and index:inspect; omitted modes keep their value. */
export type GoogleModes = { token?: GoogleTokenMode; sites?: GoogleSitesMode; inspect?: GoogleInspectMode };

/** One request the lab answered for a Google host: when, the method and URL, and the decoded body (form fields for the token). */
export type GoogleSeen = {
	time: number;
	method: string;
	url: string;
	body: Record< string, unknown >;
};

/** Set the Google modes and restart the token and inspect counters, so `401-once` and `lab-token-1` start again. */
export function labGoogle( modes: GoogleModes ): void {
	const sets = [
		modes.token ? `wp option update perfindex_lab_google_token ${ modes.token }` : '',
		modes.sites ? `wp option update perfindex_lab_google_sites ${ modes.sites }` : '',
		modes.inspect ? `wp option update perfindex_lab_google_inspect ${ modes.inspect }` : '',
	].filter( Boolean );
	testsCli( [ ...sets, 'wp option delete perfindex_lab_google_token_count perfindex_lab_google_inspect_count >/dev/null 2>&1; true' ].join( ' && ' ) );
}

/** What the lab recorded for Google: every request it answered, oldest first (the last 50). */
export function labGoogleSeen(): GoogleSeen[] {
	const json = testsCli( 'wp option get perfindex_lab_google_seen --format=json 2>/dev/null || echo "[]"' );
	return JSON.parse( json.trim() || '[]' );
}

/**
 * A service-account JSON for the lab's sites and token calls. The key pair is made at run time, so no private
 * key is committed (gitleaks, RISK.md); the lab never checks the signature.
 */
export function labGoogleKey(): string {
	const { privateKey } = generateKeyPairSync( 'rsa', {
		modulusLength: 2048,
		publicKeyEncoding: { type: 'spki', format: 'pem' },
		privateKeyEncoding: { type: 'pkcs8', format: 'pem' },
	} );
	return JSON.stringify( {
		type: 'service_account',
		client_email: 'lab@lab-project.iam.gserviceaccount.com',
		private_key: privateKey,
		token_uri: 'https://oauth2.googleapis.com/token',
	} );
}

/** The extra posts the lab seeds: slug → case. */
const EXTRA: Record< string, string > = {
	'lab-blocked': 'ok',
	'lab-blocked-noindex': 'noindex-meta',
	'lab-blocked-redirect': 'redirect-301',
};

/**
 * Set pretty permalinks (so robots.txt paths match) and create one published post per case
 * (slug `lab-<case>`) and per extra, each with its `_perfindex_lab` meta. Returns case (or extra
 * slug) → permalink. Posts are made through WP-CLI, so `requestUtils` is only kept for the
 * signature the specs share.
 */
export async function seedLab( _requestUtils?: unknown ): Promise< Record< string, string > > {
	testsCli( `wp rewrite structure '/%postname%/' --hard && wp rewrite flush --hard` );
	const posts: [ string, string, string ][] = [
		...LAB_CASES.map( ( key ): [ string, string, string ] => [ key, `lab-${ key }`, key ] ),
		...Object.entries( EXTRA ).map( ( [ slug, key ] ): [ string, string, string ] => [ slug, slug, key ] ),
	];
	const links: Record< string, string > = {};
	for ( const [ name, slug, key ] of posts ) {
		const out = testsCli(
			`wp post list --name=${ slug } --post_status=any --format=ids | xargs -r wp post delete --force >/dev/null; ` +
				`id=$(wp post create --porcelain --post_status=publish --post_title=${ slug } --post_name=${ slug }); ` +
				`wp post meta update $id _perfindex_lab ${ key } >/dev/null; wp eval "echo get_permalink( $id );"`
		);
		links[ name ] = out.trim().split( '\n' ).pop() ?? '';
	}
	return links;
}

/** Delete the posts `seedLab` made (every post with the `_perfindex_lab` meta). */
export function unseedLab(): void {
	testsCli( `wp post list --post_type=post --post_status=any --meta_key=_perfindex_lab --format=ids | xargs -r wp post delete --force >/dev/null; true` );
}

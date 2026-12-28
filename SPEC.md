# SPEC: Performant Indexing Status

<!-- This file moves to a public repo. Facts about other plugins only: nothing about the companies behind them, and nothing about our plans. -->

| Field | Value |
| --- | --- |
| Slug | `performant-indexing-status` (free on WordPress.org when checked 2026-12-06; recheck before submission) |
| Status | draft |
| Category | search-growth |
| Last updated | 2026-12-19 |
| Minimum versions | WordPress 6.8, PHP 8.0 (factory `research/PRODUCTION_PROFILE.md`). The Google part also needs PHP's `openssl` extension; without it everything else works and the Google tab says why |
| Research | factory `research/performant-indexing-status.md` (figures of 2026-12-06), rechecked in §4 and §16 |
| Taste and defaults | factory [`design-guidance.md`](https://github.com/Performant-Web/factory/blob/main/design-guidance.md) |
| Prefix | `perfindex_` (options, hooks, table); REST `performant-indexing/v1`; namespace `Performant\IndexingStatus`; CLI `wp performant-indexing` |

## 1. One-liner

See which pages search engines can index, which ones Google has indexed, and why the rest aren't. IndexNow included. No account.

(128 characters.)

## 2. The problem and who has it

A site owner publishes pages and has no idea whether they are in Google. Search Console knows, one URL at a time, in another tab, in words that don't say what to change in WordPress. The plugins that promise "instant indexing" answer a different question: they report that a URL was *submitted*, which is not the same as *indexed*, and some submit pages the owner marked noindex.

| User | Job they hire it for | How they'll judge it |
| --- | --- | --- |
| Site owner or editor | "Is my new page in Google, and if not, what do I change?" | A plain status per page, the cause, and the fix in WordPress terms |
| SEO consultant or agency | Find every page that can't be indexed after a migration or a plugin change | One list, grouped by reason, exportable from the command line |
| Developer | Tell Bing and the other IndexNow engines about changes without babysitting it | Every ping logged with its response; nothing sent for pages that shouldn't be |

## 3. Evidence: the pains we fix

From 38 one- and two-star reviews of the category's top plugins, keyword-tagged, 18% from the last 24 months (factory research, 2026-12-06), and the plugin pages read on the dates in §16.

| # | Pain (their words) | Source links | Our answer |
| --- | --- | --- | --- |
| P1 | "doesn't work"; "This plugin does not work properly." (47% of low-star reviews are crash or "does nothing" reports) | [review](https://wordpress.org/support/topic/doesnt-work-3265/), [review](https://wordpress.org/support/topic/simple-index-plugin-working-perfectly/) | Nothing fails silently (STANDARDS N10): every ping and every check records its result, and a failure shows its cause and fix on our screen (F4, F6) |
| P2 | Noindex pages get submitted anyway (a one-star review of August 2025 on the IndexNow Plugin's page says so, against that plugin's own description) | [plugin page, reviews](https://wordpress.org/plugins/indexnow/) | Must never 3: a URL is pinged only if the local check of the rendered page says it can be indexed |
| P3 | "Not Compatible with WP Multisite" | [review](https://wordpress.org/support/topic/not-compatible-with-wp-multisite/) | Multisite from v0.1: each site has its own key, table and connection (§11) |
| P4 | "Don't use composer packages or namespace them" (a bundled Google library clashing with another plugin's copy) | [review](https://wordpress.org/support/topic/dont-use-composer-packages-or-namespace-them/) | No bundled Google library. Requests go through WordPress's HTTP API and the token is signed with PHP's `openssl` (§9) |
| P5 | "Mostly features in paid" | [review](https://wordpress.org/support/topic/mostly-features-in-paid/) | Index status and the reason for each page are free (§7); the nearest plugin that shows index status sells it (§4) |
| P6 | A "submitted" tick taken for "indexed"; Google's Indexing API used on ordinary pages although Google allows it only for job postings and livestreams | [Indexing API](https://developers.google.com/search/apis/indexing-api/v3/quickstart), [Instant Indexing for Google](https://wordpress.org/plugins/fast-indexing-api/) (its own page says Google recommends the API only for those two kinds of site, and to "proceed with caution") | Must never 1 and 2: we never use that API and never say a ping indexes anything. "Sent" and "Indexed" are different columns |

## 4. Competitors and our angle

| Plugin | Active installs | Last updated | Rating | Does well | Falls short |
| --- | --- | --- | --- | --- | --- |
| [IndexNow Plugin](https://wordpress.org/plugins/indexnow/) | 100,000+ | 2026-06-26 ("6 months ago" on 2026-12-19) | 3.2/5 (46: 23 five-star, 2 four, 0 three, 3 two, 18 one; 46% are 1–2★) | Zero-setup IndexNow, key hosted by the plugin, a log of recent submissions | IndexNow only: says nothing about Google or about why a page isn't indexed. Requires PHP 5.6.20 and WordPress 5.3; deactivating deletes the key and the log |
| [Instant Indexing for Google](https://wordpress.org/plugins/fast-indexing-api/) | 100,000+ on the page copy of 2026-12-16; 200,000+ in the API on 2026-12-06 | 2025-11-21; tested up to WordPress 6.6.12, with wordpress.org's warning that it hasn't been tested with the latest 3 major releases | 3.6/5 (36: 20, 3, 1, 1, 11; 33% are 1–2★) | Free; bulk submit of up to 100 URLs | Built on Google's Indexing API, which Google limits to job postings and livestreams; needs a Google Cloud key; reports what was sent, not what is indexed |
| [CrawlWP SEO](https://wordpress.org/plugins/mihdan-index-now/) | 20,000+ | 2026-10-12 ("2 months ago" on 2026-12-14) | 4.7/5 (62: 55, 1, 4, 0, 2; 3% are 1–2★) | Well liked; IndexNow, a submission log, and index status with a 30-day history | Now a complete SEO suite, so it overlaps the SEO plugin a site already has; index status and Search Console data are in the paid version (from $59 a year on its page) |

**Our angle in one sentence:** the honest answer to "is this page indexed, and if not, why", inside WordPress, with IndexNow that never pings a page it shouldn't, and nothing held back for payment that a small site needs.

**Parity with the closest competitor's free version.** Read from the wordpress.org pages on the dates in §16 (descriptions only; no plugin was installed). The closest free plugin is the IndexNow Plugin; the indexing rows of the other two are added below it.

| Their free version | Ours | Where |
| --- | --- | --- |
| Submits new, updated and deleted pages to IndexNow in the background | v0.1, once the owner switches it on | F4 |
| No registration with each search engine | v0.1 | F4 |
| Generates the IndexNow key and serves it from the site | v0.1 | F3 |
| One endpoint, `api.indexnow.org`, shared with all participating engines | v0.1 | F4 |
| Skips noindex pages: meta robots in the rendered HTML, `X-Robots-Tag`, and WordPress's search-visibility setting | v0.1, and also robots.txt, canonical, redirect, password and error pages | F2, Must never 3 |
| Switch automatic submission on or off | v0.1 | F4 |
| Exclude URL paths with wildcard patterns | v0.1: a box of path patterns on the screen, and the `perfindex_skip_url` filter | F9, §9 |
| Submit one URL by hand | v0.1 (row action, bulk action, WP-CLI) | F4, F8 |
| Recent submissions with success or failure | v0.1 | F5 |
| Retries failed submissions | v0.1: three automatic retries for a busy or failing server, then a Retry button | F4 |
| Download recent submissions | v0.1: the rows with their IndexNow state from WP-CLI (`--format=csv`), and a "Download log (CSV)" button on the IndexNow tab | F8, F10 |
| IndexNow insights in Bing Webmaster Tools | not doing: that is Bing's own screen, and nothing in the plugin is needed for it | — |
| *Instant Indexing for Google:* submit to Google's Indexing API, remove requests, "current post status" from that API | not doing | Must never 2 |
| *Instant Indexing for Google:* bulk submit up to 100 URLs | v0.1 for IndexNow: bulk action on ticked rows | F4 |
| *CrawlWP SEO:* direct Bing and Yandex submission APIs | not doing: both engines take IndexNow, and each API needs its own account | — |
| *CrawlWP SEO:* one-click link to Google's URL Inspection tool | v0.1: "Open in Search Console" on each checked row | F6 |
| *CrawlWP SEO (paid):* Google index status per page | v0.1, free, for the 200 most recently changed URLs per check and any single URL | F6 |
| Exclude URL paths with wildcard patterns, from the screen | **In v0.1** (shipped in 0.1.0): a box of path patterns with `*` and `$`, on the screen | F9 |
| Download recent submissions, as a button on the screen | **In v0.1** (shipped in 0.1.0): "Download log (CSV)" on the IndexNow tab | F10 |

## 5. Search keywords

| Field | Value |
| --- | --- |
| Head keyword phrase (in the name) | Indexing Status |
| Tags (up to 5) | indexnow, google index, search console, noindex, seo |
| Other phrases for the readme | crawled currently not indexed; discovered currently not indexed; why is my page not indexed; check if page is indexed by google; indexnow wordpress |

How these were chosen: the two largest plugins in the category are named for "indexing" and "IndexNow"; the reason strings are the exact words Search Console shows, which people paste into search (design-guidance 15). Volumes were not measured (METHOD.md, known limits); "search console" and "indexnow" name products we work with (NAMING rule 4).

## 6. Must never

On top of STANDARDS §1. Checked against §4: none leaves the product worse than the category's free norm; rule 2 removes a feature one competitor has, on Google's own terms.

1. **Say or imply that it gets a page indexed, or indexed faster.** No "instant indexing" wording anywhere. A ping's result reads "Sent to IndexNow" with the response; only Google's own answer puts "Indexed" on a row. A test greps the plugin's strings and readme for "instant".
2. **Call Google's Indexing API.** Google allows it only for pages with `JobPosting` or livestream (`BroadcastEvent`) markup. No code path requests `indexing.googleapis.com` (outbound-request test).
3. **Ping a URL that should not be indexed.** A URL is sent to IndexNow only when its latest local check (F2), made after the change that triggers the ping, says "Can be indexed". Any of the seven other local statuses, or not checked yet: not sent, and the row says why. Private posts, drafts and non-public post types are never tracked, so never sent. The one exception: a deleted or unpublished URL that was sent before is pinged once so engines can drop it (the protocol's purpose).
4. **Contact anything before the owner asks.** No request is made, even to the site itself, until the owner presses Check now, switches IndexNow on, or saves a Google key. Activation makes none. The only hosts ever contacted are the site itself, `api.indexnow.org`, `oauth2.googleapis.com`, `searchconsole.googleapis.com` and `www.googleapis.com` (outbound-request test, STANDARDS N4).
5. **Send the Google key anywhere but Google, or show it.** The private key is used only to sign the token request to `https://oauth2.googleapis.com/token`, a fixed address: the `token_uri` inside an uploaded key file is checked, never followed. The key is never printed, exported, logged or put in Copy diagnostics; the screen shows only the service account's address.
6. **Do unbounded work** (STANDARDS N8). Checks and pings run only in the job runner, in time-limited batches. Saving a post only queues its URL. The table and the log have row caps (§9).
7. **Hide a result it can't explain.** A reason from Google that the plugin doesn't know is shown word for word under "Other reason", never dropped or counted as indexed.

## 7. Scope

| Capability | In v0.1 |
| --- | --- |
| Local check: can each public URL be indexed, and if not, what on the site stops it | every tracked URL, when the owner presses Check now, and each URL again after its post or term is saved |
| IndexNow: key, automatic pings, manual and bulk pings, log, retries | all |
| Google index status with the reason, cause and fix | the 200 most recently changed public URLs per check, plus any single URL on demand; checks started by the owner |
| Reasons grouped with counts | yes |
| WP-CLI, Copy diagnostics, Site Health info | yes |

The plugin does the whole job for one site by hand: every page's local status, IndexNow, and Google's verdict on what changed lately. All of it is free: no account, no card, nothing sent to us.

**Not doing (v1), and why:**
- **Sign in with Google (one-click connect).** v0.1 connects with the owner's own Google service-account key, so the plugin talks to Google directly and no service of ours sits in between.
- **Search performance data** (clicks, impressions, position): another product (content decay, title testing).
- **Sitemaps:** core and SEO plugins make them. v0.1 does not read or write sitemaps.
- **Bing or Yandex index status:** each needs its own account and API; add from support requests.
- **Requesting indexing in Google:** Google offers no API for ordinary pages (Must never 2). The row links to Search Console, where the owner can press Request indexing.
- **Checking URLs that aren't posts, terms or monthly archives** (author archives, search pages): later. v0.1 covers the home page, published posts of public post types, public taxonomy term archives, and monthly archives of posts (the last one shipped in 0.1.0 from the v0.2 list below).

**Shipped in 0.1.0, planned as v0.2** (from the **later** lines above; everything in it is free, needs no outside connection and stores no personal data):

| Capability | In v0.2 |
| --- | --- |
| Pages left out by path patterns, set on the screen (F9) | one box, up to 100 patterns, applied by the inventory and by the hooks |
| The IndexNow log as a file (F10) | CSV download, one line per URL sent |
| Date archives (F11) | monthly archives of posts, checked like any tracked URL |

**Not doing in v0.2, and why:** *Author archives*: the address carries a user's name, which would be new personal data in our table. *Search result pages*: the address depends on what a visitor typed, so there is no bounded list (Must never 6). *Yearly and daily date archives* and *post type archives*: not asked for; see §15.5.

## 8. User flows and acceptance criteria

Each flow says where its code lives (namespace `Performant\IndexingStatus`, under `src/`), its empty and error states, and what it leaves out. Capability for every screen, route and action: `manage_options` (filter `perfindex_capability`). v0.1 is done when every box is ticked.

**Build order.** Milestone 1: `Lifecycle`, the table, the indexing lab (§12), F1, F2 (with the drain and its check step, described in F4) and the Pages tab of F8. Milestone 2: F3, F4 (the drain's ping step), F5. Milestone 3: F7, F6 and the Reasons tab. Milestone 4: WP-CLI, Copy diagnostics, the multisite suite. Open questions 1 and 2 touch milestone 3 only.

**Words used below.** A *tracked URL* is a row of the table that isn't marked gone. Gone rows are left out everywhere (the Pages tab, every count, the status header, `list`, the checks, the cap) except for their removal ping and its log entry. *A check run* is a Check now or `wp performant-indexing check`; the drain's batches are not runs. *The drain* is the recurring background job of F4. *The status header* is the coloured line above the tabs (F8).

**F1 Inventory.** Code: `Urls`, `Jobs\InventoryJob`. The table `{prefix}perfindex_urls` holds one row per public URL:
- the home page (`object_type` `home`; with a static front page, `object_id` is that page and the page gets no second row);
- every published post of a viewable post type (`is_post_type_viewable()`: posts, pages and public custom types), attachments excluded (`post`; the page set as the posts page is an ordinary row);
- every public taxonomy term archive with at least one published post (`term`).

A URL for which the filter `perfindex_skip_url` returns true is not tracked at all. `modified` is the post's `post_modified_gmt`; for a term, the time it was last edited as seen by our hook, otherwise the time of the inventory that added it; for the home row, the time it was last queued or reconciled. The home row is created on activation.

From activation, hooks keep the rows current without any HTTP request: `transition_post_status` and `deleted_post` add a row, update `modified`, or mark it gone; a save whose permalink differs from the row's URL marks the old row gone and adds a new one; `edited_term` updates a term row's `modified` and `delete_term` marks it gone. Whoever marks a row gone (a hook or the inventory) also queues it for its removal ping when it was sent before and IndexNow is on. If a URL comes back while its row is still gone (an untrash, a slug changed back, another post taking the slug), the row is reused: gone is cleared, the object fields are updated, and it is treated as an ordinary change. A term's row is added or removed only by the inventory, as are changes to the permalink structure. A post that has a password always gets the local status `password` from the hook; when the password is removed the status becomes `new`. Every Check now first runs `InventoryJob`, which reconciles the whole table in batches of 500 (rows missing, rows for content that is no longer public, terms that became empty or non-empty, permalinks that changed) and then deletes gone rows that are finished: at once when the URL was never sent to IndexNow or IndexNow is off, otherwise after its removal ping's last try, whatever the result (F4). **The rank**, used for the cap, for the Google 200 (F6) and as the Pages tab's default order: the home row first, then posts by `modified`, newest first, then terms by `modified`; ties break on `id`, highest first. The cap keeps the top 20,000 by the rank. A hook that would add a row counts the rows first and adds nothing when the table is at the cap; the inventory and the drain trim to the cap by rank, and the inventory stores the real total. Out of scope: date, author and search archives, paginated URLs, feeds.
- [ ] Given 3 published posts, 1 draft, 1 private page and 1 password-protected page, when the inventory finishes, then the table has rows for the home page, the 3 posts, the one category archive they are in, and the password-protected page (local status `password`), and none for the draft or the private page.
- [ ] Given 25 published posts in the one default category and `perfindex_max_urls` filtered to 20, when the inventory finishes, then 20 rows exist (the home row and the 19 newest posts), and the status header is amber: "20 of 27 URLs are tracked" (the home page, 25 posts, one category archive), with the fix (raise the cap with the `perfindex_max_urls` filter).
- [ ] Given no Check now has ever run, when a post is published, then its row exists with local status `new` and no HTTP request was made.
- [ ] Given a published post that was never sent to IndexNow, when it is trashed, then its row is marked gone at once and is deleted by the next inventory or drain.
- [ ] Given a published post whose slug is changed, then the row with the old URL is gone and a row with the new URL exists, with no HTTP request made in the save.
- [ ] Given a static front page, then exactly one row has that page's URL, with `object_type` `home`.

**F2 Local check ("Can this be indexed?").** Code: `LocalCheck\Fetcher`, `LocalCheck\Analyzer`, `RobotsTxt`, `Jobs\LocalCheckJob`. A `password` row counts as checked without a request (`local_checked` is set and `recheck` cleared). For every other row, the site requests its own URL as a logged-out visitor with `wp_safe_remote_get` (no cookies, `redirection` 0, 10-second timeout, the first 512 KB of the body, user agent `PerformantIndexingStatus/<version>`), one request a second at most, and reads: the status code; the `X-Robots-Tag` header; `<meta name="robots">` and `<meta name="googlebot">`; `<link rel="canonical">`; and robots.txt (fetched from the site and cached for 10 minutes in a transient; parsed by RFC 9309: the `googlebot` group if present, otherwise `*`; longest match wins; `*` and `$` supported; redirects on the same host are followed, 5 at most; any 4xx for robots.txt means everything is allowed; a 5xx, a redirect to another host or a failed fetch makes every row `failed`). The fetcher does not go through CORE C7, which would write one log entry per page; a check run writes one summary entry to the event log, and one entry for each row that could not be checked. A drain batch writes only the per-row entries, and changes neither the "Last check" date nor the status header.

A row is checked when the owner presses Check now. A save of its post or term sets the row's `recheck` flag, **if** a Check now has run before or IndexNow is on, and the drain (F4) then checks flagged rows; otherwise a save changes nothing but `modified`. A check clears the flag. The first matching line of this table, top to bottom, is the row's status:

| # | `local_status` | Shown as | When | `local_detail` | Fix shown |
| --- | --- | --- | --- | --- | --- |
| 1 | `password` | Password protected | the post has a password (known without a request; none is made) | — | Remove the password to have it indexed |
| 2 | `failed` | Could not check | the request failed (timeout, DNS, TLS, connection refused), or answered 401 or 407, or robots.txt answered 5xx | the error message or the code | The reason in plain words, and "Site Health → Status → loopback requests"; for 401: "the host asks for a password before WordPress loads" |
| 3 | `redirect` | Redirects | 301, 302, 303, 307 or 308 | the target URL | Link to the target instead |
| 4 | `error` | Error | any other status that isn't 200 | the code | Open the page logged out to see what visitors get |
| 5 | `robots` | Blocked by robots.txt | a Disallow rule matches | the rule's line, quoted | Edit or remove that rule |
| 6 | `noindex` | Noindex | `noindex` or `none` (any letter case) in a robots meta tag or in the header (a header directive counts when it has no user-agent prefix or the prefix `googlebot`) | `setting` when `blog_public` is 0; else `meta` or `header` (meta wins when both) | `setting`: "Settings → Reading → untick 'Discourage search engines'". `meta`: "the page's HTML carries a noindex tag: look in your SEO plugin's settings for this page or its post type". `header`: "the server sends `X-Robots-Tag: noindex`: check your SEO plugin, then your host's or CDN's header rules" |
| 7 | `canonical` | Canonical points elsewhere | the canonical URL differs after lower-casing scheme and host and ignoring one trailing slash | the canonical URL | Correct if the other URL is the one you want indexed |
| 8 | `indexable` | Can be indexed | none of the above | — | — |

A row not yet checked is `new`, shown as "Not checked". A new result replaces the earlier one, including `failed`. `local_detail` is cut to 255 characters.

- [ ] Given lab pages for each line of the table, when Check now finishes, then each row carries exactly that `local_status` and `local_detail`.
- [ ] Given a lab page that is both noindex and disallowed by robots.txt, then its status is `robots`; given one that redirects and is disallowed, `redirect`.
- [ ] Given `blog_public` is 0, when the check runs, then every row that answers 200, isn't disallowed and carries the noindex tag WordPress prints for that setting is `noindex` with detail `setting`, and the status header is red: "WordPress is asking search engines not to index this site", with the fix.
- [ ] Given Yoast SEO is active and a post is set to noindex there, then the row is `noindex` with detail `meta`.
- [ ] Given robots.txt with `Disallow: /private/` and `Allow: /private/open/`, then `/private/a/` is `robots` with detail `Disallow: /private/`, and `/private/open/b/` is `indexable`.
- [ ] Given the site cannot reach itself, then every checked row is `failed` with the error as detail, the status header is amber, and nothing is pinged (Must never 3).
- [ ] Empty state before the first check: "Nothing checked yet. Check now reads each public page the way a search engine would. It contacts only this site." with the button.

**F3 IndexNow key.** Code: `IndexNow\Key`. When the owner first switches IndexNow on, a 32-character lowercase hexadecimal key is generated (`random_bytes`) and stored in the autoloaded option `perfindex_indexnow_key`, so matching a request against it costs no query. While IndexNow is on, a request whose path is exactly `<home path>/<key>.txt` on the site's host is answered on `init` with the key as `text/plain`, status 200, and nothing else runs; that address is also sent as `keyLocation`. Switching IndexNow off keeps the key (the file stops being served) and the same key is used when it is switched on again. Out of scope: writing a physical file; importing another plugin's key.
- [ ] Given IndexNow is on, when `<home path>/<key>.txt` is requested logged out, then the response is 200, `text/plain`, body exactly the key.
- [ ] Given IndexNow is off, or the path differs by one character, then WordPress answers as it would without the plugin (404), and the request adds 0 queries of ours.
- [ ] Given the owner presses "New key" and confirms a dialog saying engines must verify the new key, then a new key is stored, the old path returns 404, and the next ping uses the new key.

**F4 IndexNow pings.** Code: `IndexNow\Queue`, `IndexNow\Sender`, `Jobs\PingJob`. Off until the owner switches "Tell IndexNow engines when pages change" on, on the IndexNow tab (Must never 4).

*Queueing.* While IndexNow is on, these set the row's `indexnow_state` to `queued`, `indexnow_queued` to now and `recheck` to 1 (no HTTP, nothing scheduled): a post published, updated, unpublished or deleted; a term edited or deleted; for the home row, a post of type `post` published, unpublished or deleted when the home page shows posts, or the front page itself saved. The row action and the bulk action "Send to IndexNow" on the Pages tab, the "Retry" row action on a failed row, and "Retry all failed" on the IndexNow tab queue rows the same way through `POST /urls/ping`.

*The drain.* A recurring job, every 5 minutes, exists while IndexNow is on or after the first Check now. Each run: (1) one `LocalCheckJob` batch of up to 10 rows whose `recheck` is 1, queued rows first, oldest `indexnow_queued` first; this step is skipped while a Check now is running, which checks those rows itself; (2) one `PingJob` batch; (3) trims the table to the cap and deletes finished gone rows (F1). When nothing is waiting it makes at most two indexed queries and ends. Rows that were never checked and never saved since (`new`, `recheck` 0) are left for Check now.

*Sending.* `PingJob` takes up to 100 rows that are `queued`, or `waiting` with `indexnow_next_try` in the past. For each, the first matching line applies:
1. sent less than 10 minutes ago: held for the first run after the 10 minutes end (removal pings too);
2. gone, and sent before: included (the removal ping);
3. `recheck` is 1, or the row was never checked: left for the next run;
4. `local_status` `indexable`: included;
5. any other local status: state `skipped`, shown as "Not sent: <the local status as shown>".

The included URLs go in one `POST https://api.indexnow.org/indexnow` with `host`, `key`, `keyLocation` and `urlList` (the protocol allows 10,000 URLs per request), through CORE C7 with C7's own retries set to 0 and a 10-second timeout. C7 writes the one log entry per request (F5).

| Response | `indexnow_state` and what is shown | Next |
| --- | --- | --- |
| 200 | `sent`: Sent, with the time | — |
| 202 | `sent`: Sent; the engines are still verifying the key | — |
| 403 | `failed`: the key file could not be read at `<address>` | Fix: "Open that address logged out; a security or caching plugin may be blocking `.txt` files". No automatic retry. Status header amber until the next 200 or 202 |
| 422 | `failed`: the URL doesn't belong to this host, or the key doesn't match | no automatic retry |
| 429, 5xx, timeout, connection error | `waiting`, with the code or error | retried after 10 minutes, 1 hour, 6 hours (`indexnow_attempts`, `indexnow_next_try`); after the third retry `failed` |
| anything else (400 included) | `failed`, with the code and the first 200 characters of the body | no automatic retry |

The error text or body excerpt is kept in `indexnow_detail`.

Switching IndexNow off sets every `queued` and `waiting` row to `none` and sends nothing more. With the switch off the IndexNow column reads "Off" on every row.

- [ ] Given IndexNow is off (the default), when a post is published, then no request leaves the site and the row's IndexNow column reads "Off".
- [ ] Given IndexNow is on and the lab answers 200, when a post is published and the drain runs once, then exactly one POST is made containing that URL, the row is `sent` with the time, and the save request itself made no HTTP request and at most 5 extra queries of ours.
- [ ] Given a post set to noindex, when it is updated and the drain runs, then no POST contains its URL and the row reads "Not sent: Noindex".
- [ ] Given a post saved 5 times before the next drain, then exactly one POST contains its URL in the following 15 minutes.
- [ ] Given a post sent 2 minutes ago is saved again, then its URL is not in the next drain's POST and is in the first drain after the 10 minutes end.
- [ ] Given a sent post is trashed, then its URL is sent once more and its row is deleted afterwards, whatever the response.
- [ ] Given the lab answers 403, then the row is `failed` with the key file's address and the fix, the status header is amber, and that row is not sent again until Retry is pressed.
- [ ] Given the lab answers 429 then 200, then the row is `waiting` and, at the first retry, `sent`; the log has both entries.
- [ ] Given the lab answers 500 four times, then the row is `failed` after the third retry and has a Retry action.
- [ ] Given queued rows, when IndexNow is switched off, then they are `none`, no POST is made, and the key file answers 404.

**F5 IndexNow log.** Code: `IndexNow\Log`, a read-only view of CORE C6. Each POST is one event-log entry, written by C7: time, number of URLs, the first URL, response code, result, milliseconds; `IndexNow\Log` adds the URL list to the entry. The plugin's whole event log (pings, check summaries, Google failures) is kept for 30 days and capped at 1,000 entries, oldest dropped first. The IndexNow tab shows the ping entries, newest first, with the entry's URLs on expand. Empty state: "No pings yet. Pages you publish or update are sent within a few minutes."
- [ ] Given 1,001 ping entries, then 1,000 remain and the oldest is gone.
- [ ] Given a failed ping, then its entry shows the code and the text and fix from the F4 table.

**F6 Google index status.** Code: `Google\Client`, `Google\Token`, `Reasons`, `Jobs\InspectJob`. Needs F7. "Check with Google" inspects the first 200 tracked URLs by the F1 rank, so the home page and the 199 most recently changed posts, with term archives only when there are fewer posts. It uses the rows that exist; before any Check now that may be the home row alone, and the screen then says to press Check now first. "Check this URL" on a row inspects that one, as a one-row job. Each inspection is one `POST https://searchconsole.googleapis.com/v1/urlInspection/index:inspect` with `inspectionUrl`, `siteUrl` and `languageCode: en-US`, at most one request a second. Like the local check, and for the same reason, calls to Google use `wp_safe_remote_*` directly (10-second timeout, no retries) and not CORE C7. Stored per row: `verdict`, `coverageState` (Google's words), the reason key, `lastCrawlTime`, `googleCanonical`, `userCanonical`, `inspectionResultLink` and the time. A token older than 55 minutes is renewed first. Google's limit is 2,000 inspections a day and 600 a minute per property, shared with every tool that inspects it. A run writes one summary entry to the event log, plus one per failed call.

| Answer | Row | Job |
| --- | --- | --- |
| 200 | result stored | continues |
| 400 | "Not checked: Google says this URL isn't part of the connected property" | continues |
| URL outside the property (decided on the site, no call) | "Not checked: Google says this URL isn't part of the connected property" | continues |
| 401 | — | the token is discarded, a new one requested and the call repeated once; a second 401 is treated as 403 |
| 403 | unchanged | stops; status header red: "The key no longer has access to this property", with the F7 fix |
| 429 | unchanged | stops; status header amber: "Google's daily limit for this property is used up (2,000 inspections a day, shared with every tool). Try again tomorrow." |
| 5xx, timeout, connection error, any other answer | unchanged | continues; after 3 in a row it stops, status header amber: "Google isn't answering. Try again later." |
| a new token is refused | unchanged | as the 403 line |
| the token address can't be reached | unchanged | as the 5xx line |

The Google column reads **Indexed** (verdict `PASS`; no reason key is stored), **Not indexed** with the reason (any other verdict), or **Not checked**. Wherever a Google reason is a filter or a group (the Pages filter, the Reasons tab, `--google` in WP-CLI), the three extra values `indexed`, `not-checked` and `not-in-property` are accepted beside the reason keys. `Reasons` maps `coverageState` to a reason key; each key has a cause, a fix, and a "Learn more" link from the single map `Reasons::GUIDES` (a key with no guide yet shows no link; a test asserts every link in the map is on `performantweb.com`). The strings and verdict values are confirmed against recorded API responses before the Reasons issue is written (§15.1). The final cause and fix copy is written with that issue; the test asserts the key for each string and that each key has a non-empty cause and fix.

| Reason key | `coverageState` (Search Console's words) | Cause and fix shown (short form) |
| --- | --- | --- |
| `crawled` | Crawled - currently not indexed | Google read the page and chose not to keep it; nothing is blocked. Improve or merge thin pages; link to it from pages that are indexed |
| `discovered` | Discovered - currently not indexed | Google knows the URL and hasn't fetched it yet. Link to it internally; wait; check the server isn't slow |
| `noindex` | Excluded by 'noindex' tag | Google saw a noindex. The local check shows where it comes from (F2) |
| `robots` | Blocked by robots.txt | Google is not allowed to fetch it. The local check quotes the rule (F2) |
| `redirect` | Page with redirect | Expected for a redirected URL; link to the target |
| `not-found` | Not found (404); Soft 404 | Restore the page, redirect it, or leave it if it was removed on purpose |
| `alternate` | Alternate page with proper canonical tag | Expected: the canonical page is the one indexed |
| `duplicate` | Duplicate without user-selected canonical; Duplicate, Google chose different canonical than user | Google chose another URL, shown beside yours |
| `refused` | Server error (5xx); Blocked due to access forbidden (403); Blocked due to unauthorized request (401) | Google was refused: check the host's firewall or bot protection |
| `unknown-url` | URL is unknown to Google | Not discovered yet: link to it, and make sure it is in the sitemap |
| `other` | anything else | Google's words verbatim (Must never 7) |

Three disagreements between the two checks are spelled out on the row, and no others: Google's reason is `noindex` and the local status is `indexable` ("Google saw noindex on <last crawl date>; the page has none now. Google will see the change at its next visit."); the same for `robots`; and Google says Indexed while the local status is `noindex` or `robots` ("Google will drop this page at its next visit.").

After Disconnect, rows that have a Google result keep showing it with its date; rows without one read "Not connected", with one link to the Google tab. The local check and IndexNow work fully without Google.

- [ ] Given a connected property and lab responses for each reason above, when Check with Google finishes, then each row has the right reason key and shows that key's cause and fix, and the Reasons tab groups them with counts.
- [ ] Given 500 tracked posts, then exactly the home row and the 199 posts first in the F1 rank are inspected, at no more than one request a second, and the screen says "Checked the 200 most recently changed pages".
- [ ] Given each line of the answer table from the lab, then the row and the job behave as that line says; after 429, rows already checked keep their results.
- [ ] Given an expired token mid-run (the lab answers 401 once), then a new token is requested and the run completes.
- [ ] Given an unknown `coverageState`, then the row's key is `other` and Google's words are shown verbatim.
- [ ] Given a row whose Google reason is `noindex` and whose local status is `indexable`, then the row shows the first disagreement line.

**F7 Connect Google.** Code: `Google\Credentials`, `Google\Token`, `Google\Property`, the Google tab of `Admin\Screen`. The tab explains, in numbered steps with the exact names of Google's screens, how to create a service account and key in the owner's own Google Cloud project, switch on the Search Console API, and add the account's address as a user of the property in Search Console. The owner then pastes or uploads the JSON key (16 KB at most). On save, in this order:
1. The file is checked: `type` is `service_account`; `client_email` and `private_key` are present; `token_uri` equals `https://oauth2.googleapis.com/token`. Otherwise it is refused with the reason, and nothing is stored or requested.
2. A token is requested (JWT, RS256, scope `https://www.googleapis.com/auth/webmasters.readonly`). If Google refuses or can't be reached, nothing is stored, and the message says which: "Google rejected this key (it may have been deleted or disabled)" or "Could not reach Google: <error>".
3. The key is stored in the option `perfindex_google_key` (autoload off) and the token cached in a transient for 55 minutes.
4. The properties are listed (`GET https://www.googleapis.com/webmasters/v3/sites`). A property matches the site when it is `sc-domain:<d>` and the home URL's host is `<d>` or ends in `.<d>`, or when it is a URL-prefix property and the home URL with a trailing slash starts with it (scheme and host compared exactly: `www` and non-`www`, `http` and `https` are different). One match: chosen. A domain property and prefix properties: the domain property is chosen (the longest domain when several match). Several prefix properties and no domain property: the owner picks from a list, and the pick must be one of the matching properties. None: "This key can't see a Search Console property for <home URL>. In Search Console → Settings → Users and permissions, add <client_email>." with a Retry button; the key is kept. A 403 here saying the API is disabled: "The Search Console API is not switched on in your Google project", with Retry; the key is kept. Any other failure of this call (a timeout, 5xx, 401): "Could not reach Google: <error>", with Retry; the key is kept. Retry repeats step 4, storing a single match the same way.

There are three states: *no key*; *key saved* (a key and no property yet); *connected* (a key and a property). Only *connected* allows a Google check. When the owner picks a property, the list is fetched from Google again and the choice must be on it. Disconnect deletes the key, the property and the token and keeps the results. Out of scope: creating the Google project for the owner; signing in with a Google account.
- [ ] Given a valid key with access to the site's property, when it is saved, then the tab shows "Connected as <client_email> to <property>" and the key appears nowhere.
- [ ] Given a file that isn't a service-account key, or whose `token_uri` is another host, then it is refused with the reason and nothing is stored or requested.
- [ ] Given the lab's token endpoint refuses the key, then nothing is stored and the first message of step 2 is shown.
- [ ] Given a home URL of `https://www.example.com` and only the prefix property `https://example.com/`, then no property matches and the "can't see" message is shown; with `sc-domain:example.com` it matches.
- [ ] Given two matching prefix properties, then the owner is asked, and the choice is stored in `perfindex_google_property`.
- [ ] Given `openssl` is missing, then the tab says so and offers no upload.
- [ ] Given Disconnect, then the options `perfindex_google_key` and `perfindex_google_property` and the token transient are gone, and a later check makes no request to Google.

**F8 Screen, WP-CLI, status.** Code: `Admin\Screen` (CORE C3), `Rest`, `Status`, `Cli`. Tools → Indexing Status, one screen:
- **Status header** (`Status`), above the tabs: the first matching line, top to bottom.

| Colour | Condition | Text | Cleared when |
| --- | --- | --- | --- |
| red | the table could not be created | "The plugin's table could not be created: <database error>" | creation succeeds (tried again on each visit to the screen) |
| red | `blog_public` is 0 | "WordPress is asking search engines not to index this site" + fix | the setting changes (read live) |
| red | Google answered 403 | "The key no longer has access to this property" + fix | a Google call succeeds, or Disconnect |
| amber | the last ping answered 403 | "IndexNow could not read the key file at <address>" + fix | a ping answers 200 or 202, or IndexNow is switched off |
| amber | the last local check run ended without one page fetched | "This site could not reach itself: <error>" + fix | a run fetches a page |
| amber | Google answered 429, or stopped answering | the F6 text | a Google call succeeds, or 24 hours pass |
| amber | the cap is reached | "<tracked> of <total> URLs are tracked" + fix | the total is within the cap |
| green | a check has run | "Last check <date>: <n> can be indexed, <m> can't" (m counts every checked row whose status isn't `indexable`; `new` rows are in neither) | — |
| grey | otherwise | the F2 empty state | — |

- **Buttons:** Check now (F1 then F2) and Check with Google (F6), each with progress (checked of total, from `GET /status`) and Cancel. One check runs at a time: starting either while one runs answers 409.
- **Pages tab:** the table, 50 rows a page: URL and title (titles read from the posts and terms on the page, within the query budget), Local, Google, IndexNow, "Checked" (the local check's time; the Google time is in the Google cell). Filters by local status, Google reason and post type or taxonomy (`object_subtype`); search matches part of the URL; in the F1 rank by default, and sortable by the local check's time. Row actions: Check this URL (Google), Send to IndexNow, Retry, Open in Search Console. Bulk action: Send to IndexNow.
- **Reasons tab:** Google reasons and local statuses grouped with counts, each linking to the filtered Pages tab.
- **IndexNow tab:** the switch, the key file's address, New key, Retry all failed, the log (F5).
- **Google tab:** F7.
- **Foot of the screen, every tab:** "Keep data when the plugin is deleted" (off), and Copy diagnostics (CORE C8), which is also in Site Health → Info: counts by local status and Google reason, IndexNow on or off and its last response code, Google connected or not (never the key or the account's address), tracked and total URLs. The log lines C8 includes carry the time, kind, code and result only, never a URL.

WP-CLI (a person at the shell counts as the owner for Must never 4):
- `wp performant-indexing check` runs the inventory and the local check to the end, driving the same job batches in the CLI process, with a progress bar. `--google` runs the Google check instead (error if not connected); `--limit=<n>` applies to `--google` only, 1 to 200, default 200.
- `wp performant-indexing list [--local=<local_status>] [--google=<reason key>] [--format=table|json|csv]`; columns: `url`, `type` (the post type or taxonomy, or `home`), `local_status`, `local_detail`, `google_reason`, `google_last_crawl`, `indexnow_state`, `indexnow_sent`.
- `wp performant-indexing ping <url>…` queues the URLs and runs the drain once; URLs still waiting afterwards (held by the 10-minute rule, or not yet checked) are named in a notice.
- `wp performant-indexing cleanup --network` removes the plugin's data from every site of a network, 100 sites at a time (§14).
- Exit codes: 0 when the command finished (`list` always, and `ping` with URLs still waiting); 1 when the run stopped on an error, a row this command touched ended with local status `failed` or IndexNow state `failed`, a Google call failed, Google is not connected, or IndexNow is off for `ping`; 2 for a wrong argument or a URL that isn't tracked.

- [ ] Given a subscriber or a logged-out request, then the screen, every REST route and every action answer 403 or 401.
- [ ] Given 20,000 rows, then the Pages tab renders within §10 and paginates at 50.
- [ ] Given each line of the status-header table, then the header shows that colour and text, and the higher line wins when two apply.
- [ ] Given `wp performant-indexing list --local=noindex --format=csv`, then the output is valid CSV with the eight columns and exactly the `noindex` rows.
- [ ] Given a running check, when Cancel is pressed, then the job stops within one batch and finished rows keep their results; a second Check now meanwhile answers 409.

## 8b. v0.2 flows and acceptance criteria

v0.2 continues §8: same capability (`manage_options`, filter `perfindex_capability`), same words, same Must never rules. **Build order for v0.2** is in ROADMAP.md. v0.2 is done when every box below is ticked; nothing in v0.1's boxes changes.

**F9 Leave pages out by pattern.** Code: `SkipPatterns` (parse, validate, match), used by `Urls` and `Jobs\InventoryJob` at the point where `perfindex_skip_url` is already asked. The screen's foot (every tab, above "Keep data when the plugin is deleted") has a closed section "Pages to leave out" with one text box. One pattern a line; a line that starts with `#` is a note; blank lines are ignored. A pattern is matched against the URL's path below the home path, starting with `/` and without the query string, case-sensitively. `*` matches any run of characters (slashes included) and `$` at the end anchors the end; any other character matches itself, and a pattern without `$` also matches everything below it (the same reading as robots.txt, F2). At most 100 patterns of 200 characters each. A URL is not tracked when a pattern matches **or** `perfindex_skip_url` returns true (the filter still works and is asked second).

*Saving* (`POST /settings` with `skip_patterns`, stored in the option `perfindex_skip_patterns`, autoload off): each line is checked before anything is stored. A line that doesn't start with `/` is refused with its number ("Line 3 must start with /"); so is a line over the limits, a 101st pattern, and any pattern that matches the home page's own path (`/`, `/*`, `/$` are examples), because that would leave nothing to track ("This pattern would leave out the home page"). One refused line stores nothing. The save makes no request and does no other work; the screen says "Saved. The next Check now applies this."

*Applying.* Hooks (F1) add no row for a matching URL. The inventory (F1) treats a row that now matches as not public: it is deleted at once, **without** a removal ping, because leaving a page out is not removing it (Must never 3's one exception is for deleted and unpublished URLs only). Rows are added back by the inventory when a pattern is removed. A row that was queued or waiting for IndexNow and is deleted leaves its log entries as they are. The Pages tab says how many rows are left out by patterns ("12 pages are left out by your patterns"; nothing is shown when 0) and the count is kept in `perfindex_state`.

States. Empty: the box is empty and shows two examples as its placeholder (`/cart/` and `/tag/*/feed/$`). Error: the refusal line above, next to the box, nothing stored. Permission: a user without the capability gets 403 from the route and sees no screen.

- [ ] Given the patterns `/cart/` and `/tag/*/feed/$`, when Check now finishes, then no row exists for `/cart/`, `/cart/checkout/` or `/tag/news/feed/`, and a row for `/tag/news/` exists.
- [ ] Given a published post whose path matches a pattern, when it is saved, then no row is added and no request is made.
- [ ] Given a tracked row that was sent to IndexNow and a new pattern that matches it, when Check now runs, then the row is deleted and no POST contains its URL.
- [ ] Given the pattern is removed and Check now runs, then the row is added back with local status `new`.
- [ ] Given `/*` or `/`, or a line `cart`, or a 101st pattern, then the save is refused with the line named and the stored patterns are unchanged.
- [ ] Given `perfindex_skip_url` returns true for a URL no pattern matches, then it is still not tracked.
- [ ] Given a subscriber, then `POST /settings` with `skip_patterns` answers 403.

**F10 Download the IndexNow log.** Code: `IndexNow\LogExport`, using `IndexNow\Log` (F5). A button "Download log (CSV)" on the IndexNow tab, next to the log. It is a link to an `admin-post.php` action with a nonce, for a user with the capability, and returns `performant-indexing-log-<site host>-<date>.csv`. One line per URL of each ping entry, newest first, with the header `time_utc,code,result,milliseconds,url,detail` (`detail` is the text and fix of the F4 table for a failed entry). It reads the entries 100 at a time and writes as it reads, so memory stays flat at the cap of 1,000 entries (Must never 6). A cell that starts with `=`, `+`, `-` or `@` gets a leading apostrophe. The file holds public URLs and response codes only; no key, no Google data.

States. Empty: with no ping entries the button is disabled and the F5 empty state is shown. Error: a missing or wrong nonce answers 403 and writes nothing; a database error ends the download with a notice on the IndexNow tab ("The log could not be read: <error>"). Permission: subscriber and logged-out requests answer 403. Out of scope: Google and check-summary entries; downloading rows (WP-CLI `list --format=csv` does that).

- [ ] Given 3 ping entries of 2, 1 and 100 URLs, then the file has the header and 103 lines, newest entry first.
- [ ] Given a failed entry (403), then each of its lines has code 403 and the key-file text and fix in `detail`.
- [ ] Given 1,000 entries of 100 URLs, then the request finishes within the limits of §10b and its peak memory does not grow with the number of entries.
- [ ] Given a detail text that starts with `=`, then its cell starts with `'=`.
- [ ] Given no entries, then the button is disabled and no request to `admin-post.php` is possible from the screen; a direct request answers a file with the header only.
- [ ] Given a subscriber, a logged-out request, or a missing nonce, then the answer is 403.

**F11 Date archives.** Code: `Urls` (a third kind of row, added only by the inventory like terms), `Jobs\InventoryJob`. The table gets rows of `object_type` `archive` for each monthly archive of posts of type `post` that has at least one published post, with `object_subtype` `month` and `object_id` year × 100 + month (December 2026 is 202612); the URL is `get_month_link()`. No schema change: the column already holds 7 characters. `modified` is the newest `post_modified_gmt` among that month's posts, read by the inventory. The rank (F1) puts archive rows after term rows, newest `modified` first, ties on `id` highest first. They count against the cap and are trimmed first when the table is over it (the lowest rank goes first, as for every row).

Hooks do not add or remove these rows; the inventory does, at every Check now: a month that gains its first post is added, a month that loses its last post is marked gone and deleted at once (never sent to IndexNow on its own, see below), and a changed permalink structure replaces the URLs, as for terms. F9 patterns and `perfindex_skip_url` apply. A filter `perfindex_date_archives` (bool, default true) turns them off for a site that has no use for them.

They are checked like any row (F2, one request a second, the same status table; an archive that the SEO plugin sets to noindex is `noindex`). They are **never queued for IndexNow by a save**: only the owner's row action, bulk action or WP-CLI `ping` queues one, and then Must never 3 applies in full (sent only when the latest local check says "Can be indexed"). Google status (F6) works on them like on any row; the "200 most recently changed" rule uses the rank as it stands, so archive rows come into the 200 only when there are fewer than 200 posts and terms. The Pages tab's type filter lists "Month archive"; the WP-CLI `type` column reads `month`; the diagnostics counts by local status include them.

States. Empty: a site with no published post has no archive rows (the home row alone, F8's empty state). Error: as any local check (`failed` with its fix). Permission: as F8.

- [ ] Given posts published in 3 different months, when the inventory finishes, then 3 `archive` rows exist with the month links, none for a month without a post, and none for pages.
- [ ] Given the last post of a month is trashed, then the next inventory deletes that month's row, and no POST is made for it.
- [ ] Given a post is published, then its month's row is not added by the save (no extra query of ours beyond §10's five, no HTTP), and appears at the next Check now.
- [ ] Given IndexNow is on and a month row that is `indexable`, then a save of a post in that month does not queue the row; the row action does, and the next drain sends it.
- [ ] Given a month archive whose local status is `noindex`, then the row action "Send to IndexNow" ends in "Not sent: Noindex".
- [ ] Given `perfindex_date_archives` returns false, then the next inventory deletes the archive rows and adds none.
- [ ] Given the cap is reached, then archive rows are the first to be trimmed.

## 9. Design

- **Components** (19, one job each; CORE excluded): `Urls` (the rows and the hooks that keep them), `LocalCheck\Fetcher` (the site's request to itself), `LocalCheck\Analyzer` (headers and HTML to a local status), `RobotsTxt` (parse and match), `IndexNow\Key`, `IndexNow\Queue`, `IndexNow\Sender`, `IndexNow\Log`, `Google\Credentials` (validate, store, mask), `Google\Token` (sign, cache), `Google\Client` (the two API calls), `Google\Property` (match the site), `Reasons` (key, cause, fix, guide link), `Jobs` (the four job definitions on CORE C5: `InventoryJob`, `LocalCheckJob`, `PingJob`, `InspectJob`, and the drain), `Admin\Screen` (the four tabs and their actions), `Rest` (the routes), `Status` (the status header, Site Health info, the diagnostics block's content), `Cli`, `Lifecycle` (activation, migrations, per-site tables, uninstall, the privacy-policy text).
- **CORE:** C1, C2, C3, C4, C5, C6, C7, C8, C12, C13. How CORE reaches this repo (copied in by the generator, or as the package CORE.md "Packaging" describes) is settled when the repo is created. It is our own code under this plugin's namespace, built in this repo under `src/Core/` (C5 is `Core\Jobs`) until a shared package exists; the "no bundled library" test (§12, P4) is about third-party runtime libraries.
- **HTML parsing:** `WP_HTML_Tag_Processor` for the `<head>` tags; no regular expressions over HTML, no DOM extension.
- **No Google library.** The token is a JWT built in PHP and signed with `openssl_sign` (SHA-256). Google's hosts are class constants; no filter can change them. The dev-only lab mu-plugin answers them through `pre_http_request`.
- **Table** `{prefix}perfindex_urls`, cap 20,000 rows (`perfindex_max_urls`):

| Column | Type | Values |
| --- | --- | --- |
| `id` | BIGINT UNSIGNED, primary key | |
| `url_hash` | CHAR(32), unique | MD5 of the URL as WordPress returns it (`home_url('/')`, `get_permalink`, `get_term_link`) with scheme and host lower-cased and any fragment removed |
| `url` | TEXT | |
| `object_type` | VARCHAR(8) | `home`, `post`, `term` |
| `object_subtype` | VARCHAR(32) | the post type or taxonomy; empty for `home` |
| `object_id` | BIGINT UNSIGNED | |
| `modified` | DATETIME (UTC) | F1 |
| `gone` | TINYINT(1) | 0, 1 |
| `local_status` | VARCHAR(12) | `new`, `password`, `failed`, `redirect`, `error`, `robots`, `noindex`, `canonical`, `indexable` |
| `local_detail` | VARCHAR(255) | F2 table, cut to 255 characters |
| `local_checked` | DATETIME, null | |
| `google_verdict` | VARCHAR(12), null | Google's value, lower-cased (`pass`, …) |
| `google_reason` | VARCHAR(16), null | the reason keys of F6, or `not-in-property`; null when the verdict is `pass` or the row was never inspected |
| `google_coverage` | VARCHAR(255), null | Google's words |
| `google_last_crawl` | DATETIME, null | |
| `google_canonical`, `google_user_canonical`, `google_link` | TEXT, null | |
| `google_checked` | DATETIME, null | |
| `indexnow_state` | VARCHAR(8) | `none`, `queued`, `sent`, `waiting`, `skipped`, `failed` |
| `indexnow_code` | SMALLINT, null | the last response code |
| `indexnow_detail` | VARCHAR(255), null | the last error or body excerpt |
| `recheck` | TINYINT(1) | 1 when a save asks the drain for a local check |
| `indexnow_queued`, `indexnow_sent`, `indexnow_next_try` | DATETIME, null | |
| `indexnow_attempts` | TINYINT | retries made, 0 to 3 |

Indexes: (`local_status`), (`google_reason`), (`object_type`, `object_id`), (`object_subtype`), (`modified`), (`local_checked`), (`indexnow_state`, `indexnow_next_try`), (`recheck`), (`gone`).

| Setting / stored data | Where stored | Default | Removed on uninstall? |
| --- | --- | --- | --- |
| IndexNow on or off | option `perfindex_indexnow_on` (autoload on) | off | yes |
| IndexNow key | option `perfindex_indexnow_key` (autoload on) | none until first switched on | yes |
| Schema version | option `perfindex_db_version` (autoload on; CORE C12) | set on activation | yes |
| Google key (secret) | option `perfindex_google_key` (autoload off) | none | yes, always, even with "Keep data" |
| Google property | option `perfindex_google_property` (autoload off) | none | yes |
| Google access token | transient `perfindex_google_token`, 55 minutes | none | yes |
| Google run notice shown once | transient `perfindex_google_done`, 5 minutes | none | yes |
| robots.txt copy | transient `perfindex_robots`, 10 minutes | none | yes |
| Run state: whether a Check now has run, the total of public URLs, the last ping's code, the conditions behind the status header with their times | option `perfindex_state` (autoload off, one JSON object) | empty | yes |
| Job progress and the drain's schedule | CORE C5 | none | yes |
| URL rows | table `{prefix}perfindex_urls` | empty | yes unless "Keep data" |
| Event log | table `{prefix}perfindex_log` (CORE C6), 30 days, cap 1,000 | empty | yes unless "Keep data" |
| Keep data on uninstall | option `perfindex_keep_data` (autoload off) | off | yes |
| Network cleaned (multisite only) | network option `perfindex_cleaned` | not set | yes |

- **REST**, under `performant-indexing/v1`, all `manage_options` with the REST nonce. The routes are for actions and progress only: the tabs are rendered by the server (CORE C3's list table, with query arguments for page, filter, search and order) and reloaded after an action. A route that starts a job answers 202; what Google or IndexNow then answers shows in `GET /status`, the status header and the rows, not in the route's own status. Errors use CORE C4's shape; 409 codes: `perfindex_busy`, `perfindex_not_connected` (the state isn't *connected*), `perfindex_no_key`, `perfindex_indexnow_off`.

| Method and path | Does | Refuses with |
| --- | --- | --- |
| `POST /check` | starts the inventory and the local check | 409 busy |
| `POST /check/google` | starts the Google check | 409 busy, 409 not connected |
| `POST /check/cancel` | stops the running check | 200 even when none runs |
| `GET /status` | the running job's progress and the status header | — |
| `POST /urls/ping` (`ids`, or `failed: true` for every failed row) | queues rows for IndexNow (Send, Retry, Retry all failed) | 409 IndexNow off |
| `POST /urls/inspect` (id) | starts a one-row Google check; the result arrives through `GET /status` and the row | 409 busy, 409 not connected |
| `POST /indexnow` (`on`, `new_key`) | the switch and New key | — |
| `POST /google/key` | F7 steps 1 to 4 | 400 with the reason |
| `GET /google/properties` | repeats F7 step 4 (Retry) | 409 no key; 502 with the F7 message when Google fails |
| `POST /google/property` (`siteUrl`) | lists the properties again and stores the owner's choice if it is among them | 400, 409 no key |
| `DELETE /google/key` | Disconnect | — |
| `POST /settings` (`keep_data`) | the Keep data box | — |
| `GET /diagnostics` | Copy diagnostics, fetched when the box is opened so the screen stays in its query budget (§10) | — |

- **Hooks for developers** (public API, STANDARDS N7). Filters: `perfindex_post_types`, `perfindex_taxonomies` (what is tracked); `perfindex_skip_url` (URL → true to leave it untracked, so never checked or pinged); `perfindex_max_urls`; `perfindex_capability`. Action: `perfindex_url_checked( int $row_id, string $kind, array $row )`, fired after each local check (`$kind` `local`) and each Google inspection (`google`), with the row as stored.
- **Admin UI.** One submenu, Tools → Indexing Status (STANDARDS N2). Empty, loading and error states are in each flow of §8. No settings page (design-guidance 13). No dashboard widget, no admin-bar item, no notice outside the screen, and no column added to the posts list in v0.1.
- **Component → flows map.**

| Component (path) | Flows (§8) | Roles |
| --- | --- | --- |
| `src/Urls.php` | F1, F4 | administrator, editor (publishing) |
| `src/LocalCheck/*`, `src/RobotsTxt.php` | F2, F4 | administrator |
| `src/IndexNow/Key.php` | F3 | administrator, logged-out visitor |
| `src/IndexNow/Queue.php`, `Sender.php` | F4 | administrator, editor (publishing) |
| `src/IndexNow/Log.php` | F5 | administrator |
| `src/Google/*` | F6, F7 | administrator |
| `src/Reasons.php` | F6, F8 | administrator |
| `src/Jobs/*` | F1, F2, F4, F6, F8 (Cancel) | administrator |
| `src/Admin/Screen.php` | F8, F7, and the tabs of F4 to F6 | administrator, subscriber (refused) |
| `src/Rest.php` | F8 and every action of F3 to F7 | administrator, subscriber and logged-out (refused) |
| `src/Status.php` | F8, F2, F4, F6 (the header conditions) | administrator |
| `src/Cli.php` | F8 | shell user |
| `src/Lifecycle.php` | §14 | administrator, network administrator |

## 9b. v0.2 design

- **New components** (3, added to §9's list; each one job): `SkipPatterns` (parse, validate and match the patterns of F9), `IndexNow\LogExport` (the CSV download of F10), and the date-archive source of F11, which is `Urls\DateArchives` (reads the months that have posts for the inventory; `Urls` itself stays the table's one writer). The count in §9 ("19") is v0.1's; v0.2 has 22. `src/Admin/Screen.php` and `src/Rest.php` gain the box and the button; no other component changes.
- **Stored data** (added to the §9 table; same columns):

| Setting / stored data | Where stored | Default | Removed on uninstall? |
| --- | --- | --- | --- |
| Patterns of F9 | option `perfindex_skip_patterns` (autoload off) | empty | yes (§14 already removes every option of ours; its list gains this name) |
| Rows left out by patterns, the last count | inside `perfindex_state` | 0 | yes |

  The autoloaded options are unchanged, so the 100-byte budget of §10 is unaffected.
- **REST.** `POST /settings` accepts `skip_patterns` (a string; 400 with the line number on refusal). No new route: F10 is an `admin-post.php` action (`perfindex_download_log`) with a nonce and the capability, not a REST route, so that the browser saves a file.
- **Hooks for developers.** Filter `perfindex_date_archives` (F11). `perfindex_skip_url` is unchanged and still asked.
- **Component → flows map (v0.2).**

| Component (path) | Flows | Roles |
| --- | --- | --- |
| `src/SkipPatterns.php` | F9, F1 | administrator |
| `src/IndexNow/LogExport.php` | F10 | administrator (others refused) |
| `src/Urls/DateArchives.php` | F11, F1 | administrator |

- **Privacy and outside connections.** v0.2 adds none. No new host, no new request: patterns and the download are local, and date archives are the site's own public URLs, checked with the same request to itself (§13). The exported file holds public URLs and response codes. No personal data is stored: author archives are left out for that reason. No new Composer or npm dependency. Free and Pro: everything in v0.2 is free; nothing moves.

## 10. Performance budget

| Context | Budget | How measured |
| --- | --- | --- |
| Front-end page (active vs inactive) | +0 queries, and no script, style or markup of ours in the page (PR gate); time recorded, judged nightly | QUALITY.md §5, and the org pain suite's front-end check |
| The key-file request | 0 queries of ours, answered before the main query | a test on that request |
| Saving a post | at most 5 extra queries of ours (find the row, count against the cap for a new row, write it, the old row on a permalink change, the home row), no HTTP request, nothing scheduled (PR gate, counted by a test); time judged nightly | a test on the save request |
| Inventory batch | 500 rows or 20 seconds, whichever comes first | job runner test |
| Local check batch | 10 URLs or 20 seconds; one request a second to the site itself | job runner test |
| Google batch | 20 URLs or 20 seconds; one request a second (Google allows 600 a minute) | job runner test with the lab |
| Ping batch | one POST of up to 100 URLs, 10-second timeout | job runner test |
| An idle drain run | 2 queries of ours or fewer | job runner test |
| Our screen, 5,000 rows | 8 queries of ours or fewer; under 300 ms server time (nightly) | product fixture `tests/fixtures/urls`, which seeds table rows directly |
| Our screen, 20,000 rows (the cap) | 8 queries of ours or fewer; under 600 ms (nightly) | the same fixture at 20,000 rows |
| Autoloaded options | the three autoloaded values together under 100 bytes, counted as value lengths | autoload test (STANDARDS §4.3) |

## 10b. v0.2 performance budget

| Context | Budget | How measured |
| --- | --- | --- |
| Front-end page (active vs inactive) | unchanged: +0 queries, nothing of ours in the page. The patterns are read only in saves, the inventory and the drain, never on a front-end page load | the org pain suite's front-end check |
| Saving a post (patterns set) | still at most 5 extra queries of ours; the patterns come from `perfindex_skip_patterns`, which is read once per request, only when a post of a tracked type is saved, and is not autoloaded | a test on the save request |
| Pattern matching | 100 patterns against 20,000 URLs inside one inventory batch of 500 rows and 20 seconds | job runner test |
| Inventory with date archives | the month list is one grouped query per inventory run, then the usual batches of 500 rows or 20 seconds | job runner test |
| Log download | entries read 100 at a time; peak memory flat; 1,000 entries of 100 URLs inside 10 seconds | PHPUnit with a large fixture |
| Our screen, 5,000 and 20,000 rows | unchanged: 8 queries of ours or fewer (the count of left-out rows is in `perfindex_state`, not counted by a query) | the same fixtures |

## 11. Compatibility

- Versions: the `PRODUCTION_PROFILE.md` floors and matrix (WordPress oldest-supported, most-common, newest).
- Runs alongside the factory conflict set, plus: Yoast SEO and Rank Math (noindex and canonical are read from the rendered page, so any SEO plugin works without an integration) and LiteSpeed Cache (the key file and the local check with page caching on). Another IndexNow plugin may be active at the same time: each pings on its own, and v0.1 neither detects nor warns about it; the readme's FAQ says to use one.
- Multisite: supported. Each site has its own table, key, switch and Google connection. The table for a new site is created on `wp_initialize_site` and removed on `wp_uninitialize_site`; for a site that existed before network activation, `Lifecycle` creates it the first time our screen is opened, one of our WP-CLI commands runs, or one of the F1 hooks fires on that site with no `perfindex_db_version` (never on a front-end page load; activation itself loops over nothing). No network screen in v0.1.
- Editors: block and classic; nothing is added to either.
- WooCommerce: products are a public post type and are tracked like posts; nothing WooCommerce-specific.

## 12. Tests that prove it

**The indexing lab.** The sandbox has no network, so a dev-only mu-plugin serves, on the dev site itself: a page for every line of the F2 table and the two precedence cases; a robots.txt with the RFC 9309 cases; and, through `pre_http_request`, recorded answers for `api.indexnow.org` (200, 202, 400, 403, 422, 429 then 200, 500, a timeout), Google's token endpoint (issued, refused, a timeout), the `sites` list (domain, prefix, two prefixes, none, API disabled), and `index:inspect` for every reason in F6 plus 400, 401, 403, 429 and 500. Live APIs are never called from CI (QUALITY.md §4).

| Pain # / flow # | Test (type, file) | Passes when |
| --- | --- | --- |
| P1, F4, F5 | PHPUnit `IndexNow/SenderTest`; Playwright `indexnow.spec` | every line of the F4 response table produces its row state, log entry, text and fix; nothing fails without an entry |
| P2, Must never 3 | PHPUnit `IndexNow/QueueTest`; Playwright `indexnow-noindex.spec` | for each of the seven local statuses other than `indexable`, for `new`, and for a row whose `recheck` is 1, no POST contains the URL; drafts, private posts and non-public post types have no row; the one exception is the removal ping of a gone URL that was sent before |
| P3 | PHPUnit multisite group `MultisiteTest`; Playwright on the multisite stack | two sites keep separate keys, tables and switches; a new site gets its table; an older site gets it on first use; a deleted site leaves nothing |
| P4 | `bin/check` dependency scan | the build contains no Google client library and no third-party runtime Composer package |
| P5, F6 | Playwright `google-status.spec` | index status, reasons and fixes work with no licence code in the build |
| P6, Must never 1, 2 | PHPUnit `StringsTest`; outbound-request logger | no string or readme line contains "instant"; no request to `indexing.googleapis.com` in any suite |
| Must never 4 | outbound-request logger; Playwright `fresh-install.spec` | activation, a post published, and a visit to every tab make no outbound request; only the five hosts appear in any suite |
| Must never 5 | PHPUnit `Google/CredentialsTest`; Playwright `google-connect.spec` | the key never appears in HTML, REST responses, logs, diagnostics or CLI output; a foreign `token_uri` is refused |
| Must never 6 | large fixture, nightly | inventory, local check and drain batches stay inside §10 at 20,000 rows |
| Must never 7 | PHPUnit `ReasonsTest` | an unknown `coverageState` maps to `other` and is shown verbatim |
| F1 | PHPUnit `UrlsTest` | the F1 criteria, the cap, the static front page |
| F2 | PHPUnit `LocalCheck/AnalyzerTest`, `RobotsTxtTest`; Playwright `local-check.spec` | every line of the F2 table in order; the RFC 9309 matching cases |
| F3 | PHPUnit `IndexNow/KeyTest`; perf job | the key file served exactly; +0 queries on other requests |
| F7 | PHPUnit `Google/TokenTest` (a fixed test key and its known signature), `PropertyTest` | the JWT verifies with the public key; the F7 matching rules |
| F8 | Playwright `screen.spec`, `permissions.spec`; PHPUnit `StatusTest`, `RestTest`, `CliTest` | tabs, filters, Cancel; the status-header table; 401, 403 and 409 answers; exit codes |
| §14 | upgrade and uninstall suites (CORE C12, C14) | the leftover scan is empty after uninstall; the Google key is gone even with "Keep data" |

Edge cases to test, each with its expected result: a site in a subdirectory (the key file is served under the home path and sent as `keyLocation`); a home URL on `www` with a non-`www` prefix property (no match, F7); an `http` home URL (tracked and checked as `http`); a URL with non-ASCII characters (stored and sent percent-encoded as WordPress returns it); a post whose slug changes (on save the old row is gone and gets a removal ping; a new row is added); a changed permalink structure (the same, at the next Check now); a 4 MB page (the fetch stops at 512 KB and the check uses what it read); robots.txt answering 404 or 403 (everything allowed) and robots.txt answering 500 (every row `failed`, nothing pinged); two robots meta tags (noindex in either counts); `NOINDEX` in upper case (counts); the job runner on Action Scheduler and on plain WP-Cron (the same results).

**v0.2 tests.** The lab gains: URL paths for the F9 examples, a site with posts in several months, and a pre-seeded log of ping entries (including a failed one and one with a detail that starts with `=`).

| Flow # | Test (type, file) | Passes when |
| --- | --- | --- |
| F9 | PHPUnit `SkipPatternsTest`, `UrlsTest`; Playwright `skip-patterns.spec` | the F9 criteria: matching with `*` and `$` and the prefix reading, the refusals with the line number, the home page guard, deletion without a ping, the filter still honoured, 403 for a subscriber |
| F10 | PHPUnit `IndexNow/LogExportTest`; Playwright `log-download.spec` | the F10 criteria: the header, one line per URL, newest first, the formula guard, the empty and 403 cases, flat memory at 1,000 entries |
| F11 | PHPUnit `Urls/DateArchivesTest`, `IndexNow/QueueTest` (archives never queued by a save; manual send obeys Must never 3); Playwright `date-archives.spec` | the F11 criteria: the rows by month, removal when a month empties, the filter, the cap trim |
| Must never 3, 4 | the v0.1 suites, re-run | no POST contains a left-out URL or a `noindex` archive; no new host appears in the outbound-request logger |
| §14 | upgrade and uninstall suites | `perfindex_skip_patterns` is gone after uninstall; an upgrade from v0.1 to v0.2 keeps every row and adds the archive rows only at the next Check now |
| §10b | job runner test, front-end query budget, autoload test | the budgets above hold |

## 13. Privacy, security and outside connections

- **External requests**, each started by the owner (STANDARDS N4) and listed in the readme's "External services" section with what is sent:
  - *The site itself:* on Check now; and after a post or term is saved, once a Check now has run or IndexNow is on. Its own public URLs, no cookies.
  - *IndexNow* (`api.indexnow.org`), only while the owner has it switched on: the site's host, the key, and the public URLs that changed. IndexNow shares them with its participating search engines.
  - *Google*, only for these actions of the owner: saving their key, Retry and picking a property (`www.googleapis.com`, the list of properties); Check with Google and Check this URL (`searchconsole.googleapis.com`); and, before any of them when the cached token is older than 55 minutes, a signed token request (`oauth2.googleapis.com`). What is sent: the token request, and the public URLs to inspect in the owner's own Search Console property.
  - Nothing is ever sent to us. There is no account with us, no card and no email address anywhere in the plugin.
- **Personal data:** none stored. The rows are the site's own public URLs; the service account's address identifies a machine account. No exporter or eraser is needed. `Lifecycle` registers privacy-policy text (CORE C13) naming the two outside services the owner may switch on.
- **Security beyond STANDARDS §3:** the Google key is a secret (§3.6): autoload off, write-only in the UI and REST, masked everywhere, deleted on Disconnect and always on uninstall. The token endpoint and API hosts are constants, so an uploaded file cannot point the plugin at another server. Uploaded JSON is capped at 16 KB and parsed with `json_decode`. The local check requests only URLs from our own table, on the site's own host.

## 14. Install, upgrade, deactivate, uninstall

- **Activate:** creates and verifies the table and sets `perfindex_db_version` (failure shows on our screen, never a fatal). Registers the hooks that keep rows current. Makes no request and shows no notice; a first activation schedules nothing.
- **Upgrade:** versioned, idempotent migrations keyed on `perfindex_db_version` (CORE C12); v0.1 is the first version.
- **Deactivate:** stops the jobs and removes the drain's schedule. Keeps the table, the log, the switches and both keys. The IndexNow key file is not served while deactivated; on reactivation the same key is served, and the drain is scheduled again if IndexNow is on or a Check now has run.
- **Uninstall:** drops the table, the event log, every option and transient and the scheduled jobs. With "Keep data" ticked, the table and the log stay; the Google key is deleted regardless.
- **Multisite:** as §11. Uninstall walks the network's sites 100 at a time in the request WordPress gives it. For a network too large to finish that way, the readme says to run `wp performant-indexing cleanup --network` first: it does for each site what uninstall does (honouring that site's "Keep data"), then sets the network option `perfindex_cleaned`. While that option is set, no table is created on any site and uninstall skips the walk; uninstall deletes the option, and activating the plugin again clears it.

## 15. Open questions

1. **The exact `coverageState` strings and verdict values** in F6. *Partly answered 2026-12-24, from inspections of a property we own (`tests/e2e/fixtures/google/`): "Submitted and indexed" (verdict `PASS`), "Discovered - currently not indexed", "Page with redirect" and "URL is unknown to Google" (all `NEUTRAL`) are word for word as F6 has them. The property has no page in the other states, so those strings stay Search Console's wording as known when this was written. The Reasons work no longer waits: a string that turns out different falls to `other` and is shown verbatim (Must never 7).* Also seen: inspecting a URL outside the property was answered **403** `PERMISSION_DENIED` ("You do not own this site, or the inspected URL is not part of this property."), not the 400 in F6's answer table. The job now decides it on the site, before any call, by the property's rule (#113).
2. **The least Search Console permission that allows URL inspection for a service account** (Restricted or Full). *Settled 2026-12-24 (#112): the steps say **Full**. Google's table gives URL Inspection to Full users and marks it "Fetch only" for Restricted users, and doesn't mention service accounts or the API. Restricted may be enough, but nobody has tried it, so the text never says Full is the least.* An Owner can add the user.
3. **Which engines IndexNow reaches today.** The plugin's copy says "IndexNow's participating search engines" without a list, so it stays true. *Checked for the readme only.*
4. **The guide addresses for `Reasons::GUIDES`.** Until a guide exists its key shows no link.
5. **Yearly and daily date archives, and post type archives (v0.2).** F11 covers monthly archives of posts only. A site may want the others; each adds rows without adding a request. Decided for v0.2: not included; add from support requests.

## 16. Sources

- IndexNow Plugin: https://wordpress.org/plugins/indexnow/ (version 1.0.4, installs, ratings by star, requirements, features, deactivation behaviour, the August 2025 review; page copy of 2026-12-19). Last-updated date 2026-06-26 from factory `research/performant-indexing-status.md` (API, 2026-12-06).
- Instant Indexing for Google: https://wordpress.org/plugins/fast-indexing-api/ (version 1.1.22, installs, ratings by star, tested-up-to warning, features, its statement on the Indexing API; page copy of 2026-12-16). Installs of 200,000+ and last-updated 2025-11-21 from the factory research (API, 2026-12-06).
- CrawlWP SEO: https://wordpress.org/plugins/mihdan-index-now/ (version 3.1.2, installs, ratings by star, free and paid features, price; page copy of 2026-12-14). Last-updated 2026-10-12 from the factory research (API, 2026-12-06).
- Low-star review themes and the linked reviews: factory `research/performant-indexing-status.md` (38 reviews, 2026-12-06).
- URL Inspection limits (2,000 a day and 600 a minute per site): https://developers.google.com/webmaster-tools/limits (read 2026-12-19).
- URL Inspection result fields: https://developers.google.com/webmaster-tools/v1/urlInspection.index/UrlInspectionResult (read 2026-12-19).
- Indexing API limited to `JobPosting` and `BroadcastEvent` pages; default 200 requests a day: https://developers.google.com/search/apis/indexing-api/v3/quickstart and https://developers.google.com/search/apis/indexing-api/v3/quota-pricing (read 2026-12-19).
- IndexNow protocol (key file at the root or `keyLocation`; up to 10,000 URLs per POST; 200 means received): https://www.indexnow.org/documentation and https://www.indexnow.org/faq (read 2026-12-19). Response codes 202, 403, 422, 429 and the 128-character key limit: https://yandex.com/support/webmaster/indexnow/reference.html (read 2026-12-19).
- Google sign-in apps that read Search Console need Google's review, and unreviewed ones are capped at 100 users: https://support.google.com/cloud/answer/7454865 and https://developers.google.com/identity/protocols/oauth2/production-readiness/sensitive-scope-verification (read 2026-12-19). Why v0.1 connects with the owner's own key.
- robots.txt matching: RFC 9309, https://www.rfc-editor.org/rfc/rfc9309 (cited from the standard; not re-read on 2026-12-19).

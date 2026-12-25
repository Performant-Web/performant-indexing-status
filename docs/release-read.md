# v0.1 release read

Read on 2026-12-25 against commit `b405215` (main). Read against SPEC §6 (Must never), §7, §8 and the parity table in §4.

## How it was read

- **Security pass, by search and targeted reading** (not every line of `src/`, about 8,000 lines): every `$wpdb` call, every REST route, every `$_GET`/`$_POST`/`$_FILES`/`$_REQUEST` use, every outbound HTTP call, `uninstall.php` and the main file.
  - Routes: every route is registered through `Core\Rest::route()`, which adds a `permission_callback` that requires the `perfindex_capability` capability (default `manage_options`); answers 401 logged out and 403 without it. Cookie requests also need the REST nonce (seen: a request without it got `rest_cookie_invalid_nonce`, 403).
  - Form handlers: none. There is no `admin-post` or `admin-ajax` handler; the admin screen reads only `$_GET` (tab, filters, page numbers) through `sanitize_text_field`/`sanitize_key`/`(int)`, and the screen itself needs the capability (`Admin\Screen`).
  - SQL: values go through `$wpdb->prepare()`. The `IN (...)` lists are built from `intval` or from ids read back from our own table (`PingJob`, `Sender`, `Queue`). Table names come from `Lifecycle::table()`.
  - Outbound: only `wp_safe_remote_*` calls (`Core\Http`, `Google\Token`, `Google\Client`, `LocalCheck\Fetcher`). No string `indexing.googleapis.com` exists in `src/`.
  - Multisite: not read beyond `MultisiteTest` and `Lifecycle`; not run by hand (single-site dev stack).
- **Used by hand** in Chrome against the dev site: see below.
- `bin/check --gate`: see the pull request for the result.

## Must never (SPEC §6)

| # | What proves it |
| --- | --- |
| 1 No "instant" / indexed-faster wording | `StringsTest::test_no_instant_wording_in_any_case`. By hand: the IndexNow tab reads "Sending an address tells the engines it changed; it does not get the page indexed." |
| 2 No Indexing API | Search of `src/` finds no `indexing.googleapis.com`; the outbound-request logger in `tests/e2e/org/no-outbound.spec.ts`. |
| 3 No ping of a URL that shouldn't be indexed | `IndexNow/QueueTest`, `Jobs/PingJobTest`, `tests/e2e/indexnow-noindex.spec.ts`. By hand: a post published after switching IndexNow on showed state `new`, then `indexable` after its check, and only then `waiting`/queued for a ping. |
| 4 Nothing contacted before the owner asks | `tests/e2e/org/no-outbound.spec.ts`. By hand: after activation and before pressing Check now, the table showed every row "Not checked". (The Action Scheduler list was not read before the first Check now.) |
| 5 The Google key never shown or sent elsewhere | `Google/CredentialsTest`, `Google/TokenTest`, `tests/e2e/google-connect.spec.ts`. Not exercised by hand (no key available in the sandbox). |
| 6 No unbounded work | `Jobs/DrainTest`, `Jobs/InventoryJobTest`, `Jobs/LocalCheckJobTest`; row caps in `Urls`, `Core\Events`. The 20,000-row nightly fixture was not run. |
| 7 Unknown Google reasons shown verbatim | `ReasonsTest`. Not exercised by hand. |

## Parity table (SPEC §4), v0.1 rows

| Row | What proves it |
| --- | --- |
| Submits new, updated, deleted pages to IndexNow | `IndexNow/QueueTest`, `Jobs/PingJobTest`; by hand: a published post became a queued row and a log entry |
| No registration with each engine | no account code in `src/`; by hand: switching on made a key and nothing else was asked |
| Generates the key and serves it | `IndexNow/KeyTest`; by hand: `/<key>.txt` answered 200 `text/plain` with the key; 404 while deactivated; 200 again, same key, after reactivation |
| One endpoint, `api.indexnow.org` | `Core/HttpTest`, `no-outbound.spec.ts` |
| Skips noindex pages, plus robots, canonical, redirect, password, error | `LocalCheck/AnalyzerTest`, `RobotsTxtTest`, `local-check.spec.ts`; by hand: 9 "Can be indexed", 1 "Error 404" with "Open the page logged out to see what visitors get." |
| Switch automatic submission on or off | `IndexNowTabTest`, `indexnow.spec.ts`; by hand: switched on |
| `perfindex_skip_url` filter | `src/Urls.php`, `src/Jobs/InventoryJob.php`; not run by hand |
| Submit one URL by hand (row action, bulk, CLI) | `PagesTable` row actions; `CliTest`; by hand: the row action "Send to IndexNow" shows on a row and `wp performant-indexing ping` ran |
| Recent submissions with result | `IndexNow/LogTest`; by hand: log row with time, address, result, code, time taken |
| Retries failed submissions | `IndexNow/SenderTest`, `indexnow.spec.ts`; by hand the row showed "Waiting: ..., next try 12:38 am" |
| Download recent submissions (CLI CSV) | by hand: `wp performant-indexing list --format=csv` printed the rows |
| Bulk submit | `QueueTest`; not run by hand |
| Open in Search Console | `PagesTable`; shows only on a row Google has checked, so not seen by hand |
| Google index status per page | `Jobs/InspectJobTest`, `google-status.spec.ts`; not run by hand |

## Used by hand

Dev site, Chrome, 1280 px and 390 px. Sandbox: no network, so nothing real reaches IndexNow or Google.

| Flow | 1280 px | 390 px |
| --- | --- | --- |
| Activate, open Tools, Indexing Status | Opens with "Nothing checked yet." and 7 rows (home page and the 6 posts made for this read). | Same; header, buttons and tabs fit. |
| Check now | The progress bar stayed on "Listing pages…" for over 15 s, then the header turned green: "9 can be indexed, 1 can't". The row for the Uncategorized category showed "Error 404" with a fix line. That 404 was real: the dev site's rewrite rules had no category rules until `wp rewrite flush`. Not a plugin fault. | Not run at this width (same screen state). |
| Pages tab | Table readable; long addresses wrap inside the cell (screenshot). | Rows collapse to a name and address with the usual WordPress toggle; the toggle opens Local, Google, IndexNow and Checked. **The three filters are not visible** (zero width): [#148](https://github.com/Performant-Web/performant-indexing-status/issues/148). |
| Reasons tab | Only its text was not read; the page was not screenshotted. | No sideways scroll (measured, not screenshotted). |
| IndexNow tab | Switch on made a key and showed its address; log showed one entry. In this sandbox the entry reads "Waiting: A valid URL was not provided." after 4002 ms; the cause (no network, or IndexNow refusing `localhost`) was not told apart. | **Found:** the log table was 401 px wide in a 368 px box, so the page scrolled sideways. Fixed in this pull request (the table now scrolls inside its own box); page width is 390 px afterwards. |
| Google tab | Not opened at this width. Connecting was not done: no key. | No sideways scroll (measured, not screenshotted). |
| Deactivate, reactivate | Key file 404 while deactivated, 200 with the same key after; the drain was scheduled again. | — |
| Uninstall (`wp plugin uninstall performant-indexing-status --skip-delete`) | After it, no option with `perfindex`/`performant` in its name and no `perfindex` table remained. | — |

Also noticed:
- `wp performant-indexing list --fields=...` ignores `--fields` and prints every column.
- `wp performant-indexing ping` prints nothing when it finishes.
- `ERR_NAME_NOT_RESOLVED` once per admin page: the admin-bar avatar, not a finding.

## Not checked

- Multisite by hand; the Google connect and check flows with a real key; the 20,000-row run; the bulk action by hand; "Open in Search Console"; `wp performant-indexing cleanup --network`; Action Scheduler leftovers after uninstall (the plugin was reactivated right after the table and option scan).
- At 390 px the "Check now" flow and the Reasons and Google tabs with data.
- Some tests SPEC §12 names don't exist under those names: `screen.spec`, `permissions.spec`, `fresh-install.spec`. `tests/e2e/org/security.spec.ts` and `no-outbound.spec.ts` cover the nearest ground; not compared line by line.

## Found

- Fixed here: IndexNow log table overflowed the page at 390 px (`IndexNowTabTest::test_log_table_scrolls_inside_its_own_box_on_a_narrow_screen`).
- [#148](https://github.com/Performant-Web/performant-indexing-status/issues/148): Pages-tab filters unreachable at 390 px.

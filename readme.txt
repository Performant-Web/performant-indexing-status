=== Performant Indexing Status ===
Contributors: performantweb
Tags: indexnow, google index, search console, noindex, seo
Requires at least: 6.8
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

See which pages search engines can index, which ones Google has indexed, and why the rest aren't. IndexNow included. No account.

== Description ==

Performant Indexing Status is in development and not yet released.

Tools → Indexing Status shows a status header and a table of your pages, with a Check now button. Check now reads each public page the way a search engine would. It contacts only this site.

== External services ==

This plugin connects to these services only when you ask it to. Nothing is ever sent to us.

= The site itself =

Check now, and the background re-check after a post or term is saved, request your own public pages and your robots rules, without cookies, to read them the way a search engine would.

= IndexNow (api.indexnow.org) =

Only while you have IndexNow switched on: after a public page is published, updated or removed, or when you send it by hand, the plugin sends one request to api.indexnow.org with your site's host name, your IndexNow key, the address of the key file on your site, and the public URLs that changed (up to 100 per request). IndexNow shares them with its participating search engines. Sending a URL tells the engines it changed; it does not get it indexed.

IndexNow terms of use: https://www.indexnow.org/terms
IndexNow privacy (operated by Microsoft): https://privacy.microsoft.com/privacystatement

= Google (oauth2.googleapis.com, www.googleapis.com, searchconsole.googleapis.com) =

Only when you ask. Saving a Google service-account key, pressing Retry and picking a Search Console property on the Google tab, and checking pages with Google, send requests to Google. Before them, when the saved token is older than 55 minutes, the plugin first asks oauth2.googleapis.com for a new one.

What is sent: to oauth2.googleapis.com, a signed request (made on your server with PHP's openssl) that names the service account and asks for read-only Search Console access, which returns a short-lived access token; to www.googleapis.com, a request for the list of Search Console properties the account can see; to searchconsole.googleapis.com, one request for each page you check, with that page's public address and your Search Console property, which returns Google's index status for the page (at most one request a second). The read-only permission is named by a www.googleapis.com address that only identifies the permission. The private key never leaves your site. Nothing is sent to us.

Google APIs terms of service: https://developers.google.com/terms
Google privacy policy: https://policies.google.com/privacy

== Frequently Asked Questions ==

= I'm removing the plugin from a large network =

Deleting the plugin on a network cleans each site, 100 at a time, within the one request WordPress gives it. For a network too large for that, run `wp performant-indexing cleanup --network` first: it removes the plugin's data from every site, honouring each site's Keep data, then you can delete the plugin. It exits 1 and names the sites if the database refused one; run it again.

= Can I use it from WP-CLI? =

Yes. `wp performant-indexing check` lists the pages and checks each one on your own site, with a progress bar. `wp performant-indexing check --google [--limit=<n>]` checks the first `n` tracked pages (1 to 200, default 200) with Google, the same as the Check with Google button. It exits 1 when Google stops the check or a page can't be checked, and 2 for a wrong `--limit`. `wp performant-indexing list [--local=<status>] [--google=<reason>] [--format=table|json|csv]` prints the tracked pages with their local, Google and IndexNow state. `wp performant-indexing ping <url>...` sends the given tracked URLs to IndexNow now. It exits 0 when it finished, 1 on an error or a failed page, and 2 for a wrong argument or a URL that isn't tracked.

= Does sending a page to IndexNow get it indexed? =

No. IndexNow tells its participating search engines that the page changed. Only Google's own answer on the Pages tab says Indexed.

= Can I use another IndexNow plugin at the same time? =

Use one. Each plugin would send the same pages on its own.

= How do I leave a page out? =

Open "Pages to leave out" at the foot of the screen and type one path pattern a line: `*` matches anything and `$` at the end matches the end. For example `/cart/` leaves out the cart page and everything under it, and `/tag/*/feed/$` leaves out every tag feed. A line starting with # is a note. The next Check now applies your patterns, and the Pages tab says how many pages they leave out.

Developers can also use the `perfindex_skip_url` filter. A page for which it returns true is never tracked, checked or sent. This example leaves out every URL under /thank-you/:

`add_filter( 'perfindex_skip_url', function ( $skip, $url ) {`
`	return $skip || false !== strpos( $url, '/thank-you/' );`
`}, 10, 2 );`

= What pages are checked? =

Your home page, published posts and pages and every other public post type, the archive pages of every public taxonomy that have posts (categories and tags, and any custom taxonomy that is public), and the monthly archives of your posts. Attachments are not tracked. To stop tracking the monthly archives, return false from the `perfindex_date_archives` filter: `add_filter( 'perfindex_date_archives', '__return_false' );`

= Why does a page say "Could not check"? =

The plugin's request to the page failed: a timeout, a DNS, TLS or connection error, a 401 or 407 answer, or a robots.txt that answered with a 5xx error. The screen gives the error. For a 401 it says "the host asks for a password before WordPress loads". Often the host blocks requests from the site to itself: see Site Health → Status → loopback requests.

= Can I download the IndexNow log? =

Yes. The IndexNow tab has a "Download log (CSV)" button next to the log: one line per URL, newest entry first. For the rows themselves, `wp performant-indexing list --format=csv` also works from WP-CLI.

== Changelog ==

= 0.1.0 =
* In development.
* Pages tab: each row's checkbox has a label screen readers read out.
* The release zip leaves out the repo's docs, SECURITY.md, tool config folders and the JS tool lockfiles and config, so only the plugin ships.
* IndexNow tab: a "Download log (CSV)" button next to the log, disabled when there is nothing to download, and a notice there when the download could not be read.
* Monthly archives of your posts are tracked like any other page, and come last when the list is trimmed; the filter `perfindex_date_archives` turns them off.
* Foot of the screen: a "Pages to leave out" box for path patterns, and a line on the Pages tab with how many pages they leave out.
* Google's reason for a page that isn't indexed comes with a plain cause and fix, and shows both Google's answer and the local check's when they disagree.
* Pages tab: a Google result filter with counts, and the reason, its cause and fix, and any disagreement with the local check in the Google column.
* Reasons tab: Google's reasons and the local statuses grouped with counts, each line linking to the Pages tab filtered to those pages.
* Google check: a page outside the connected Search Console property is marked "not in the property" without a request, and no longer stops the whole check (Google answers 403 for it, which used to look like lost access).
* FAQ: whether sending a page to IndexNow gets it indexed (it does not), using one IndexNow plugin at a time, leaving a page out, and "Could not check".
* Foot of the screen: a Keep data box, and Copy diagnostics (also in Site Health → Info) with counts, versions and log lines. It never includes a page's address, a log message or the Google key; it does show the site's home address.
* Network uninstall cleans every site, and `wp performant-indexing cleanup --network` does it ahead of time for large networks.
* WP-CLI: `check` (with `--google` and `--limit`), `list` and `ping`, with exit codes.
* Google tab: setup steps use Google's own screen names and ask for the Full permission. They were written from Google's pages and not tried with a live Google account.
* Google tab: steps to create a service account, paste or upload its key, pick the Search Console property, and Disconnect.
* Google tab: with two prefix properties for the site, the owner is asked to pick one on the first save, as well as on Retry; nothing is stored until a pick.
* Pages tab, with Google connected: a Check with Google button, a Google column (Indexed or Not indexed with Google's own coverage text, and its dates), Check this URL and Open in Search Console per row, and a notice when a check finishes.
* Google: an uploaded service-account key is checked on save. A key this server cannot sign with is reported as such, not as refused by Google.
* Tools → Indexing Status: the status header, Check now with progress and Cancel, and the Pages tab (filters, search, sort by check time).
* A background job every 5 minutes re-checks pages that changed since the last check, once a check has run or IndexNow is on, and removes the rows of deleted pages and keeps the table within its cap.
* For developers: `POST /performant-indexing/v1/indexnow` switches automatic submission on or off (off empties the queue and keeps the key) and makes a new key. Nothing is sent by these routes.
* Activation creates and checks the URL table (one per site on multisite); uninstall removes the plugin's options, transients, scheduled events and table (the table stays when "Keep data" is ticked; the Google key is always removed).
* IndexNow sending: one request to api.indexnow.org for up to 100 URLs, with a 10-second timeout; each row records the answer (Sent, failed with the reason, or waiting with retries after 10 minutes, 1 hour and 6 hours).
* While IndexNow is on, the 5-minute job sends the queued pages that were checked and can be indexed, oldest first and at most 100 a run; pages that can't be indexed are marked "Not sent" with the reason, a page sent in the last 10 minutes waits, and a deleted page that was sent is sent once more and then removed. The status header says when IndexNow could not read the key file.
* For developers: `POST /performant-indexing/v1/check/google` starts a Google check, and `POST /urls/inspect` (`id`) checks one tracked row; both answer 202, or 409 when a check runs or Google isn't connected. The status header shows red when Google says the key no longer has access to the property, and amber when Google's daily limit is used up or Google isn't answering (for 24 hours).
* A check cut short by its time limit carries on with the rows it had not reached; a cancelled check writes one "Cancelled:" summary to the event log.
* Pages tab on a phone (390 px): the Local status, Google result and Type filters and the Filter button show, stacked full width, instead of being hidden by WordPress.

=== Performant Indexing Status ===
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

== Changelog ==

= 0.1.0 =
* In development.
* Tools → Indexing Status: the status header, Check now with progress and Cancel, and the Pages tab (filters, search, sort by check time).
* A background job every 5 minutes re-checks pages that changed since the last check, once a check has run or IndexNow is on, and removes the rows of deleted pages and keeps the table within its cap.
* Activation creates and checks the URL table (one per site on multisite); uninstall removes the plugin's options, transients, scheduled events and table (the table stays when "Keep data" is ticked; the Google key is always removed).
* A check cut short by its time limit carries on with the rows it had not reached; a cancelled check writes one "Cancelled:" summary to the event log.

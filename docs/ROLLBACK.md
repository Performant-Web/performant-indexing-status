# Rolling back Performant Indexing Status

This is for a site owner or an agency who wants to stop using the plugin, or go back to an earlier version. Each claim names the code that makes it.

## Going back to an earlier version

- **Version 0.1.0 is the first release.** There is no earlier zip to go back to. The ways out are the two below.
- **Stop it, keep the data:** deactivate it (Plugins → Deactivate). Nothing is lost.
- **Remove it:** untick "Keep data" first (Tools → Indexing Status, foot of the screen), then delete the plugin. See "What uninstall removes".
- **A later version:** deactivate, delete it, then upload the earlier zip from Plugins → Add New → Upload Plugin, and activate it. Check the readme changelog for that version first.

Deleting the plugin runs `uninstall.php`. Deactivating does not.

## What deactivation does

Deactivation keeps every table and option. It stops the plugin's work:

- Its WP-Cron events (hooks starting `perfindex_`) and its Action Scheduler actions (group `perfindex`) are unscheduled, so no check, IndexNow send or Google call runs. `Core\Jobs::stop_all()`, called from `Lifecycle::deactivate()`.
- The IndexNow key file stops being served (`/<key>.txt` answers 404) until the plugin is active again. `IndexNow\Key::serve()` only runs while the plugin is loaded.
- Pending batches stop; the job state stays. Reactivating brings the five-minute drain back if IndexNow was on or a check had run. `Lifecycle::activate()` → `Jobs\Drain::ensure_scheduled()`.
- The Google service-account key stays in the database while the plugin is deactivated.

## What the plugin stores

Nothing is written to the disk. Everything is in the database.

| Kind | Name | Notes |
| --- | --- | --- |
| Options | `perfindex_indexnow_on`, `perfindex_indexnow_key`, `perfindex_db_version`, `perfindex_google_key`, `perfindex_google_property`, `perfindex_state`, `perfindex_keep_data`, `perfindex_skip_patterns` | `perfindex_google_key` is the service-account key. |
| Options | every option starting `perfindex_job_` | One per background job's state. |
| Transients | `perfindex_google_token`, `perfindex_google_done`, `perfindex_robots`, `perfindex_log_error` | Cached; they expire on their own. |
| Network option | `perfindex_cleaned` | Set only by `wp performant-indexing cleanup --network`. |
| Tables (per site) | `{prefix}perfindex_urls`, `{prefix}perfindex_log` | One row per tracked page; the IndexNow and event log. |
| Scheduled work | WP-Cron hooks starting `perfindex_`; Action Scheduler actions in group `perfindex` | Removed on deactivation and on uninstall. |

Sources: `src/Lifecycle.php` (`STORED`, `create_tables()`), `src/Core/Jobs.php` (`PREFIX`, `GROUP`), `src/IndexNow/Key.php`.

## What uninstall removes

Deleting the plugin runs `uninstall.php`, which calls `Lifecycle::uninstall()`.

- **Single site:** every option, job option and transient in the table above, and all scheduled work, is deleted. The two tables are dropped unless "Keep data" is ticked. The Google key is deleted in every case.
- **Network:** each site is purged in turn, 100 at a time, honouring that site's "Keep data". The network option is then deleted. For a network too large for one request, run `wp performant-indexing cleanup --network` first, then delete the plugin.
- **A deleted site:** its tables are dropped whatever "Keep data" says.

So with "Keep data" ticked on a single site, uninstall leaves `perfindex_urls` and `perfindex_log` in place, and removes everything else, the Google key included. Ticking "Keep data" does not keep the Google key.

Sources: `src/Lifecycle.php` (`uninstall()`, `purge()`, `purge_sites()`, `uninitialize_site()`), `uninstall.php`.

## Before you delete the plugin

1. Note the IndexNow key if you use IndexNow elsewhere. Uninstall deletes it.
2. Untick "Keep data" only if you want the URL and IndexNow log tables removed.
3. Delete the plugin. Check Tools → Indexing Status is gone and that `wp option list --search=perfindex` returns nothing.
4. On a network, run `wp performant-indexing cleanup --network` first if the network is large.

## Not covered here

- Screenshots of the rollback steps (they need someone at a browser).
- Data that another IndexNow or Search Console plugin holds. This plugin does not change it.

# Roadmap

**Now: v0.1, then v0.2.** v0.1: (the free scope in SPEC §7, and every **v0.1** row of the parity table in SPEC §4). The planner fills this repo's queue with `ready` issues from SPEC.md; the developer takes the highest-priority, then oldest, pickable one (factory DECISIONS rows 90, 94 and 108).

**Build order:** Milestone 1: `Lifecycle`, the table, the indexing lab (§12), F1, F2 (with the drain and its check step, described in F4) and the Pages tab of F8. Milestone 2: F3, F4 (the drain's ping step), F5. Milestone 3: F7, F6 and the Reasons tab. Milestone 4: WP-CLI, Copy diagnostics, the multisite suite. Open questions 1 and 2 touch milestone 3 only.

**Then: v0.2** (SPEC §8b to §10b and the **v0.2** rows of §4 and §7: F9 skip patterns, F10 log download, F11 date archives). v0.2 issues do not wait for the v0.1 release (Mike, 2026-12-25), so the planner may queue them beside v0.1's. No code path of v0.2 contacts anything new.

**v0.2 build order** (after the v0.1 milestones they touch): Milestone 5: F9 (`SkipPatterns`, the setting, the inventory and hook changes; needs F1). Milestone 6: F10 (`IndexNow\LogExport`; needs F5). Milestone 7: F11 (`Urls\DateArchives`; needs F1 and F9, so the patterns apply to the new rows), then the v0.2 upgrade and uninstall checks.

**Next:** feedback from the first users, then the Pro candidates in SPEC §7 (in the Pro repo, once v0.1 ships).

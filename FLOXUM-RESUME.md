# Floxum wave — paused 2026-11-19, resume after the weekly reset (Nov 26)

Delete this file before the release commit (it lives only on `wip/floxum-wave`).

## Where things are

- **garrison**: branch `wip/floxum-wave` (local only, not pushed), 8 commits on top of
  `4f188c5`. `origin/main` has since gained `215538e` (CI announcer sync): rebase onto it first.
- **garrison-pro**: branch `wip/floxum-wave` (local only), 2 commits (`cdcb75d`, `9904fd8`) on
  top of `bba008d`. `origin/main` has since gained `40839cb`: rebase onto it first.
- Nothing pushed, tagged, released or deployed. The Command Center has not reviewed yet.

## Scores

- Floxum's review of v1.6.5: 85 (4 findings, all fixed in round 1).
- pre-floxum: round 1 = 52 predicted (24 findings) → round 2 = 83 (13 lows; 72–94 band).
  Round 2's findings are fixed in commit `a7ea5f6` except the two below. Round 3 was started
  and stopped by the pause: **run pre-floxum again first** when resuming.
  Round JSONs: Command Center notes folder, `garrison-pre-floxum-round1.json` / `-round2.json`.

## Deliberately not changed (decision for Ernest, send with the review package)

1. **Agent long-poll** (`src/Agent/Gateway.php::awaitCommands`, usleep, 25 s, one PHP worker per
   agent). Existing agents wait only 250 ms after an empty answer
   (`agent/internal/agent/httplink.go`), so the forum cannot stop holding without an agent
   release. README "Installing" now documents the worker cost. Floxum charged it low on 1.6.5.
2. **Migrations 000005–000015 stay raw with hasColumn/hasTable guards** (not `Migration::`
   helpers). 000005's docblock: MySQL issues one ALTER per column with no DDL rollback; an
   interrupted run left the extension unable to finish installing. Guards make the retry work.

## Tested so far (on the wip branch)

- PHPUnit: 73 unit, 30 integration — green on SQLite, MySQL (`dev_` prefix) and PostgreSQL 16
  (`dev_`), driver confirmed in `vendor/flarum/testing/src/integration/tmp/config.php` each time.
- phpstan clean; `npm run check-typings` 0 errors; prettier clean; JS tests pass (Node 22 with
  `--experimental-strip-types`; CI set to Node 26).
- garrison-pro's 3 unit + 6 integration tests pass against this Garrison (vendor copy swapped
  temporarily, now restored).
- Browser: local `https://garrisondev.test` (Herd, MySQL db `garrisondev`, admin password in
  `~/Herd/garrisondev-admin.txt`, both packages path-linked with `dev-main as 1.7.0/1.1.0`).
  Admin page, status page, server page, light/dark, 390 px, iOS Simulator (iPhone 17e) and
  Android emulator (Studio_Pixel). Admin actions exercised: edit + blur save, toggle, pair
  (token shown once), queued logo fetch, unpair.
- Not yet: the round-3 pre-floxum, ship-check's full pass, a real agent on dev.

## What garrison-pro reads from Garrison (the contract this wave changed)

- **JS, forum** — `ext:ernestdefoe/garrison/forum/api` (default-exported object, `version: 2`):
  `registerPanel`, `command`, `awaitCommand`, `refresh`, `subscribe`, `byId`, `bytes`, `duration`.
  Replaces `globalThis.Garrison` and `globalThis.GarrisonPanelQueue` (both removed).
- **JS, admin** — `ext:ernestdefoe/garrison/admin/api`: `registerAdminSlot`, `awaitCommand`.
  Replaces `globalThis.GarrisonAdminQueue` (removed). Slots still receive plain rows:
  `page` {identities, servers, onchange}, `host` {agent, servers, onchange},
  `server` {server, schedules, identities, onchange}; same keys as the old admin endpoint
  (agent rows keep `servers` = count beside `serverCount`).
- **HTTP** — still `POST /api/garrison/servers/{id}/command` (unchanged).
  `GET /api/garrison/commands/{id}` is GONE: now `GET /api/garrison-commands/{id}` (JSON:API);
  pro's Provision uses `awaitCommand` from the admin API instead.
  `GET /api/garrison/admin/state` and the `/garrison/admin/agents|servers` writes are GONE:
  JSON:API `garrison-agents`, `garrison-servers`, `garrison-incidents`, `garrison-schedules`,
  `garrison-identities`. Pro's own routes (`/garrison/admin/schedules…`, `/identities/{id}`,
  playtime, leaderboard, identity) are untouched.
- **PHP** — `Dispatcher::queue()` signature unchanged; refusals are now
  `PermissionDeniedException` (403) / `ModelNotFoundException` (404) instead of
  `ValidationException` (pro's Runner catches Throwable, fine). New `queueAsSystem()` (pro's
  schedule runner could use it instead of user 1 — a pro follow-up). Models, `Tracker::MAX_SESSION_SECONDS`,
  `Edition::enablePro()` unchanged; `Edition::isProVerb()` removed (no callers).
- **Composer** — Garrison 1.7 `conflict: ernestdefoe/garrison-pro <1.1.0`; pro 1.1 requires
  `ernestdefoe/garrison ^1.7.0`. Release Garrison first, then pro; pro's `composer.lock` needs
  updating once 1.7.0 is on Packagist.

## To resume

1. Rebase both wip branches on `origin/main`; check `get_usage` first (65% weekly rule).
2. Run pre-floxum on HEAD; fix what it finds (except the two items above unless Ernest decides).
3. Full ship-check; tests on all three databases again.
4. Send the Command Center the commit ranges (both repos), the pre-floxum score, the test
   results and the two decisions; wait for approval.
5. After approval: delete this file, merge to main, release Garrison (feat → 1.7.0), deploy,
   then garrison-pro 1.1.0; edonline changelog only; KB article update (admin moved to JSON:API,
   logo fetch now queued, free-edition server picker).

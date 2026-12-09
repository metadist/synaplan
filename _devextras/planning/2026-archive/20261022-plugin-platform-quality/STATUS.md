> **Archived 2026-12-08.** Every step is on `main`: PQ0 [#2644](https://github.com/metadist/synaplan/pull/2644), PQ1 [#2719](https://github.com/metadist/synaplan/pull/2719), PQ2 [#2720](https://github.com/metadist/synaplan/pull/2720), PQ3 [#2722](https://github.com/metadist/synaplan/pull/2722), PQ5 [#2648](https://github.com/metadist/synaplan/pull/2648), PQ6 [#2649](https://github.com/metadist/synaplan/pull/2649), and PQ4 in the pull request that moved this folder. J-PQ-1, J-PQ-4 and J-PQ-6 are walked below. Not walked: J-PQ-2 (`synaplan-charts`), J-PQ-3 and J-PQ-5. The J-PQ-1 walk found that the page header and the menu entry stay English; that follow-up is handed to row 43, hosted plugins.

# Plugin platform quality — status

Step log for [`00_master_plan.md`](./00_master_plan.md). A walk, a count
and a CI run are entries here, not chat messages.

## Steps

| Date | Step | Pull request | State | Notes |
| ---- | ---- | ------------ | ----- | ----- |
| 2026-10-22 | PQ0 | [#2644](https://github.com/metadist/synaplan/pull/2644) | merged | plan |
| 2026-10-24 | PQ5 | [#2648](https://github.com/metadist/synaplan/pull/2648) | merged | `thinking_seconds` is the server measurement; the length formula is gone |
| 2026-10-24 | PQ6 | [#2649](https://github.com/metadist/synaplan/pull/2649) | merged | one `FilesTable.vue`, `table-fixed` |
| 2026-10-24 | PQ1 | [#2719](https://github.com/metadist/synaplan/pull/2719) | merged 2026-10-24 | All Checks Passed on run [40119393572](https://github.com/metadist/synaplan/actions/runs/40119393572). Copilot round 1: `plugins-format` entrypoints, fixed in the follow-up commit. Synaform's controller, HTML preview and page stay outside PHPStan and ESLint until its split (row 43, HP8) |
| 2026-10-24 | PQ2 | [#2720](https://github.com/metadist/synaplan/pull/2720) | merged 2026-10-24 | tested tar, native arm64, no short-commit tag |
| 2026-10-24 | PQ3 | [#2722](https://github.com/metadist/synaplan/pull/2722) | merged 2026-10-24 | locale files and `t()` |
| 2026-12-08 | PQ4 | the pull request that moved this folder | in review | `PluginManifestRoutesTest` and `BundledPluginsAreTestedTest`; a controller test each for castingdata and hello_world; the castingdata, Synaform and serper_search tests moved from `tests/Unit/Plugin/` and `tests/Integration/Plug/` to `tests/Plugin/<Namespace>/`; the manifests of hello_world (1 route), Synaform (4) and synascriber (1) list the routes they were missing; "Checks and tests" in `plugins/README.md` and a paragraph in `docs/DEVELOPMENT.md` |

## Baselines

| Date | What | Value | Source |
| ---- | ---- | ----- | ------ |
| 2026-10-22 | Plugin PHP under `plugins/*/backend` | 4 plugins; php-cs-fixer over `backend/` sees 3,302 files and none of them; over `/plugins/synascriber/backend` it sees 14 files, 1 out of style | `make -C backend lint`; `php-cs-fixer fix --dry-run /plugins/synascriber/backend` |
| 2026-10-22 | Plugin JavaScript | 1,254 lines in four plugins, never linted | `wc -l plugins/*/frontend/*.js plugins/*/frontend/*/*.js` |
| 2026-10-22 | PHPStan findings in plugins | not counted yet (PQ1 commit 1 records it) | — |
| 2026-10-22 | Transcriber image tags today | `latest`, `<version>`, `<major>.<minor>`, short sha; published by a second build under QEMU | `ci.yml` `transcriber-publish` |
| 2026-10-22 | Thinking header after reload | `max(3, floor(length / 100))` seconds; a 4,900–4,999-character block reads "49 seconds" | `frontend/src/utils/messageMapper.ts:215`; #2619 |
| 2026-10-22 | Files desktop table | two copies in `FilesView.vue` (2,989 lines), automatic layout, no bound on the name column | `FilesView.vue` ~955 and ~1329; #2606 |
| 2026-12-08 | Manifest routes against the router | 7 plugins; 6 routes declared but not listed (hello_world 1, Synaform 4, synascriber 1), none listed but missing; after PQ4 all equal | `PluginManifestRoutesTest` |
| 2026-12-08 | Plugin tests under `backend/tests/Plugin/<Namespace>/` | before PQ4: 3 of 7 plugins (Synafastbill, Synamail, SynaScriber); after: 7 of 7 (CastingData 2, HelloWorld 1, SerperSearch 1, Synafastbill 5, Synaform 2, Synamail 1, SynaScriber 14 test classes) | `BundledPluginsAreTestedTest` |
| 2026-12-08 | Lint and analysis with plugins inside | php-cs-fixer: 0 of 5,269 files to fix; PHPStan: no errors; `tests/Plugin`: 265 tests | `make -C backend lint`, `make -C backend phpstan`, `bin/phpunit tests/Plugin` |

## Walks

All on the local dev stack on 2026-12-08 (branch of PQ4 on `main`
`3f2e81f04`), headless Chromium, signed in as `admin@synaplan.com`.
synascriber and hello_world were installed for user 1 for the walk; that
is not a committed default. The videos, screenshots and the check log
(86 checks, none failed) are attached to the PQ4 pull request.

- **J-PQ-1, walked.** Settings → Appearance → Deutsch; the rail's Apps
  group → Meeting notes: the plugin reads "Mitschrift" and "Ihre
  Mitschriften", no raw key. Back through history to Appearance →
  Français, forward: "Notes de réunion", "Vos notes de réunion",
  "Réglages", no raw key, and a marker set on the page survived, so the
  switch needed no reload. Undo: English, forward: "Meeting notes", "Your
  meeting notes". The Speech card says the speech server is not reachable,
  which is true on this stack. **Finding:** the header Synaplan draws
  above the plugin ("Meeting notes" and its subtitle) and the plugin's
  menu entry stay English in every language: `PluginView.vue` and the
  sidebar take them from the manifest's `displayName` and `description`,
  which have no locale. D7 keeps plugin copy in the locale files, so the
  fix is a contract decision; handed to row 43.
- **J-PQ-6, walked.** Five transcripts named like `Mitschrift 2026-10-11-18-01
  availableexplosionsesposedownstairs 1.md` uploaded on Files. At 320, 640,
  768, 1024 and 1440 px, light and dark: the page never scrolls sideways;
  every row stays inside the card; a card list at 320 px and the table from
  640 px; Size from 768 px, Uploaded from 1024 px; names cut with an
  ellipsis (all five below 1440 px, four of five at 1440 px) and the full
  name as the cell's title; row actions inside the card and the viewport.
  Undo: the five files deleted, the empty library shown. Found on the way,
  outside this plan: files picked before the page's first loads finish
  bring up "After reloading the page, 5 selected file(s) were lost"
  although nothing reloaded (`FilesView.vue` reads the saved selection
  only after it awaits four loads).
- **J-PQ-4, walked from the run records.** `main` run
  [47672193750](https://github.com/metadist/synaplan/actions/runs/47672193750)
  built `77cccac75` and published `ci-77cccac75…-amd64`
  (`sha256:faa90d53…`) and `-arm64` (`sha256:f3865a4f…`). The `v6.1.0` run
  [47682412888](https://github.com/metadist/synaplan/actions/runs/47682412888)
  skipped "Build Docker Image" and "Transcriber Sidecar (Node)" and
  published the manifest. `docker buildx imagetools inspect
  ghcr.io/metadist/synaplan-transcriber:6.1.0` lists exactly `linux/amd64`
  `sha256:faa90d53…` and `linux/arm64` `sha256:f3865a4f…`, the two
  `ci-<sha>` images.
- **PQ4 exit check.** With castingdata's `/test-connection` changed to
  `/test-conection` in the working tree, `PluginManifestRoutesTest` failed
  and named both sides: `POST /api/v1/user/{userId}/plugins/castingdata/test-connection`
  declared but not listed, and `…/test-conection` listed but not declared.
  The change was reverted.
- **Not walked.** J-PQ-2 belongs to the openDesk e2e in `synaplan-charts`.
  J-PQ-3 needs a throwaway pull request that is red, then green; none was
  opened. J-PQ-5 needs a model that streams reasoning; this stack has no
  provider key and the test model streams none.

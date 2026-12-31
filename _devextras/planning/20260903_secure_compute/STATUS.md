# Status — Secure Compute

Track 5 of [`../20260903_roadmap.md`](../2026-archive/20260903_roadmap/20260903_roadmap.md). Plan of record:
[`00_master_plan.md`](./00_master_plan.md). **Decision checklist (§0) ticked 2026-09-03.**

Checked 2026-12-31 against `main` (`8b610a0f1`). The sidecar, PHP client,
run card, workspaces, egress proxy, reapers, T1 hardening and the public
docs are on `main`. Local `make up` starts the sidecar and turns file work
and workspaces on. Website fetches stay off until an operator turns
`COMPUTE.EGRESS_ENABLED` on together with the sidecar's
`COMPUTE_EGRESS_ENABLED`. The leftover is operations: CI signing of the
compute images (CP29), T2 evidence, the staging rehearsal, and a platform
runbook correction.

## Steps

| Sprint / step | Branch / repo | State | Notes |
| ------------- | ------------- | ----- | ----- |
| A0 Spike & threat model | `sidecars/synaplan-compute` | done | Go/no-go: **own Go sidecar**. Threat model + HostConfig dump. |
| A1 Runner MVP | same | done | Health, auth, Python/Node images, `TestHostConfigHardening`, hostile corpus scripts. |
| A2 Workspaces & tiers | same | done | Workspace layout + contract fixtures. PHP never mounts `docker.sock`. |
| A3 Freeze | `main` (#1860) | done | Protocol 1 fixtures vendored + checksums; compose profile `compute`. |
| B1 Client & capability | `main` (#1860) | done | FeatureModule `compute`, `ComputeClient`, `code_run`, run card, artefacts as `BFILES` `source=compute`. |
| B2 Tools & policy | `main` (#1860) | done | `code_execution` is offered only with `compute:run`. Write-class / unattended default `approve`. |
| B3 Workspaces & egress | `main` (#1870, later B4) | done | Workspaces and egress flags exist. The egress proxy shipped with B4. A default sidecar still reports `features.egress: false` until `COMPUTE_EGRESS_ENABLED` is on. `COMPUTE.EGRESS_ENABLED` stays off by default. |
| B4 Hardening & GA | `main` (#2015, #2016, #2017, #2021, #2022) | code done | Status card, reapers, `REQUIRE_TIER` gate, egress proxy, nightly T1 load, published 1.0.0 run-image digests (#2021), local compose starts file work (#2022). |
| CP29 — sign and release compute images in CI | — | open | CI change. Images were published once by hand. |
| T2 gVisor node + nightly evidence | operations | open | Platform has a compute-node runbook. The T2 nightly leg stays off until `COMPUTE_T2_NIGHTLY_ENABLED=true` and a self-hosted gVisor runner exists. Hostile corpus on T2 is not filed. |
| CS24 — docs-site pages | `synaplan-docs` | done | `docs/modules/compute.md` and `docs/compute-sidecar.md`. |
| CS25 — platform runbook | `synaplan-platform` | open | `docs/COMPUTE-NODE.md` still says the sidecar reports `features.egress: false`. |
| Staging rehearsal + J-CP-1 walk | operations | open | Ten-run flag rehearsal and the CSV → card → PNG walk on staging. |

## Decisions

| Date | Decision |
| ---- | -------- |
| 2026-09-03 | Track created from the September 2026 partner feedback; order fixed in the roadmap. |
| 2026-09-03 | All 16 checklist rows accepted; two tightened: row 6 ships **Python + Node** images in v1 (LibreOffice v2); row 14 makes **T2 (gVisor) on a separate compute node mandatory** before enabling on Synaplan Cloud. |
| 2026-09-03 | Open questions resolved: Go; adopt an OSS runner only on A0-proven parity (isolation ≥ T1, push/pull, egress policy, multi-arch, permissive license, no mandatory extra infra); `sh` allowed inside the sandbox; interactive default `auto`, unattended `approve`. |
| 2026-09-03 | Persistent user workspaces and per-run egress allow-lists stay in B3 (default off). |
| 2026-09-07 | **UX contract.** J-CP-1/2: chat-native run card, quota as a sentence, no new page. Wireframe `compute-run-card.md`. |
| 2026-09-10 | A0–A2 land in this repo under `sidecars/synaplan-compute`. No PHP integration in Wave 4. |
| 2026-09-10 | A0–A2 merged to `main` as [#1774](https://github.com/metadist/synaplan/pull/1774). |
| 2026-09-10 | **Wave 5 decisions ticked:** Desktop is not the compute runtime. A3 + B1–B4 stay the next compute strain after Tools S5. `code_run` is write-class / unattended default `approve`. Cloud stays off until T2 on a compute node. Born as a feature module when B1 starts. |
| 2026-09-13 | Research [`01_compute_vs_headless_desktop.md`](../2026-archive/20260910-wave5-architecture-research/01_compute_vs_headless_desktop.md) §7: rows 1–4 and 6 settled (Desktop ≠ runtime; compute-node vocabulary; B1–B4 stay Wave 5; headless Desktop is a Desktop backlog item, not compute; doc stays in this repo). Row 5 (Wave 5 marketing name) stays open. |
| 2026-09-13 | **Compose (CP30):** opt-in `compute` profile builds `sidecars/synaplan-compute` and mounts `docker.sock` **only** on that service. Backend/worker `COMPUTE_URL`/`COMPUTE_TOKEN` stay empty unless the operator sets them. |
| 2026-09-14 | Review follow-up on #1860: unique artefact names, refuse oversized tool input, grant `compute:run` with `desktop:messages`/`desktop:files` (no `*`), enforce concurrent/CPU quotas, cancel the sidecar on PHP wait timeout, unique multipart names, fail missing inputs, document docker GID + runtime-image preload. Workspace MB stays B3. |
| 2026-09-14 | B1/B2 merged as #1860. B3 starts on `feat/wave5-compute-b3` (workspaces + egress, both default off). |
| 2026-09-14 | B3 merged as [#1870](https://github.com/metadist/synaplan/pull/1870) (workspaces + egress behind default-off flags, SSRF widening, fail-closed approval gating, sidecar nested listing + quota). |
| 2026-09-18 | **B3 repo-local scope closed (CS18–CS23 on `main` via #1870).** STATUS corrected (was stale): flags seeded `0`, J-CP-2 verified against the shipped UI. **Not closed:** exit criterion 2 (working egress — CP22 proxy not built, `features.egress=false`) and criterion 4 (docs-site page — CS24 `synaplan-docs` + CS25 `synaplan-platform`, both excluded from #1870). Nothing silently dropped: egress rides with B4/sidecar work, docs with their repos. Corrected after Copilot review on #2009. |
| 2026-12-31 | Plan text refreshed against `main`. A0–B4 code is shipped. Remaining: CP29, T2 evidence, staging rehearsal, CS25 runbook. |

## Review log

**2026-12-31 (plan refresh):** B4 PRs #2015–#2017 are on `main`. Run images
are pinned to published 1.0.0 digests (#2021). CS24 pages exist on the docs
site. `docs/COMPUTE.md` describes the shipped flags, including egress as a
separate switch that stays off. Open items are listed in the step table
and in [`TODO_CODER.md`](./TODO_CODER.md).

**2026-09-19 (fixture values, not a protocol change):** `health.json`
fixtures (both sides, byte-identical) now carry the published 1.0.0 image
digests instead of placeholders; both `CHECKSUMS.sha256` ledgers
recomputed. Wire shapes untouched — decode suites green on both sides.

**2026-09-19 (B4 CS32 — success criteria evidence):** checked against §10
plus the B4 additions. T1 evidence is in hand; T2/staging rows stay open
until the compute node and a release tag exist.

| # | Criterion (§10) | State 2026-12-31 | Evidence |
| - | --------------- | ---------------- | -------- |
| 1 | Hostile corpus contained on T1 and T2 | T1 done, T2 open | T1: sidecar tests and the egress refusal matrix. T2: needs the gVisor runner (`COMPUTE_T2_NIGHTLY_ENABLED`, compute-nightly.yml T2 leg). |
| 2 | XLSX recalculation returns a downloadable XLSX | Done (dev) | `_devextras/testing/compute/xlsx-recalc.sh`. Run images are pinned to published 1.0.0 digests. |
| 3 | No `compute:run` scope ⇒ no `code_execution`; assistant without `code_run` never plans it | Done | `GatewayCodeExecutionToolTest`, `AssistantSkillGateTest`. |
| 4 | Scheduled task pauses for approval, runs after approval, audit complete | Tests done, staging open | `SavedTaskComputePauseTest` green; manual staging run pending. |
| 5 | Flag off / URL unset: gate green, snapshots untouched, `code_execution` unavailable, no `docker.sock` in PHP | Done | `check-no-docker-sock.sh` in the Compute Sidecar CI job; local rollback rehearsal 2026-09-19. |
| 6 | Contract fixtures identical in both repos | Done | `TestFixtureChecksums` (Go) + `ComputeContractFixtureTest` (PHP). |
| 7 | J-CP-1 walked (CSV → card → PNG, quota sentence) | Open | Walk it on staging. |

**2026-09-19 (B4 CS33 — rollback rehearsal, local):** flag on → `COMPUTE.ENABLED=0`
→ both reaper commands exit idle (SUCCESS, no work); `/api/v1/compute/*`
answers 404; System status card reads OFF with the disabled sentence;
`--profile compute down` → features payload degrades (`reachable:false`,
counts kept), page stays HTTP 200, no 500 anywhere. Planner/gateway
disappearance is covered by unit tests (`AssistantSkillGateTest`,
gateway suites); the ten-run staging rehearsal in §2.6 stays an ops item.
Rollback section added to `docs/COMPUTE.md`.

**2026-09-03 (first pass):** master plan drafted against the verified
codebase state (see roadmap §5).

**2026-09-03 (second pass):** all §0 rows ticked via the product-owner
questionnaire; open questions converted into the master plan's decisions table;
sprint files written. Next: technical plan review (roadmap §7 step 3).

**2026-09-07 (UX contract):** results stay in the thread. See
[`../2026-archive/20260907_ux_user_flows/20260907_ux_user_flows.md`](../2026-archive/20260907_ux_user_flows/20260907_ux_user_flows.md) §5.5.

**2026-09-10 (Wave 4 implementation):** sidecar A0–A2 implemented and merged
to `main` as #1774. Phase B waits on the approval policy (this wave) being
enabled in production.

**2026-09-10 (review):** Egress allow-lists stay Wave 5 (B3); A1/A2 do not
implement network policy. PHP still never mounts `docker.sock`.

**2026-09-10 (review follow-up):** `safepath` now `openat`+`O_NOFOLLOW`s every
component including the root; chown uses sandbox uid + service gid so `/out`
listing stays readable; `ValidateHardened` rejects `Env`, recursive binds, and
symlink mount sources; artefact list I/O errors return `500` instead of `200 []`.

# TODO — compute leftovers that need a human

The B4 code track is on `main`. Everything below needs infrastructure,
a CI change, another repository, or staging access. Plan text refreshed
2026-12-31. Do not treat this file as a licence to start new feature work.

## 1. Sign and release the compute images in CI (CP29)

The 1.0.0 run images were published once by hand
([#2021](https://github.com/metadist/synaplan/pull/2021)) and pinned in
`internal/images/map.go`. CP29, signing and a release job in CI, never
landed.

1. Add the release job that builds and signs all three images with cosign:
   `ghcr.io/metadist/synaplan-compute` (the sidecar),
   `ghcr.io/metadist/synaplan-compute-python`, and
   `ghcr.io/metadist/synaplan-compute-node`. A3 requires that set.
2. Keep the `@sha256:` pins in `map.go`.
3. Re-run `_devextras/testing/compute/xlsx-recalc.sh` against the release
   as the smoke proof.

Ask first: this is a CI change.

## 2. T2 gVisor node + evidence (the hard gate for Cloud)

1. Confirm the compute node from the private platform runbook, with
   `runsc` installed and `COMPUTE_TIER=gvisor`.
2. Set the repo variable `COMPUTE_T2_NIGHTLY_ENABLED=true` once a
   self-hosted `gvisor` runner exists, so the T2 nightly leg activates.
3. Collect and file in `STATUS.md` (criterion 1): `/v1/health` showing
   `tier=gvisor`, hostile-corpus result, one load-mix summary.
4. Cloud enablement per instance: seed `COMPUTE.REQUIRE_TIER=gvisor` and
   verify `COMPUTE_URL` does not resolve to a web host (runbook check
   from `docs/COMPUTE.md`).

## 3. CS25 platform runbook

CS24 is done: the docs site has `docs/modules/compute.md` and
`docs/compute-sidecar.md`.

**CS25** (`synaplan-platform`, private): `docs/COMPUTE-NODE.md` still says
the sidecar reports `features.egress: false`. Update the runbook to the
shipped proxy, keep egress off until an operator turns it on, and keep
the separate-node rule and the `REQUIRE_TIER=gvisor` seed.

## 4. Platform ops gaps

- `synaplan-platform/compute/install.sh` creates `scratch/` + `workspaces/`
  as root. The nonroot sidecar cannot write those directories until they
  are chowned. Confirm ownership on the node before the first run.
- Schedule the two reaper commands in the platform cron:
  `app:compute:reap-runs` (every ~5 min) and
  `app:compute:expire-workspaces` (daily).
- The installer still writes `COMPUTE_IMAGE_PYTHON/NODE` as local `:local`
  tags. Production pins live in `map.go`. Align the node with the published
  digests when CP29 lands.

## 5. Staging rehearsal + J-CP-1

1. Ten-run rehearsal: flag on → ten runs → flag off; assert catalog loses
   `code_run`, gateways stop offering `code_execution`, routes 404,
   reapers idle-exit, history/artefacts stay readable, Workspace shows
   not-available (local rehearsal already covered the flag/profile halves).
2. Walk J-CP-1 end to end (CSV → card → previewable PNG + quota sentence).
3. Manual saved-task pause → approve → resume run for criterion 4.

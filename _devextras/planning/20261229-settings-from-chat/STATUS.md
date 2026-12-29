# Settings from the chat (row 62) — status

Plan: [`00_master_plan.md`](./00_master_plan.md).
Issue: [#3411](https://github.com/metadist/synaplan/issues/3411).

Written 2026-12-29. The owner asked for the plan only. Nothing is built,
and every decision in §0 (D1–D13) is open. SC0 needs none of them.

| Step | Class | State | Notes |
| ---- | ----- | ----- | ----- |
| SC0 | backend-only | not started | needs no decision; no behaviour change |
| SC1 | backend-only | not started | needs D1, D2, D3, D9, D11 |
| SC2 | ota-candidate | not started | needs SC0, SC1, D8, D9, D12; the first step a person can use |
| SC3 | ota-candidate | not started | needs SC2, D10 |
| SC4 | ota-candidate | not started | needs SC3, D4 |
| SC5 | backend-only, migration | not started | needs SC3 walked and the owner's word |
| SC6 | ota-candidate | not started | needs SC3, D6; one pull request per area |
| SC7 | ota-candidate | waits | row 52 S2 for agents; a prompt service for task prompts |
| SC8 | — | parked | D5; needs an API key scope |
| SC9 | — | parked | D8; needs its own design |

## Decisions

None yet.

## Log

- 2026-12-29: plan written from a read of `main` at `b2979ed64`. No code
  was changed and nothing was run.
- 2026-12-29: seven review comments on the pull request checked against
  the code; all seven held. The plan's change log lists what moved.
  SC2 now carries the audit tab's part.
- 2026-12-29: one more review comment, on D9: the audit log holds no
  content. The entry now names the changed fields and no value; old and
  new values stay in the form stored with the run.

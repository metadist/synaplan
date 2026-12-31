# Status — developer backend

Plan: [`00_master_plan.md`](./00_master_plan.md).
Findings: [`01_findings.md`](./01_findings.md).
Steps: [`02_steps.md`](./02_steps.md).
Review: [`03_review.md`](./03_review.md).

Written 2026-11-09. The first draft was reviewed against the code the
same day (`03_review.md` §2). Copilot's review of that draft, and the
decision that one model is an option rather than the product, are in
`03_review.md` §5 and §6. No product code. §8 of the master plan is
unticked. No step starts until the owner ticks the decisions that step
names.

| Step | State | Notes |
| ---- | ----- | ----- |
| CB0 | revised 2026-11-09 | this folder, row 45. Two modes, Developer backend page |
| CB1 | not started | needs D1, D5, D15 |
| CB2 | not started | needs D2, D3, D4, D11, and CB1 on `main`. Capture the Pi and OpenCode `User-Agent` first |
| CB3 | not started | needs D6, D7, D13, and CB1–CB2 on `main`. Copy reviewed before the component |
| CB4 | not started | needs D8, D14, and CB2 |
| CB5 | not started | needs D9 and CB3. No lock control |
| CB6 | not started | needs D10; docs site PR waits for CB3 on `main` |
| A1–A8 | not started | operator checklist, after the matching step is deployed |

## Open questions

Q1 and Q2 in `03_review.md` §3. Q3 and Q4 are decided in §6. Q1 is
checked again in the week CB3 is written. Q2 is answered by the capture
in CB2, before that code is committed.

## Walks

None yet.

## 2026-12-31: Kilo Code with GLM 5.3

The owner asked to continue this plan with Kilo Code first and GLM 5.x on
TensorX. It was built under row 61
([its status](../20261222-coding-agents/STATUS.md)), and settles three
things here: a developer connects with one command instead of a page of
setup blocks (CB3), the model list carries the window (CB1's D5), and the
client's name is read from the request (CB2). Two modes and the Developer
backend page are not started and still need their decisions.

## 2026-12-22: row 61

[Row 61](../20261222-coding-agents/00_master_plan.md) plans the coding
clients as a whole: four first-class clients, a policy file, a session
log. Its D5, which the owner took on 2026-12-22, says that this row
waits behind its steps CA1–CA5, and that three small parts move there:
the client's name from the
`User-Agent` (D8 here), the window on `GET /v1/models` (part of D5 here),
and the setup blocks of CB3, for Claude Code, Grok Build, Kilo Code and
OpenCode. The two modes, the one-model mode, the statistics and the group
default stay here.

What changed in the clients since 2026-11-09 is in row 61's
[`01_findings.md`](../20261222-coding-agents/01_findings.md) §9:

- Q1 of `03_review.md` §3 (which model variables Claude Code reads) and
  Q2 for OpenCode (its `User-Agent`) are answered by row 61's walk, CA2.
- `CLAUDE_CODE_MAX_CONTEXT_TOKENS` now declares a window to Claude Code,
  so D7's sentence for the Claude Code block has to change before CB3 is
  written.

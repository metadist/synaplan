# Coding agents (row 61) — status

Plan: [`00_master_plan.md`](./00_master_plan.md).
Findings: [`01_findings.md`](./01_findings.md).
Steps: [`02_steps.md`](./02_steps.md).

Written 2026-12-22. No product code. §0 of the plan is unticked: D1–D15
are proposals. CA1 needs no decision and can start. Every other step
waits for the rows it names.

| Step | Class | State | Notes |
| ---- | ----- | ----- | ----- |
| CA0 | docs | in review | this folder, row 61 |
| CA1 | backend-only | not started | no decision needed; lists the variables for `synaplan-charts` |
| CA2 | docs | not started | needs D2. Answers Q1–Q9 and corrects the findings |
| CA3 | ota-candidate | not started | needs D2, D3, D5, and CA2 |
| CA4 | backend-only | not started | needs D5, and CA2 |
| CA5 | ota-candidate | not started | needs D6, D7, D11, and CA2, CA3 |
| CA6 | ota-candidate, schema | not started | needs D8, D9, D10 and the table's columns; CA1 |
| CA7 | docs | not started | needs D3, D4, D15, and CA3, CA5 |
| CA8 | — | waits | D12 and a legal read |
| CA9 | — | waits | CA2's answer to Q6 |
| CA10 | — | waits | `ChatModelGateways` in VS Code Stable |

## How the plan came about

2026-12-22, in one conversation with the owner:

1. The owner asked whether OpenHands should be integrated. Answer:
   connect, do not embed. OpenHands can use Synaplan as its model and as
   an MCP server by configuration (findings §6, §7).
2. The owner asked whether Synaplan can take over Claude Code completely,
   "maybe even as a mitm proxy", and whether to include a coding agent
   framework or be the first choice for Grok Build or Claude Code.
   Answer: yes to the takeover through the client's own policy file, no
   to the proxy, no to a framework inside Synaplan (findings §2, §3, §7).
3. The owner set the focus: two frontier clients, two open-source ones,
   VS Code as a possible first place, a small team. The plan was cut to
   that (D2, D4, D13).

## What is read and not run

Every fact about a client in `01_findings.md` comes from its vendor's
pages on 2026-12-22. These were not confirmed word for word and are
marked for CA2:

- `ANTHROPIC_SMALL_FAST_MODEL` deprecated (read from a summary).
- The paths of Kilo Code's managed directory (in its source, not in its
  docs).
- Grok Build's default wire format and its sandbox (from a repository
  last synced on 2026-09-29).
- That nothing in Grok Build forces all model traffic to one address
  (nothing was found; that is not proof).
- VS Code's gateway policy (merged, not released).

## Walks

None yet.

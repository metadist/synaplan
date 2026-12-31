# Coding agents (row 61) — status

Plan: [`00_master_plan.md`](./00_master_plan.md).
Findings: [`01_findings.md`](./01_findings.md).
Steps: [`02_steps.md`](./02_steps.md).
Handoff: [`03_handoff.md`](./03_handoff.md).

Written 2026-12-22. Decided the same day: the owner took D1–D13 as
proposed. D14 and D15 are open. CA1 is merged. CA2 started on
2026-12-31 with a Kilo Code walk on macOS; the other three clients, and
the rest of the Kilo walk, are still open. The next agent starts from
the handoff.

| Step | Class | State | Notes |
| ---- | ----- | ----- | ----- |
| CA0 | docs | merged 2026-12-22 | #4028: this folder, row 61 |
| CA1 | ota-candidate | merged 2026-12-22 | #4064: one variable for each of the 18 settings. The class is `ota-candidate`, not `backend-only`, because the admin page shows a pinned setting as locked. `deploy/compose.yaml` forwards all 18 since the same day, on the owner's word. The chart learns the group in `synaplan-charts` #167 (open) |
| CA2 | docs | in progress | Kilo Code walked on macOS 2026-12-31 (findings §11). Claude Code, Grok Build and OpenCode not walked. Q1–Q4 and Q6–Q9 still open. Q5 answered for Kilo only |
| CA3 | ota-candidate | not started | its decisions are in; needs CA2 |
| CA4 | backend-only | not started | its decision is in; needs CA2 |
| CA5 | ota-candidate | not started | its decisions are in; needs CA2, CA3 |
| CA6 | ota-candidate, schema | not started | its decisions are in and the table is approved (D10); the columns come with its pull request; needs CA1 |
| CA7 | docs | not started | needs D15, and CA3, CA5 |
| CA8 | — | waits | D12 is decided: it waits for the legal read |
| CA9 | — | waits | CA2's answer to Q6 |
| CA10 | — | waits | `ChatModelGateways` in VS Code Stable |

## Decisions

2026-12-22, the owner, in a questionnaire of ten questions. Each answer
was the plan's proposal.

| Rows | Answer |
| ---- | ------ |
| D1, D13 | Park all of them: no agent of our own, no OpenHands inside Synaplan, no inbound `/v1/responses`, no endpoint that decides each tool call, no OpenTelemetry intake |
| D2 | Kilo Code and OpenCode, next to Claude Code and Grok Build |
| D3 | First-class means the five things |
| D4 | No VS Code extension of our own |
| D5 | Row 45 waits behind CA1–CA5 |
| D6, D7 | The policy file, and no proxy |
| D8, D10 | Yes, as an organisation's choice. The table is approved |
| D9 | The developer reads their own session; an administrator exports, and the export is recorded |
| D11, D12 | On the hosted service the developer's own key, until the legal read. The developer's own plan waits for the same read |
| D14, D15 | Not ticked. Open |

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

2026-12-31, the owner asked to install Kilo with Synaplan as the
provider, then to save the walk in this plan so another agent can finish
the work. The Kilo CLI walk is in findings §11. CA2 is not done.

## What is read and not run

Every fact about a client in `01_findings.md` comes from its vendor's
pages on 2026-12-22, except §4.2 and §11, which the Kilo walk corrected.
These were not confirmed word for word and are marked for CA2:

- `ANTHROPIC_SMALL_FAST_MODEL` deprecated (read from a summary).
- The paths of Kilo Code's managed directory (in its source, not in its
  docs). The walk did not write `/etc/kilo` or the macOS managed
  directory.
- Grok Build's default wire format and its sandbox (from a repository
  last synced on 2026-09-29).
- That nothing in Grok Build forces all model traffic to one address
  (nothing was found; that is not proof).
- VS Code's gateway policy (merged, not released).

## Walks

- 2026-12-22, J-CA-1 (CA1), dev stack, headless browser, both themes:
  with `FEATURE_MESSAGES_GATEWAY_ENABLED` and
  `CONFIG_MESSAGES_GATEWAY_WEB_SEARCH_MODE` set, the Coding clients page
  locks both settings and names each variable, and the settings next to
  them still save. Without the variables nothing is locked.
- 2026-12-22, `deploy/compose.yaml`: `docker compose config` with three of
  the variables in an env file hands all 18 names to the backend, the
  worker and the scheduler, the unset ones empty. Not started as a stack
  by hand; CI starts it from `deploy/selfhost.env.example`.
- 2026-12-31, Kilo Code CLI 7.8.40 (bundled with Desktop 1.0.1), macOS,
  dev stack. Findings §11. Connect, work, identify and models were
  walked on both routes. MCP, pin, telemetry, image, cancel, Desktop
  GUI, the VS Code extension and Linux were not.

### CA2 table so far

| Client | Connect | Work | Identify | Models | MCP | Pin | Other traffic | Version |
| ------ | ------- | ---- | -------- | ------ | --- | --- | ------------- | ------- |
| Kilo Code | yes, both routes, macOS CLI | yes: read, edit, run, stream, one tool call | yes: `Kilo-Code/7.8.40`, `x-title`, `x-session-id` | list needs a key; no window; mixed kinds | not walked | not walked | not walked | CLI 7.8.40, Desktop 1.0.1 |
| Claude Code | not walked | | | | | | | |
| Grok Build | not walked | | | | | | | |
| OpenCode | not walked | | | | | | | |

Q5 for Kilo: Chat Completions is the route that worked with Coding
clients still off. Messages needs that switch and a provider key.

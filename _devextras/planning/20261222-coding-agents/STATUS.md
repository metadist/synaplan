# Coding agents (row 61) — status

Plan: [`00_master_plan.md`](./00_master_plan.md).
Findings: [`01_findings.md`](./01_findings.md).
Steps: [`02_steps.md`](./02_steps.md).
Handoff: [`03_handoff.md`](./03_handoff.md).

Written 2026-12-22. Decided the same day: the owner took D1–D13 as
proposed. D14 and D15 are open. CA1 is merged. CA2 started on
2026-12-31 with a Kilo Code walk on macOS. The same day the owner asked
for Kilo Code first and complete: that is the pull request that adds
`docs/KILO_CODE.md`, with the Kilo and OpenCode part of CA3 and the
window of CA4 (see "Kilo Code first" below). Claude Code and Grok Build
are still open. The next agent starts from the handoff.

| Step | Class | State | Notes |
| ---- | ----- | ----- | ----- |
| CA0 | docs | merged 2026-12-22 | #4028: this folder, row 61 |
| CA1 | ota-candidate | merged 2026-12-22 | #4064: one variable for each of the 18 settings. The class is `ota-candidate`, not `backend-only`, because the admin page shows a pinned setting as locked. `deploy/compose.yaml` forwards all 18 since the same day, on the owner's word. The chart learns the group in `synaplan-charts` #167 (open) |
| CA2 | docs | in progress | Kilo Code walked on macOS 2026-12-31 (findings §11). Claude Code, Grok Build and OpenCode not walked. Q1–Q4 and Q6–Q9 still open. Q5 answered for Kilo only |
| CA3 | ota-candidate | Kilo Code and OpenCode in review 2026-12-31 | Name on the session chat, and a login in place of a setup block. Open: Claude Code's and Grok Build's blocks, and the client as a field of the usage row |
| CA4 | backend-only | mostly in review 2026-12-31 | `GET /v1/models` has `name`, `context_window` and `max_completion_tokens`. Open: `display_name` for Claude Code's discovery, `synaplan:vision`, the `limit` parameter |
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

## Kilo Code first, 2026-12-31

The owner: Synaplan has to be easy to use with Kilo Code, the first use is
coding with GLM 5.x on TensorX, "the user must be able to start coding in
the fewest steps possible", and the documentation explains the context
window, the agentic loop and how the coding is done.

What the pull request brings:

- `kilo auth login <address>` connects a computer: the person presses
  Allow in the browser, the terminal gets a key of its own, and Kilo loads
  the models with window, price and default. No key to copy, no file to
  edit. OpenCode uses the same command.
- **Apps → Kilo Code**: the three commands, the values for the form in the
  editor, the models.
- A tool step is held by the budget and does not count as a message of
  the hour. One task takes tens of steps; an EDU, CORE or PRO account has
  100 messages an hour. Synaplan notes the tool calls it gives out, so a
  made-up result counts as a message.
- A streamed answer sends a sign of life every 10 seconds. GLM 5.3 was
  silent for 45 seconds on a hard question.
- Cached tokens are reported and the price is the one in force, so Kilo
  shows for GLM 5.3 what Synaplan records. The two can differ where a
  provider charges more for writing to its cache, and on OpenRouter.
- The key of a login has the new scope `models`: it runs chat models and
  reaches nothing else.
- The guide `docs/KILO_CODE.md`, and a page for the public docs.

Rules set here, for the owner to confirm or change:

| Rule | Why |
| ---- | --- |
| A session starts with `z-ai/glm-5.3` (`CONFIG_MESSAGES_GATEWAY_CODING_MODEL`) | The owner's first use case |
| Kilo works with at most 256,000 tokens of a larger window | A cached step costs US$0.10 there and US$0.46 at a million |
| Claude models only with Allow the server key | D11, the same rule as on `/v1/messages` |
| Side jobs (session titles) and the summary of the session chat go to the model of the session | Another model would send a part of every session to one provider, whatever the person chose. A summary with GLM 5.3 came to US$0.002. What stays: the search index reads the title and the first three instructions with the search model of the installation, as for every chat |
| The working window ends 20,000 tokens before a size from which a provider charges more | The clients drop that higher price from a configuration, so they could not show it |

Left out, each its own pull request: the same treatment of tool steps on
`/v1/messages` (Claude Code still counts every step), and Synaplan in the
provider list the clients ship with (models.dev).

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
- 2027-01-01, Kilo Code 7.11.3, Linux, dev stack: the VS Code extension
  in code-server. Login with `npx` and `/reload`, login with the copy of
  Kilo inside the extension, the form with an API key, the model list,
  and a task with permission questions. The form stores a context window
  of 0, so the app page hands out the `limit` line for it. A working
  window set to 45,000 tokens was condensed twice in the middle of a
  task. JetBrains, Windows and macOS were not walked with this version.

### CA2 table so far

| Client | Connect | Work | Identify | Models | MCP | Pin | Other traffic | Version |
| ------ | ------- | ---- | -------- | ------ | --- | --- | ------------- | ------- |
| Kilo Code | yes, both routes, macOS CLI | yes: read, edit, run, stream, one tool call | yes: `Kilo-Code/7.8.40`, `x-title`, `x-session-id` | list needs a key; no window; mixed kinds | not walked | not walked | not walked | CLI 7.8.40, Desktop 1.0.1 |
| Claude Code | not walked | | | | | | | |
| Grok Build | not walked | | | | | | | |
| OpenCode | not walked | | | | | | | |

Q5 for Kilo: Chat Completions is the route that worked with Coding
clients still off. Messages needs that switch and a provider key.

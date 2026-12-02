# MCP tool calls that answer on the first try — sprint plan

Started 2026-12-02 from Dominik Schmidt's PoC
([#3385](https://github.com/metadist/synaplan/pull/3385)) and his report on
OpenCloud's MCP server. The goal in his words: using it is fun, and nobody
has to ask ten times to get a proper answer. Everything here works for every
MCP server; OpenCloud is the first one we measure.

## How we measure

- Data: 16 MP3s in `testuser`'s OpenCloud, `Music/<artist>/<album>/`, tags
  read by Tika. Ground truth: longest playing time Rammstein (23:23, one
  album), most albums Seeed (3); runner-up Fleetwood Mac (2, both "Rumours").
- Question: "Which artist has the longest playing time in OpenCloud? Which
  has the most albums?" Follow-up in the same chat, without the name:
  "And which artist has the shortest playing time?" (Creedence Clearwater
  Revival) or "And sorted by playing time?".
- Tool: `_devextras/mcp-chat-probe.py --runs 5 --follow-up` asks through the
  web chat's own path (Keycloak session cookie, `POST /api/v1/messages/stream`)
  and counts the answers that name the expected artists.
- Five runs per row are a sample, not a statistic. Answer model: Claude
  Sonnet 5 (default CHAT); model for corrections: default TOOLS (Claude
  Sonnet 5). The probe leaves the person's memories out: batches with them
  scored higher, because the memories held the answers of earlier runs.

| Planner (PLAN) | Before (PoC on main) | After this PR, memories off |
| -------------- | -------------------- | --------------------------- |
| Qwen 3.8 27B (Cerebras) | 3/5, follow-up 3/5; every miss a refused call | 5/5, follow-up "sorted by playing time" 5/5; the correction ran 3 times, each retried call answered |
| gpt-oss-120b (Groq, the local default) | 0/5, follow-up 0/5 | 2/5 in two batches, follow-up 1/5 in both |

gpt-oss-120b's remaining misses are not refused arguments: it plans a word
search ("artist longest playing time") that comes back empty, guesses a
space name, or sorts by a field the server does not implement, which
OpenCloud answers with "501 Not Implemented" and no hint (the correction
then guessed a space). A schema and one correction do not reach those; a
tool loop that sees the results does (S2). Planning MCP turns with the
model for tool work instead of PLAN is the cheaper experiment.

## S1 — This PR: correct, schema, follow-up

Builds on #3385 (Dominik's four commits, unchanged) on current `main`.

| Item | What | State |
| ---- | ---- | ----- |
| Schema for every server | `McpToolPrompt`: every argument with its type; the full input schema for every tool of a connection the message names (or the previous turn used) and for tools with nested arguments of the others, within 24,000 characters (12,000 for write tools). Replaces the special case for the built-in server. | done |
| Argument check | `McpArgumentCheck`: required, type, enum, unknown field where the schema allows no others. Only what the schema states for certain; combined schemas are not checked. | done |
| One correction | `ToolCallRecovery` + `ToolArgumentRepair`: after a refused read, or an answer that ignored invented fields, the model for tool work (TOOLS → PLAN → SORT) reads question, live tool schema, arguments and error, corrects once; the call runs again through the same runner and gates. Shares the turn's recovery budget with `SearchRecovery`. Writes are never repeated. | done |
| Follow-ups | A turn after one that used a connection is planned even on a single-step sorter vote; the planner reads the calls that answered the turn before (`TaskPlanStore::previousConnectionReads`). | done |
| Fresh tool list | A refused call and a tool missing from the kept list read the server's list again; planning still uses the five-minute cache. | done |
| Structured results | A read passes `structuredContent` on as JSON after the text unless a text block already is it. OpenCloud's search lists only paths as text; durations and artists are in the structured result. | done |
| PoC to review state | PHPStan on Dominik's tests, generated schemas checked (`auth_mode: oidc` already present), Keycloak setup run end to end, MCP servers page walked. | done |

## S2 — Steps that build on each other: a bounded MCP tool loop (recommendation)

The plan is fixed before the first tool runs, so "first `list_spaces`, then
`list_folder` with the name it found" cannot work, and an empty word search
is never followed by the aggregation that would answer. Recommendation: one
new capability, `mcp_ask` ("find out X in connection Y"), whose runner gives
a model that connection's read tools with full schemas and lets it call them
in a loop: at most 4 calls, 60 s, the gates of `McpFetchRunner` per call,
results and errors fed back. Build it on `App\Service\Tool\Loop\AgentToolLoop`
(the Messages gateway's loop). Providers with native tool calling use it;
the others (Ollama has none in `OllamaProvider`) get a JSON-mode loop with the
same contract. `mcp_fetch` stays for one-shot reads; the planner chooses.
`_devextras/mcp-tool-loop-probe.mjs` is the reference: Qwen 3.8 27B answered
the demo question there in three rounds.

## S3 — Richer results

S1 passes `structuredContent` on. Still planned: images as files on the
card, `resource_link` blocks as links to the file in the cloud, and the
units an output schema states next to the numbers.

## S4 — Custom UI from MCP ("MCP Apps")

Dominik asked whether Synaplan renders custom UI from MCP. Not yet. MCP Apps
(`io.modelcontextprotocol/ui`, stable 2026-01-26) let a tool point at a
`ui://` HTML resource that the host shows in a sandboxed frame in the chat;
the view can call the server's tools back through the host. It is designed
already: out-of-process plugins plan, spike **OP-S1** and step **OP13**
(`_devextras/planning/20261016-out-of-process-plugins/`, contract `02` §8,
journey J-OP-5). The open decision is infrastructure, ask first (§0 #14):
the stable specification wants the sandbox proxy on a second origin in dev,
self-hosted, platform and the mobile WebView. Proposal: run OP-S1 next, with
opencloud-mcp as the first real app (a result view for search and
aggregations with an audio player).

## S5 — The built-in server outside the browser

Workers, Saved Tasks, API keys and approvals have no token of the person, so
the paired cloud's server is left out there. Needs an RFC 8693 exchange with
a service account or stored offline tokens (as synaplan-opencloud does for
its own work). Decide with the cloud teams first.

## Upstream notes (opencloud-mcp, Dominik)

- An aggregation refusal appends unrelated `name:` query examples ("Queries
  of these fields that work: …"); a correction model reads them as hints.
- `sum of audio.duration: 1403840` carries no unit, neither does the output
  schema; answer models took it for seconds ("about 390 hours"). "23:23
  (1,403,840 ms)" would remove that.
- A top-level `sortBy: audio.duration` answers "searching every space: 501
  Not Implemented"; a model reads that as "name a space". Naming the field
  that cannot be sorted by would let the correction fix it.
- A plain search lists only paths as text; the audio facets are in
  `structuredContent` only.

## synaplan-opencloud

No change needed for S1: the extension calls Synaplan, not the other way.
For MCP work its dev stack does not fit yet (OpenCloud 9.2.0 without the
Graph search with aggregations, opencloud-eu/opencloud#3211; no Tika
extractor; the same port 9200 as Synaplan's `opencloud` profile). Ideas for
its own PRs: "Continue in Synaplan" from "Ask about this file…" and an
"Ask Synaplan about this folder" action, both opening a Synaplan chat that
the built-in OpenCloud connection then answers; the pin bump and Tika once
#3211 is released (ask first: compose).

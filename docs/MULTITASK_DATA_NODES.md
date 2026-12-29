> **[Main README](../README.md)** · **[Documentation Index](README.md)** · **Track 3: AI Engine, Knowledge & Execution (4/6)**  
> **← Previous:** [3.3 Session Files & Follow-Up Edits](SESSION_FILES.md) · **Next:** [3.5 Deep & Automatic Research →](RESEARCH.md)

# Multi-Task Planner & Data Nodes

> **In this guide:** How Synaplan's multi-task DAG planner (`backend/src/Service/Multitask/`) pulls live external data (`web_search`, `url_fetch`, `mcp_fetch`, `mcp_action`, `email_search`, `rag_query`), repairs planner dependency edges, and guarantees that upstream outputs reach the answering model.

The multitask engine plans a user request into a small DAG of capability
nodes (`backend/src/Service/Multitask/`). Besides the generator/answer nodes
(chat, media, documents, TTS) it has a **data layer**: planner-placed nodes
that pull external information into the turn and hand it downstream as
citable text via `$nX.text`.

Planning docs: `_devextras/planning/2026-archive/20260623-release4.0/08_mcp-data-nodes-and-skill-registry.md`
and `09_external-data-nodes.md` (locked decisions).

## The uniform data-node contract

Every data node obeys the same rules (plan 09 §2):

1. **Planner-placed, never speculative** — a node runs only because the plan
   says this request needs it.
2. **Isolated failure** — runners return `NodeResult::failed()` for expected
   failures; the turn still answers honestly. Never hang, never invent data.
3. **Timeout-bounded** — a slow source degrades one node, not the turn.
4. **Read-only in v1** — pull only. No mutating MCP tools, no IMAP flag
   changes (`OP_READONLY`/`FT_PEEK`), no POSTing to arbitrary URLs.
5. **One SSRF guard** — `App\Service\Security\SsrfGuard` for every outbound
   fetch (URL node, MCP client, URL enrichment).
6. **Tenant isolation** — credentials/connections are only ever resolved for
   the requesting user.
7. **Flag-gated** — one `BCONFIG` flag per node; a disabled block is omitted
   from the planner catalog entirely (the planner never learns it exists) and
   the runner re-checks the flag at run time.
8. **Guaranteed handover** — the answering node always sees what its data
   nodes returned, however the planner wired the reference (see below).

## How data reaches the answer (and what guards it)

The planner is asked to wire `"… based on:\n$n1.text"` into the answering
node's `inputs.text` and to list `n1` in `depends_on`. Planner models get this
wrong in predictable ways, and every one of them used to end as "the tool
call succeeded, the answer says no data was provided" (reported against a
connected B2 storage server). Three layers now make the handover structural:

| Layer | Where | What it catches |
| ----- | ----- | --------------- |
| Sorter hint | `ConnectedSystemsHint` → appended to the `tools:sort` prompt | The BMULTI vote decides whether the planner runs at all. Without knowing the user's connections, "is my Backblaze bucket reachable?" was voted single-step and MCP never ran. The hint names the enabled MCP servers (and cached tool names); no connection ⇒ prompt unchanged. A connected mailbox (IMAP account or Microsoft 365, `MULTITASK.EMAIL_SEARCH_ENABLED` on) adds a second block without any mailbox name, so "what did my tax advisor write me last week?" is voted multi-step and `email_search` runs instead of a chat answer that has no mail. |
| Plan repair | `TaskPlanNormalizer` (before validation) | A node that reads `$nX.text` but omits `nX` from `depends_on` could be scheduled before its data node. Missing edges are inferred from the references (logged as `TaskPlanner: inferred missing depends_on edges`). |
| Reference tolerance | `NodeContext` | `$n1.output`, `$n1.result`, `$n1.content`, `${n1.text}` … resolve to the node text instead of leaking as literal placeholders. |
| Runner safety net | `UpstreamHandover` in `ChatRunner` | Whatever is still missing — `inputs.text = "$message.text"`, data parked under `inputs.context` — is appended to the user message as a labelled "Data returned by the previous steps" block. A correctly spliced plan already contains the text verbatim, so nothing is added; when it fires, `ChatRunner: plan did not hand over upstream step output` is logged with the node ids. |

`calendar_event` consumes upstream text as well. When its plan carries no
start time the person named, it takes its entries from the steps it depends
on (a `file_analysis`, an `email_search`, a `url_fetch`), however the planner
wired them, and falls back to the text of the turn's files. See
[Calendar entries from a file or an earlier step](CONNECTIONS.md#calendar-entries-from-a-file-or-an-earlier-step).

`chat` and `rag_query` steps also read the earlier turns of the chat
(`StepConversation`), by the single chat's replay rules. The planner sees
each earlier answer cut to 200 characters, so it cannot copy a summary into
a step; a follow-up such as "put this summary into my Dropbox" needs the step
to read it itself. `summarize` and `translate` work on the text they are
given only. A `document_generation` step gets the text of the steps it
depends on when the plan did not splice it in. When one of them is a
`file_analysis` that read the turn's uploads, the uploads are not attached a
second time, so the file is written from the answer and not copied from the
source (`DocumentStepSource`). Uploaded pictures are still offered to embed,
without the text read from them. An office file the step can edit stays
attached, unless the person asked for a summary or a translation.

Debugging a turn: `BMESSAGEMETA.task_plan_definition` holds the executed plan
(exact `inputs`/`depends_on`), the usage ledger shows whether a `PLANNING`
call happened at all, and `McpFetchRunner: tool call succeeded` reports the
returned character count per tool call.

A tool attempt that does not succeed is a **reportable failure**. The card
stays `failed`, and answer steps (`chat`, `summarize`, `translate`,
`rag_query`, `compose_reply`) still run. Two shapes:

- `isError: true` — the tool answered. The error says the server reported it
  (`McpFetchRunner: tool reported an error`).
- `McpClientException` — the request failed or the response could not be read,
  including after a write POST. The error says the server could not be reached,
  or, for a write, that it did not confirm the action (`McpActionRunner: write
  action was not confirmed`). It does not claim the tool reported an error.

`UpstreamHandover` appends that text as a `FAILED` block for the model.
`compose_reply` copies only the labelled block, not the model instructions.
Refusals made before the call (flag off, unknown tool, topic not allowed,
mutating tool) stay hard failures: dependents skip. A plan that contains
`mcp_fetch` or `mcp_action` does not fall back to legacy chat, which cannot
see the connection and would claim none exists.

### A document step whose model does not deliver

`document_generation` reads the model's answer as a stream. A long document
takes minutes to write, and a call that waits for the whole answer sends no
byte until the end, so the provider's idle limit cut it off (60 seconds at
Google).

When the model still fails, the step is an **explained failure**
(`NodeResult::explainedFailure()`): a reportable failure whose error is one
plain sentence for the person, in the run's language, with no provider name
and no URL in it. Its `model_failure` metadata says whether another model
could do better:

| The model | Another model is tried |
| --- | --- |
| did not answer in time, could not be reached, was overloaded or rate limited | yes |
| answered without a usable file | yes |
| has no key, or the account has no quota left | no |
| wrote a document that could not be stored (`document_generation.reason` is `not_stored`) | no |
| was not the cause (an error in our own code) | no |

`ModelFallbackRecovery` then runs the step again with at most two other
models. `FallbackModels` picks them from the person's own chat model and
the working chat models the person may select:

1. A model of another provider comes before one of the provider that
   failed. A provider that stalls stalls with all its models.
2. Within each, a model that costs no more than the person's own (output
   price) comes first, in catalog order. Dearer models follow, cheapest
   first, so a failed step does not quietly move to the most expensive
   model.
3. The model that failed is tried again only when nothing else is there.

No further model is started after 180 seconds. While the step runs
again its card says "The AI model failed. Trying another one…"
(`task_update` with `retrying: true` and `retry: "model"`). Only this step
uses the other model; no default is changed.

Stop still ends the whole turn. Nothing of the document answer is shown in
the chat, so no chunk relay would notice the click: `TurnStop` asks the
cancellation store on each beat of the stream, when the model call threw
(a provider may wrap the stop into an error of its own), and before each
other model is started. The document tool loop makes buffered model calls
and gets the same beat after each tool step and before it stores the
file, so a stopped turn ends with the model call that is running and
leaves no file behind. Stop is not noticed inside one buffered call, or
while a provider's stream forwards nothing (a model that thinks, or
writes its whole answer before the first chunk).

A provider's stream loop wraps what the chunk callback threw into an error
of its own. `AiCallPipeline::stream()` takes the Stop out of such an error
(`StreamCancelledException::within()`), so a person's Stop is a cancelled
call for every hook and never a failure counted against the provider's
circuit.

When no model delivers, the reply is the step's sentence. `compose_reply`
shows it as a paragraph of its own, without a step label, and the assembler
does the same when the document step was the reply node. Text an earlier
step wrote for a model (search results, a fetched page, extracted text) is
not shown in its place.

A plan in which no step succeeded is normally run again through the legacy
router. A plan whose reply is an explained failure is not
(`PlanFallbackRule`): the router would start the same generation again and
put another answer in place of the sentence. The assembled metadata
carries `explained_failure` for that.

A Saved Task run is never run again through the router: nobody reads
along, and the router's answer would be stored, and mailed, as the result
of a run in which no step did its work.

A step that answers in words (`chat`, `summarize`, `translate`,
`rag_query`, `compose_reply`; the list is `AnswerSteps`) also runs after a
step whose remote system answered with an error, to say so. Such an answer
is no work of the run: when every step it depends on failed or was
skipped, directly or through other such answers, it does not count as a
step that succeeded (`no_step_succeeded` in the assembled metadata). A
Saved Task run reads that flag, ends as failed with the reason of the
failed step, and counts toward the automatic pause after three failures in
a row. A run in which one step did its work and another failed stays
completed.

A runner whose step can run with another model implements
`ModelFallbackRunner`.

## The nodes

| Capability | Runner | Source | Flag (`BCONFIG`) | Default |
| ---------- | ------ | ------ | ---------------- | ------- |
| `web_search` | `WebSearchRunner` | Brave web search | – (provider config) | on |
| `url_fetch` | `UrlFetchRunner` | A specific URL named in the message (`UrlContentService`: robots.txt/noindex compliant). With `inputs.compare: true` (or a compare/difference request), one snapshot per owner+URL is saved in `BURLWATCHES` and `$nX.text` is the diff (or first-save / no-changes). CRUD: Saved Tasks → Watched pages. | `MULTITASK.URL_FETCH_ENABLED` | **on** |
| `mcp_fetch` | `McpFetchRunner` | The user's connected external MCP servers (`McpClient`, Streamable HTTP) | `MCP.CLIENT_ENABLED` + `MULTITASK.MCP_FETCH_ENABLED` + per-topic `tool_mcp` prompt metadata (optional `mcp_servers` id allowlist) | **on** (seeded) |
| `mcp_action` | `McpActionRunner` | WRITE actions (create/update — e.g. Confluence pages, Jira tickets) on connected MCP servers, per the tool permissions of the connection (`BMCPSERVERS.BTOOLPOLICY`: Auto / Approve / Block); a Block tool is never offered, a destructive tool asks | `MCP.CLIENT_ENABLED` + `MULTITASK.MCP_ACTION_ENABLED` + per-topic `tool_mcp` + per-tool permission | **on** (seeded); writes Auto, destructive Approve |
| `email_search` | `EmailSearchRunner` | Live read-only search over the user's IMAP accounts (`InboundEmailHandler`) **and** Microsoft 365 connections (`GraphMailboxSearcher`, delegated `Mail.Read`) | `MULTITASK.EMAIL_SEARCH_ENABLED` | **on** (seeded) |
| `research` | `ResearchRunner` | A quick or standard research for a saved task. The step pauses, the research runs on its own worker, and the report text, with its sources listed at the end, is the step result. It does not ask questions. A failed, stopped or deleted research fails the step and later steps skip. Offered to the planner only inside a saved task. | `MULTITASK.RESEARCH_ENABLED` plus `RESEARCH.ENABLED` | **off** |
| `rag_query` | `ChatRunner` | User knowledge base (Qdrant). A plan with only this step on a chat turn goes to the normal chat instead: it searches the same knowledge and also uses the user's memories (`PlanEligibility`). | – | on |
| `tool_call` | `ToolCallRunner` | A registered custom or MCP tool from an authored Saved Task. Hidden from the planner. | `WORKFLOWS.BUILDER_ENABLED` | **on** (seeded; `FEATURE_WORKFLOWS_BUILDER_ENABLED`) |
| `outbound_webhook` | `OutboundWebhookRunner` | HMAC-signed HTTPS POST of a step result. Hidden from the planner. | `WORKFLOWS.BUILDER_ENABLED` | **on** (seeded; `FEATURE_WORKFLOWS_BUILDER_ENABLED`) |
| `condition` | `ConditionRunner` | Gate: on false the node stops and later steps skip; the run completes. Hidden from the planner. | `WORKFLOWS.BUILDER_ENABLED` | **on** (seeded; `FEATURE_WORKFLOWS_BUILDER_ENABLED`) |

Authored step inputs (`params.inputs`) are `{ "literal": "…" }`,
`{ "from": "step_2", "field": "summary" }`, or
`{ "from": "trigger", "field": "body.title" }`. Every `from` other than
`trigger` must be listed in that step’s `depends_on`. `params.approval` may
only tighten policy (`approve` or `block`).

## Webhook trigger, templates, and export

An inbound **webhook** Saved Task (`BTRIGGERTYPE = webhook`) is started by
`POST /api/v1/webhooks/saved-tasks/{token}`. The token lives in
`BTRIGGERCONFIG` and is minted on the server; optional HMAC uses
`X-Synaplan-Signature: sha256=<hex>` over the raw body. The JSON body
(≤ 64 KiB) is the run’s starting event (`from: trigger`). Unknown and
disabled tokens return the same 404. See `docs/N8N.md`.

**Save as template** is an IAM share of kind `saved_task` with permission
`use` — not a second object. **Use template**
(`POST /api/v1/saved-tasks/{id}/copy`) creates a copy owned by the caller:
the graph and trigger type are kept, the copy is **paused** (`enabled=false`,
`allowUnattended=false`), a webhook token is regenerated, outbound `secret`
and HMAC are stripped. If the caller cannot use the source agent, the
copy points at a fallback prompt they can use and the response `checklist`
lists `needsAssistant` (and `needsTool` for tools they cannot run). 409 only
when there is no fallback prompt at all.

The `saved_tasks` bundle section exports name, trigger, graph and settings.
Tokens, HMAC secrets and outbound secrets are never written. Prompts are
rewritten by topic; MCP tools by server name. Import creates paused rows, mints
a new webhook token, and rejects unknown item keys. Checklist codes:
`needsAssistant`, `needsTool`, `needsConnection`, `unknownKey`, `schedulesOff`.

Flags resolve per-user row → global row → built-in default (see
`MultitaskRoutingConfig::isFeatureEnabled`).

The outbound MCP client rolls out via seed rows, not a code default:
`McpConfigSeeder` (`MCP.CLIENT_ENABLED = 1`, `MCP.NODE_TIMEOUT = 60`) and
`MultitaskConfigSeeder` (`MULTITASK.MCP_FETCH_ENABLED = 1`) run inside
`app:seed` on every container start, insert-if-missing — so a deploy
activates the client, while an operator's explicit `0` override survives
every deploy (the kill switch). The built-in code default stays OFF as the
safety net when no row exists and the seeder has not run. Calls still
require a connected server (Manage → Connections → MCP Servers) and the per-topic
"MCP Data Sources" opt-in.

`email_search` rolls out the same way (Phase M step M3d):
`MultitaskConfigSeeder` seeds `MULTITASK.EMAIL_SEARCH_ENABLED = 1`
insert-if-missing, so mail search works out of the box on new installs while
an operator's explicit `0` survives every deploy. The built-in code default
stays OFF as the no-row safety net. The capability remains invisible to the
planner until the user connects at least one mail source (IMAP account or
Microsoft 365 connection).

### `email_search` details (two backends, one contract)

- **IMAP** (`ImapMailboxSearcher`): stateless search over every active
  `InboundEmailHandler` account; peek fetches only, up to 2000 chars of body
  per hit.
- **Microsoft 365** (`GraphMailboxSearcher`): Graph `$search` (KQL:
  free-text + `from:` + `received>=`) over every m365 connection that is not
  disconnected/reauth-required; results re-sorted newest-first. Graph search
  returns ~255-char previews, so the FULL body is fetched for the TOP hit
  only (one extra request, never bulk) — that is what a downstream
  `summarize`/`chat` node consumes. Read-only; nothing is persisted.
- Hits from all sources are merged newest-first and capped at 10; a failing
  source degrades only itself (per-source error, the rest still answer).
- `params.since` is the first day to search. A day the user named goes as
  `YYYY-MM-DD` and stays fixed. A period relative to now ("yesterday",
  "last week", "this month", "the last 3 days") goes as a period word:
  `today`, `yesterday`, `this_week`, `last_week`, `this_month`,
  `last_month`, `this_year`, `last_year`, `last_N_days`, `last_N_weeks`,
  `last_N_months`. `MailSearchSince` turns it into
  a day when the step runs, on the user's clock (profile timezone, then
  country, then server; weeks start on Monday). A Saved Task stores the
  executed step, so a weekly "what did X write me last week?" reads the
  week before each run, not the week before the first one. A day with a
  time keeps its day. An unknown value drops the date filter and is logged.
  It is a lower bound only: "last week" also
  returns this week's mail, and the answering step reads the dates.

**Release defaults for the `general` topic** (`PromptCatalog`, bootstrap-only
— written once when the prompt row is first created, never resurrected over
an operator's change): `tool_mcp = 1` (MCP data sources ON, so a freshly
connected server works for normal chat out of the box). Web search is left
on **auto**: `tool_internet` is deliberately not seeded, because an absent
key is the tri-state "auto" (the classifier's per-message vote decides and
the manual search toggle keeps working), whereas a seeded `0` would be a
hard disable that beats even the per-message toggle
(`WebSearchTopicPolicy` rule 1).

## The skill catalog (how the planner learns about blocks)

Each `TaskRunner` declares its capabilities via `describe()` returning
`SkillDescriptor`s; the `SkillCatalog` assembles the planner prompt's
`[CAPABILITYLIST]` from them (catalog-lite, plan 08 §2). Adding a block is
one runner file — no parallel edit of a descriptions array.

**Dynamic blocks** set `requiresDynamicNote`: the capability only appears
when its per-user note expands to something.

- `mcp_fetch` renders the per-user tool sub-catalog (server ids, read-safe
  tools, argument hints) — only when the matched routing topic has
  `tool_mcp = true` ("MCP Data Sources" toggle in AI Instructions).
- `mcp_action` renders the write-tool sub-catalog — tools that are not
  read-only, minus every tool set to Block in the connection's permissions.
  Destructive tools are listed and the gate asks before they run. Same topic
  gate as `mcp_fetch`.
- `email_search` renders the connected-mailbox note — only when the user has
  an active mail source (IMAP account or Microsoft 365 connection).

No note ⇒ no capability line ⇒ the planner cannot emit (or hallucinate) the
node. The runner re-checks every gate at run time (defense in depth).

## Connections UI

- **Manage → Connections → MCP Servers** (`/channels/mcp`): connect external MCP servers
  (Streamable HTTP URL + optional auth header, encrypted at rest), test the
  connection, browse discovered tools. The page also shows a **task usage
  panel**: one flip switch per routing topic that toggles the topic's
  `tool_mcp` opt-in directly (a plain user flipping a system default gets a
  personal override prompt, mirroring the AI Instructions save semantics),
  plus a warning when servers are connected but no topic allows them —
  closing the "I connected a server but nothing happens" onboarding gap.
- **Channels → Email Automation**: the existing IMAP accounts double as the
  `email_search` corpus.
- **Connections → Microsoft 365**: a connected M365 account is the second
  `email_search` source (delegated `Mail.Read`, live search, read-only).
- **AI Instructions → prompt → Available tools → MCP Data Sources**: the
  per-topic opt-in for `mcp_fetch` (same flag as the usage panel, with the
  full editor around it).

## Classifier interplay (fast-path)

A message classified by the fast-path heuristic (`source =
fast_path_heuristic`) never reaches the planner — `TaskPlanExecutor` only
plans for `ai_sorting` / `attachment_document_or_audio`. Short messages that
reference the user's own knowledge base or a connected system ("search my
knowledge base…", "look up X in our CRM", "meine Wissensdatenbank…")
therefore defer to the AI sorter via the `DATA_SOURCE_TRIGGERS` list in
`FastPathClassifier::canFastPathClassify()`; otherwise a connected MCP server
could silently never be consulted while the fast-path flag is on.

## Testing instruments

- `PlannerPromptCharacterizationTest` — golden snapshot of the fully rendered
  planner prompt. Any prompt/catalog change is an explicit, reviewed diff
  (`UPDATE_ROUTING_SNAPSHOTS=1` to re-record).
- `RoutingCharacterizationTest` — locks the classifier contract.
- `make -C backend plan-eval` (`app:multitask:plan-eval`) — LIVE-model eval
  of the planner against `backend/tests/Eval/plan_eval_corpus.json`
  (compound prompts, multilingual variants, negative must-not-trigger cases;
  asserts required/forbidden capabilities + dependency edges). Run it before
  and after every planner-prompt change; not part of the CI gate.
  Cases needing per-user state declare `"requires": "mcp_connections"` and
  are SKIPPED (not failed) when the resolved user has no entitled MCP
  catalog — run those with `--user=<id>` against an account that has a
  connected server and a `tool_mcp`-enabled topic
  (`--filter=mcp --user=1` on the dev stack).

---

> **[Main README](../README.md)** · **[Documentation Index](README.md)** · **Track 3: AI Engine, Knowledge & Execution (4/6)**  
> **← Previous:** [3.3 Session Files & Follow-Up Edits](SESSION_FILES.md) · **Next:** [3.5 Deep & Automatic Research →](RESEARCH.md)

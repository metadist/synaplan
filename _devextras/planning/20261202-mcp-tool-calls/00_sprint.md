# MCP tool calls that answer on the first try, and views from MCP — sprint plan

Started 2026-12-02 from Dominik Schmidt's PoC
([#3385](https://github.com/metadist/synaplan/pull/3385)) and his report on
OpenCloud's MCP server. The goal in his words: using it is fun, and nobody
has to ask ten times to get a proper answer. Everything here works for every
MCP server; OpenCloud is the first one we measure. S4 is a generic MCP Apps
host: no code path knows a server by name, and OpenCloud is one test server
among several (Grafana, the reference examples, OpenProject).

| File | Content |
| ---- | ------- |
| this file | S1–S8: what each sprint does, decisions, step tables, upstream notes |
| [`01_views_contracts.md`](./01_views_contracts.md) | views (S3, S4, S6–S8): why MCP Apps, settings and environment, client, data, API, frame and headers, bridge, security, chart |
| [`02_views_steps.md`](./02_views_steps.md) | journeys and one card per step of S3, S4 and S6–S8 |
| [`STATUS.md`](./STATUS.md) | step log from S3 on |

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

## S3 — Richer results: sound, pictures and files on the card

S1 passes `structuredContent` on. Everything else a tool returns is dropped
today (`McpFetchRunner::formatContent` keeps text only). S3 keeps it, for
every MCP server, with views on or off:

- `audio`, `image` and `resource` blocks with a `blob` become files of the
  person and show on the card through `TaskCardMedia.vue` (player,
  picture). The model reads a placeholder:
  `[audio: sonne.mp3, audio/mpeg, 3.2 MB]`. Limit `MCP_MAX_MEDIA_MB` (25).
- `resource_link` blocks are read with `resources/read` on the same
  connection, or else shown as a link to the file in the cloud. A link is
  never fetched with the person's session.
- The units an output schema states go next to the numbers.

This is the player wherever no view plays a file: a host mode without
views, a server without one. Card S3 in
[`02_views_steps.md`](./02_views_steps.md#s3--sound-and-pictures-from-any-connection-ota-candidate).

## S4 — Views from MCP (MCP Apps), a generic host

Dominik asked whether Synaplan renders custom UI from MCP. Not yet. MCP Apps
(`io.modelcontextprotocol/ui`, stable 2026-01-26) let a tool point at a
`ui://` HTML resource that the host shows in a sandboxed frame in the chat;
the view calls the server's tools back through the host. MCP-UI
(mcpui.dev) now implements this standard and is not an alternative to it
([why](./01_views_contracts.md#0-why-mcp-apps-and-the-shape-of-it)). The
design was spike OP-S1 and step OP13 of the out-of-process plugins plan;
this sprint takes both over.

**Generic, professionally: five rules**

1. **No server by name.** Nothing in the client, the frame, the bridge or
   the admin page branches on which server sent a view. The only
   server-specific code is a test fixture and a doc note. A fixture that
   fails is a host bug or an upstream note, never a special case.
2. **The spec is the contract, pinned.** MCP Apps 2026-01-26 plus the
   draft's framing rule; ext-apps 2.1.0 in the browser; a behaviour a
   fixture needs that the spec does not give is not built.
3. **Honest capabilities.** Synaplan advertises only what the bridge
   implements in that step, so a view feature-detects instead of breaking.
4. **Every fixture pinned** (image digest or package version) and runnable
   from the dev stack; CI stays on the stub, real servers are dev and
   release walks.
5. **A conformance matrix, not a demo** (contracts
   [§9](./01_views_contracts.md#9-conformance-fixtures)): each fixture
   proves named spec behaviours, and S4 is done when the matrix is green,
   not when one view renders.

**Test servers** (checked 2026-12-02; full matrix in contracts §9)

| Server | What it is | Views today | What it proves for Synaplan |
| ------ | ---------- | ----------- | --------------------------- |
| `mcp-apps-stub` (ours, S4.2) | hand-written wire server for CI | player, form, basket | deterministic CI: handshake, approvals, limits, flag off |
| opencloud-mcp (`feat/mcp-apps`) | OpenCloud files, Go, React views, LibreChat's demo host | browser, shares, history | real product: tables, navigation inside one view, clipboard, locales de/en, result `_meta` |
| Grafana `mcp-grafana` (Apache-2, Go, ~3.7k stars) | Grafana metrics and traces | charts and trace waterfall via `render_grafana_app` | a second real product: app-only tool, `resources/read` of a script resource, `ui/update-model-context`, a follow-up question via `ui/message`, 1 MiB results, no outside domains |
| ext-apps examples: map, pdf (TypeScript, the reference implementations) | Cesium map, PDF annotator | map, pdf | heavy views: outside tile domains and WebGL (map, fullscreen), `ui/download-file` and view-called tools (pdf) |
| OpenProject (official MCP server) | work packages, APIv3 over HTTP `/mcp`, OAuth `mcp` scope | **none** | the server without views: tools work unchanged, and a written view (S6) is the form. Catch: the official server is an Enterprise add-on; the community servers have no views either. Its card checks the licence first |
| Entire (`entire mcp`) | agent checkpoints in Git | **none, and stdio only** | **not a fixture.** Two read tools over stdio; Synaplan's client is Streamable HTTP, so it cannot connect at all. It needs a stdio topic of its own (the out-of-process plan owns local servers); a dev-only stdio→HTTP bridge may make it an S6 playground later |

OpenProject and Entire were the owner's candidates. Both stay in the plan,
with their real roles above instead of as view fixtures they cannot be
today.

**What changed since OP-S1 was planned**

- **No spike needed.** The draft of 2026-11-04 (ext-apps #717, released in
  ext-apps 2.1.0) no longer requires the double frame. It still requires a
  frame on a second origin, the CSP as an HTTP header from a server the
  host controls, and nothing sent to the view before `initialized`.
  Synaplan serves that view host itself (S4.7); a basic isolated frame
  works without any setup (S4.5). This answers §0 #14 of the out-of-process
  plan.
- **opencloud-mcp already has views.** Branch `feat/mcp-apps` (Florian
  Schade, 24 commits, 2026-11-27 to 11-29): `ui://opencloud/browser`
  (spaces, folders, search hits, trash, shares, documents, previews),
  `ui://opencloud/shares` and `ui://opencloud/history`. They are React with
  the ext-apps SDK, one HTML file each, in the host's language, and they
  move between results by calling the tools themselves. LibreChat 0.8.9 is
  the demo host, with its sandbox on `sandbox.localhost`. Two things are
  missing for the first real app: a host in Synaplan, and a player (an
  audio file shows artist, album and title, but does not play).
- **A trap, before anything renders.** opencloud-mcp serves stateless HTTP
  (2026-07-28). A client of an older protocol names its capabilities only in
  `initialize`, which the next request never sees, and such a client "gets
  the tools with their views, as if it showed them" (its `docs/tools.md`).
  Synaplan speaks 2025-11-25: as soon as its dev stack runs a build with
  views, its models read "the user sees the result in a view already"
  while no view is shown. S4.1 sends the capabilities with every request
  (`_meta["io.modelcontextprotocol/clientCapabilities"]`, `{}` while views
  are off); the Go SDK reads them on old-protocol requests too. Until S4.1
  is merged, a ref bump sets `OPENCLOUD_MCP_VIEWS=none`.

**Demo (J-S4-1).** testuser asks the measurement question ("Which artist has
the longest playing time in OpenCloud?"). The search step's card shows
opencloud-mcp's browser view: the hits as a table with artist, album and
playing time. She opens Music/Rammstein inside the view (it calls
`list_folder` through Synaplan), presses Play on "Sonne" and hears it. She
reloads the chat: the view is still there. She switches off "Show
interactive views" for OpenCloud: the card shows the text result. The other
journeys are in
[`02_views_steps.md`](./02_views_steps.md#journeys).

**Decide first** (ask first, except #5 to #7, which are the owner's)

| # | Decision | Proposal | Decided |
| - | -------- | -------- | ------- |
| 1 | Browser dependency | `@modelcontextprotocol/ext-apps` 2.1.0 with its peers `@modelcontextprotocol/client` and `@modelcontextprotocol/core` 2.x, in the view chunk only (budget 60 KB gzip). If refused: an own bridge, checked against the package's `schema.json` | approved 2026-12-03 |
| 2 | Schema | one table, `BMCPVIEWS` | approved 2026-12-03 |
| 3 | Docker and CI | a view-host block in the Caddyfile, the host derived in `docker-entrypoint.sh`, `MCP_APPS_VIEW_ORIGIN` and the opencloud-mcp ref in `docker-compose.yml`, an `mcp-apps-stub` in `docker-compose.test.yml` | approved 2026-12-03 |
| 4 | Words | "interactive view" in all five locales; "app" collides with the Apps menu | approved 2026-12-03 |
| 5 | Domain of the hosted platform | views on a registrable domain of their own, with wildcard DNS and TLS; a view on a subdomain could set cookies for the app's domain. Private platform repository | open |
| 6 | Default | `MCP_APPS_ENABLED` stays off until S4.7 is walked; the enabling release then ships a migration that inserts the row as on where it is missing (insert-if-missing) and never overwrites an administrator's explicit off. A plain `UPDATE` would miss installs that never created the row | approved 2026-12-03 |
| 7 | Mobile app | text only in the native shell until S8, a store release | open |

**Pass-through** (owner, 2026-12-03): Synaplan's `/mcp` relays the views of
a person's connections (MCP client → Synaplan → MCP server), as it relays
their tools. Tools Synaplan answers from its own API get no view. S7
carries it.

**Steps** (one pull request each; cards in
[`02_views_steps.md`](./02_views_steps.md))

| Step | What | Release class | After |
| ---- | ---- | ------------- | ----- |
| S4.1 | Client: capabilities in `initialize` and in every request, `_meta.ui` and the result's `_meta` kept, `resources/read`, view-only tools hidden from every model | backend-only | – |
| S4.2 | MCP stub with views for CI (player, form, basket) | no-app-impact | – |
| S4.3 | Settings `MCP_APPS_*`, module `mcp_apps`, admin section, runtime config, a switch per connection | backend-only | S4.1, connection hub merged |
| S4.4 | The view on the card: table, service, read API | backend-only | S4.3 |
| S4.5 | Frame and bridge in the chat, basic isolation; the first walk with opencloud-mcp's browser view | ota-candidate | S4.4 |
| S4.6 | Views that call tools, write a message, give context, download, open links | ota-candidate | S4.5, connection hub approvals |
| S4.7 | The view host on a second origin, one host per connection, admin Test | ota-candidate | S4.5 |
| S4.8 | Chart, self-host stack, operator docs | no-app-impact | S4.7 |
| S4.9 | Upstream: a player in opencloud-mcp's views, one ref with views and aggregations | opencloud-mcp | S4.5 |
| S4.10 | Real servers in the dev stack (Grafana, map, pdf) and the conformance matrix walked | no-app-impact | S4.6 |

S4 is done when the conformance matrix (contracts §9) is green: J-S4-1
walked with real OpenCloud data on the view host, Grafana's chart and the
map walked, CI green against the stub, and the admin page and the chart
set every value.

## S5 — The built-in server outside the browser

Workers, Saved Tasks, API keys and approvals have no token of the person, so
the paired cloud's server is left out there. Needs an RFC 8693 exchange with
a service account or stored offline tokens (as synaplan-opencloud does for
its own work). Decide with the cloud teams first.

## S6 — Views Synaplan writes

Games, forms, calculators, baskets: when a person asks for one, the answer
is a view in the same frame as a connection's view. A small kit is
injected (`synaplan.send`, `setContext`, `callTool`, `download`,
`openLink`); a written view uses only the tools it declares and the person
allows, read tools only by default. Today's HTML preview (`ArtifactPanel`)
moves into that frame. After S4.6. Card S6. Its second proof is
OpenProject: a "new work package" form Synaplan writes over a server that
has tools and no views (J-S6-2).

## S7 — Synaplan's MCP server serves views

Claude, ChatGPT or VS Code, connected to Synaplan's `/mcp`, show written
views (`open_view`) and ask Synaplan to write one (`create_view`), and the
views of the person's connections that the hub relays; only for clients
that name the extension. Tools Synaplan answers from its own API get none.
After S6. Card S7.

## S8 — Views in the mobile app

The native shell shows views as the web app does: a store release reviewed
under App Store guideline 4.7, never over the air. After S4.7. Card S8.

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
- Views (`feat/mcp-apps`) and the search with aggregations (#20) are
  separate branches: #20 is 4 commits ahead of `main`, the views 24. The
  demo needs one build with both (S4.9).
- Player: the browser view shows an audio file's artist, album and title
  but cannot play it. Proposal for S4.9: a read tool that gives a
  short-lived URL of the file for the view's `<audio>` (OpenCloud signs
  download URLs for its own web client, and the view's CSP already names
  OpenCloud's origin in `resourceDomains`); where that is not possible, an
  `audio` block of a few MB. A table of hits plays row after row. Their
  call; Synaplan's side works with either.
- The capabilities of an older-protocol client over stateless HTTP are
  documented ("as if it showed them"). Synaplan answers with capabilities
  in every request (S4.1); nothing to change upstream.
- Synaplan is a second host to test the views against, besides LibreChat:
  several views in one chat (one per card), `prefersBorder` honoured, the
  host's locale, the result's `_meta` (`opencloud.eu/tools`,
  `opencloud.eu/again`) passed to the view unchanged.

## Upstream notes (Grafana, OpenProject, Entire)

- Grafana's `mcp-grafana` is the second real server with views (checked
  2026-12-02, `docs/mcp-apps.md` in its repo). Things it will catch in
  Synaplan if they are wrong: an app-only tool
  (`grafana_app_viz_renderer`, `visibility: ["app"]`) that a host must
  hide from the model; a view that reads a *script* resource through the
  host (`resources/read`, its `serverResources` capability), so
  `resources/read` is not only for `ui://`; viewer data of up to 1 MiB in
  `structuredContent` (contracts §1 raises `MCP_APPS_MAX_RESULT_KB` to
  match); a view that refreshes by calling its tools again, hands a time
  window back as a follow-up question (`ui/message`), and reports its
  state as model context (`ui/update-model-context`). Its views need no
  outside domains. Transport for Synaplan: `--transport streamable-http`,
  a Grafana service-account token in the fixture server's own environment
  (`GRAFANA_SERVICE_ACCOUNT_TOKEN`, its credential to Grafana); a bearer on
  Synaplan's connection is only MCP caller auth (`--server-auth-token`) and
  is separate.
- Grafana has the same stateless trap as opencloud-mcp: "A request with no
  client capabilities, such as a stateless HTTP request of an older
  protocol, keeps the view." S4.1's capabilities on every request answer
  it for both.
- OpenProject's official MCP server (17.2+, `/mcp`, OAuth `mcp` scope or
  API token) exposes tools and data resources, no `ui://` views; it is an
  Enterprise add-on (Professional and up), so a dev instance needs an
  Enterprise token or a community server (for example
  `AndyEverything/openproject-mcp-server`). Neither has views. Its role
  here: tools-only regression, then the S6 form (J-S6-2). Contributing a
  native view upstream (Rails) is a topic of its own, not planned.
- Entire (`entire mcp`, docs.entire.com) is stdio only, two read-only
  tools (`agent_help`, `entire_status`), no views, no HTTP endpoint.
  Synaplan cannot connect until a stdio transport exists; that belongs to
  the out-of-process plugins plan, not to S4. As a playground it fits S6
  later: behind a dev-only stdio→HTTP bridge (`mcp-proxy` or
  supergateway), a written view could show a checkpoint timeline. Not
  scheduled; do not build the host around it.

## synaplan-opencloud

No change needed for S1 or S4: the extension calls Synaplan, not the other
way, and it is no MCP host.
For MCP work its dev stack does not fit yet (OpenCloud 9.2.0 without the
Graph search with aggregations, opencloud-eu/opencloud#3211; no Tika
extractor; the same port 9200 as Synaplan's `opencloud` profile). Ideas for
its own PRs: "Continue in Synaplan" from "Ask about this file…" and an
"Ask Synaplan about this folder" action, both opening a Synaplan chat that
the built-in OpenCloud connection then answers; the pin bump and Tika once
#3211 is released (ask first: compose).

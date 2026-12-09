# Status — MCP tool calls and views from MCP

S1 is logged in [`00_sprint.md`](./00_sprint.md) (its table and
measurements). This file logs S3 on.

| Step | State | Pull request | Journey walked |
| ---- | ----- | ------------ | -------------- |
| S3 | planned | | |
| S4 decisions | #1–#4 and #6 approved 2026-12-03; #5 and #7 open; pass-through decided (S7) | – | – |
| S4.1 | merged 2026-12-04 | [#3430](https://github.com/metadist/synaplan/pull/3430) | – |
| S4.2 | planned (#3 approved) | | – |
| S4.3 | planned, after the connection hub merged | | – |
| S4.4 | planned (#2 approved) | | – |
| S4.5 | planned (#1 approved) | | |
| S4.6 | planned, after the connection hub's approvals | | |
| S4.7 | planned (#3 approved) | | |
| S4.8 | planned (`synaplan-charts` and `synaplan`) | | – |
| S4.9 | proposed upstream (opencloud-mcp) | | |
| S4.10 | planned, ask first (compose profile) | | |
| S6 | planned (second proof: OpenProject, J-S6-2) | | |
| S7 | planned | | |
| S8 | waiting for decision #7 | | |

## Log

- **2026-12-02** — S3 extended (sound and pictures), S4 rewritten as the
  views sprint, S6–S8 added. Research: MCP Apps is stable since 2026-01-26;
  the draft of 2026-11-04 (ext-apps #717, released in 2.1.0) drops the
  double frame but keeps the second origin and the CSP header, so OP-S1
  needs no spike. mcpui.dev now points to MCP Apps.
  `@modelcontextprotocol/ext-apps` 2.1.0 is on npm; its peers need `zod`
  4.2, which the frontend has. opencloud-mcp `feat/mcp-apps` (Florian
  Schade) already serves three views, demoed in LibreChat 0.8.9; it has no
  player. Its stateless HTTP treats a request without capabilities as from
  a host that shows views (confirmed in the Go SDK: old-protocol requests
  get synthesized initialize parameters without capabilities), hence the
  per-request capabilities in S4.1. Synaplan has no MCP Apps code yet. No
  code written.
- **2026-12-02 (generic pass)** — S4 restructured as a generic host with a
  conformance matrix (contracts §9) at the owner's request: no server by
  name in any code path. Fixtures checked the same day: Grafana's
  `mcp-grafana` already ships MCP Apps views (charts, trace waterfall,
  app-only tool, `resources/read`, model-context updates, 1 MiB results)
  and becomes the second real fixture with the ext-apps map/pdf examples
  (S4.10, journeys J-S4-5/J-S4-6). OpenProject's official MCP server has
  tools and no views and is an Enterprise add-on, so it is the tools-only
  regression and S6's form proof (J-S6-2), not a view fixture. Entire's
  `entire mcp` is stdio only with two read tools, so Synaplan cannot
  connect at all today; it is named as a later playground behind a
  stdio→HTTP bridge, not a fixture. `MCP_APPS_MAX_RESULT_KB` raised to
  1024 for Grafana's viewer data. No code written.

- **2026-12-02** — Plan committed as PR
  [#3394](https://github.com/metadist/synaplan/pull/3394). Three Copilot
  rounds fixed in the plan: rollout inserts the row where missing (never
  overwrites an explicit off); view availability per connection and
  caller, registry cache keyed by it; one size budget for transport, view,
  resource and media (`McpResponseCap`, `MCP_APPS_MAX_RESOURCE_KB`, HTML
  default 2048); `_meta` kept through `McpToolExecutor`; `worker-src
  blob:` in the CSP; `updateModelContext` advertised only with its
  handler; Grafana fixture with `dsquery` and its token in the server's
  environment; download links through the link check; S3 shows every
  media file on the card, live and after reload.

- **2026-12-03** — S4 decisions recorded: #1 to #4 and #6 approved by
  the owner, #5 and #7 stay open. Pass-through decided: Synaplan's `/mcp`
  relays the views of a person's connections; tools answered from
  Synaplan's own API get none (S7).
- **2026-12-03 (S4.1)** — The client tells every server whether it shows
  views, in `initialize` and in each request's `_meta`; it keeps
  `_meta.ui`, the result's `_meta` and reads resources; a view-only tool is
  in no model-facing list. Measured on the local stack against
  opencloud-mcp `feat/mcp-apps` (642babf): a `tools/list` without
  capabilities in `_meta` gets 47 of 57 descriptions saying the user sees
  the result "in a view"; with `{}` none does and no tool has `_meta.ui`.
  mcp-grafana 2.5.0 (`--enable-query`, category `dsquery`) lists
  `grafana_app_viz_renderer` (`visibility: ["app"]`) only to a client that
  names the extension. Both recorded as fixtures. Not in this step: no
  caller asks with views yet (S4.4 wires the chat when the card can show
  one); `McpAppsConfig::viewsShownFor` already reads the person's switch
  row, S4.3 adds its endpoint and the other settings; `McpResponseCap`
  uses the defaults until S4.3; `MCP_APPS_ENABLED` is wired in
  `services.yaml` in S4.3 with `McpAppsModule`, which owns it
  (`ModuleOwnershipTest` wants every optional variable owned by a
  module), so until then the `MCP_APPS.ENABLED` row decides. Found on the way: opencloud-mcp merged
  PR 20 on 2026-12-03 and deleted `feat/graph-search-aggregations`, the
  ref `docker-compose.yml` builds by default; and `feat/mcp-apps` builds
  only after `mise run ui`, its Dockerfile does not build the views.
  Review: the 4/3 factor missed JSON escaping (a 25 MiB file from a server
  that writes `/` as `\/` was refused); the cap now counts text at six
  bytes a byte and base64 at 8/3 (contracts §2). Second review: those
  caps let in a million tiny values; the JSON outside strings now has its
  own budget, checked before decoding (29 ms over a 34 MiB media reply).
  Third review: an event stream was split into lines first (108 MiB for
  two million short lines), and JSON wrapped in one long text reached the
  runners' second decode; the stream is now searched from the end, and
  a tool result's text stays within `MAX_RESULT_KB`. Fourth review: that
  budget counts property names too. Fifth review: a paginated list kept
  every raw item of up to 20 pages; items are now mapped as each page
  arrives, and a list stops at 50,000 kept values (OpenCloud's 57 tools
  keep about 1,400).
- 2026-12-04 — S4.1 walked with OpenCloud in text mode (testuser, files in
  `Projects/Apollo` and `Documents`): "what's in my home folder", "list the
  action items of the Apollo meeting notes", "total of
  Projects/Apollo/budget-2026.csv", "hotel limit of the travel policy".
  Four faults on the way, fixed in the same PR: an `ask_user` whose
  question the planner wrote into `inputs` failed as empty; a reply of a
  read (or a `compose_reply` of one) showed the raw output with its
  structured JSON; the planner cannot know OpenCloud's space names, so a
  read without a space or with a folder as the space was refused
  (`OpenCloudSpaceArguments` fills the personal space from `list_spaces`
  and moves the folder into the path; the planner reads that it may leave
  `space` out); and `$n1.path` of a read never resolved, because the
  structured result follows the text. The chat also cut a list of bold
  folder links into link cards (`responseParser`). Planner variance stays:
  now and then it answers a named connection from chat alone.

## Housekeeping

- 2026-12-08 — Registered in [`ROADMAP.md`](../ROADMAP.md) as row 51 (row
  50 had gone to AgentMemory), with a decision line.
- 2026-12-08 — `20261016-out-of-process-plugins/STATUS.md` marks OP-S1 and
  OP13 as moved to S4 here.

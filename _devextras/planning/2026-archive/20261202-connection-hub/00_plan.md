> **Archived 2026-12-08.** The hub shipped in [#3396](https://github.com/metadist/synaplan/pull/3396) on 2026-12-02 (REST and MCP relay as the person, Apps → Hub, the `hub:read` and `hub:write` key scopes, `docs/HUB.md`), with the review fixes in [#3399](https://github.com/metadist/synaplan/pull/3399) the next day. "Later" at the end is not scheduled; its third item is S5 of [`20261202-mcp-tool-calls`](../../20261202-mcp-tool-calls/00_sprint.md). No dated browser walk was entered. The folder was never a roadmap row.

# Synaplan as a hub for connected services — plan

Synaplan already calls a person's connected services: MCP connections
(Jira, Notion, OpenCloud, any MCP server) and custom HTTP tools. This sprint
lets the person reach those same services **through Synaplan** from any API
or MCP client, as the identified user, with the permissions, approvals,
audit and limits that apply in chat. Synaplan becomes the one place where a
person's external services are connected, governed and used.

## What a client sees

| Way in | Endpoint | What it gives |
| --- | --- | --- |
| REST | `GET /api/v1/hub/tools` | The tools the caller may use: name, title, description, input schema, read/write class, permission |
| REST | `POST /api/v1/hub/call` | Calls one tool: the service's answer (content blocks, structured content, error flag), or an approval to wait for |
| REST | `GET /api/v1/hub/approvals/{id}` | The state of an approval a hub call asked for |
| MCP | `POST /mcp` (Synaplan's MCP server) | Every shared tool as a native MCP tool, named like the Messages gateway (`mcp__<id>__<tool>`, `custom__<id>__<slug>`) |

Management is in the web app (**Apps → Hub**): what is shared, how to connect a
client, a preview of what a client sees.

## Journey (U1)

Ada connected her team wiki (an MCP server) in Synaplan for chat. She wants
her own script and her Cursor session to search it too.

1. **Apps → Hub.** One card per service she connected, each at *Off*. The
   paired cloud is shown locked: "Only in the browser: it signs in with your
   sign-in here, which apps do not have".
2. She sets the wiki to **Read only**. The sentence under the choice changes
   to what apps can now do ("Apps can look things up. Tools that change
   something stay closed."). A toast confirms with **Undo**. The preview at the
   bottom lists the tools an app reaches now, each with its class and whether
   it asks first. A service with no read-only tool shows none, and the empty
   preview says why.
3. **Connect an app.** Step 1 links to **Apps → API & developers**: she creates
   a key and picks **Hub: Read only** (optionally **MCP server** for Synaplan's
   own tools in the same MCP connection). Step 2 lists the three addresses
   with copy buttons and a curl example.
4. Her script calls `POST /api/v1/hub/call`. A tool set to Approve answers
   `202`; she approves it under **Approvals** (Open leads back to the hub); the
   script repeats the call and gets the result.
5. To stop: the wiki back to **Off**, or revoke the key. Both hold from the
   next call.

```
┌ Apps → Hub ───────────────────────────────────────────────────┐
│ What apps may use                                             │
│  Wiki · Tool server (MCP) · 3 tools        [ Read only     ▾] │
│   Apps can look things up. Tools that change something…       │
│  OpenCloud · Only in the browser…          [ Off (locked)  ▾] │
├───────────────────────────────────────────────────────────────┤
│ Connect an app                                                │
│  1. Create a key under API & developers, choose Hub: …        │
│  2. GET  …/api/v1/hub/tools                        [Copy]     │
│     POST …/api/v1/hub/call                         [Copy]     │
│     MCP  …/mcp                                     [Copy]     │
├───────────────────────────────────────────────────────────────┤
│ What an app with read and write sees              [Refresh]   │
│  Wiki: mcp__12__search  Read · Runs without asking            │
└───────────────────────────────────────────────────────────────┘
```

Failure copy names what did not happen ("The change was not saved. Wiki stays
at Off. Try again."; "The hub could not be loaded. Nothing was changed.").
With the instance switch off, the app, the key choice and every route are
gone, with no teaser.

## Security model

Every layer must agree before a call leaves Synaplan:

1. **The instance allows it.** `TOOLS.HUB_ENABLED`, on by default as a kill
   switch (admin features page, group policies, `FEATURE_TOOLS_HUB_ENABLED`).
   Nothing is shared until a person shares it, so on by default exposes nothing.
2. **The person shared the service.** Per connection or custom tool: *off*
   (default), *read only*, or *read and write*. One BCONFIG row per person
   and service (group `HUB`, setting `mcp:<id>` / `custom:<id>`), written in
   one statement, so two changes at once cannot restore a level the person
   took away. Changed only in Synaplan's own session (web cookie, or the
   native app's session token); no key, access token or query token.
   Shared organisation tools and the shared Notion are never relayed: the
   person did not connect them.
3. **The client holds the right grant.**
   - API key: an explicit `hub:read` or `hub:write` scope (or `*`). Legacy
     full-access keys (empty or webhook-only scopes) do **not** inherit the
     hub, as with `compute:run`.
   - Synaplan OAuth access token (linked clouds): only with a hub scope in the
     token. The OAuth server grants platform scopes only, so a linked cloud
     never reaches the hub today.
   - OIDC bearer (a token issued for Synaplan) and the browser session: the
     person themselves, read and write.
   A key whose hub scope is its only way to `/mcp` sees only the hub there,
   whatever else it holds; Synaplan's own tools need `desktop:mcp`,
   `desktop:*` or full access.
4. **The tool's permission allows it.** The call goes through `ToolInvoker`
   and `ToolExecutionGate` exactly like chat: Block refuses, Approve asks the
   person in Synaplan, Auto runs. Read-only sharing or a `hub:read` client
   only ever reaches tools the service declares read-only.
5. **Limits.** `hub_calls` rate limiter per person (120 per minute), counted
   before the catalog asks any service; 64 KiB of arguments; the clamps of
   the executors (MCP responses 512 KiB). The catalog asks only the shared
   connections for their tools, building it is limited per person
   (`hub_discovery`, every MCP request and every listing), and the gate
   looks a call's tool up among its own connection's tools only.

Not relayed on purpose: the paired cloud's built-in server (it needs the
person's browser sign-in; relaying a client's token would be token
passthrough), organisation-shared tools, Synaplan's own skills.

## Approvals without a chat

A hub call to a tool set to *Approve* creates an approval whose requester is
`hub:<HMAC-SHA256 of tool and arguments, keyed with kernel.secret>`, so the
row gives nothing away about an argument such as a password. The client gets `202` with the approval
id (MCP: a tool error that says to wait). The person approves in Synaplan
(**Approvals**). The resume handler does **not** run hub approvals: approval
rows store redacted arguments, and only the client holds the real ones. The
client calls again with the same tool and arguments; the hub finds the
approved row by the hash, runs it once with `alreadyApproved`, and marks it
executed. Identical calls take turns (a lock per person, tool and argument
hash), so two at once cannot each ask the person. Redeeming an approval spares
the ask, not a Block that came later: the gate asks the policy again for the
call as it is classified now and refuses a block. Pending: the same approval
again, no second request. Rejected: `403`
until the row's lifetime ends. Approved rows nobody redeems expire with the
sweep.

## Audit, usage

- `hub.tool_called` for every call: tool, service, outcome, way in (api/mcp),
  client (key id, OAuth client, OIDC azp).
- `tool.executed` for writes (existing), usage as `TOOLS` / `MCP_TOOL`.

## Building blocks

| Piece | Where |
| --- | --- |
| Models | `App\Service\Hub\{HubLevel, HubTool, HubCallResult, HubAccess}` |
| Sharing | `App\Service\Hub\HubSharing`, `HubServices` (the list on Apps → Hub) |
| Access from the request | `App\Service\Hub\HubAccessResolver` |
| Catalog | `App\Service\Hub\HubCatalog` (on `ToolRegistry`) |
| Calls | `App\Service\Hub\HubCallService` (on `ToolInvoker`, channel `hub`) |
| Approvals | `HubApprovals` (redeem by hash), `ApprovalReference::KIND_HUB`, handler and sweep |
| REST | `App\Controller\HubController` |
| MCP | `App\Mcp\McpHubTools`, registered by `McpServerFactory` |
| Scopes | `ApiKeyScope::HUB_READ`, `HUB_WRITE`; `/api/v1/hub/sharing` session only |
| UI | `components/config/hub/*`, app `hub`, API key scopes, admin policy flag |
| Docs | `docs/HUB.md`, links from CONNECTIONS, API docs, ADMIN, README |

## Later

- More services through the same hub: calendar, mail and cloud folders as
  executors in the tool layer.
- Per-client grants (which key may use which service) and an activity view.
- The paired cloud's server for API clients through a token exchange (S5 of
  the MCP sprint).

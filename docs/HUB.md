> **[Main README](../README.md)** · **[Documentation Index](README.md)** · **Track 4: Channels, Gateways & Integrations**
> **See also:** [External Connections](CONNECTIONS.md) · [OpenAI-Compatible API](OPENAI_COMPATIBLE_API.md) · [Anthropic-Compatible API](ANTHROPIC_COMPATIBLE_API.md) · [Synaplan Desktop](DESKTOP.md)

# Hub: your connected services, through Synaplan

> **In this guide:** Synaplan consumes MCP, provides an MCP server, and bridges the servers you connect into one consumer. This page is the bridge: one REST API and Synaplan's own MCP server, the five checks every call passes, the sharing choice under **Apps → Hub**, the `hub:read` / `hub:write` key scopes, approvals without a chat, limits, audit, and troubleshooting.

Synaplan uses MCP in three directions.

- **Consume.** A person connects MCP servers (a wiki, a ticket system, a CRM,
  an n8n flow, OpenCloud) so chat, saved tasks, and agents can call their
  tools. Setup is [External Connections](CONNECTIONS.md).
- **Provide.** Synaplan is itself an MCP server at `POST /mcp`. A client with
  a key reaches that person's knowledge, chats, and memories. See the public
  [MCP guide](https://docs.synaplan.com/mcp).
- **Bridge.** The hub is the third direction. Call your own Synaplan — `POST
  /api/v1/hub/call`, or the same tools on `POST /mcp` — and you reach every
  MCP service that person shared. One address, one key. Synaplan calls each
  service **as that person**, with the permission they set for each tool,
  and writes the call to the audit log. The service's own credentials
  (OAuth tokens, API keys) stay in Synaplan's credential vault and never
  reach the client.

A script, a Cursor or Claude session, or another AI client talks to Synaplan
only. A key that also includes the MCP server reaches Synaplan's own tools
in that same connection; the hub grant is what reaches the bridged servers.

| What a client uses | Address | Credential |
| ------------------ | ------- | ---------- |
| List the tools it may call | `GET /api/v1/hub/tools` | API key with `hub:read` or `hub:write` |
| Call one tool | `POST /api/v1/hub/call` | same |
| Check an approval | `GET /api/v1/hub/approvals/{id}` | same |
| The same tools as MCP tools | `POST /mcp` (Streamable HTTP) | same, or a key that also has `desktop:mcp` |

---

## Five checks before a call runs

Every call passes all five, in this order. Any one of them alone keeps a
call from running.

1. **The installation allows the hub.** `TOOLS.HUB_ENABLED`
   (`FEATURE_TOOLS_HUB_ENABLED`, Admin → System configuration → Features →
   Tools & approvals) is on by default and works as a kill switch. Off: every
   `/api/v1/hub/*` route answers 404, the MCP server lists no hub tools, and
   **Apps → Hub** is not shown. A group policy can switch it off for some
   people only (Users → Policies → feature switches).
2. **The person shared the service.** Under **Apps → Hub** every service has a
   level: **Off** (the default), **Read only**, or **Read and write**. Nothing
   is reachable until the person picks a level. Each choice is one `BCONFIG`
   row of the person (group `HUB`, setting `mcp:<id>` or `custom:<id>`), so
   changing one service never touches another. It can only be changed while
   signed in to Synaplan itself (the web app's session, or the mobile app):
   no API key, access token or token in the address reaches
   `/api/v1/hub/sharing`.
3. **The client has a hub grant.** An API key reaches the hub only with the
   scope `hub:read` or `hub:write`, chosen when the key is created
   (**Apps → API & developers → Hub**). `hub:write` includes `hub:read`.
   An explicit `*` includes the hub; no other scope does, `legacy` included. A token the identity
   provider issued for Synaplan and Synaplan's own session are the person
   themselves and reach read and write. A linked cloud (Nextcloud, ownCloud,
   OpenCloud) signs in with Synaplan's OAuth and never reaches the hub: its
   scopes do not include it. Any other way in reaches nothing.
4. **The tool's permission allows it.** The same gate as chat applies
   (`ToolExecutionGate`): **Auto** runs, **Approve** waits for the person (see
   [Approvals without a chat](#approvals-without-a-chat)), **Block** never runs
   and is not listed. While approvals are switched off for the installation
   (`TOOLS.APPROVALS_ENABLED`), tools set to Approve are left out of the hub,
   because there would be nobody to ask.
5. **The limits hold.** 120 calls per minute per person (rate limiter
   `hub_calls`, counted before any service is asked), arguments up to 64 KiB
   of JSON, and the tool's own timeout. Building the list of tools (every
   request to the MCP server and every `GET /api/v1/hub/tools`) has its own
   limit of 120 per minute per person (`hub_discovery`). Only the
   connections the person shared are asked for their tools, and a call
   looks its tool up among its own connection's tools only.

### What Read only reaches

Read only reaches the tools a service declares as read-only: an MCP tool with
`readOnlyHint: true`, a custom tool whose side effect is **Read**. Everything
else needs Read and write. An MCP tool without hints counts as destructive,
as the MCP specification defines; most of them ask before they run by default
(see [Tool permissions](CONNECTIONS.md#tool-permissions-every-mcp-connection)).

The grant applies on top: a `hub:read` key sees only read-only tools, even
when the person chose Read and write for the service.

### What never goes through the hub

- **Services someone else shares with the person**, such as an organisation's
  shared connection or shared Notion. Only the owner of a connection may relay
  it.
- **The paired cloud** (the built-in OpenCloud connection, see
  [CONNECTIONS.md](CONNECTIONS.md#the-paired-cloud-built-in-mcp-connection)).
  It signs in with the person's own sign-in. Relaying it would hand that
  sign-in to a client, so **Apps → Hub** shows it as "Only in the browser"
  and refuses it (`409`).
- **Connections and custom tools that are turned off.** They stay at their
  level, but nothing is reachable until they are turned on again.

---

## Set it up

1. Connect a service: **Apps → Tool servers (MCP)** or **Apps → Custom tools**.
2. Open **Apps → Hub** and choose **Read only** or **Read and write** for the
   service. The sentence under the choice says what an app can do now; the
   toast offers **Undo**. The preview at the bottom lists the tools a key with
   read and write reaches right now.
3. Open **Apps → API & developers**, create a key, and pick **Hub: Read only**
   or **Hub: Read and write**. A key with only a hub choice reaches the hub and
   nothing else. Tick **MCP server** as well to use Synaplan's own tools (chat,
   knowledge, memories) in the same MCP connection.
4. Give the client the key and one of the addresses from the **Connect an app**
   card.

To stop a client, set the service to **Off** or revoke the key. Both take
effect with the next call.

---

## REST

The key goes into `X-API-Key: sk_…` (or `Authorization: Bearer sk_…`).

### List the tools

```bash
curl -H "X-API-Key: sk_…" https://your-synaplan-host/api/v1/hub/tools
```

```json
{
  "success": true,
  "tools": [
    {
      "name": "mcp__12__search",
      "title": "Wiki · search",
      "description": "Find pages by text",
      "inputSchema": { "type": "object", "properties": { "query": { "type": "string" } }, "required": ["query"] },
      "sideEffect": "read",
      "permission": "auto",
      "service": { "kind": "mcp", "id": 12, "name": "Wiki" },
      "annotations": { "readOnlyHint": true }
    }
  ]
}
```

Tool names are `mcp__{connectionId}__{tool}` for an MCP connection and
`custom__{toolId}__{name}` for a custom tool. Characters other than letters,
digits, `_` and `-` become `_`. If two tools of one connection would then share
a name (`notes.list` and `notes_list`), the tool really called that keeps it
and the other one's name ends in a mark (`mcp__12__notes_list_1f8325b2`).
Otherwise names stay the same as long as the connection or the tool exists.
`permission` is `auto` or `approve`; tools
set to Block are not listed.

### Call a tool

```bash
curl -X POST -H "X-API-Key: sk_…" -H "Content-Type: application/json" \
  -d '{"tool": "mcp__12__search", "arguments": {"query": "invoice 2026"}}' \
  https://your-synaplan-host/api/v1/hub/call
```

```json
{
  "success": true,
  "status": "done",
  "tool": "mcp__12__search",
  "isError": false,
  "text": "3 pages found …",
  "content": [{ "type": "text", "text": "3 pages found …" }],
  "structuredContent": null,
  "approval": null,
  "retryAfter": null
}
```

`content` carries the service's MCP content blocks as they came;
`structuredContent` its structured result, if any. For a custom tool,
`structuredContent` holds the HTTP status and the mapped fields, and
`isError` is true for a status outside 2xx. `isError` means the tool ran and
the service reported an error; the call itself succeeded.

| HTTP | `status` | Meaning | What the client does |
| ---- | -------- | ------- | -------------------- |
| 200 | `done` | The tool ran. | Read `content` / `structuredContent`; check `isError`. |
| 202 | `approval_required` | The person approves the call first. | Wait, then call again with the same tool and arguments. |
| 400 | – | The body is not `{"tool": "…", "arguments": {…}}`. | Fix the request. |
| 403 | `refused` | The tool's permission refused it. | Do not retry. |
| 403 | `rejected` | The person rejected this call. | Do not retry with the same arguments. |
| 404 | `not_found` | No such tool for this client: a typo, not shared, or beyond the key's grant. | List the tools again. |
| 422 | `invalid` | The arguments are larger than 64 KiB. | Send less. |
| 429 | `rate_limited` | More than 120 calls in a minute. | Wait `Retry-After` seconds. |
| 502 | `failed` | The service could not be reached, refused the sign-in, or a custom tool's request could not be sent. | Retry later; the person may need to reconnect it. |
| 504 | `timed_out` | The service did not answer in time. | Retry later. |

`GET /api/v1/hub/tools` answers `429` with `Retry-After` past its own limit.

### Approvals without a chat

A tool set to **Approve** does not run on the first call. The client gets
`202` and the approval:

```json
{
  "success": false,
  "status": "approval_required",
  "tool": "mcp__12__create_page",
  "isError": false,
  "text": "This call needs the approval of the person in Synaplan (approval #41, under Approvals). Call mcp__12__create_page again with the same arguments once it is approved.",
  "content": [],
  "structuredContent": null,
  "approval": { "id": 41, "status": "pending", "expiresAt": 1796236800 },
  "retryAfter": null
}
```

1. The person sees the request under **Approvals**, with the tool and its
   arguments (secrets masked), and approves or rejects it. **Open** leads to
   **Apps → Hub**.
2. The client checks `GET /api/v1/hub/approvals/41` (or simply calls again):
   `pending`, `approved`, `rejected`, `expired`, `executed`, or `failed`.
3. Once it is `approved`, the client sends **the same call again**: same tool,
   same arguments. Synaplan matches it to the approval by a hash of the tool
   name and the arguments, keyed with the installation's secret (so the
   stored value gives nothing away about an argument such as a password),
   runs it once, and answers `200`. The approval is then `executed`, or
   `failed` when a custom tool's service answered with a status outside 2xx.

A repeat before the decision answers `202` with the same approval; no second
request reaches the person, even when identical calls arrive at the same
moment (they are taken one at a time). An approval spares asking again, not a
Block that came later: when a group policy, the instance default or the
connection blocks the tool by the time the client repeats the call, it
answers `403` `refused` and does not run. A rejected call answers `403` until its approval
expires. Different arguments are a different call and ask again. An approved
call that nobody sends again expires at `expiresAt`, so an old approval never
lets a later call through.

Synaplan does not run the call itself after the approval: it stores the
arguments only with secrets masked, and the client holds the real ones. The
client also gets the result in its own request.

---

## MCP

Synaplan's MCP server at `/mcp` lists the same tools as native MCP tools.

```bash
# Claude Code
claude mcp add --transport http synaplan https://your-synaplan-host/mcp \
  --header "X-API-Key: sk_…"
```

```json
// Cursor: ~/.cursor/mcp.json
{
  "mcpServers": {
    "synaplan": {
      "url": "https://your-synaplan-host/mcp",
      "headers": { "X-API-Key": "sk_…" }
    }
  }
}
```

- A key whose hub scope is its only way to `/mcp` sees only the hub tools,
  and the server's instructions describe just those; other scopes the key
  holds do not change that. Synaplan's own tools need `desktop:mcp` (the
  **MCP server** box on the key form), `desktop:*` or `*`.
- Names are the REST names. Each description starts with
  `[Service through Synaplan]`, and the service's hints (`readOnlyHint`,
  `destructiveHint`, `idempotentHint`, `openWorldHint`) are passed on.
- The MCP SDK checks the arguments against the tool's schema before the call
  reaches the service (`-32602` on a mismatch).
- Past 120 requests a minute per person, a request lists no hub tools until
  the minute is over, so a client in a loop does not keep asking the
  person's services.
- A tool set to Approve says so in its description. Its first call returns a
  tool error that names the approval; after the person approved it, the
  client calls again with the same arguments. Everything else follows the
  REST rules above.

---

## Audit and usage

Every call that reached a tool writes the audit action `hub.tool_called`
(Admin → Users → Audit) with the service, the way in (`api` or `mcp`), the
client (`api_key:<id>`, `oidc:<client>` or `session`), the outcome, and the
approval, if any. The arguments are not written to the audit log. Writes are
audited by the tool layer as well, and usage is booked the same way as a tool
call from chat.

---

## Troubleshooting

| What you see | Why | What to do |
| ------------ | --- | ---------- |
| `403` `insufficient_scope` | The key has no hub scope. Full-access keys from before do not include it. | Create a key with a hub choice. |
| `404` on every `/api/v1/hub/*` route | The hub is switched off for the installation or for the person's group. | Ask the administrator. |
| The tool list is empty | Nothing is shared yet; or the key has `hub:read` and the service declares no read-only tool; or every tool is set to Block. | Check **Apps → Hub** and the preview there. |
| A tool is missing that chat can use | Its permission is Block, or Approve while approvals are switched off. | Change the tool's permission on its connection. |
| `202` again and again | The approval is still pending. | The person approves it under **Approvals**. |
| `403` `rejected` | The person rejected this call. | Change the request; different arguments ask again. |
| `502` `failed` | The service did not answer or its sign-in expired. | Open the connection in Synaplan and reconnect it. |
| The hub tools vanish from an MCP client for a minute | More than 120 requests a minute. | Slow the client down; they come back by themselves. |
| Every tool of one connection is missing | Two of its tools have the same name once cleaned up for MCP (`search.items`, `search_items`); the connection is left out so the others keep working, and the log says so. | Rename one of them on the server. |
| `409` when sharing a service | It signs in with the person's own sign-in (the paired cloud). | It works in Synaplan's chat only. |

---

## For developers

| Piece | Where |
| ----- | ----- |
| Sharing levels, storage | `App\Service\Hub\HubSharing`, `HubLevel`, `HubServices`, `ConfigRepository::upsertValue()` / `ownValues()` |
| Who is calling (key scope, token, session) | `App\Service\Hub\HubAccessResolver`, `App\Security\ApiKeyScope::hubGrant()` / `grantsMcpServer()`, `CookieTokenAuthenticator::SESSION_ATTRIBUTE` |
| Which tools a client sees | `App\Service\Hub\HubCatalog` (over `ToolRegistry::forUser()` and `ApprovalPolicy`) |
| One call: limits, approval (one at a time per person, tool and arguments), gate, audit | `App\Service\Hub\HubCallService`, `HubApprovals`, `HubCallResult` |
| Which connections are asked for their tools | `McpClientToolSource::CONTEXT_SERVER_IDS`, `McpToolRegistry::catalogForUser()` |
| REST | `App\Controller\HubController` (OpenAPI tag `Hub`) |
| MCP | `App\Mcp\McpHubTools`, registered by `McpServerFactory::build()` |
| Approvals | `ApprovalReference::KIND_HUB`; `ResumeApprovalCommandHandler` leaves hub approvals to the client; `ApprovalExpiryService` expires approved ones nobody redeemed |
| UI | `frontend/src/components/config/hub/`, `frontend/src/services/api/hubApi.ts`, the key form in `ApiKeyScopeChoices.vue` |
| Tests | `backend/tests/Unit/Service/Hub/`, `backend/tests/Controller/HubControllerTest.php`, `backend/tests/Unit/Mcp/McpHubToolsTest.php`, `frontend/tests/e2e/tests/hub.spec.ts` |

Every hub call runs through `ToolInvoker` with `ToolChannel::HUB`, the same
path chat and saved tasks use, so a tool permission, an approval policy, or
a kill switch on a connection applies to the hub without extra code.

---

> **[Main README](../README.md)** · **[Documentation Index](README.md)** · **Track 4: Channels, Gateways & Integrations**

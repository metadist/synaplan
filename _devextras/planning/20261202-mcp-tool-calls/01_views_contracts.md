# Contracts — views from MCP (S3, S4, S6–S8)

Binding for every card in [`02_views_steps.md`](./02_views_steps.md). A change
here is a change of the plan, written down before the code.

## 0. Why MCP Apps, and the shape of it

| | MCP Apps (`io.modelcontextprotocol/ui`) | MCP-UI ([mcpui.dev](https://mcpui.dev/)) |
| --- | --- | --- |
| What it is | The official MCP extension (SEP-1865), **stable 2026-01-26**. The draft adds downloads, teardown asked by the view, sampling and tools a view offers | The community project MCP Apps grew out of. Its site now reads "MCP-UI → MCP Apps": its packages implement MCP Apps and keep an adapter for older hosts |
| Browser side | `@modelcontextprotocol/ext-apps` 2.x `AppBridge`: no framework, takes `null` instead of an MCP client and lets the host answer every request itself | `@mcp-ui/client` `AppRenderer`: a React component around the same bridge |
| Who renders it | Claude, ChatGPT, VS Code, Goose, LibreChat and other hosts | older MCP-UI hosts, through its adapter |
| Fit for Synaplan | Vue 3 front end, the MCP session held in PHP | React only |

Synaplan speaks MCP Apps, wraps `AppBridge` in a Vue composable and installs
no `@mcp-ui/*` package. Servers built with MCP-UI's server package, or with
ext-apps as opencloud-mcp is, work unchanged. The plain `text/html` format
of older MCP-UI hosts is not supported.

```text
 Browser, app origin (https://synaplan.example)
 ┌──────────────────────────────────────────────────────────────────────┐
 │ task card ── McpViewCard.vue ── useMcpViewBridge (AppBridge)         │
 │                   │ postMessage, JSON-RPC          │ /api/v1/mcp-views│
 │  ┌────────────────▼────────────────────────────┐   │ (session)       │
 │  │ iframe sandbox="allow-scripts               │   │                 │
 │  │        allow-same-origin allow-forms"       │   │                 │
 │  │ src=https://{hash}.views.example/_view/{t}  │   │                 │
 │  └────────────────▲────────────────────────────┘   │                 │
 └───────────────────┼─────────────────────────────────┼─────────────────┘
       GET, no cookie, CSP header for this view        │
 ┌───────────────────┴─────────────────────────────────▼─────────────────┐
 │ Synaplan backend: McpViewService · McpViewCsp · McpViewCalls          │
 │ ToolInvoker (permissions, approvals, audit, limits)                   │
 │ McpClient holds the only MCP session ── tools/call, resources/read ──► MCP server
 └───────────────────────────────────────────────────────────────────────┘
```

Three rules: the MCP session and its tokens stay in PHP; the view host
answers one route and nothing else; a call from a view goes through
`ToolInvoker` exactly like a call from chat.

One variable picks the frame:

| `MCP_APPS_VIEW_ORIGIN` | Frame | What the person gets |
| --- | --- | --- |
| empty | `srcdoc`, `sandbox="allow-scripts allow-forms"`, CSP as `<meta>`, an opaque origin | every view on its own, no storage. A documented deviation from the spec (no `allow-same-origin`). For a laptop and the first walk (S4.5) |
| `https://views.example.org` | one view host | storage works; views of different connections share one origin |
| `https://*.views.example.org` | one host per connection and person (`{hash}.views.example.org`) | storage works and connections are separated. **Production** |

LibreChat, opencloud-mcp's demo host, does the same: its views come from
`sandbox.localhost`, framed only by the chat (`MCP_SANDBOX_FRAME_ANCESTORS`).

## 1. Settings and environment

One prefix, `MCP_APPS_*`. Order: environment → global `BCONFIG` row (group
`MCP_APPS`, owner 0) → default. A set variable locks its admin field and
names itself (`envOverride`, as `CHAT_ARTIFACTS_ENABLED` does today). The
field key is the variable name. Admin page: System configuration → Channels
→ **Interactive views (MCP Apps)**, next to `MCP_CLIENT_ENABLED`.

| Variable | `BCONFIG` setting | Default | Values |
| --- | --- | --- | --- |
| `MCP_APPS_ENABLED` | `ENABLED` | off | master switch. Off: capabilities say no views, no card, routes answer 404 |
| `MCP_APPS_VIEW_ORIGIN` | – (infrastructure) | empty | empty, `https://views.example.org` or `https://*.views.example.org` (§0) |
| `MCP_APPS_FRAME_ANCESTORS` | – | origins of `FRONTEND_URL` and `APP_URL` | space-separated origins |
| `MCP_APPS_CONNECTION_DEFAULT` | `CONNECTION_DEFAULT` | `on` | `on`: a connection shows its views until the person switches them off; `off`: the person switches them on per connection |
| `MCP_APPS_EXTERNAL_DOMAINS` | `EXTERNAL_DOMAINS` | `declared` | `declared` (what the view declares, minus the blocklist), `allowlist` (only the allowlist), `none` |
| `MCP_APPS_DOMAIN_ALLOWLIST` | `DOMAIN_ALLOWLIST` | empty | comma-separated `https://host[:port]` or `https://*.host` |
| `MCP_APPS_DOMAIN_BLOCKLIST` | `DOMAIN_BLOCKLIST` | empty | same format |
| `MCP_APPS_PERMISSIONS` | `PERMISSIONS` | `clipboardWrite` | subset of `camera,microphone,geolocation,clipboardWrite` (opencloud-mcp's shares view asks for `clipboardWrite`) |
| `MCP_APPS_MESSAGES` | `MESSAGES` | `confirm` | what `ui/message` does: `confirm`, `allow`, `off` |
| `MCP_APPS_WRITTEN` | `WRITTEN` | on | views Synaplan writes (S6) use the frame and the kit; also needs `CHAT_ARTIFACTS_ENABLED` |
| `MCP_APPS_WRITTEN_TOOLS` | `WRITTEN_TOOLS` | `read` | `none`, `read`, `read_write` (a write still asks) |
| `MCP_APPS_MAX_HTML_KB` | `MAX_HTML_KB` | 2048 | 64–8192 (Grafana's view alone is about 1.3 MB) |
| `MCP_APPS_MAX_RESOURCE_KB` | `MAX_RESOURCE_KB` | 8192 | 256–16384: a resource a view reads through the host (Grafana's renderer script is about 3.7 MB) |
| `MCP_APPS_MAX_RESULT_KB` | `MAX_RESULT_KB` | 1024 | the tool result kept for the view, 64–2048 (Grafana's viewer data alone can be 1 MiB; the text a model reads stays clamped far below this) |
| `MCP_APPS_CALLS_PER_MINUTE` | `CALLS_PER_MINUTE` | 60 | per person, 10–600 |
| `MCP_APPS_MAX_DOWNLOAD_MB` | `MAX_DOWNLOAD_MB` | 25 | `ui/download-file`, 1–100 |
| `MCP_APPS_MOBILE` | `MOBILE` | off | frames in the native shell (S8, a store release) |
| `MCP_MAX_MEDIA_MB` | `MCP.MAX_MEDIA_MB` | 25 | S3: audio, image and file blocks kept as files; S4.6: the size of such a block a view asked for, 1–200 |

A value outside its range or list is ignored and logged, and the default
applies.

Per person: the row `MCP_APPS.CONNECTIONS` (owner = the person) holds JSON
`{"<serverId>": true|false}`, the "Show interactive views" switch of each
connection, stored the way `TOOLS.HUB_SHARING` is. The paired cloud's
built-in server (`OidcCloudMcp`, OpenCloud's MCP server) is a connection
like any other.

Module `mcp_apps` (`App\Module\Chat\McpAppsModule`): `configuredBy` lists
every variable above; `routeNames` are `api_mcp_view_*` and
`mcp_view_host_*`; the status reads off, basic isolation, one view host, or
one host per connection; `mobileClass` is `OtaCandidate`.

## 2. MCP client (S4.1)

- `initialize`: when on, send
  `capabilities.extensions["io.modelcontextprotocol/ui"] = {"mimeTypes": ["text/html;profile=mcp-app"]}`;
  when off, `capabilities` without that extension.
- **Every request** also carries the same object in
  `params._meta["io.modelcontextprotocol/clientCapabilities"]`, `{}` while
  off. A stateless server of the 2026-07-28 revision (opencloud-mcp) never
  sees `initialize` again, treats a request without capabilities as coming
  from a host that shows views, and then describes its tools as shown in a
  view. The Go SDK reads this key on old-protocol requests too; other
  servers ignore an unknown `_meta` key.
- **Availability is per connection and per caller**, not global: views are
  advertised to a server only when the module is on, the person's switch
  for that connection is on, and the caller can render (the web and native
  chat). Everywhere else — the Messages and OpenAI gateways, Saved Tasks,
  workers, the hub — the capabilities are `{}` and no view is opened, so
  those callers keep the text behaviour (a server like Grafana then
  directs the model to its source query, as it is designed to). One
  resolver (`McpAppsConfig::viewsShownFor(user, server, channel)`) answers
  for `McpClient`, the registry and `McpViewService`; no caller decides
  alone. `McpToolRegistry`'s cache key gains this availability next to the
  URL/auth revision, because a server's `tools/list` answer (view links,
  even descriptions) depends on it — a server-only key would serve
  view-shaped tools for 300 s after views were switched off.
- `tools/list`: keep `_meta.ui.resourceUri` (starts with `ui://`, at most
  512 characters) and `_meta.ui.visibility` (a subset of `model`, `app`;
  both when absent). Read the deprecated `_meta["ui/resourceUri"]` as well.
- `tools/call`: keep the result's `_meta` for the view, and never give it to
  a model. opencloud-mcp names the tools a view may click in
  `_meta["opencloud.eu/tools"]` and the call that repeats a read in
  `_meta["opencloud.eu/again"]`.
- `resources/read` (new `McpClient::readResource`): for a view, the first
  content item whose MIME type is `text/html;profile=mcp-app` (parameters
  normalized), from `text` or base64 `blob`, at most `MAX_HTML_KB` before
  decoding. `_meta.ui` comes from the content item, otherwise from the
  `resources/list` entry (paginated, read only when needed). The same
  method serves a view's own reads of *any* resource of its connection
  (Grafana's view reads a script resource this way): passed through
  unchanged, at most `MAX_RESOURCE_KB`, never a resource of another
  connection.
- Value objects in `App\Model\Mcp`: `McpToolUi` (resourceUri, visibility)
  and `McpUiResource` (uri, html, sha256, csp with the four lists,
  permissions, domain, prefersBorder).
- Cache pool `cache.mcp_views` (Redis, 600 s), keyed by person, connection
  and uri.
- **Response size follows the operation, not one constant.** Today
  `McpClient::MAX_RESPONSE_BYTES` (512 KiB) rejects a response before
  anything can process it, which would break both S3's media and a 1 MiB
  view result. One helper (`McpResponseCap`) computes the cap, counting
  each payload as JSON may write it at worst (text six bytes a byte,
  `\u00XX` or Go's `\u003c`; base64 8/3, since PHP writes `/` as `\/`)
  plus 64 KiB of envelope: `tools/call` gets `MAX_RESULT_KB` as text plus
  `MCP_MAX_MEDIA_MB × 1024` as base64; `resources/read` gets the largest of
  `MAX_HTML_KB` and `MAX_RESOURCE_KB` as text and `MCP_MAX_MEDIA_MB × 1024`
  as base64; everything else keeps 512 KiB. With the defaults that is
  about 73 MiB and 67 MiB, within the 512 MiB of PHP and the workers.
  Only long strings may use that room: the JSON outside string literals
  (with their quotes) stays within 512 KiB, for `tools/call` within
  `MAX_RESULT_KB` plus 64 KiB, checked before `json_decode`, because a
  million tiny values would decode into more PHP arrays than a worker has
  memory for. Of a decoded tool result only media (the base64 of image and
  audio blocks and of resource blobs) may exceed `MAX_RESULT_KB` (strings
  and property names at every level count), since
  callers decode a result's text as JSON once more. An event stream is
  searched for its last `data:` line from the end, never split into lines.
  A paginated list keeps only the mapped entries of each page and stops at
  50,000 kept values across its pages. What a model reads stays clamped
  as today (`formatContent`); the larger caps only feed files (S3) and
  views (S4). Whoever lands first of S3 and S4.1 adds the helper; the
  other reuses it. The budgets are consistent by construction: no setting
  may permit a payload the transport then refuses.
- **The result's `_meta` survives the tool path.** `McpToolExecutor`
  rebuilds its result today without `_meta`, so keeping it in `McpClient`
  is not enough: it goes into `ToolExecution`'s details as `meta`, and
  `ToolInvoker` forwards it untouched. It never enters model-facing text,
  which an end-to-end test asserts (S4.1).
- A tool whose visibility lacks `model` is in no model-facing list: the
  planner prompt (`McpToolPrompt`), the chat loop (`ConnectedToolCatalog`),
  the Messages and OpenAI gateways (`McpToolCatalogAdapter`,
  `OpenAiGatewayToolCatalog`) and the hub catalog. The tool permissions page
  still lists it, labelled "Only the view uses this".

## 3. Data

Table `BMCPVIEWS`, created by a migration in raw, idempotent SQL:

| Column | Type | Meaning |
| --- | --- | --- |
| `BID` | bigint, primary key | |
| `BPUBLICID` | char(26), unique | ULID, used in URLs |
| `BUSERID` | bigint | the person; every query filters by it |
| `BMESSAGEID` | bigint, null | the chat message the card belongs to |
| `BSOURCE` | varchar(16) | `connection` or `written` |
| `BSERVERID` | bigint, null | the connection, as `CardTrace` names it (`server_id`) |
| `BTOOL` | varchar(160) | the tool that opened the view |
| `BURI` | varchar(512) | `ui://…`; written views: `ui://synaplan/view/{BPUBLICID}` |
| `BFILEID` | bigint, null | written views: the HTML file of the person |
| `BINPUT` | mediumtext | the tool arguments as JSON, at most 16 KB |
| `BRESULT` | mediumtext | the `CallToolResult` with its `_meta` as JSON, at most `MAX_RESULT_KB` |
| `BTOOLS` | text, null | written views: declared and allowed tools, JSON |
| `BCONTEXT` | text, null | the last `ui/update-model-context`, at most 8 KB |
| `BHTMLSHA256` | char(64) | the template served last, for the audit log |
| `BCREATED` | varchar(20) | house format |

Index `(BUSERID, BMESSAGEID)`. Deleting the message or the account deletes
its rows (`AccountRecordsEraser`).

## 4. API

Every route acts as the signed-in person (session or the person's bearer
token), answers `404 feature_not_configured` while the module is off, and
carries complete OpenAPI annotations. The frontend uses the generated Zod
schemas.

| Method | Path | Body → answer | Step |
| --- | --- | --- | --- |
| GET | `/api/v1/mcp-views/{id}` | → `{id, source, title, connection?: {id, name}, tool, frame: {mode, url?, html?, sandbox, allow}, prefersBorder, toolInput, toolResult, tools?: {declared, allowed}}` | S4.4 |
| POST | `/api/v1/mcp-views/{id}/call` | `{name, arguments}` → `CallToolResult` with its `_meta`; `202 {approvalId}`; `403` refused; `429` limit | S4.6 |
| POST | `/api/v1/mcp-views/{id}/read` | `{uri}` → `ReadResourceResult` (same connection) | S4.6 |
| PUT | `/api/v1/mcp-views/{id}/context` | `{content?, structuredContent?}` → `204` | S4.6 |
| POST | `/api/v1/mcp-views/written` | `{messageId, title, html}` → the view | S6 |
| POST | `/api/v1/mcp-views/{id}/tools/allow` | `{tools: [...]}` → `204` | S6 |
| GET, PUT | `/api/v1/mcp-servers/{id}/views` | `{enabled}` | S4.3 |
| GET | `{view host}/_view/{token}` | the view document | S4.7 |
| GET | `{view host}/_view/health` | `204` | S4.7 |

Limits: arguments at most 64 KB; a view call's result is clamped by
`MAX_RESULT_KB`, except an `audio` or `image` block a view asked for, which
may reach `MCP_MAX_MEDIA_MB` — the transport cap of §2 is sized to carry
both, so nothing is rejected before the clamp. Rate limiter
`mcp_view_calls` at `CALLS_PER_MINUTE` per person.

## 5. The frame and the view document

**Frame attributes**

| Mode | Attributes |
| --- | --- |
| opaque | `sandbox="allow-scripts allow-forms"`, `srcdoc` |
| one host, one host per connection | `sandbox="allow-scripts allow-same-origin allow-forms"`, `src`, `allow` from the granted permissions (`buildAllowAttribute` of ext-apps), `referrerpolicy="no-referrer"` |

Never: `allow-popups`, `allow-popups-to-escape-sandbox`,
`allow-top-navigation*`, `allow-modals`, `allow-downloads`. `allow-forms` is
there because a sandbox without it does not even fire `submit`; the
reference host of ext-apps sets it too.

**CSP**, built in one place (`McpViewCsp`). On the view host it is an HTTP
header. In opaque mode it is the first `<meta>` in `<head>`, without
`frame-ancestors`, which a meta tag cannot carry.

```text
default-src 'none';
script-src 'self' 'unsafe-inline' R;  style-src 'self' 'unsafe-inline' R;
img-src 'self' data: blob: R;  font-src 'self' data: R;  media-src 'self' data: blob: R;
connect-src C or 'none';  frame-src F or 'none';  base-uri B or 'self';
worker-src 'self' blob: R;  object-src 'none';  form-action 'none';
frame-ancestors A
```

- R, C, F and B are the view's `resourceDomains`, `connectDomains`,
  `frameDomains` and `baseUriDomains` after `MCP_APPS_EXTERNAL_DOMAINS` and
  the blocklist. An entry is kept only as `https://host[:port]` or
  `https://*.host` (`http` only when `APP_ENV=dev`); an entry with a path,
  quote, semicolon or whitespace is dropped and logged. opencloud-mcp
  declares OpenCloud's origin in `resourceDomains`, which is what lets its
  view load previews and play a file from OpenCloud.
- `blob:` for pictures and sound lets a view play what a tool returned.
  `worker-src 'self' blob:` is there because workers otherwise fall back
  to `script-src` and the map's Cesium workers (built from `blob:`) would
  never start; the reference host allows the same. `form-action 'none'`
  keeps a form from posting data away. A is `MCP_APPS_FRAME_ANCESTORS`.

**View document headers** on the view host: `Content-Type: text/html;
charset=utf-8`, the CSP, `Cache-Control: no-store`, `Referrer-Policy:
no-referrer`, `X-Content-Type-Options: nosniff`, a `Permissions-Policy` that
matches the granted permissions. No `X-Frame-Options`, never `Set-Cookie`.

**Host per connection.** `{hash}` is the first 20 hex characters of
HMAC-SHA256(`APP_SECRET`, `view|{userId}|{serverId}`) for a connection's
views and of `view|{userId}|written|{BPUBLICID}` for a written view. It
replaces the `*` of `MCP_APPS_VIEW_ORIGIN`.

**Token.** 32 random bytes, base64url, kept in `cache.mcp_views` for 120 s,
deleted on the first GET, valid only on the host it was issued for.

**Caddy.** The first block of `:80` matches `MCP_APPS_VIEW_HOST` (derived
from the origin in `docker-entrypoint.sh`, default `mcp-views.invalid`,
which matches nothing). On that host only `/_view/*` reaches PHP; every
other path answers 404, and none of the document headers (`X-Frame-Options`
among them) is added. A request listener does the same in PHP, and answers
404 for `/_view/*` on the app host.

## 6. Bridge and host context

| The view sends | Synaplan does |
| --- | --- |
| `ui/initialize` | `hostInfo {name: "synaplan", version}`; capabilities `openLinks`, `serverTools`, `serverResources`, `logging`, `downloadFile`, `updateModelContext` (only once S4.6 implements its handler — Grafana sends no context without it) and `sandbox` with the permissions and CSP actually applied; the host context below |
| `tools/call` | `POST …/call` → `ToolInvoker` on channel `view`. A connection's view: same connection, visibility includes `app`. A written view: declared and allowed tools only. `202`: the approval card shows above the frame; once approved, the call runs once (the hub's redeem-by-hash) |
| `resources/read` | `POST …/read`, same connection only |
| `ui/message` | `confirm`: a dialog with the text, then it is sent as the person with a chip "from {view}"; `allow`: sent with the chip; `off`: error |
| `ui/update-model-context` | `PUT …/context`; the next turn adds it as data, not instructions, at most 8 KB; a removable chip shows it |
| `ui/open-link` | `https` only (`http` in dev), checked against the blocklist; a dialog with the full address; `window.open(url, '_blank', 'noopener,noreferrer')` |
| `ui/download-file` | a dialog with name and size, at most `MAX_DOWNLOAD_MB`. An embedded resource becomes a Blob; a `resource_link` is never fetched with the session and opens only through the `ui/open-link` flow above (scheme, blocklist, confirmation with the full address) — a download is not a second, unchecked way to open an address |
| `ui/request-display-mode` | `inline` and `fullscreen` |
| `ui/notifications/size-changed` | the frame height, at most 70 vh inline |
| `ui/notifications/request-teardown` | the card closes the frame; the text result stays |
| `notifications/message` | browser console in dev, dropped in production |
| `sampling/createMessage` | not offered (no `sampling` capability) |

Synaplan sends `ui/notifications/tool-input` and `tool-result` (with the
result's `_meta`) only after `ui/notifications/initialized`,
`tool-cancelled` when the step was cancelled, `host-context-changed` on a
theme or size change, and `ui/resource-teardown` before the card unmounts.

Host context: `theme` (`light`, `dark`); `styles.variables`, Synaplan's
tokens from `style.css` mapped to the spec's `--color-*`, `--font-*` and
`--border-radius-*` names as `light-dark()` pairs, in one table in
`mcpViewHostStyles.ts` (opencloud-mcp's views take only `--font-sans` and
keep OpenCloud's colors); `locale` (the UI language as BCP 47; its views
speak German or English); `timeZone`; `platform` (`web`, or `mobile` in the
native shell); `displayMode`; `availableDisplayModes` (`inline`,
`fullscreen`); `containerDimensions` (`maxHeight`, 70 vh inline);
`deviceCapabilities`; `toolInfo`.

## 7. Security

| Risk | Answer |
| --- | --- |
| A view reads the person's session | a different origin (view host) or an opaque one. Auth cookies are host-only (`AuthCookieFactory`), and the view host serves no SPA, API or upload |
| A view on a sibling subdomain plants cookies for the parent domain | views on a registrable domain of their own ([S4 decision #5](./00_sprint.md#s4--views-from-mcp-mcp-apps-a-generic-host)); `__Host-` cookie names would close it for self-hosters too (a separate change) |
| Data leaves through the network | CSP from the declared domains with the admin policy on top, `form-action 'none'`, `connect-src 'none'` by default. CSP does not cover WebRTC in any browser: a residual risk that the operator page names |
| A view calls tools it should not | same connection, visibility `app`, the `ToolInvoker` gates and approvals, the limiter and the audit log. Written views reach only declared and allowed tools |
| A credential reaches a model | the result's `_meta` and the results of calls a view makes never go to a model; a playback URL (S4.9) comes from a tool only the view calls |
| One view reads another | opaque frames are each alone; one host per connection separates connections; one shared host does not, and the admin page says so |
| Spoofing | the card around the frame names the source; links and downloads are confirmed with the full address or file name; no popups and no top navigation |
| Prompt injection through a view | `ui/message` is confirmed and labelled; model context is marked as data, capped and removable |
| Heavy views | the HTML cap, one open frame per card, earlier views of the same connection in a turn collapsed, teardown when the card leaves the chat |
| Audit | `mcp_view.opened` (connection, uri, sha256, the CSP applied) and `mcp_view.tool_called` |

## 8. Chart (`synaplan-charts`, S4.8)

```yaml
mcpApps:
  enabled: null            # MCP_APPS_ENABLED; null = the admin page decides
  viewOrigin: ""           # MCP_APPS_VIEW_ORIGIN
  frameAncestors: ""       # MCP_APPS_FRAME_ANCESTORS; empty = derived from publicUrl
  connectionDefault: ""    # on | off
  externalDomains: ""      # declared | allowlist | none
  domainAllowlist: []
  domainBlocklist: []
  permissions: []          # camera, microphone, geolocation, clipboardWrite
  messages: ""             # confirm | allow | off
  written: null
  writtenTools: ""         # none | read | read_write
  limits: {}               # maxHtmlKb, maxResultKb, callsPerMinute, maxDownloadMb
  ingress:
    enabled: false         # adds the view host to the Ingress, same Service and port
    host: ""               # views.example.org or *.views.example.org
    tls: []                # a wildcard host needs a DNS-01 certificate
```

An empty value emits no variable, so the admin page decides. The render
fails when `ingress.host` does not match `viewOrigin`, when `viewOrigin`
has the origin of `publicUrl`, or when `ingress.enabled` is set without
`viewOrigin`. Tests in `tests/mcp_apps_test.yaml`; the README section comes
from `README.md.gotmpl` through helm-docs.

Not used: the chart's generic `settings:` block. It emits
`CONFIG_<GROUP>_<SETTING>`, which no code in `backend/src` reads, although
its help says Synaplan 5.1.0 does (`ConfigEnvOverride::envVarFor` exists in
neither the code nor its history). Worth an issue in `synaplan-charts`.

## 9. Conformance fixtures

The host is generic; these servers prove it. No fixture changes a code
path. Pins are set when S4.10 lands and recorded in `STATUS.md`; a bump is
its own commit with the matrix re-walked.

| Fixture | Pin / how it runs | Proves (pass = …) | Where |
| ------- | ----------------- | ----------------- | ----- |
| `mcp-apps-stub` (S4.2) | in-repo, `docker-compose.test.yml` | handshake order, tool-input/result, app-only tools hidden, approval 202 flow, download, link dialog, limits, flag off = text | CI (Playwright) |
| opencloud-mcp | image/ref in `docker-compose.yml` (`feat/mcp-apps` + #20, S4.9) | a real React view navigates by calling tools (`list_folder`), several views in one chat, `prefersBorder: false`, clipboard permission, locale de/en, result `_meta` passed unchanged, player (S4.9) | dev walk (J-S4-1, J-S4-2) |
| Grafana `mcp-grafana` | official image, `--transport streamable-http --enabled-tools=tempo,prometheus,rendering,dsquery` (`dsquery` is what registers the renderer tool and its script resource), Grafana + Prometheus in a compose profile; `GRAFANA_SERVICE_ACCOUNT_TOKEN` in the fixture server's environment (its credential to Grafana), a Synaplan connection bearer only if `--server-auth-token` is set | app-only tool hidden (`grafana_app_viz_renderer`), view reads a script resource (`serverResources`), refresh by calling `query_prometheus` again, a `query_datasource` chart drawn by that renderer, follow-up via `ui/message`, state via `ui/update-model-context`, 1 MiB `structuredContent` kept, CSP with no outside domains | dev walk (J-S4-5, S4.10) |
| ext-apps map server | `@modelcontextprotocol/server-map` (pinned), HTTP mode | outside domains in CSP (`resourceDomains`/`connectDomains` for tiles), WebGL, fullscreen, large HTML | dev walk (J-S4-6, S4.10) |
| ext-apps pdf server | `@modelcontextprotocol/server-pdf` (pinned), HTTP mode | `ui/download-file`, view-called tools with own results, `resources/read` | dev walk (S4.10) |
| OpenProject | official `/mcp` where an Enterprise token exists, else a pinned community server; compose profile, off by default | no views: tools, resources and approvals behave exactly as before S4 (regression), then the S6 written form creates a work package through the approval (J-S6-2) | dev walk (S6) |
| LibreChat 0.8.9 (not a fixture of Synaplan) | opencloud-mcp's own demo | the same opencloud-mcp views in a second host: a difference is a bug on one side, named in the upstream notes | manual, upstream |

Rules: fixtures run under compose profiles that are off by default
(`--profile fixtures`); their credentials are dev-only and named as such;
a fixture is never seeded into a person's connections by default — the
walk adds it as a connection like a user would. Entire is not a fixture
(stdio only, no views; see the upstream notes in `00_sprint.md`).

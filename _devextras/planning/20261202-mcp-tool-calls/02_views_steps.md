# Steps — views from MCP (S3, S4, S6–S8)

One card is one branch and one pull request. Hand the coding agent the
card, [`01_views_contracts.md`](./01_views_contracts.md) and the
repository's `AGENTS.md`. The card's tests are the definition of done; a UI
card is done when its journey has been walked in the browser and logged in
[`STATUS.md`](./STATUS.md). Paths are relative to the repository root.

## Journeys

**J-S4-1 — The OpenCloud demo.** testuser asks the measurement question
("Which artist has the longest playing time in OpenCloud?"). The search
step's card shows opencloud-mcp's browser view: the hits as a table with
artist, album and playing time. She opens Music/Rammstein inside the view,
presses Play on "Sonne" and hears it (Play needs S4.9). She reloads the
chat: the view is still there. She switches off "Show interactive views"
for OpenCloud: the card shows the text result.

**J-S4-2 — A change from inside a view.** In OpenCloud's view of what
others share with him, Ben presses Accept on a share. It is a write, so the
approval card asks once (or not, as his tool permissions say); the row then
shows the share accepted. If he rejects, the row says that nothing changed.
He finds the decision under Approvals and in the audit log. In CI the same
journey runs against the stub's ticket form.

**J-S4-3 — A basket (stub).** Ada asks the stub's shop for coffee grinders
under 100 €. The view lists them; Add fills the basket through a tool only
the view can call; Check out asks "Open shop.example in a new tab?" with
the full address. Nothing is bought inside Synaplan.

**J-S4-4 — The administrator decides.** Ines opens System configuration →
Channels → Interactive views (MCP Apps), reads the mode ("one host per
connection"), presses Test ("The view host answered and could not see your
session"), limits outside addresses to an allowlist, then switches views
off for everyone: chats show text results, no frame, no teaser. A value set
in the environment shows locked, with its variable name.

**J-S3-1 — A song without a view.** With views off, a tool returns the song
as an `audio` block. The card plays it with Synaplan's own player, and the
song is under Files.

**J-S6-1 — A game Synaplan writes.** Ada asks "Write me a Snake game." The
answer carries an interactive view: Fullscreen, play, it follows the dark
theme. The game's Send score puts "My score: 31" into the chat after she
confirms. Download saves the HTML. Reopened next week, it is still in the
chat. A form Synaplan writes works the same way: its answers come back as a
message.

**J-S7-1 — A Synaplan view in another tool.** In Claude Desktop or VS Code,
connected to Synaplan's MCP server, Ben asks "show my Snake game", and it
renders there. "Make me a quiz about the Hanseatic League" is written by
Synaplan's model and shown the same way.

**J-S4-5 — A Grafana chart.** Ada asks "Show the request rate of the demo
service for the last hour." The Grafana step's card shows a time-series
chart (not a table of numbers). She picks another chart type, presses
Refresh (the view calls `query_prometheus` again through Synaplan), marks
a time window and sends it back as a follow-up question. No model ever
sees `grafana_app_viz_renderer` in its tool list. A chart from
`query_datasource` draws with a renderer the view first reads through
Synaplan (`resources/read`).

**J-S4-6 — A map.** Ben asks the map server for a route. The view loads its
tiles from the domains it declared, goes fullscreen, and Synaplan's admin
blocklist can take those domains away again (the map then stays empty and
says why in the browser console; the card still shows the text result).

**J-S6-2 — A form for a server without views (OpenProject).** Ada asks
"Create a work package 'Fix the printer' in project Demo." Synaplan writes
a small form view (title, type, assignee from OpenProject's tools); she
checks it, presses Create, the approval asks once, and the work package
exists in OpenProject. OpenProject shipped no view at all: the form is
Synaplan's, the tools are OpenProject's.

---

## S3 — Sound and pictures from any connection (ota-candidate)

**Goal.** A tool that returns an `audio` or `image` block or a file
resource gives the person a player or a picture on the card, without any
view.

**User flow.** J-S3-1.

**Build**
- `App\Service\Mcp\McpMediaBlocks`: `audio`, `image` and `resource` with a
  `blob` become files of the person (the store generated media uses), at
  most `MCP_MAX_MEDIA_MB`. A `resource_link` is read with `resources/read`
  on the same connection, or else shown as a link. The model gets a
  placeholder: `[audio: sonne.mp3, audio/mpeg, 3.2 MB]`.
- `McpFetchRunner`, `McpActionRunner` and `ToolCallRunner` put the files on
  `NodeResult->files`; `TaskCardMedia.vue` already plays audio and shows
  pictures.
- `App\Service\Mcp\McpResponseCap` and the per-operation cap in `McpClient`
  (contracts §2): today the 512 KiB transport cap rejects a large response
  before media processing can see it. S4.1 reuses this helper for view
  results.
- **Every file on the card, live and after reload.** Today the live stream
  keeps one `card.url` (`tasks.ts` overwrites it per file) and `TaskCard`
  renders that one, so a tool returning an image plus audio would show
  only the last. The stream handler collects `card.files`, `TaskCard`
  renders each through `TaskCardMedia.vue`, and the reload state carries
  the same list.
- The units an output schema states, next to the numbers in the text.

**Rules.** A link is never fetched with the person's session. The MIME type
is sniffed and checked against an allowlist: `audio/*`, `image/*` except
SVG, `video/mp4`, `application/pdf`.

**Tests.** `McpMediaBlocksTest`. `McpResponseCapTest`: a 2 MiB tool
response is accepted, an oversized one refused with a sentence, the
model-facing text still clamped. Playwright: with views off, the stub's
`play_tone` (S4.2) shows the native player, and its `media_mix` (an image,
an audio block and a second image) shows all three, live and after a
reload.

**Exit (UX contract §6).**
1. J-S3-1 walked.
2. The song is also under Files.
3. Placeholder and card copy in five locales.
4. A file over the limit says so on the card.
5. Dark, V2 and 320 px checked.

---

## S4.1 — The MCP client reads views (backend-only)

**Goal.** Synaplan tells every server whether it shows views, on every
request; it knows which tool has a view, can fetch the view, keeps the
result's `_meta` for it, and never offers a view-only tool to a model.

**Build**
- `McpClient`: the extension in `initialize` and the same capabilities in
  `params._meta["io.modelcontextprotocol/clientCapabilities"]` of every
  request (`{}` while off, contracts §2); `_meta.ui` kept in `listTools`;
  the result's `_meta` kept in `callTool`; new `readResource()` and
  `listResources()` (paginated like `listTools`). Parsing goes into
  `App\Service\Mcp\Apps\McpUiResourceParser`, so `McpClient` stays well
  under 800 lines.
- `App\Model\Mcp\McpToolUi`, `App\Model\Mcp\McpUiResource` (contracts §2).
- `ToolDescriptor` carries `?McpToolUi`; `McpClientToolSource` fills it.
- View-only tools filtered out of every model-facing catalog named in
  contracts §2; the result's `_meta` never reaches a prompt.
- `App\Service\Mcp\Apps\McpAppsConfig` with `isEnabled()` only (env
  `MCP_APPS_ENABLED`, then the row, default off); the rest follows in S4.3.
- Availability per connection and caller (contracts §2):
  `viewsShownFor(user, server, channel)` decides what `McpClient` sends for
  that server; callers that cannot render send `{}`. `McpToolRegistry`'s
  cache key gains the availability, and `McpResponseCap` is reused or
  added (contracts §2).
- The result's `_meta` through the tool path: `McpToolExecutor` puts it in
  `ToolExecution`'s details as `meta`, `ToolInvoker` forwards it (contracts
  §2). It reaches `McpViewService` and never a model.

**Rules.** No route, no UI. A server without `_meta.ui` behaves exactly as
today. Check the size before decoding; a bad `blob` is an
`McpClientException`.

**Tests.** `McpClientTest`: the capabilities in `initialize` and in the
`_meta` of `tools/list` and `tools/call`, `{}` when off; `_meta.ui` kept,
the deprecated key read; the result's `_meta` kept; `resources/read` with
text and with blob; size cap; list fallback. `McpUiResourceParserTest`.
`ViewOnlyToolsHiddenTest`: every catalog of contracts §2 drops a tool with
`visibility: ["app"]`. `McpToolRegistryCacheTest`: switching views off for
a connection re-reads its tools instead of serving the view-shaped list.
An executor test: `_meta` arrives in the outcome's details and is absent
from the model-facing text. `McpResponseCapTest` at the boundaries: a
4096 KiB view, a 3 MiB base64 audio block and a 3.7 MB resource pass; one
byte more is refused. A `tools/list` fixture recorded from opencloud-mcp
`feat/mcp-apps` and one from Grafana (its app-only renderer tool).

**Done when** `make ci-local` is green and, against opencloud-mcp
`feat/mcp-apps` on the local stack, the planner prompt shows OpenCloud's
tools without the words "in a view" while views are off.

---

## S4.2 — An MCP server with views for CI (no-app-impact)

**Goal.** A server in the test stack with three views that speaks MCP Apps
by hand, without an SDK, so the suite tests the wire and not a library.
opencloud-mcp stays the local walk: in CI it would need OpenCloud, an
identity provider and Tika.

**Build** `frontend/tests/e2e/stub-servers/mcp-apps/mcp-apps-stub-server.ts`
(Node 22, no dependency, Streamable HTTP as `ollama-stub`): `initialize`,
`tools/list`, `tools/call`, `resources/list`, `resources/read`.

| Tool | Visibility | Returns | View |
| --- | --- | --- | --- |
| `play_tone` | model, app | an `audio` block (a one-second WAV made in code) and a text | `ui://stub/player`: `<audio>` from the result, Play and Pause |
| `ticket_form` | model, app | a text | `ui://stub/ticket`: a form whose Create calls `ticket_create` |
| `ticket_create` | app | "Ticket 42 created", annotated as a write | – |
| `shop_search` | model, app | products as `structuredContent` | `ui://stub/shop`: Add calls `basket_add`, Check out sends `ui/open-link` |
| `basket_add` | app | the basket | – |
| `media_mix` | model, app | an image, an `audio` block and a second image (S3's mixed-media fixture) | – |

Service `mcp-apps-stub` in `docker-compose.test.yml` (pinned
`node:22-alpine`, bind mount, as `ollama-stub`). `SsrfGuard` refuses private
addresses for connections a person adds, so the test stack needs an
allowance for this one host (the operator rule `OidcCloudMcp` uses), never
in a production configuration. A Playwright helper `mcpAppsStub.ts` adds
the stub as a connection of a test user.

**Approved** 2026-12-03: S4 decision #3 (compose, CI).

**Done when** the helper connects the stub for a seeded user and the
connection's tool list shows all five tools.

---

## S4.3 — Settings, module and admin section (backend-only)

**Goal.** Every setting of contracts §1 works from the environment and from
the admin page, and the frontend learns what it may render.

**Build**
- `McpAppsConfig`: every key of contracts §1, environment → row → default,
  ranges, `envOverrides()`.
- `App\Module\Chat\McpAppsModule` (`ID = 'mcp_apps'`), status text per
  mode.
- `App\Service\Admin\SystemConfig\Tab\McpAppsFields`, included by
  `ChannelsTab` as the section "Interactive views (MCP Apps)".
  `SystemConfigValues` reports the pins next to `CHAT_ARTIFACTS_ENABLED`.
- Runtime config: `mcpViews: {enabled, frameMode: opaque | single |
  perConnection, viewOrigin, written, messages}` in `ChatRuntimeConfig` and
  `RuntimeConfigResponse`, then `make -C frontend generate-schemas`.
- Per-connection switch: `GET, PUT /api/v1/mcp-servers/{id}/views`, stored
  in `MCP_APPS.CONNECTIONS`.
- `docs/FEATURE_FLAGS.md` (module switches) and `docs/CONFIGURATION.md`
  (the variable table).

**Rules.** No seeder at first: an absent row is off (S4 decision #6). The
later enabling release ships a migration that inserts `MCP_APPS.ENABLED`
as on where the row is missing and never overwrites an explicit off; the
admin page says which of the two an installation has.
`ChatRuntimeConfig`, `RuntimeConfigResponse` and `ChannelsTab` are touched
only after the connection hub merged, which edits the same files.

**Tests.** `McpAppsConfigTest`: each variable pins, ranges hold, bad values
fall back. `McpAppsModuleTest`. The admin schema test: field keys equal the
variables. A controller test for the per-connection switch (owner only).

**Done when** `MCP_APPS_ENABLED=1` in `backend/.env` shows locked on the
admin page and the runtime config reports `mcpViews.enabled: true`.

---

## S4.4 — A view on the card (backend-only)

**Goal.** When a tool with a view answers in a chat turn, the step card
carries the view, and the view survives a reload.

**Build**
- Entity `McpView`, `McpViewRepository`, the migration for `BMCPVIEWS`
  (contracts §3); `AccountRecordsEraser` deletes the rows.
- `App\Service\Mcp\Apps\McpViewService::open(user, server, tool, arguments,
  result, messageId): ?McpViewRef`, which is null when the module is off,
  the connection's switch is off, or the tool has no view.
- `McpFetchRunner`, `McpActionRunner`, `ToolCallRunner`: after a successful
  call, `metadata['view']`; `CardTrace` passes `view: {id, title, source}`
  on (live `task_update`, reload, run snapshot). The chat loop's
  `tool.result` event carries the same field.
- `McpViewController`: `GET /api/v1/mcp-views/{id}` (contracts §4). Opaque
  mode only for now: `frame.html` is the template with the CSP `<meta>` in
  front, built by `App\Service\Mcp\Apps\McpViewCsp` (contracts §5).
- Complete OpenAPI, `make -C frontend generate-schemas`.

**Rules.** Every read filters by `BUSERID`. Arguments and result are
clamped before they are stored. The model still gets the text result,
unchanged.

**Tests.** `McpViewServiceTest`. `McpViewCspTest`: the defaults equal the
spec's, declared domains meet the policy, invalid entries are dropped,
`none` empties all four lists, `worker-src` carries `blob:`. `CardTraceTest` (the view field).
`McpViewControllerTest`: owner only, 404 while off.

**Approved** 2026-12-03: S4 decision #2 (schema).

**Done when** a chat turn against opencloud-mcp `feat/mcp-apps` (local) and
against the stub (CI) stores one row, and reloading the chat returns the
card with its `view`.

---

## S4.5 — The frame and the bridge in the chat (ota-candidate)

**Goal.** A step card shows the connection's view. The view gets the tool
input and the result with its `_meta`, the theme and the language, and
sizes itself.

**User flow.** J-S4-1 up to the table of hits (opening a folder is S4.6,
Play is S4.9); J-S4-4 switching off. The copy is reviewed before the
components are written.

**Build**
- `frontend/src/components/mcpViews/McpViewCard.vue`: the chrome outside
  the frame ("Interactive view from {connection}", Fullscreen, Close), no
  border when the view prefers none, and the text result as the fallback.
  One line in `TaskCard.vue` (635 lines; nothing else goes there).
- `McpViewFrame.vue`: the iframe of contracts §5; teardown in
  `onUnmounted()`.
- `frontend/src/composables/useMcpViewBridge.ts`: `new AppBridge(null,
  hostInfo, capabilities)` from a dynamic
  `import('@modelcontextprotocol/ext-apps/app-bridge')`, a
  `PostMessageTransport` on the frame's window, `oninitialized` →
  `sendToolInput` and `sendToolResult`, `onsizechange`, `onopenlink`
  (dialog). Every other request answers "not available".
- `frontend/src/utils/mcpViewHostStyles.ts`: the token table of contracts
  §6.
- `frontend/src/services/api/mcpViewsApi.ts` on the generated Zod schemas.
- MCP servers page: the switch "Show interactive views" per connection, in
  a new `McpServerViewsToggle.vue` (`McpServersConfiguration.vue` has 766
  lines: one line there).
- Native shell: no frame, the text result, no teaser (S4 decision #7).
- Copy in all five locales.

**Rules.** Dialogs through `useDialog()`, never `alert()`. One open frame
per card; when one connection answers several steps of a turn with views,
the last one is open and the earlier ones are collapsed. A frame that sends
no `initialized` within 10 s shows "This view did not start." and the text
result. opencloud-mcp's views must run without storage in this mode; if one
needs it, S4.7 comes before the walk.

**Tests.** Vitest: `useMcpViewBridge` against a fake view on a
`MessageChannel` (handshake order, nothing sent before `initialized`, size
clamped, `_meta` passed); `McpViewCard` (fallback, flag off, collapsed).
Playwright `mcp-views.spec.ts` against the stub: the player plays the tone,
survives a reload, and the switch turns it into text.

**Approved** 2026-12-03: S4 decision #1 (dependency).

**Exit (UX contract §6).**
1. J-S4-1 (up to the table) and J-S4-4 walked in the browser.
2. The card is found again by reopening the chat, within ten seconds.
3. Copy in five locales says whose view it is.
4. "Did not start", flag off and connection off are shown.
5. Dark, V2 and 320 px checked.

---

## S4.6 — Views that act (ota-candidate)

**Goal.** A view calls its connection's tools, reads its resources, writes
a message, gives the next turn context, downloads a file, opens a link and
goes fullscreen.

**User flow.** J-S4-1 (opening Music/Rammstein inside the view), J-S4-2
(accepting a share, approval), J-S4-3 (basket and link).

**Build**
- `McpViewController`: `POST …/call`, `POST …/read`, `PUT …/context`
  (contracts §4); a call answers with the result's `_meta`.
- `App\Service\Mcp\Apps\McpViewCalls`: the checks (owner, same connection,
  visibility `app`, method allowlist, sizes), `ToolInvoker` on a new
  channel `view`, the rate limiter `mcp_view_calls`, approvals through the
  hub's redeem-by-hash (`ApprovalReference::KIND_VIEW`), the audit event
  `mcp_view.tool_called`.
- Turn context: `ChatTurnContextLoader` adds the latest context of each
  view in the chat as a data block.
- Bridge: `oncalltool`, `onreadresource`, `onmessage`,
  `onupdatemodelcontext`, `ondownloadfile`, `onrequestdisplaymode`,
  `onrequestteardown`. While a call waits, the existing `ApprovalCard.vue`
  shows above the frame.

**Rules.** A write never runs past the gate. A rejected write answers the
view with an error that says nothing was changed (opencloud-mcp's views
show it and keep their page). `ui/message` is sent as the person and
carries "from {view}". Context shows as a removable chip.

**Tests.** `McpViewCallsTest`: wrong owner, other connection, model-only
tool, Block, Approve, Auto, limit. The audit test. Vitest for every bridge
handler, including that `updateModelContext` is advertised only from this
step and Grafana's state then reaches the next turn. Playwright J-S4-2 (stub's ticket form) and J-S4-3 against the
stub.

**Exit (UX contract §6).**
1. J-S4-1 up to the folder, J-S4-2 with OpenCloud, J-S4-3 walked.
2. The approval is also under Approvals.
3. Consequence copy in five locales ("OpenCloud wants to accept a share").
4. Rejected, limit reached and flag off are shown.
5. Dark, V2 and 320 px checked.

---

## S4.7 — The view host (ota-candidate; no-app-impact for Docker)

**Goal.** Views load from a second origin that Synaplan controls, with the
CSP as an HTTP header, and with one host per connection when the origin has
a wildcard. This is the mode the spec asks for and the production default;
LibreChat runs its views the same way.

**Build**
- `App\Service\Mcp\Apps\McpViewHost`: origin parsing, `{hash}` and the
  one-use tokens of contracts §5.
- `McpViewHostController`: `GET /_view/{token}` and `GET /_view/health`,
  limited to the view host; the headers of contracts §5. In host modes
  `GET /api/v1/mcp-views/{id}` returns `frame.url`.
- A request listener answers 404 for every other path on the view host and
  for `/_view/*` on the app host.
- `_docker/backend/Caddyfile` and `docker-entrypoint.sh` as in contracts §5.
- `docker-compose.yml`: `MCP_APPS_VIEW_ORIGIN:
  ${MCP_APPS_VIEW_ORIGIN:-http://127.0.0.1:8000}`. That is a different
  origin from `localhost:5173` and `localhost:8000`, and the host-only
  `localhost` cookies are not sent to it. One host per connection in dev:
  `http://*.views.localhost:8000` (Chromium resolves `*.localhost`).
- The frame switches to `src` with `allow-same-origin` and the `allow`
  attribute.
- Admin **Test**: a test view in a frame reports whether it saw a cookie or
  reached the API ("The view host answered and could not see your
  session").
- `docs/MCP_VIEWS.md` for operators (modes, DNS, TLS, the cookie note),
  linked from `docs/CONNECTIONS.md` and the docs index.

**Rules.** The view host never sets a cookie and never serves the SPA, the
API or uploads. A token is bound to its view and its host. The CSP is built
once, in `McpViewCsp`, for both modes.

**Tests.** `McpViewHostTest`: hash, a token works once, a wrong host fails.
`McpViewHostControllerTest`: exact headers, no cookie, 404 everywhere else.
Caddy through `make test-e2e-full`. Playwright: the player on the view
host, the admin Test.

**Approved** 2026-12-03: S4 decision #3 (Caddyfile, entrypoint, compose).

**Exit (UX contract §6).**
1. J-S4-1 and J-S4-4 walked on the view host.
2. The administrator finds the mode and Test on one page.
3. Copy in five locales explains each mode in one sentence.
4. View host down: the card says the view could not load, the text stays.
5. Dark, V2 and 320 px checked.

---

## S4.8 — Chart, self-host stack, operator docs (no-app-impact)

**Goal.** An operator turns views on with the chart or with the self-host
stack, with one view host or one host per connection.

**Build, in `synaplan-charts`** (its own pull request)
- The `mcpApps` block of contracts §8 in `values.yaml`, the variables in
  `_helpers.tpl`, a second rule in `templates/ingress.yaml` (same Service)
  and its TLS entry.
- The render checks of contracts §8, `tests/mcp_apps_test.yaml`, a section
  in `README.md.gotmpl`, then `make docs`.

**Build, in `synaplan`**
- `deploy/compose.yaml` and `deploy/selfhost.env.example` forward every
  `MCP_APPS_*` with an empty default; `docs/INSTALLATION.md` and
  `docs/UPDATE_SELFHOST.md` explain the second DNS name.
- The hosted platform (DNS, edge TLS for the wildcard, S4 decision #5) is a
  change in the private platform repository and is not described here.

**Tests.** `make all` in `synaplan-charts` (helm-docs, lint, kubeconform,
unit tests).

**Done when** `helm template` with `mcpApps.viewOrigin:
https://*.views.example.org` renders the wildcard rule and the variables,
and a mismatched `ingress.host` fails the render.

---

## S4.9 — A player in opencloud-mcp's views (upstream)

**Goal.** opencloud-mcp's browser view plays an audio file, and one build
carries the views and the search with aggregations, so J-S4-1 runs end to
end.

**Build, in `opencloud-mcp`** (their repository and their review; a
proposal to Florian and Dominik, not a spec)
- A read tool for playback with `visibility: ["app"]`, for example
  `play_file {space, path}`: a short-lived URL of the file that the view's
  `<audio>` loads straight from OpenCloud (the signed download URLs
  OpenCloud's web client uses). Where that is not possible, an `audio`
  block of a few MB.
- The browser view: Play on the audio rows of a table and on an audio
  item, one player under the header, the next row when a song ends.
- One ref with `feat/mcp-apps` and #20, or #20 merged and the views
  rebased on it.
- Demo seed: a few short MP3s under a free licence beside the documents.

**Build, in `synaplan`**
- `docker-compose.yml`: `SYNAPLAN_OPENCLOUD_MCP_REF` of that build (ask
  first: compose). `OPENCLOUD_MCP_VIEWS=none` only while S4.1 is not merged.

**Rules.** Only the view calls the playback tool, so its URL never reaches
a model. The URL is valid for minutes and for one file. OpenCloud must
serve it to the view's origin: no `Cross-Origin-Resource-Policy` that
blocks it.

**Done when** J-S4-1 is walked end to end in Synaplan and the same view
plays in LibreChat.

---

## S4.10 — Real servers in the dev stack, conformance walked (no-app-impact)

**Goal.** Grafana, the map server and the pdf server run beside the dev
stack, pinned, and the conformance matrix (contracts §9) is walked against
them — so the host is proven generic before S4.7/S4.8 freeze it.

**User flow.** J-S4-5 (Grafana chart, refresh, follow-up), J-S4-6 (map,
outside domains, fullscreen).

**Build**
- Compose profile `fixtures` in `docker-compose.yml` (off by default, ask
  first: compose): Grafana with a provisioned Prometheus datasource and
  demo metrics, `mcp-grafana` (official image, streamable-http,
  `--enabled-tools=tempo,prometheus,rendering,dsquery`), the map and pdf
  example servers (pinned npm packages in a small `node:22` image, HTTP
  mode).
- A seed note in `docs/DEVELOPMENT.md`: how to add each as a connection,
  and the walk for each row of the matrix. Grafana's token goes in the
  fixture server's environment (`GRAFANA_SERVICE_ACCOUNT_TOKEN`, its
  credential to Grafana); Synaplan's connection carries a bearer only when
  the fixture is started with `--server-auth-token`.
- The matrix itself in `STATUS.md`: one line per fixture and behaviour,
  walked or named as an upstream note.

**Rules.** No fixture is a default connection, no fixture credential
leaves the dev stack, and no code path names a fixture. A red row is a
host fix in the step that owns the behaviour, or an upstream note — never
a per-server branch.

**Tests.** The walks (J-S4-5, J-S4-6, pdf download) on the running stack;
the CI suite stays on the stub (S4.2).

**Done when** every row of contracts §9 for Grafana, map and pdf is green
or an upstream note with a link, recorded in `STATUS.md`.

---

## S6 — Views Synaplan writes (ota-candidate)

**Goal.** When a person asks for a game, a form, a calculator or a basket,
the answer is a view in the same frame as a connection's view. It can talk
back to the chat and, if allowed, use the person's connections.

**User flow.** J-S6-1, then J-S6-2 (OpenProject form over a server without
views).

**Build**
- The kit: `backend/resources/mcp-views/view-kit.js`, about 150 lines,
  without dependencies. It speaks MCP Apps for the page and offers
  `synaplan.ready()`, `send(text)`, `setContext(data)`, `callTool(name,
  args)`, `download(name, mime, data)`, `openLink(url)`, auto-resize and the
  theme variables. It is injected when a written view is served; the stored
  HTML stays as the model wrote it.
- Today's HTML preview (`extractArtifacts`, `ArtifactPanel.vue`) opens
  `McpViewCard` in panel mode instead of its own `srcdoc` frame (U12).
  `POST /api/v1/mcp-views/written` stores the HTML as a file of the person
  and returns the view (source `written`).
- Tools: `<meta name="synaplan-tools"
  content="mcp__12__search_products,mcp__12__basket_add">`. The card lists
  them ("This view wants to use: Shop → search products, add to basket")
  with **Allow** (`POST …/tools/allow`). `MCP_APPS_WRITTEN_TOOLS` caps the
  class.
- Chat prompt: when `MCP_APPS_WRITTEN` is on, `ChatSystemPromptAssembler`
  adds a short section: one complete HTML document in an `html` fence,
  inline scripts and styles only, the kit's six calls, the meta tag for
  tools. If the routing snapshots drift, re-record them and review every
  line.

**Rules.** A written view reaches no outside domain (`connect-src 'none'`)
unless the admin allowlist names one. It follows the same CSP, sandbox and
limits as a connection's view, on a host of its own (contracts §5).

**Second proof: OpenProject (J-S6-2).** OpenProject's MCP server has tools
and no views, so the form is Synaplan's. Before the walk, its card checks
which server the dev stack can run: the official one is an Enterprise
add-on (a token the team has, or not), else a pinned community server
(contracts §9). The walk adds it as a connection, asks for the work-package
form, creates one through the approval, and finds it in OpenProject. If no
licence is available, the same walk runs against the community server and
says so in `STATUS.md`; the generic point (tools-only server + written
view) does not depend on the edition.

**Not a proof: Entire.** `entire mcp` is stdio only, so Synaplan cannot
connect (upstream notes in `00_sprint.md`). A checkpoint-timeline written
view behind a dev-only stdio→HTTP bridge is a playground for later, in its
own commit, and never a reason to shape the host.

**Tests.** Vitest: the kit against the real `AppBridge` (handshake, every
call). PHPUnit: injection, the tools meta parser, the allow endpoint.
Playwright J-S6-1, with the Ollama stub returning a fixed Snake document.

**Exit (UX contract §6).**
1. J-S6-1 walked; J-S6-2 walked against the OpenProject fixture.
2. The reopened chat shows the view within ten seconds; the file is under
   Files.
3. Five locales; the tool list says what each tool does, in the
   connection's words.
4. A blocked tool, a document without the kit, and flag off are shown.
5. Dark, V2 and 320 px checked.

---

## S7 — Synaplan's MCP server serves views (backend-only)

**Goal.** Claude, ChatGPT, VS Code or any other MCP Apps host connected to
Synaplan's `/mcp` shows written views, and can ask Synaplan to write one.

**Build** `App\Mcp\McpViewTools`, registered by `McpServerFactory` with one
line (the factory is in the size ratchet), and only when the client's
`capabilities.extensions` contains `io.modelcontextprotocol/ui` and the
module is on:
- Resource `ui://synaplan/view` (`text/html;profile=mcp-app`): the kit plus
  a loader that puts the written HTML from the tool result into the page and
  runs its scripts; `_meta.ui.csp` empty, `prefersBorder: true`.
- Tool `open_view {id}`: the stored HTML in `structuredContent` and a text
  fallback; `_meta.ui.resourceUri: ui://synaplan/view`.
- Tool `create_view {request}`: Synaplan's chat model writes the view with
  the S6 prompt section, stores it and returns it like `open_view`. Usage is
  counted as for today's MCP chat tool.

**Relay** (owner, 2026-12-03). A connection's tool that the hub offers
keeps its `_meta.ui`, and its view is read through `resources/read` on
Synaplan's `/mcp` (MCP client → Synaplan → the connection), with the
connection's own checks: only a `ui://` resource one of its tools
declares, the size caps of contracts §2, the person's switch for that
connection. Synaplan asks the connection with the views extension only for
a client that names it. Tools Synaplan answers from its own API carry no
view.

**Rules.** A view's `callTool` reaches only the tools of its own
connection, through the same approvals as a chat. A client without the
extension sees neither tool and no relayed view.

**Tests.** `McpViewToolsTest`: registered only with the extension, the
result shape, owner only. A protocol test with `mcp/sdk`'s client.

**Done when** the protocol test reads `ui://synaplan/view` and calls
`open_view`, and J-S7-1 is walked by hand in one real host (Claude Desktop
or VS Code) connected with an API key.

---

## S8 — Views in the mobile app (store-required)

**Goal.** The iOS and Android apps show views as the web app does.

**Build.** `MCP_APPS_MOBILE`; `frame-ancestors` adds `capacitor://localhost`
and `https://localhost`; host context `platform: mobile` with safe-area
insets; tap targets in the card chrome; the store review note (guideline
4.7: HTML5 views, no native interfaces, content can be reported).

**Rules.** Ships as a store release from `synaplan-apps`, never over the
air (S4 decision #7). The anti-steering rules of `synaplan-apps` apply: a
view never shows Synaplan's plans, prices or payment links; a checkout link
of a connection opens the system browser.

**Done when** the owner has decided S4 decision #7 and the release gate of
`synaplan-apps` has passed.

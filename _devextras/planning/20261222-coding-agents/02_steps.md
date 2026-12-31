# Coding agents — steps

Cards for [`00_master_plan.md`](./00_master_plan.md) §4. One step is one
branch and one pull request. Read the plan's "Words", sections 0 to 2 and
5 first. Evidence is in [`01_findings.md`](./01_findings.md).

A card names what the step does, what it leaves alone, and when it is
done. It does not write the code.

## CA0 This plan

This folder, row 61 in the roadmap, and a pointer in row 45's status. No
product code.

## CA1 The gateway's settings from the environment

**Why.** F1: a partner who installs with the Helm chart cannot switch the
coding gateway on. The rule is in the root `AGENTS.md`, "Configured from
the environment". No decision is needed.

**Does.**

- Adds `MESSAGES_GATEWAY` to `ConfigEnvOverride::OVERRIDABLE_GROUPS`
  (`Model/ConfigEnvOverride.php`). The eleven values of the plan's §2.7
  are then read from `CONFIG_MESSAGES_GATEWAY_<SETTING>`. The group holds
  no secret: a person's provider key is saved through the key resolver,
  not as a row of this group.
- Makes `MessagesGatewayConfig` ask `FeatureFlagEnv` for the seven
  switches, the way `Service/Desktop/DesktopAgentConfig.php` does. The
  variable wins over the installation's row and over a person's row.
- The admin page shows a pinned field as locked and names the variable.
  The status answer of `GET /api/v1/messages-gateway` says which settings
  are pinned.
- `MODEL_ALIASES` from a variable is JSON. A value that does not parse is
  ignored with one log line, and the stored value applies.
- `docs/CONFIGURATION.md`, "Messages gateway": the full table of 18 with
  both prefixes. `docs/ANTHROPIC_COMPATIBLE_API.md` keeps its sentence
  on `MESSAGES_GATEWAY_UPSTREAM_URL` and points at the table for the
  variables that win.

**Leaves alone.** `MESSAGES_GATEWAY_UPSTREAM_URL` keeps its place below
the stored value. No default changes. No new setting.

**Tests.** T1, T2. `AdminSwitchReachesMembersTest` and
`FeatureFlagChainTest` cover the seven switches, or say why one has no
probe.

**Done when.** J-CA-1 is walked on the dev stack with the variable set in
the compose file. The pull request body lists the variables for
`synaplan-charts`.

## CA2 Walk the four clients

**Why.** Everything this plan knows about the clients was read, not run.
Every later step builds on it.

**Does.** A person installs the current release of each client and walks
it against the dev stack, on Linux and on macOS. The record goes into
`STATUS.md` and corrects `01_findings.md` in the same pull request. No
product code. Scripts that help go under
`_devextras/testing/coding-clients/`.

For each of Claude Code, Grok Build, Kilo Code and OpenCode:

1. **Connect.** The smallest configuration that reaches Synaplan, on each
   route the client can use. Write down the exact block and the client
   version.
2. **Work.** One task that reads a file, edits it and runs a command.
   Streaming, tool calls, a long tool result, an image where the client
   has one, a cancelled turn.
3. **Identify.** The `User-Agent` and every header the client sends that
   names it, its session or its agent.
4. **Models.** What the client does with `GET /v1/models`, which fields
   it reads, and how it learns a model's window.
5. **MCP.** Connect `/mcp` with a key and through the identity provider.
   Call one Hub tool.
6. **Pin.** Write the policy file by hand. Then try to leave: another
   base URL, the vendor's own login, a second provider, a project
   setting, a command-line flag, an environment variable. Write down
   what the file stops and what it does not.
7. **Other traffic.** With the client's telemetry switches set, which
   hosts it still contacts (a local proxy log is enough).

Questions this step must answer:

| # | Question | From |
| - | -------- | ---- |
| Q1 | The exact JSON of Claude Code's pin, and what a developer sees when they try to leave | findings §2.2 |
| Q2 | Does Grok Build's `/etc/grok/requirements.toml` stop a `grok login` session from reaching xAI, and can it fix the model list? | findings §3 |
| Q3 | Does Kilo Code read `/etc/kilo` in the extension and in the CLI, and does `enabled_providers` there remove Kilo's own gateway? | findings §4.2 |
| Q4 | Does OpenCode's `policies` with `provider.use` do the same, in its current v2 file? | findings §4.3 |
| Q5 | Which of the two routes is the better default for Grok Build, Kilo Code and OpenCode: tool calls, caching, the window | findings §3, §4 |
| Q6 | Does Claude Code's company sign-in (`inferenceIdpOidc`) get through `OidcBearerAuthenticator` as it is? | findings §2.7 |
| Q7 | Is `ANTHROPIC_SMALL_FAST_MODEL` still read, and what do the hint headers hold with `CLAUDE_CODE_GATEWAY_HINT_HEADERS=1`? | findings §2.4, §9 |
| Q8 | Where does our gateway differ from Anthropic's contract in a way a client notices: error bodies, `retry-after`, `ping`, the two dropped betas (D14)? | findings §2.3, F6 |
| Q9 | Can a client show a message from the policy file at start-up, for the notice of D8? | plan §2.5 |

**Leaves alone.** The product. A defect the walk finds is written down
and gets its own pull request.

**Already walked.** 2026-12-31, Kilo Code CLI 7.8.40 on macOS: findings
§11, `STATUS.md` table. Still open for Kilo: MCP, pin (Q3), telemetry,
an image, a cancelled turn, Desktop GUI, the VS Code extension, Linux.
Claude Code, Grok Build and OpenCode are not walked. Q5 for Kilo: Chat
Completions needed fewer switches; that is not yet the answer for the
other two.

**Done when.** `STATUS.md` has a table of four clients by seven points
with the client versions, Q1–Q9 are answered, and every sentence in
`01_findings.md` that the walk contradicts is corrected.

## CA3 Each client by its name, and a setup block for each

**Why.** F3 and F10. The plan's §2.2, points 1 and 2.

**Does.**

- **The name.** A class next to `AI/Messages/ApiSessionClient.php` reads
  the client from the request, with the signals CA2 wrote down. Known:
  Claude Code, Grok Build, Kilo Code, OpenCode, Synaplan Desktop.
  Anything else: "API client". Both gateways use it. A paired Desktop key
  is Desktop whatever the request says, as today.
- The session chat's title and the usage row carry that name. The usage
  row gets the client as a field of its own, so row 45 can group by it
  later without reading titles.
- **The blocks.** `frontend/src/utils/codingClientSetup.ts` grows from
  one snippet into one per client, in a file per client. Manage →
  Developer & devices → Coding clients shows a client picker, the block,
  a block for `/mcp`, and what the client cannot do through Synaplan
  (for Grok Build: its own web search). A model picked from the list
  fills the block, with the window where the client needs it. The pick
  is not saved.
- The fifth entry is "Another client": the base URL of each route and
  where the key goes.
- `MessagesGatewayConfiguration.vue` has 243 lines. The picker and the
  blocks are components of their own.

**Leaves alone.** Which model runs. Row 45's page, its two modes and its
statistics. The titles of sessions that already exist.

**Tests.** T3. Vitest for each block: the installation's address, no key
value, valid for its client's format.

**Done when.** J-CA-2, J-CA-3 and J-CA-9 are walked in the browser and
with the real clients.

## CA4 The model list names the model and its window

**Why.** F5. Kilo Code switches compaction off for a model whose limits
it does not know. Claude Code's discovery reads a display name. Grok
Build and VS Code read the list. This is row 45's D5, taken alone.

**Does.**

- `GET /v1/models` gains, per chat model: `display_name`,
  `context_window`, `max_output` and `synaplan:vision`, from the catalog
  row. All additive. `Service/Api/OpenAiModelList.php`.
- A `limit` query parameter is accepted and ignored above the list's own
  size, because Claude Code sends `?limit=1000`.
- The OpenAPI annotation and the generated Zod schema follow.
- The docs of both APIs name the fields.

**Leaves alone.** Which models are listed, and the allow-list. Row 45's
`GET /v1/coding`, its `context_pricing` and its storage (its D1, D15).

**Tests.** The list for a model with and without a window in the catalog.
An OpenAI SDK client still parses the list.

**Done when.** Kilo Code's "Fetch models" shows the names, and a block
from CA3 carries the window of the model that was picked.

## CA5 A policy file for the organisation

**Why.** The owner's first question. The plan's §2.4.

**Does.**

- On the Coding clients page, an administrator picks a client and ticks
  what the file enforces:
  - only this Synaplan as the backend (the pin);
  - only Synaplan's `/mcp` as MCP server;
  - only the models of a group's allow-list;
  - the client's own telemetry and update checks off;
  - rules that forbid commands or paths, from a short editable list
    (for example reading `.env`, `rm -rf`, pushing with force).
- `GET /api/v1/admin/coding-policy/{client}` answers the file in the
  client's own format: JSON for Claude Code, TOML for Grok Build, a
  configuration file for the managed directory of Kilo Code and of
  OpenCode. One class per client builds it.
- The page says, per operating system, where the file goes and how a
  device management tool delivers it, and it names the client version
  the file was walked with.
- The page states per client what the file does **not** stop, in the
  words of CA2's record.
- The file holds the installation's address and no key. A test reads
  every generated file for anything that looks like one.
- The same route serves an operator's script with an administrator's
  key, so an installation that is configured from files needs no click
  to get its policy files.

**Leaves alone.** The developer's machine: Synaplan never installs
anything. No root certificate and no proxy (D6). No stored policy state:
the ticks are parameters of the download (plan §2.7).

**Hosted service.** On an installation where `ALLOW_OPERATOR_KEY` is off,
the page says that each developer needs their own provider key (D11).

**Tests.** T4. `AdminRoutesRequireAdminTest` for the route. Each file is
parsed by a parser of its format in the test.

**Done when.** J-CA-4 and J-CA-5 are walked for Claude Code, and the pin
is walked for each other client as far as CA2 found it to hold.

## CA6 The full session log

**Why.** F2. The plan's §2.5. Needs D8, D9 and D10 ticked, and the
table's columns approved.

**Does.**

- **The setting.** `SESSION_LOG` with `off`, `excerpt`, `full`, resolved
  for the installation and for a group through `LayeredConfigResolver`.
  A person can lower it to `off` only where it is not `full`. The group
  form goes through `GroupPolicyService::putGroupConfig()`.
- **The writer.** A class that takes a finished turn, finds the messages
  the session has not stored yet by their hashes, masks them, cuts a
  block over the limit, and writes the rows. It runs after the answer is
  sent, on both gateways. The agent id and its parent come from the
  request headers.
- **The mask.** One class, with its patterns in one list and a test per
  pattern. It is used here only.
- **The table.** `BSESSIONLOG` as proposed in the plan's §2.5, by a
  Doctrine migration with raw idempotent SQL (`docs/MIGRATIONS.md`).
- **The reaper.** A command that deletes rows older than
  `SESSION_LOG_DAYS`, scheduled like the others.
- **Erasure.** `ConversationEraser` and the account erasure delete the
  rows.
- **The notice.** One sentence in the first answer of a session at
  `full`, and the same sentence on the session's chat.
- **The view.** The session's chat shows each turn. A turn opens to its
  tool calls and results, read from the table. A marker shows where
  something was masked or cut.
- **The export.** `GET /api/v1/admin/coding-sessions/export` for a period
  answers JSONL. It writes an audit row through `AuditLogWriter` and
  marks the sessions it contains.
- Before the size limit is chosen, one real session of an hour is
  recorded on the dev stack and its row count and bytes are written into
  `STATUS.md`.

**Leaves alone.** `excerpt`: its two messages, its summary and its cost
stay as they are. The usage rows. A page where an administrator reads a
session (D9).

**Tests.** T5–T12. `FeatureFlagChainTest` and
`AdminSwitchReachesMembersTest` for the group setting. The route ledger
for the export.

**Done when.** J-CA-6, J-CA-7 and J-CA-8 are walked with Claude Code and
with one client on `/v1/chat/completions`.

## CA7 The docs, and the walk before a release

**Does.**

- One page per first-class client in `docs/`, and the page
  "Coding clients" that links them: setup, the Hub, the policy file, the
  session log, what does not work. The Claude Code part of
  `docs/ANTHROPIC_COMPATIBLE_API.md` moves there.
- A short section for VS Code's own chat with the Custom Endpoint block
  for both routes, marked as not first-class (D4).
- A page for the administrator: the three ways a turn is paid, what the
  pin does per client, the session log and its notice, and the sentence
  on the works council.
- `docs/DESKTOP.md` gets its new title (D15).
- The docs site (`synaplan-docs`) is its own pull request.
- **The walk.** `_devextras/testing/coding-clients/` holds one script per
  client that runs it headless against the test stack with the recorded
  upstream (`claude -p`, `grok -p`, `kilo run`, `opencode run`) and
  checks the session's name and the usage row. A person runs the four
  before a release that changed either gateway and writes the client
  versions into `STATUS.md`. It is not a CI job.

**Done when.** A person who has never seen Synaplan connects each of the
four from its page alone.

## Later

### CA8 A developer's own Claude plan through a customer's installation

Only after D12 and the legal read. The Synaplan key moves to a header of
its own for this mode, `Authorization` and `anthropic-beta` pass
untouched to `api.anthropic.com`, the login is never stored or logged,
and the usage row says `key_source: subscription` at no cost. Off by
default, refused on the hosted service.

### CA9 Company sign-in for Claude Code

If CA2's Q6 is yes: the policy file gets the entry, and a developer signs
in with the company account and needs no key. If no: what
`OidcBearerAuthenticator` would have to accept is written down first.

### CA10 VS Code's own chat on the policy page

When `ChatModelGateways` is in VS Code Stable: walk it, then add VS Code
as a fifth entry of CA5's page, with the device policy for Windows, macOS
and Linux.

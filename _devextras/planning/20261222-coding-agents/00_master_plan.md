# Coding agents: four clients on one backend

Row 61. Written 2026-12-22.

A developer's coding agent talks to a model many times a minute. This
plan makes Synaplan the place those calls go: one address, one key, the
organisation's models and budgets, its connectors, and a record of the
session. Synaplan does not become a coding agent. It serves the agents
developers already use, and it serves four of them well.

The owner asked on 2026-12-22: "Can we completely take over claude code
as the backend, so everything is logged and handled via synaplan? Maybe
even as a mitm proxy?" And, after the first answer: "we should focus on 2
Open Source and 2 Frontier ones: Claude Code and Grok Build are the
frontier ones … Maybe Visual Studio Code would be a good first candidate
and plugin there? We are a small team and we need to be focussed!"

The short answers:

- **Yes, Claude Code can run entirely through Synaplan.** It reads a
  policy file an organisation installs on the developer's machine, and
  with it refuses any other backend. The other three read such a file
  too. How far theirs goes is the first thing CA2 finds out.
- **No proxy that opens TLS.** It would show nothing the gateway does not
  already receive, and it would intercept logins that Anthropic's terms
  do not let a product handle (D6).
- **"Everything logged" is a setting we do not have yet.** Today Synaplan
  keeps a 1,500-character excerpt of each turn. A full record is step
  CA6, switched on by the organisation and visible to the developer.
- **The four:** Claude Code, Grok Build, Kilo Code, OpenCode (D2).
- **VS Code, without a plugin of our own.** Claude Code, Kilo Code and
  OpenCode already run there as extensions. An extension that brings its
  own models sits on a part of VS Code that is removed by February 2027
  (D4).

Evidence is in [`01_findings.md`](./01_findings.md), cited as F1–F18 and
by section. Step cards are in [`02_steps.md`](./02_steps.md). The step log
is [`STATUS.md`](./STATUS.md). The next agent starts at
[`03_handoff.md`](./03_handoff.md). Paths are relative to `backend/src/`
unless they start with `frontend/`, `docs/` or `_devextras/`. Code facts
are from `main` at `1d6bf23fe`, except CA1 and the Kilo walk of
2026-12-31.

## Words

| Word | Meaning here |
| ---- | ------------ |
| **Client** | A coding agent on the developer's computer: a terminal program or an editor extension. It runs the tools (read a file, run a command). The model only asks for them |
| **Gateway** | Synaplan's two routes a client calls for a model: `POST /v1/messages` (Anthropic shape) and `POST /v1/chat/completions` (OpenAI shape) |
| **First-class** | One of the four clients of D2, with the five things of §2.2 |
| **Generic block** | The base URL and the key, for any other client on the two routes. No name, no policy file, no walk |
| **Policy file** | A settings file in a system directory of the developer's machine. The client reads it above every user setting. An administrator installs it, by hand or through device management |
| **Pin** | The entries of a policy file that make the client refuse any backend but Synaplan |
| **Own key** | The developer's own provider key, saved in Synaplan. The developer pays the provider. Synaplan counts tokens at no cost |
| **Installation key** | The provider key the installation holds (`ALLOW_OPERATOR_KEY`). The installation pays, and the person's budget is charged |
| **Own plan** | The developer's Claude subscription. Not usable through Synaplan today (F7, D12) |
| **Session** | One run of a client, from start to exit. Claude Code names it in a header. Synaplan keeps one chat per session (`BCHATS` source `api`) |
| **Turn** | One request to the gateway and its answer |
| **Session log** | What Synaplan keeps of a session. Three levels: `off`, `excerpt` (today), `full` (CA6) |
| **Hub** | Synaplan's bridge to a person's connected services, reachable as MCP tools on `POST /mcp` ([`docs/HUB.md`](../../../docs/HUB.md)) |
| **Walk** | A person runs the real client against a running Synaplan and writes down what happened |

## 0. Decisions for the owner

The recommendation is the row's text. A step starts when the rows it
names are ticked.

**Decided on 2026-12-22.** The owner took D1–D13 as proposed, in a
questionnaire of ten questions after this plan was written. D10 is the
go for a table of its own; its columns come with CA6's pull request.
D14 and D15 were not ticked and stay open. Nothing changes for D14
until it is decided: the two betas are dropped today. CA7 does not
rename the title until D15 is ticked. The owner picked CA1 as the next
step.

| # | Decision | Needed by |
| - | -------- | --------- |
| D1 | **Synaplan is the backend for coding agents. It is not one.** No agent of our own, no agent framework inside the server, and no OpenHands inside Synaplan, in this plan. What was found about running one is kept in findings §7 | every step |
| D2 | **Four first-class clients: Claude Code, Grok Build, Kilo Code, OpenCode.** Every other client keeps working on the two routes with the generic block. Kilo Code and OpenCode are chosen because both read a managed directory an organisation installs, they share one engine, and together they cover the editor and the terminal (findings §4.4). Pi and Goose have no such layer | CA2, CA3, CA5 |
| D3 | **First-class means five things** (§2.2): a setup block, the client's name on sessions and usage, the Hub as its MCP server, a policy file, and a walk before a release that changes the gateway | CA3, CA5, CA7 |
| D4 | **No VS Code extension of our own.** VS Code is reached through the extensions of Claude Code, Kilo Code and OpenCode. VS Code's own chat gets a configuration block in the docs and is not first-class. The gateway policy VS Code is adding is looked at again when it reaches Stable (CA10) | CA3, CA7 |
| D5 | **Row 45 waits behind CA1–CA5.** Three small parts of it move here: the client's name from the `User-Agent` (its D8), the model list's window (its D5), and the setup blocks, narrowed to the four. Its page with two modes, the one-model mode, the usage statistics by editor and the group default stay in row 45, unstarted | CA3, CA4 |
| D6 | **No proxy that opens TLS, and no root certificate, in the product or in the docs.** The pin is the client's own policy file. A customer who already inspects TLS in their network keeps doing so; it is not our feature | CA5 |
| D7 | **The admin page writes the policy file; the organisation installs it.** The file holds no key and no secret, because every user of the machine can read it. Each developer keeps their own Synaplan key | CA5 |
| D8 | **The session log has three levels. The default stays `excerpt`.** `full` is chosen for the installation or for a group, never by a person and never by default. The developer is told: once in the client at the start of a session, and on the session's chat in Synaplan. Secrets are masked before a turn is stored. A full log is deleted after a set number of days, 30 unless changed | CA6 |
| D9 | **Who reads a full log:** the developer, in their own session chat. An administrator cannot open another person's session. An administrator can export the sessions of a period as a file; every export writes an audit row, and the developer sees on the session that it was exported, by whom and when | CA6 |
| D10 | **A table of its own for the full log** (proposed in §2.5). Schema needs the owner's go, as the root `AGENTS.md` says | CA6 |
| D11 | **On the hosted service, a coding client runs on the developer's own key only**, until a lawyer has read Anthropic's sentence "Customers may not pay for, resell, or intermediate Claude usage on their end users' behalf." It stands under the heading about running Claude Code inside a product; whether it reaches a hosted gateway is the question (findings §2.13). `ALLOW_OPERATOR_KEY` is not switched on for web.synaplan.com (off is the default; the production value was not checked for this plan). A customer's own installation with the customer's own key is the documented case and is not held back | CA5, CA7 |
| D12 | **A developer's own Claude plan through Synaplan waits for the same legal read.** If it is allowed: only on a customer's own installation, off by default, never on the hosted service, and the login is forwarded and never stored or logged (CA8) | CA8 |
| D13 | **Not now, and re-opened only by a customer who asks:** an inbound `POST /v1/responses` (Codex CLI), an agent of our own or the Agent Client Protocol, an endpoint that decides each tool call, an OpenTelemetry intake (§7) | — |
| D14 | **The two betas stay dropped on the installation's key** (`context-1m-…`, `extended-cache-ttl-…`, F6), until the budget can price them. That is row 45's D15 | CA2 |
| D15 | **Rename the title of [`docs/DESKTOP.md`](../../../docs/DESKTOP.md)** to "Synaplan Desktop (job protocol)". "Agent Client Protocol" is the name of an open standard the page does not mean (F12) | CA7 |

## 1. What exists

- **The gateway works for Claude Code today.** Client tools are relayed,
  web search and page reads can run on Synaplan's side, usage is counted
  per request, and a budget is enforced on the installation's key
  (findings §1.1).
- **Kilo Code already works as a custom provider** on Chat Completions,
  and on Messages once Coding clients and a provider key are on
  (findings §11). That is a lab setup, not the first-class five things.
- **Coding clients is off by default.** CA1 made every switch of that
  group settable from the environment (F1, closed). Chat Completions
  does not ask that master switch (F13).
- **A session leaves an excerpt and a summary**, not a record (F2).
- **A Messages client is called "Claude Code"** in the session title; a
  Chat Completions client is called "API client (OpenAI-compatible)"
  (F3). A subagent's turns are mixed into its parent's (F4).
- **The setup help is three lines for Claude Code** (F10). There is no
  policy file.
- **The Hub is already the one door to a person's services** for any MCP
  client, with a permission per tool and an audit row per call.

## 2. The concept

### 2.1 Why Synaplan, when a logging gateway is a commodity

LiteLLM, Portkey, Kong, Cloudflare and Vercel each publish a guide for
Claude Code, and Anthropic ships a gateway inside its own program
(findings §8). All of them count and log requests. None of them has what
is already in Synaplan:

- **The Hub.** The agent reaches the wiki, the tickets and the files
  through Synaplan, as that person, with the permission they set for each
  tool.
- **Knowledge in the same session.** A pinned knowledge folder and the
  account's memories, on the gateway's own tools.
- **Budgets per person and group**, and the partner hierarchy above them.
- **Any model behind one address**, including local ones, with web search
  and page reads that work on a model that has none.
- **Run where the customer wants**, on their own server, in the EU.

The plan adds nothing to that list. It makes the list reachable from four
clients, enforceable by an organisation, and recorded.

### 2.2 The four clients and what first-class means

| | Claude Code | Grok Build | Kilo Code | OpenCode |
| - | ----------- | ---------- | --------- | -------- |
| Kind | Frontier, terminal and editor extension | Frontier, terminal | Open source (MIT), editor extension and terminal | Open source (MIT), terminal |
| Route | `/v1/messages` | `/v1/chat/completions` or `/v1/messages` | either | either |
| Policy file | `/etc/claude-code/managed-settings.json` and the macOS, Windows and device-management forms | `/etc/grok/requirements.toml` | a managed directory, `/etc/kilo` | a managed directory, `/etc/opencode`, documented |
| The pin | `allowedProviders: ["customEndpoint"]` and the base URL in `env` | not documented as one setting; CA2 finds out how far the file goes | `enabled_providers`, `disabled_providers`, `policies` | `policies` with `provider.use` |
| MCP | remote, OAuth or a header | remote, OAuth or a bearer | remote, OAuth or a header | remote, OAuth or a header |
| Runs in VS Code | yes | no extension found | yes | yes |

First-class is the same five things for each:

1. **A setup block.** Copy, paste, it works: the base URL, where the key
   goes, a model, and the model's window where the client needs to be
   told.
2. **Its name.** The session chat and the usage rows say which client it
   was.
3. **The Hub as its MCP server.** One block connects `/mcp`.
4. **A policy file** the admin page writes, with the pin, the Hub as the
   only MCP server if the organisation wants that, and the client's
   switches for its own telemetry.
5. **A walk** before a release that changes the gateway, with the real
   client (CA7).

### 2.3 Who pays for a turn

| Credential | Who pays the provider | Works today | Held back by |
| ---------- | --------------------- | ----------- | ------------ |
| Own key | The developer | Yes, from the Pro plan | — |
| Installation key | The installation; the person's budget is charged | Yes, when the administrator allows it | D11 on the hosted service |
| Own plan (a Claude subscription) | The developer's plan | No (F7) | D12 |

A developer on a flat-rate plan pays per token as soon as they use a
gateway key. That is the main reason a developer will not want the
gateway, and the reason CA8 is in the plan at all.

### 2.4 The pin

- The administrator opens Manage → Developer & devices → Coding clients,
  chooses a client and what the file should enforce, and downloads it.
  The page says where the file goes on each operating system.
- The file never holds a key (D7). After the pin, the developer still
  enters their own Synaplan key once.
- What a file can enforce differs by client (§2.2). The page says per
  client what the file does and what it cannot do. It does not promise
  more than CA2 has seen.
- Each file also switches off what the client sends elsewhere when the
  client has a switch for it: its own telemetry, update checks, its
  vendor's model catalog. The page lists what stays (findings §2.11 for
  Claude Code).
- Rules that forbid a command or a path go into the same file, because
  the client enforces them on the machine without a network call. An
  endpoint that decides each tool call is not built (D13).

### 2.5 The session log

**Levels**

| Level | What is kept | Who sets it |
| ----- | ------------ | ----------- |
| `off` | Usage rows only | The installation, a group, or the person |
| `excerpt` | Today: two messages of 1,500 characters per turn and a rolling summary. The default | — |
| `full` | Every turn: what the developer typed, what the model answered, every tool call and every tool result, the model, the tokens, the time | The installation or a group. Not a person |

**What a turn is.** A client resends the whole conversation with every
request. Storing each request would store the session hundreds of times.
So the log keeps, per session and per agent, a list of hashes of the
messages it has seen, and stores only the messages that are new, then the
answer.

- A subagent's turns are a thread of their own, keyed by
  `x-claude-code-agent-id` and its parent (F4).
- When the client compacts the conversation, the list no longer matches.
  The new summary is stored and the turn is marked.
- The system prompt and the tool list are stored once per session and
  again only when they change.
- For a client that sends no session header, the session is what the
  gateway already derives today.

**What is not stored.** Images and other binary blocks are kept as type,
size and hash. A block over the size limit is cut, with its hash and its
full size.

**Masking.** Before a turn is stored, provider keys, bearer tokens,
private keys and assignments to names like `PASSWORD`, `SECRET`, `TOKEN`
and `KEY` are replaced by a marker. A coding session reads `.env` files
and prints command output; without this the log collects secrets. The
masking is on with `full` and cannot be switched off.

**Where it is computed.** After the answer has been sent, never before
the provider call. A failure to log never fails a request.

**Storage (D10, proposal).** One table, `BSESSIONLOG`: the user, the
session's chat, the session key, the agent id, a sequence number, the
kind (`system`, `tools`, `request`, `response`), the masked content as
JSON, its size, whether it was cut, the model, the time. Erasing a chat
or an account erases its rows (`Service/Iam/Erasure/ConversationEraser.php`).

**Retention.** A scheduled command deletes rows older than the set
number of days, like `Command/ReapAuditLogCommand.php`.

**Who reads it (D9).** The developer opens the session's chat and sees
the turns with their tool calls. An administrator's export is a file of
a period, one line per stored row. Each export writes an audit row
(`Service/Iam/AuditLogWriter.php`), and the session shows the developer
that it was exported.

**The developer is told.** At `full`, the first answer of a session
carries one sentence that the session is recorded, the way the budget
notice is added today (`MessagesGateway.php`, `budgetNoticeText()`). The
session's chat carries the same sentence.

Recording what a developer types is monitoring of an employee. In
Germany that usually needs an agreement with the works council. The
product makes the recording visible and accountable. The agreement is
the customer's, and the docs say so.

### 2.6 Connectors through the Hub

Nothing to build in the server. A first-class client's setup block
connects `/mcp`, and its policy file can make that the only MCP server.
The developer then reaches every service through the permissions and the
audit log of the Hub. Where an identity provider is configured, `/mcp`
already publishes what a client needs to sign in through it
(`Controller/McpController.php:165`).

### 2.7 Configuration

Every setting below can be set from the environment, and the environment
wins. The admin field then shows as locked and names the variable.

| Setting (`MESSAGES_GATEWAY`) | Variable | Step |
| ---------------------------- | -------- | ---- |
| The seven switches that exist: `ENABLED`, `ALLOW_OPERATOR_KEY`, `MCP_TOOLS_ENABLED`, `MCP_TOOLS_WITH_CLIENT_TOOLS`, `CONTEXT_INJECTION_ENABLED`, `BUDGET_NOTICE_ENABLED`, `SESSION_SUMMARY_ENABLED` | `FEATURE_MESSAGES_GATEWAY_<SETTING>` | CA1 |
| The eleven values that exist: `UPSTREAM_URL`, `MODEL_ALIASES`, `MCP_MAX_ITERATIONS`, `WEB_SEARCH_MODE`, `WEB_SEARCH_MAX_ROUNDS`, `WEB_FETCH_MODE`, `WEB_FETCH_MAX_PER_TURN`, `KNOWLEDGE_TOOLS`, `VISION_MODE`, `VISION_IMAGE_DETAIL`, `VISION_MAX_IMAGES` | `CONFIG_MESSAGES_GATEWAY_<SETTING>` | CA1 |
| `SESSION_LOG` (`off`, `excerpt`, `full`) | `CONFIG_MESSAGES_GATEWAY_SESSION_LOG` | CA6 |
| `SESSION_LOG_DAYS` (default 30) | `CONFIG_MESSAGES_GATEWAY_SESSION_LOG_DAYS` | CA6 |
| `SESSION_LOG_MAX_BLOCK_KB` | `CONFIG_MESSAGES_GATEWAY_SESSION_LOG_MAX_BLOCK_KB` | CA6 |

- `MESSAGES_GATEWAY_UPSTREAM_URL` keeps working as it does today, below
  the stored value.
- `SESSION_SUMMARY_ENABLED` off keeps meaning `off` on an installation
  that has no `SESSION_LOG` row.
- The policy file is built from these values and from the installation's
  address. It adds no setting of its own that only a click can change:
  what the administrator ticks on the page is a parameter of the
  download, not a stored state.
- **The chart** has to learn the two variable prefixes for this group.
  Each step's pull request says what it adds.

### 2.8 Visual Studio Code

- **Claude Code** in VS Code is the same program with the same settings
  and the same policy file. Nothing extra.
- **Kilo Code** is a VS Code extension first. Its custom provider reads
  our model list (findings §4.2).
- **VS Code's own chat** can use Synaplan today through its "Custom
  Endpoint" model type, on either route, without a GitHub account
  (findings §5.2). The docs get the block (CA7). It is not first-class:
  VS Code is changing its agent host this winter, and the block may
  change with it.
- **A pin for VS Code's own chat** does not exist yet. The device policy
  `ChatModelGateways` was merged on 2026-12-17. When it is in Stable,
  CA10 adds VS Code to the policy page.
- **No extension of our own** (D4, findings §5.3).

### 2.9 How this fits the other plans

| Row | Link |
| --- | ---- |
| 45 Developer backend | Waits behind CA1–CA5 (D5). Its findings on the two gateways and on usage rows stay the reference. What changed in the clients since November is in findings §9 |
| 37 Audit and usage reporting | The export of D9 writes audit rows now. When row 37's sinks exist, a session export can go to one |
| 41 Governance and privacy | Its conversation retention (`CHAT.RETENTION_DAYS`) is a different rule. The session log has its own days because it is on only by an organisation's choice |
| 23 Per-user budget | A coding client on the installation's key spends the person's budget. Unchanged |
| 59 OIDC login partners | The `^/v1` firewall already runs the authenticator for a token of the identity provider. CA2 tries Claude Code's company sign-in against it (Q6), and CA9 follows from the answer |
| 54 Public API hardening | Key scopes. A coding client's key needs `api`, and a hub scope for the Hub |
| 5 Secure Compute | Not touched. The sidecar is not a coding agent |

## 3. Journeys

| # | Journey | Who |
| - | ------- | --- |
| J-CA-1 | A partner sets `FEATURE_MESSAGES_GATEWAY_ENABLED=true` in the chart's values and installs. Coding clients is on, and the switch on the admin page is locked and names the variable | Operator |
| J-CA-2 | A developer opens the Coding clients page, picks Kilo Code, copies the block into the extension, and asks it to rename a function. The session appears in Synaplan titled "Kilo Code", with the model that ran | Developer |
| J-CA-3 | The same with Claude Code in a terminal, with Grok Build, and with OpenCode. Four sessions, four names | Developer |
| J-CA-4 | An administrator downloads the policy file for Claude Code and installs it on a laptop. The developer on that laptop tries to point Claude Code at Anthropic directly and is refused. With their Synaplan key it works | Administrator, developer |
| J-CA-5 | The same policy file makes Synaplan the only MCP server. The developer asks for a ticket; the call goes through the Hub and asks for approval where the developer set "ask" | Developer |
| J-CA-6 | An administrator sets the session log of the group "Engineering" to `full`. A developer of that group starts a session and reads, in the first answer, that it is recorded. In Synaplan the session shows every turn with its tool calls. A key that was in a file the agent read shows as a marker | Administrator, developer |
| J-CA-7 | The administrator exports last week's sessions. The audit log has the row. The developer's session says it was exported, by whom and when | Administrator, developer |
| J-CA-8 | After 30 days the full turns are gone. The summary chat and the usage rows remain | Developer |
| J-CA-9 | A developer with a client that is not one of the four uses the generic block. It works, and the session is titled "API client" | Developer |

## 4. Steps

One step is one branch and one pull request (root `AGENTS.md`). Cards are
in [`02_steps.md`](./02_steps.md). Classes follow
`.github/mobile-impact-policy.json`; confirm each when the step starts.

| Step | Title | Needs | Class |
| ---- | ----- | ----- | ----- |
| CA0 | This plan | — | docs |
| CA1 | The gateway's settings from the environment | — (the rule exists) | backend-only |
| CA2 | Walk the four clients | D2 | docs, no product code |
| CA3 | Each client by its name, and a setup block for each | D2, D3, D5; CA2 | ota-candidate |
| CA4 | The model list names the model and its window | D5; CA2 | backend-only |
| CA5 | A policy file for the organisation | D6, D7, D11; CA2, CA3 | ota-candidate |
| CA6 | The full session log | D8, D9, D10; CA1 | ota-candidate, schema |
| CA7 | The docs, and the walk before a release | D3, D4, D15; CA3, CA5 | docs |

Decided later, each with its own go:

| Step | Title | Waits for |
| ---- | ----- | --------- |
| CA8 | A developer's own Claude plan through a customer's installation | D12 and the legal read |
| CA9 | Company sign-in for Claude Code | What CA2 finds |
| CA10 | VS Code's own chat on the policy page | `ChatModelGateways` in VS Code Stable |

Order: CA1 and CA2 first and side by side. CA3 and CA4 after CA2. CA5
after CA3. CA6 needs only CA1 and its decisions, and can run next to CA3.
CA7 closes.

## 5. Rules for every step

- Read "Words", sections 0 to 2, and your step. Do that step only,
  following the root `AGENTS.md`.
- `AI/Messages/MessagesGateway.php` is at its size limit (F11). A step
  adds a class. It does not grow that file or `prepare()`.
- With the gateway off, every route answers as it does today. With
  `SESSION_LOG` at `excerpt`, nothing about a turn changes.
- Logging and naming never fail or slow a request. They run after the
  answer is sent.
- No log line, audit row or error text holds a key, a token or a turn's
  content.
- A policy file holds no key, no token and no person's name.
- A claim about a client's behaviour comes from CA2's walk or from a new
  walk in the step. A sentence in a vendor's docs is not enough for a
  promise on our page.
- Every new setting follows §2.7: the variable wins, a test proves it,
  `docs/CONFIGURATION.md` names it, the pull request body says what the
  chart has to learn.
- Every new route: OpenAPI annotations, a route-ledger row, and
  `AdminRoutesRequireAdminTest` for an admin route.
- Every new text in all five locales. Grep the Vitest files and the E2E
  specs for every text, test id and route the step changes.
- The step's row in `STATUS.md` is updated in the same pull request.

## 6. Tests that guard the risks

| # | What it proves | Step |
| - | -------------- | ---- |
| T1 | Each of the 18 settings is read from its variable, and the variable wins over a stored row of the installation and of a person | CA1 |
| T2 | With no variable set, every setting resolves as before | CA1 |
| T3 | The four clients and Synaplan Desktop are named from the request; anything else is "API client"; a paired Desktop key is never renamed | CA3 |
| T4 | Every generated policy file parses in its client's format and holds no key, for every combination of ticks on the page | CA5 |
| T5 | At `excerpt` and `off`, no row is written to the log table | CA6 |
| T6 | A session of 50 turns that resends its history stores each message once | CA6 |
| T7 | A subagent's turns land in their own thread; a compaction stores the summary and marks the turn | CA6 |
| T8 | A provider key, a bearer token, a private key and a `PASSWORD=` line in a tool result are stored as markers, and the marker says what kind it was | CA6 |
| T9 | A person cannot set `full` for themselves and cannot read or export another person's session; an administrator cannot open one | CA6 |
| T10 | An export writes the audit row, and the session shows it to its owner | CA6 |
| T11 | Erasing the chat or the account erases the log rows; the reaper deletes by age and nothing else | CA6 |
| T12 | A failing log write leaves the request and its usage row untouched | CA6 |

## 7. Risks

| Risk | Answer |
| ---- | ------ |
| A vendor changes its client and a block or a pin stops working | Four clients, not ten. CA7's walk before a release. The page says the client version a file was walked with |
| We promise a pin a client does not hold | The page states per client what the file enforces, from CA2's walk only. Grok Build's pin is unproven until then |
| The full log becomes a store of secrets | Masking that cannot be switched off (T8), a size limit, 30 days, no admin reading page |
| The full log is used to watch people without their knowing | The notice in the client and on the session, the export's audit row shown to the developer, the docs' sentence on the works council |
| The table grows without bound | Only new messages are stored (T6), blocks are cut, the reaper runs daily. CA6 measures one real session before the limit is chosen |
| The hosted service resells Claude usage against Anthropic's terms | D11: own key only on the hosted service until the legal read |
| A developer refuses the gateway because their flat-rate plan stops counting | §2.3 says so openly. CA8 is the answer if it is allowed |
| The small team spreads over too many clients | D2 and D13. A fifth client needs a row here first |
| Row 45 and this plan change the same files | D5: row 45 waits. Its clients become these four when it starts |

## 8. Not in scope

- An agent of our own, the Agent Client Protocol, OpenHands or any other
  framework inside Synaplan (D1, findings §7).
- An extension for VS Code or JetBrains (D4).
- Codex CLI and an inbound `POST /v1/responses` (F8, D13). Grok Build's
  own web search needs the same and is named as a limit on its block.
- Gemini CLI, Aider, Pi, Goose, Cline, Qwen Code as first-class clients.
  They use the generic block.
- An endpoint a client's hook calls for each tool, and an OpenTelemetry
  intake (D13).
- A page where an administrator reads another person's session (D9).
- Row 45's two modes, its usage statistics and its group default (D5).
- Anything in `synaplan-desktop`. The Desktop client keeps its own keys
  and is never renamed or pinned by this plan.

## 9. How a coding session starts

Paste this into a new session in the repository, with N set:

> Read `_devextras/planning/20261222-coding-agents/03_handoff.md`, then
> `_devextras/planning/20261222-coding-agents/00_master_plan.md`:
> "Words", sections 0 to 2 and 5, and the card of step CAN in
> `02_steps.md`. Do step CAN only, following the root `AGENTS.md`.

Until CA2 is done, N is 2. The Kilo walk of 2026-12-31 is already in
findings §11; finish the rest of CA2 before CA3.

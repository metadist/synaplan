# Coding agents — findings

Evidence for [`00_master_plan.md`](./00_master_plan.md). Read on
2026-12-22.

- **Code facts** are from `main` at `1d6bf23fe`. Paths are relative to
  `backend/src/` unless they start with `frontend/`, `docs/` or
  `_devextras/`.
- **Vendor facts** are from the pages in §10, read that day. Version
  numbers are the vendors' own gates.
- **Nothing here was run against a live client.** CA2 walks every claim
  the plan builds on and corrects this file.

A sentence in quotation marks is the page's own wording. Everything else
is a summary.

## 1. What Synaplan does today

### 1.1 The two gateways

| Route | Shape | Who uses it |
| ----- | ----- | ----------- |
| `POST /v1/messages`, `POST /v1/messages/count_tokens` | Anthropic Messages | Claude Code and Synaplan Desktop. Grok Build, Kilo Code and OpenCode can |
| `POST /v1/chat/completions` | OpenAI Chat Completions | Grok Build, Kilo Code, OpenCode and every other OpenAI-shaped client |
| `GET /v1/models` | OpenAI list | Both |
| `POST /mcp` | MCP, Streamable HTTP | Any MCP client. Synaplan's own tools and, with a hub scope, the services a person shared ([`docs/HUB.md`](../../../docs/HUB.md)) |

- Both gateways skip the chat router and bill the account
  ([`docs/ANTHROPIC_COMPATIBLE_API.md`](../../../docs/ANTHROPIC_COMPATIBLE_API.md),
  [`docs/OPENAI_COMPATIBLE_API.md`](../../../docs/OPENAI_COMPATIBLE_API.md)).
- `/v1/messages` relays client tools verbatim, answers `web_search` and
  `web_fetch` itself when it can, and translates to OpenAI Chat
  Completions, OpenAI Responses and Gemini for a model that is not
  Anthropic's.
- `/v1/chat/completions` passes client tool calls through on a model that
  advertises tool use, and answers 400 `tools_not_supported` on one that
  does not.
- The firewall for `^/v1` and for `^/mcp` runs three authenticators:
  `OAuthBearerAuthenticator`, `OidcBearerAuthenticator`,
  `ApiKeyAuthenticator` (`backend/config/packages/security.yaml`). So a
  bearer token of the identity provider can be a credential on
  `/v1/messages`, not only an API key. Which tokens that authenticator
  accepts was not traced.
- The gateway is off until an administrator turns it on
  (`MESSAGES_GATEWAY.ENABLED`, default `0`). The installation's own
  provider key is off as well (`ALLOW_OPERATOR_KEY`, default `0`): a
  person brings their own key, which needs the Pro plan.

### 1.2 What a coding session leaves behind

- **A usage row per request**: provider, model, tokens, cache tokens,
  `source: MESSAGES_API`, `key_source` (`user` or `operator`), and the
  last user text and the answer text
  (`AI/Messages/MessagesGateway.php`, `recordUsage()`).
- **One chat per session** (`BCHATS` source `api`), with two messages per
  request, each cut to 1,500 characters, and one rolling summary. The
  class says so itself: "no full transcripts are persisted, only the short
  capped excerpts" (`Service/MessagesGateway/ApiSessionSummaryService.php`,
  `EXCERPT_MAX_CHARS = 1500`).
- **The session is keyed on Claude Code's own id**: the gateway reads
  `x-claude-code-session-id` (`MessagesGateway.php:324`).
- **Nothing else.** Tool calls, tool results, the system prompt and the
  files the agent read are forwarded and not kept.

### 1.3 Gaps

| # | Finding | Evidence |
| - | ------- | -------- |
| F1 | **No environment variable turns the gateway on or sets a mode.** `MessagesGatewayConfig` reads `ConfigRepository::getValue()` on the group `MESSAGES_GATEWAY`. That group is not in `ConfigEnvOverride::OVERRIDABLE_GROUPS`, and the class does not ask `FeatureFlagEnv`. The one variable, `MESSAGES_GATEWAY_UPSTREAM_URL`, loses against the stored value. A partner who installs with the Helm chart cannot offer coding without a click in the admin pages. This breaks the rule "Configured from the environment" in the root `AGENTS.md` | `Model/ConfigEnvOverride.php:49-84`, `Service/MessagesGateway/MessagesGatewayConfig.php:160-175, 512-530` |
| F2 | **Only excerpts are stored.** See §1.2. "Everything is logged" is not true today, by design | `ApiSessionSummaryService.php:44-53` |
| F3 | **Every key that is not a paired Desktop key is titled "Claude Code"**, also for Grok Build, Kilo Code and OpenCode. Row 45 found this for Pi and OpenCode (its D8) | `AI/Messages/ApiSessionClient.php:24-45` |
| F4 | **Subagents are not told apart.** Claude Code sends `x-claude-code-agent-id` and `x-claude-code-parent-agent-id` on a subagent's requests (§2.4). The gateway reads neither | no match for either header in `backend/src` |
| F5 | **`GET /v1/models` has no `display_name`** and no window. A row holds `id`, `object`, `created`, `owned_by`, `synaplan:kind` and `capabilities`. Claude Code's model discovery reads `id`, `display_name` and `description`, and keeps only ids that contain `claude` or `anthropic` (§2.5) | `Service/Api/OpenAiModelList.php:95-110` |
| F6 | **Two betas are dropped on the installation's key**: `context-1m-…` and `extended-cache-ttl-…`, because the installation pays and the budget counts list prices. On a person's own key every beta passes. Anthropic's contract says to forward the header verbatim (§2.3). This is a chosen deviation, not a defect | `AI/Messages/AnthropicBetaHeader.php:19-22` |
| F7 | **The Synaplan key travels only in `Authorization` or `X-API-Key`.** Those are the two headers an Anthropic login needs. So a request cannot carry a Synaplan identity and the developer's own Claude login at once (§2.6) | `Security/ApiKeyAuthenticator.php:50-90`, `Security/ExplicitCredential.php:28` |
| F8 | **No inbound `POST /v1/responses`.** Synaplan speaks the Responses API to OpenAI upstream and not to a client. Codex CLI needs it (§6) | routes of `Controller/OpenAICompatibleController.php` |
| F9 | **No endpoint a client hook can call, and no OpenTelemetry intake.** | no `otlp` or `opentelemetry` in `backend/src` or `backend/config` |
| F10 | **The setup help is three lines, for Claude Code only.** There is no policy file for an organisation and no block for any other client | `frontend/src/utils/codingClientSetup.ts` (41 lines), `frontend/src/components/config/MessagesGatewayConfiguration.vue` |
| F11 | **`MessagesGateway.php` is at its size limit**: 1,016 lines against 1,025 in the ledger, and `prepare()` has 284 lines. Every step adds a class and does not grow this file | `backend/tests/Architecture/sizeRatchetBaseline.json:16, 121` |
| F12 | **A name collision.** [`docs/DESKTOP.md`](../../../docs/DESKTOP.md) is titled "Synaplan Desktop (Agent Client Protocol)" and describes Synaplan's own job contract. The Agent Client Protocol is also the name of the open standard between editors and coding agents (§7). The page does not mean that standard | `docs/DESKTOP.md:4` |

## 2. Claude Code

Sources C1–C12 in §10.

### 2.1 Pointing it at a gateway

| Setting | What it does |
| ------- | ------------ |
| `ANTHROPIC_BASE_URL` | The gateway's address. Inference posts to `/v1/messages?beta=true` |
| `ANTHROPIC_AUTH_TOKEN` | Sent as `Authorization: Bearer` |
| `ANTHROPIC_API_KEY` | Sent as `x-api-key`. Asked for once in interactive mode, always used with `-p` |
| `apiKeyHelper` (settings key) | A command whose output is sent in both headers. Cached five minutes |
| `ANTHROPIC_CUSTOM_HEADERS` | Extra headers, one `Name: Value` per line |
| `ANTHROPIC_MODEL`, `ANTHROPIC_DEFAULT_OPUS_MODEL`, `ANTHROPIC_DEFAULT_SONNET_MODEL`, `ANTHROPIC_DEFAULT_HAIKU_MODEL`, `CLAUDE_CODE_SUBAGENT_MODEL` | Which model each slot runs |

Credential order: cloud provider variables, `ANTHROPIC_AUTH_TOKEN`,
`ANTHROPIC_API_KEY`, `apiKeyHelper`, `CLAUDE_CODE_OAUTH_TOKEN`, an
Anthropic profile, the subscription login.

The same settings reach the VS Code extension, the Agent SDK and GitHub
Actions, because they all start the `claude` program.

### 2.2 Pinning it so a developer cannot switch away

- **The managed settings file.** macOS
  `/Library/Application Support/ClaudeCode/managed-settings.json`, Linux
  and WSL `/etc/claude-code/managed-settings.json`, Windows
  `C:\Program Files\ClaudeCode\managed-settings.json`. A macOS
  configuration profile (domain `com.anthropic.claudecode`) and the
  Windows registry (`HKLM\SOFTWARE\Policies\ClaudeCode`) carry the same
  keys. No user, project or command-line setting overrides it.
- **The pin.** The gateway page says to "set `allowedProviders` to
  `["customEndpoint"]` in the same managed settings file and put the
  gateway's `ANTHROPIC_BASE_URL` in that file's `env` block." Then "Claude
  Code then refuses a session pointed anywhere else". "Requires Claude
  Code v2.1.285 or later." Neither page shows the JSON. CA2 writes it and
  tries it.
- **Side effect.** "If you omit `"anthropic"` from `allowedProviders` in
  an MDM policy or managed settings file, that session is refused", said
  of a Cowork session of Claude Desktop on the same machine.
- **No key in the file.** Any user of the machine can read it. A
  developer's credential comes from their own settings, from
  `apiKeyHelper`, or from a company sign-in (§2.7).
- **Models.** `availableModels` limits `/model` and `--model`.
  `enforceAvailableModels: true` also limits the default.
- **Not used here:** `forceLoginMethod` and `forceLoginOrgUUID`. They
  "cannot coexist with" a gateway key or `apiKeyHelper`.

### 2.3 What a gateway has to do

The compatibility page (C3) is a contract. The parts that matter to us:

- Forward `anthropic-version` and `anthropic-beta`. "Forward the header
  verbatim; don't allowlist individual values, because the set changes
  with Claude Code releases." (F6 deviates on purpose.)
- Forward the request body unchanged, including `system`,
  `metadata.user_id`, `thinking`, `output_config`, `context_management`
  and every `cache_control`. Without `cache_control` "the conversation
  bills as uncached input on every turn."
- Stream without buffering, pass `ping` events, return upstream error
  bodies unmodified, give `retry-after` as whole seconds, pass
  `x-should-retry` and `anthropic-ratelimit-unified-*`.
- Do not redirect. Exempt `/v1/messages` from body inspection by a WAF.
- `count_tokens` is optional. Without it Claude Code estimates.

### 2.4 Headers a gateway can use

| Header | When | Use for us |
| ------ | ---- | ---------- |
| `x-claude-code-session-id` | Every request | Already the session key |
| `x-claude-code-agent-id` | A subagent's requests | One thread per subagent (F4) |
| `x-claude-code-parent-agent-id` | A nested agent's requests | The tree |
| `x-claude-code-request-class`, `-agent-type`, `-compaction`, `-context-compacted`, `-prev-tool-durations` | Only with `CLAUDE_CODE_GATEWAY_HINT_HEADERS=1` on a custom base URL (v2.1.273+) | Tell a background call from the developer's turn; see a compaction |
| `x-claude-code-prompt-id` | Same switch (v2.1.283+) | Group the requests of one prompt |

The page says the hint headers carry no prompt text.

### 2.5 Models and the window

- **Discovery is off by default.** With
  `CLAUDE_CODE_ENABLE_GATEWAY_MODEL_DISCOVERY=1` Claude Code calls
  `GET /v1/models?limit=1000`, waits three seconds, and "keeps an entry
  when its `id` contains `claude` or `anthropic` anywhere in the string".
  It reads "`id`, the optional `display_name`, and the optional
  `description`".
- **The window.** "Claude Code assumes a 1M token context window by
  default since v2.1.323" for an id it does not know.
  `CLAUDE_CODE_MAX_CONTEXT_TOKENS=<tokens>` declares the real one. Row 45
  says Claude Code cannot be told the window (§9).
- **Other models.** "Anthropic doesn't endorse, maintain, or audit
  third-party gateway products, and doesn't support routing Claude Code to
  non-Claude models through any gateway." Our aliases do it and it works;
  it is ours to support.

### 2.6 Subscriptions and gateways

There are three cases, and the difference decides who pays.

| Case | What Claude Code sends | Who pays Anthropic |
| ---- | ---------------------- | ------------------ |
| A gateway key is set | The gateway key. "requests carry that credential in place of a developer's claude.ai subscription login, and the subscription's usage limits don't apply to them." | Whoever owns the provider key behind the gateway |
| Only the base URL is set | The subscription login. "Requests still route through the gateway, but a saved claude.ai login remains the active credential, so its usage limits and billing apply." | The developer's plan |
| A company sign-in is set (§2.7) | The identity provider's token | Whoever owns the provider key behind the gateway |

For the second case: "Gateways that pass this traffic on to Anthropic must
forward `Authorization` and the OAuth capability in `anthropic-beta`".
LiteLLM and Portkey document this mode for Max plans (§8). Synaplan
cannot do it today (F7).

### 2.7 Company sign-in

`inferenceIdpOidc` (v2.1.347+) "Lets developers sign in with their company
accounts." The gateway accepts tokens from the identity provider, and
Claude Code sends the ID token as `Authorization: Bearer`. The schema is
on the settings reference, which was not read. Synaplan's `^/v1` firewall
already runs `OidcBearerAuthenticator` (§1.1). Whether it accepts this
token as sent is a question for CA2.

### 2.8 MCP

- `managed-mcp.json` in the same system directory takes exclusive control:
  a developer cannot use a server from any other place. Any user can read
  the file, so it holds no key.
- `allowedMcpServers` with `allowManagedMcpServersOnly: true` (v2.1.273+)
  is the allow-list form. Entries are `serverUrl`, `serverCommand` or
  `serverName`.
- `managedMcpServers` (v2.1.259+) gives every developer a remote server
  next to their own.
- A developer signs in to a remote server through OAuth, or a
  `headersHelper` supplies the header. Synaplan's `/mcp` publishes the
  metadata for that sign-in (`/.well-known/oauth-protected-resource/mcp`,
  `Controller/McpController.php:165`).

### 2.9 Hooks

- Hook types: `command`, `http`, `mcp_tool`, `prompt`, `agent`.
- An `http` hook posts the event as JSON: `session_id`, `transcript_path`,
  `cwd`, `hook_event_name`, and for a tool event `tool_name`,
  `tool_input`, `tool_use_id`, and after the call `tool_response`.
- `PreToolUse` answers with `permissionDecision` (allow, deny, ask,
  defer). `updatedInput` "replaces a tool's arguments before it runs."
- A failed or non-2xx call is a "non-blocking error" unless the hook sets
  `onFailure: "block"` (v2.1.295+). The default timeout is 600 seconds.
- Hooks in the managed file cannot be removed by a developer.
  `allowManagedHooksOnly` blocks every other hook. `allowedHttpHookUrls`
  limits where an `http` hook may post.
- The managed file can also carry plain permission rules (deny a command,
  deny a path). They are enforced on the machine and need no network.

### 2.10 OpenTelemetry

- `CLAUDE_CODE_ENABLE_TELEMETRY=1` with the `OTEL_*` exporter variables,
  from the managed `env`.
- Metrics: sessions, lines of code, commits, pull requests, cost, tokens,
  edit decisions, active time.
- Content is off by default. `OTEL_LOG_USER_PROMPTS` exports prompt text,
  `OTEL_LOG_TOOL_DETAILS` exports commands and tool input,
  `OTEL_LOG_RAW_API_BODIES` exports "the full Anthropic Messages API
  request and response JSON".

### 2.11 What does not pass through the gateway

- To `api.anthropic.com`: the hostname check before a web fetch, feature
  flags, the fast-mode check, telemetry events.
- Elsewhere: sign-in, update checks and downloads, plugin marketplaces,
  error reports, and every MCP server the developer configured.
- `CLAUDE_CODE_DISABLE_NONESSENTIAL_TRAFFIC=1` turns off telemetry, error
  reports, surveys, updates and the fast-mode check. `DISABLE_TELEMETRY`
  turns off metrics and feature flags. `skipWebFetchPreflight: true`
  turns off the hostname check.
- **Lost behind any gateway:** Remote Control, and cloud sessions "aren't
  part of a gateway deployment."

### 2.12 Local records

Transcripts are plain JSONL under `~/.claude/projects/`, kept 30 days by
default (`cleanupPeriodDays`). The format "changes between versions". A
`SessionEnd` hook can archive one. There is no supported central export
for interactive sessions.

### 2.13 Terms that shape the product

From the legal page (C4):

- "Anthropic does not permit third-party developers to offer Claude.ai
  login into their own applications, or to route requests through Free,
  Pro, Max, or Ultra plan credentials on behalf of their users. Moreover,
  developers may not collect, store, or intermediate Claude.ai credentials
  or session tokens".
- "This does not restrict how customers provision and manage their own API
  keys or third-party inference provider credentials".
- Under "Can customers offer Claude Code in their products?":
  "preinstalling or running Claude Code in your products or services
  (e.g. in hosted sandboxes or other agent infrastructure) requires
  agreeing to our Commercial Terms of Service", with the conditions "The
  Claude Code binary must not be modified." and "Customers may not pay
  for, resell, or intermediate Claude usage on their end users' behalf."

What follows for us is a reading, and a lawyer has not seen it:

- A customer's own installation, with the customer's own provider key,
  for the customer's own staff, is the documented gateway case.
- A person's own provider key on any installation is theirs to manage.
- The hosted service paying Anthropic for outside customers' Claude Code
  use, and the hosted service forwarding a subscription login, are the
  two open cases. Decisions D11 and D12 hold them back.

### 2.14 A proxy that opens TLS

- Claude Code honours `HTTPS_PROXY` and `NO_PROXY`. "Claude Code does not
  support SOCKS proxies."
- "Enterprise TLS-inspection proxies work without additional
  configuration when their root certificate is installed in the OS trust
  store and the runtime can read it."
- Such a proxy shows nothing of the model traffic that the gateway does
  not already receive in plain form. What it adds is the traffic of a
  subscription login that was never pointed at the gateway, which is the
  case §2.13 forbids a product to intermediate.

## 3. Grok Build

Sources G1–G9 in §10. xAI's pages now sit under `docs.grok.com`.

| Topic | Finding |
| ----- | ------- |
| What it is | A terminal coding agent, `grok`. "Now in early beta" since 2026-05-25. Also headless (`grok -p`) and as an agent for editors (`grok agent stdio`) |
| Source | `xai-org/grok-build`, Apache-2.0, Rust. Synced from xAI's own repository; last push 2026-09-29; no outside contributions |
| Model endpoint | `~/.grok/config.toml`, `[model.<id>]` with `base_url`, `api_key`, `env_key`, `api_backend`, `context_window` |
| Wire format | `api_backend` is `chat_completions`, `responses` or `messages`. The live reference states no default. The repository's guide, three months old, says `chat_completions` |
| Model list | `GROK_MODELS_BASE_URL`: "Custom inference base URL; model list from `{base}/models`." |
| Credential order | "`model.api_key` > `model.env_key` > active session token > `XAI_API_KEY`". A saved `grok login` wins over `XAI_API_KEY`, and a key on the model wins over the login |
| Policy files | Lowest to highest: `/etc/grok/managed_config.toml`, `~/.grok/managed_config.toml`, `~/.grok/config.toml`, `~/.grok/requirements.toml`, `/etc/grok/requirements.toml`. "Settings in `requirements.toml` cannot be overridden by lower layers, remote settings, or user config" |
| Claude Code's file | Read in part: "a subset of policies from it (permission rules, MCP server allowlists, a few telemetry/feedback flags, and marketplace restrictions)". The provider pin is not in that subset |
| MCP | Stdio and HTTP. `[mcp_servers.<name>]` with `url`, `headers`, `bearer_token_env_var`; OAuth in the browser. It also reads `.mcp.json` and `~/.claude.json` |
| Hooks | `command` and `http`. `PreToolUse` can deny. Everything else is fail-open unless `failClosed` is set; `PreToolUse` waits five seconds by default. It also reads Claude Code's hooks from `.claude/settings.json` |
| Sandbox | Landlock on Linux, Seatbelt on macOS, off by default |
| Web search | Vercel's guide says its web search tool "requires a separate model configured to use the OpenAI Responses API". Synaplan does not serve that (F8) |
| xAI's own Anthropic endpoint | "The Anthropic SDK compatibility is fully deprecated." A Claude Code user who wants a Grok model needs a gateway that translates. Synaplan's aliases do (§1.1) |

Open, and for CA2:

- **No setting was found that forces all model traffic to one base URL**,
  or that turns off inference through a `grok login`. Whether
  `/etc/grok/requirements.toml` can pin the model list and the default
  model tightly enough is not documented.
- The version on npm (`@xai-official/grok` 1.0.116) and the changelog
  (CLI 2.0.13) disagree.
- Plans and prices were not verified on an xAI page.

## 4. Open-source clients

Sources K1–K8 and O1–O3 in §10. The numbers are from the GitHub, npm,
Marketplace and Open VSX interfaces on 2026-12-22.

### 4.1 The candidates

| Client | Reach | Our APIs | A pin an organisation installs | State |
| ------ | ----- | -------- | ------------------------------ | ----- |
| **Kilo Code** | 28,378 stars. VS Code Marketplace 1.84 M installs, Open VSX 4.97 M, JetBrains 464,000. Fourth app by tokens on OpenRouter | Chat Completions, Anthropic Messages, Responses | Yes. A managed directory, read last. The paths are in the source, not in the docs | MIT. A company. v7.10.0 on 2026-12-18 |
| **OpenCode** | 235,260 stars. npm 4.0 M a week (v1 line) and 1.1 M (v2). VS Code extension 1.43 M | Chat Completions, Anthropic Messages, Responses | Yes, documented, with policies that allow or deny a provider | MIT. v2.6.7 on 2026-12-22 |
| Pi | 128,319 stars. npm 9.95 M a week. Second app by tokens on OpenRouter | Chat Completions, Anthropic Messages | **No.** User and project settings only | MIT. One company. v1.11.0 on 2026-12-21. It "does not ask for approval before every tool call" |
| Goose | 58,045 stars. VS Code extension 8,670 | Chat Completions, Anthropic Messages | **No.** A system file exists and is the lowest layer; the user's file and the environment win | Apache-2.0. Agentic AI Foundation (Linux Foundation). v1.64.0 on 2026-12-17 |
| Cline | 72,295 stars. Marketplace 6.3 M | Chat Completions, Anthropic Messages | Hosted only, and not for its CLI | Apache-2.0. Bought by Replit on 2026-12-16; its sign-in ends 2027-01-15 |
| Qwen Code | 31,527 stars. Marketplace 416,764 | Chat Completions, Anthropic Messages | Not looked up | Apache-2.0. v0.31.0 on 2026-12-22 |
| Roo Code, Continue | — | — | — | Roo's repository is archived. Continue's "is no longer actively maintained and is read-only" |

An npm count includes automated installs. It shows a size, not a number
of people.

### 4.2 Kilo Code

- **Surfaces.** A VS Code extension, a JetBrains plugin, a CLI, and hosted
  services. "Kilo CLI is a fork of OpenCode", and the extension "is built
  on the Kilo CLI". One configuration serves the extension and the CLI.
- **A custom provider.** In the extension: Settings → Providers → Custom
  provider, with the choice "OpenAI Compatible", "OpenAI Responses" or
  "Anthropic Messages", a base URL, an optional key, models and headers.
  The dialog reads the model list from the provider's `/v1/models`.
- **In the file.** `~/.config/kilo/kilo.jsonc`: `provider.<id>.npm` is
  `@ai-sdk/openai-compatible` (Chat Completions, the default) or
  `@ai-sdk/anthropic` (Messages); `options.baseURL`, `options.apiKey`;
  `models.<id>` with `limit.context` and `limit.output`. Without limits,
  and for a model the public catalog does not know, both are 0 and
  compaction is off. So the block has to carry the window.
- **Its own gateway is the default.** On install "you'll be prompted to
  sign in or create a free account". Signed out it "still loads the
  anonymous catalog and can use free Kilo Gateway models".
  `"disabled_providers": ["kilo"]` or a list in `enabled_providers` stops
  that.
- **The pin.** A managed configuration directory with the highest
  priority: `/etc/kilo`, `/Library/Application Support/kilo`,
  `%ProgramData%\kilo`, and on macOS a managed preferences file. The
  loader reads it whenever it exists. The schema has `enabled_providers`,
  `disabled_providers` and `policies`. Kilo's own documentation names the
  layer and not the paths, so CA2 tries it before the plan relies on it.
- **Kilo's hosted controls** (provider block list, "Disable client BYOK")
  are an Enterprise plan at 60 USD a user a month. They are not ours to
  use.
- **MCP.** `mcp.<name>` with `type: "remote"` (Streamable HTTP, then SSE),
  `headers`, and OAuth that starts by itself.
- **Rules before a tool runs.** Permission rules (allow, ask, deny), and
  plugins with `tool.execute.before` and `permission.ask`.
- **Other traffic.** Telemetry is on by default in the CLI
  (`KILO_TELEMETRY_LEVEL=off`). The public model catalog is fetched every
  hour.

### 4.3 OpenCode

- **A custom provider.** `opencode.jsonc`, `providers.<id>` with the
  package `@opencode/ai/providers/openai-compatible` or
  `…/anthropic-compatible`, `settings.baseURL`, `env`, `headers`, and
  `models.<key>` with `limit.context` and `limit.output`. The v2 file
  differs from v1; row 45 recorded the v2 form in November.
- **The pin, documented.** `/etc/opencode`,
  `/Library/Application Support/opencode`, `%ProgramData%\opencode`, a
  macOS managed preferences file, and the Windows registry
  (`HKLM\SOFTWARE\Policies\opencode`). "users and projects cannot
  override the values they set". Settings alone do not stop a user from
  adding a provider; `policies` with `provider.use` do.
- **MCP.** Stdio and Streamable HTTP, headers, OAuth.
- **No sandbox.** "OpenCode does **not** sandbox the agent".
- **Server mode** exists (`opencode serve`), marked experimental. Not
  used by this plan.

### 4.4 Why these two

- **Both can be pinned.** Pi and Goose cannot, so the promise "your
  developers' coding runs through Synaplan" cannot be kept for them.
- **One engine.** Kilo is built on OpenCode. The custom provider, the
  managed directory and the MCP block have the same shape in both, so the
  second client costs a fraction of the first.
- **Two surfaces.** Kilo is the editor (VS Code and JetBrains). OpenCode
  is the terminal.
- **Reach.** OpenCode has the most stars of the open-source terminal
  agents. Among the open-source editor extensions Cline has more installs
  than Kilo, but it was bought by Replit on 2026-12-16 and its sign-in
  ends in January; Roo Code is archived and Continue is read-only.

Pi has larger numbers than Kilo. It keeps working on the two APIs
with the generic block, and row 45's block for it stays valid. It is not
first-class because nothing can pin it and it asks nobody before a tool
runs.

## 5. Visual Studio Code

Sources V1–V8 in §10. Stable was 1.151 on 2026-12-15.

### 5.1 What already runs there

| In VS Code | Installs | Points at Synaplan by |
| ---------- | -------- | --------------------- |
| Claude Code's extension | 32.7 M | The same settings and the same managed file as the CLI (§2.1) |
| Kilo Code's extension | 1.84 M | Its custom provider (§4.2) |
| OpenCode's extension | 1.43 M | Its configuration file (§4.3) |
| VS Code's own chat | every install | A "Custom Endpoint" model (§5.2) |
| Grok Build | no extension found | — |

### 5.2 VS Code's own chat

- **Custom Endpoint**, in Stable since 1.122: Chat: Manage Language Models
  → Add Models → Custom Endpoint. It is stored in
  `chatLanguageModels.json` with `apiType` `chat-completions` (the
  default), `responses` or `messages`, a `url`, a key, and per model
  `toolCalling`, `contextWindow`, `maxInputTokens`, `maxOutputTokens`. A
  provider-level `url` discovers the models.
- **No GitHub account is needed**: "you can use BYOK models, including
  local models, without a Copilot plan and without signing into a GitHub
  account". Inline suggestions still need GitHub.
- "For a model to be available when using agents in chat, it must support
  tool calling."
- MCP servers come from `.mcp.json` or `~/.copilot/mcp-config.json`
  (`type: "http"`, `url`, `headers`, OAuth through the editor).
- **Policies** for an organisation: `ChatAllowedMcpServers`,
  `ChatAllowManagedMcpServersOnly`, `ChatDefaultModel`,
  `AllowedExtensions` and others, through Windows group policy, a macOS
  profile or `/etc/vscode/policy.json`. No policy in the table limits
  which model endpoint a person adds.
- **Coming.** `chat.modelGateways` and the device policy
  `ChatModelGateways` (`baseUrl`, `wireApi`, `authentication`, `headers`,
  `models`) were merged on 2026-12-17 and are not in Stable 1.151. They
  name Chat Completions and Responses, not Messages. That policy would be
  VS Code's own pin.

### 5.3 An extension of our own

- **The interface exists.** `vscode.lm.registerLanguageModelChatProvider`
  has been final since 1.104, and
  `vscode.lm.registerMcpServerDefinitionProvider` registers a remote MCP
  server. Microsoft's samples are 46, 95 and 195 lines. The Hugging Face
  provider extension is about 1,390 lines.
- **The host under it is being removed.** VS Code's built-in agent, the
  "Local harness", is deprecated and "will be removed by February 2027".
  The default is the Copilot harness, a separate process.
- A member of the VS Code team wrote on 2026-12-15 that supporting
  extension-contributed model providers is "unlikely ... long term with
  the switch to the agent host", and that the direction is "proxies which
  customers implement that we then point the agent host to". On
  2026-12-17: "We are no longer investing any engineering support into
  the local harness".
- **Other editors.** Cursor does not support the language model
  interfaces of VS Code, per a forum reply. For Windsurf, VSCodium, Kiro
  and Antigravity nothing was found.

So an extension that contributes Synaplan's models would be built on the
part VS Code is taking away, and VS Code's own answer for the case is a
gateway it is pointed at. Synaplan is that gateway already.

## 6. Looked at and not chosen

| Client or framework | Why it is not one of the four |
| ------------------- | ----------------------------- |
| **Codex CLI** (OpenAI, Apache-2.0) | Its config reference lists `responses` as the only `wire_api`. It cannot use Synaplan until F8 is closed |
| **Gemini CLI** (Google, Apache-2.0) | Gemini's own format only. Its README limits it to enterprise Code Assist |
| **Aider** (Apache-2.0) | Last release in February 2026. No MCP option in its reference |
| **OpenHands** (MIT core) | A platform with its own sandboxes, PostgreSQL, Redis and Keycloak in the enterprise edition, which is commercial. It can use Synaplan as its model and as an MCP server through configuration alone. It is not embedded: §7 |
| **Pi**, **Goose**, **Cline**, **Qwen Code**, **Roo Code**, **Continue** | Compared with Kilo Code and OpenCode in §4.1 |
| **An extension of our own for VS Code** | §5.3 |

## 7. Running an agent ourselves

Not in this plan. Recorded so the question does not have to be researched
again.

- **Where it would run.** On the developer's computer through Synaplan
  Desktop: the code and the git credentials are there and no sandbox is
  needed, but Desktop's rule today is "no shell and no network"
  ([`docs/DESKTOP.md`](../../../docs/DESKTOP.md), "The one rule that makes
  RCE structurally impossible"). On the server: one container per task
  with repository credentials and network access, which the compute
  sidecar is not ("It is **not** a general coding agent",
  [`docs/COMPUTE.md`](../../../docs/COMPUTE.md)).
- **One protocol instead of one framework.** The Agent Client Protocol
  (agentclientprotocol.com, governed by Zed and JetBrains, Apache-2.0,
  stable version 1) is spoken by about 60 agents, among them Grok Build,
  OpenCode, Goose, Qwen Code, Cline and OpenHands, with adapters for
  Claude Code, Codex and Pi. A client of that protocol drives any of
  them. Remote transport is "a work in progress".
- **Server modes that exist:** `opencode serve` (HTTP, marked
  experimental), `goose serve` (the protocol over HTTP and WebSocket),
  `qwen serve`, the OpenHands agent server, `codex app-server`.
- **The Claude Agent SDK** starts the `claude` program per session
  (about 1 GiB of memory each), falls under Anthropic's Commercial Terms,
  takes an API key only, and may not be branded "Claude Code".

## 8. Other gateways

- LiteLLM, Portkey, Kong, Cloudflare and Vercel each publish a guide for
  Claude Code. Vercel also has one for Grok Build.
- LiteLLM and Portkey document forwarding a Max-plan login (§2.6).
  Portkey notes that such requests show a cost of zero while requests and
  tokens are still recorded.
- Anthropic ships its own gateway inside the `claude` program
  (`claude gateway`): OIDC sign-in, PostgreSQL, usage metrics with the
  user's identity. It "doesn't log or store prompt or completion
  content".
- No cross-vendor standard for such a gateway was found. Anthropic's
  compatibility page (§2.3) is the contract for Claude Code.

A log of requests is what all of them offer. What they do not have is in
the plan's §2.1.

## 9. What row 45 says that has changed

Row 45 was checked against the editors' docs on 2026-11-09. Its
`01_findings.md` §4 asks for a new check before CB3.

| Row 45 says | Today |
| ----------- | ----- |
| Five variables, among them `ANTHROPIC_SMALL_FAST_MODEL` | The model page gives `ANTHROPIC_DEFAULT_HAIKU_MODEL` for the small model and background work, and marks the old name as deprecated (read from a summary of the page; confirm in CA2). There is also `CLAUDE_CODE_SUBAGENT_MODEL` |
| "Claude Code does not read `context_window`" and packs any other id as a Claude model (D7) | Still true for `/v1/models`. But `CLAUDE_CODE_MAX_CONTEXT_TOKENS` declares the window, and an unknown id is assumed to have 1M tokens since v2.1.323, where it was 200K before. D7's sentence for the Claude Code block changes |
| `GET /v1/models` gains `context_window` (D5) | Also add `display_name`, which Claude Code's discovery reads (F5) |
| OpenCode's packages and file | The repository moved to `anomalyco/opencode`; the v2 docs differ from v1. Check again |
| Pi's file | The repository moved to `earendil-works/pi`. `api` values are unchanged |
| Known clients: Claude Code, Pi, OpenCode, Synaplan Desktop (D8) | The four of this plan (its D2) |

## 10. Sources

Claude Code, all under `https://code.claude.com/docs/en/`:

| # | Page |
| - | ---- |
| C1 | `llm-gateway` |
| C2 | `llm-gateway-connect`, `llm-gateway-rollout` |
| C3 | `llm-gateway-protocol` |
| C4 | `legal-and-compliance` |
| C5 | `managed-settings`, `server-managed-settings`, `settings-reference` |
| C6 | `managed-mcp` |
| C7 | `hooks` |
| C8 | `monitoring-usage` |
| C9 | `network-config`, `data-usage` |
| C10 | `model-config` |
| C11 | `authentication`, `sessions`, `feature-availability` |
| C12 | `agent-sdk/hosting`, `agent-sdk/secure-deployment` |

Grok Build:

| # | Page |
| - | ---- |
| G1 | `https://grok.com/news/grok-build-cli` |
| G2 | `https://docs.grok.com/build/overview.md` |
| G3 | `https://docs.grok.com/build/settings/reference.md` |
| G4 | `https://docs.grok.com/build/enterprise.md` |
| G5 | `https://docs.grok.com/build/features/mcp-servers.md` |
| G6 | `https://docs.grok.com/build/features/hooks.md` |
| G7 | `https://github.com/xai-org/grok-build` and its user guide |
| G8 | `https://vercel.com/docs/ai-gateway/coding-agents/grok-build` |
| G9 | `https://docs.grok.com/developers/rest-api-reference/inference/legacy.md` |

Kilo Code and OpenCode:

| # | Page |
| - | ---- |
| K1 | `https://github.com/Kilo-Org/kilocode` (README, `LICENSE`, `packages/opencode/src/config/managed.ts`) |
| K2 | `https://kilo.ai/docs/ai-providers/openai-compatible` |
| K3 | `https://kilo.ai/docs/code-with-ai/agents/custom-models`, `/agents/model-selection` |
| K4 | `https://kilo.ai/docs/getting-started/settings`, `/setup-authentication` |
| K5 | `https://kilo.ai/docs/collaborate/enterprise/model-access-controls`, `/teams/about-plans` |
| K6 | `https://kilo.ai/docs/automate/mcp/using-in-kilo-code`, `/extending/plugins` |
| K7 | `https://kilo.ai/docs/getting-started/settings/product-telemetry` |
| K8 | `https://blog.kilo.ai/p/thank-you-roo` |
| O1 | `https://opencode.ai/docs/config/`, `https://opencode.ai/docs/policies/` |
| O2 | `https://opencode.ai/docs/providers/`, `https://opencode.ai/docs/mcp-servers/` |
| O3 | `https://github.com/anomalyco/opencode/blob/dev/SECURITY.md` |

Visual Studio Code:

| # | Page |
| - | ---- |
| V1 | `https://code.visualstudio.com/docs/agent-customization/model-providers` |
| V2 | `https://code.visualstudio.com/docs/agents/run/agent-harnesses` |
| V3 | `https://github.com/microsoft/vscode/issues/353176`, `/issues/340335` |
| V4 | `https://github.com/microsoft/vscode/pull/353860`, `/pull/353868` |
| V5 | `https://code.visualstudio.com/docs/enterprise/policies` |
| V6 | `https://code.visualstudio.com/docs/agents/reference/mcp-configuration` |
| V7 | `https://code.visualstudio.com/api/extension-guides/ai/language-model-chat-provider`, `/ai/mcp` |
| V8 | `https://github.com/microsoft/vscode-extension-samples`, `https://github.com/huggingface/huggingface-vscode-chat` |

Others:

| Topic | Page |
| ----- | ---- |
| The other open-source clients | `https://github.com/earendil-works/pi`, `https://goose-docs.ai/docs/guides/config-files`, `https://docs.cline.bot/joining-replit`, `https://openrouter.ai/apps` |
| Agent Client Protocol | `https://agentclientprotocol.com/get-started/introduction`, `/overview/agents`, `/community/governance` |
| Codex CLI | `https://learn.chatgpt.com/docs/config-file/config-reference.md` |
| Gemini CLI | `https://github.com/google-gemini/gemini-cli` |
| OpenHands | `https://docs.openhands.dev/`, `https://openhands.dev/pricing` |
| LiteLLM | `https://docs.litellm.ai/docs/tutorials/claude_code_max_subscription` |
| Portkey | `https://portkey.ai/docs/integrations/libraries/claude-code-anthropic` |
| Kong, Cloudflare | `https://developer.konghq.com/ai-gateway/use-claude-code-with-ai-gateway-anthropic/`, `https://developers.cloudflare.com/ai-gateway/integrations/coding-agents/claude-code/` |

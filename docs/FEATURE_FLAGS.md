> **[Main README](../README.md)** · **[Documentation Index](README.md)** · **Track 1: Getting Started & Deployment (4/9)**  
> **← Previous:** [1.3 Configuration & AI Providers](CONFIGURATION.md) · **Next:** [1.5 Runtime & Outbound Options →](RUNTIME_OPTIONS.md)

# Feature Flags & Module Gates

> **In this guide:** How every platform feature flag resolves (`FEATURE_*` environment pin → per-user row → group policy → global `BCONFIG` row → code fallback), where each flag lives in the Admin UI, and how to close the API of unconfigured optional modules (`FEATURE_MODULES_GATE_<ID>`).

Every feature that shipped in the September 2026 waves is behind a flag in
`BCONFIG` (owner `0`). All of them are **on by default**: a fresh install seeds
them on, and the migration `Version20260911090000` turns the existing global
rows on for installs that were created earlier. This page lists the flags,
where to switch them, and how an automated deployment pins one off.

> **Upgrading an existing install:** the migration sets every listed flag
> whose global row reads as off (`0`, `false`, `off`, `no`, empty) to on. It
> cannot tell a value the seeder wrote from one an administrator chose, so a
> feature you switched off before this release comes back on. If it must stay
> off, pin it with `FEATURE_<GROUP>_<SETTING>=false` **before** deploying (the
> environment wins over the database, so the flipped row has no effect) or
> switch it off again afterwards under **Admin → System configuration →
> Features**. Per-user and group rows, module gates and the
> `TOOLS.REGISTRY_ENABLED` kill switch are not touched.

## Three ways to switch a flag

| Where | Who | Notes |
| ----- | --- | ----- |
| **Admin → System configuration → Features** (`/admin/config?tab=features`) | administrator, in the browser | Takes effect immediately; the page reloads the runtime config so menus and pages appear or disappear without a restart. |
| Environment variable `FEATURE_<GROUP>_<SETTING>` | Helm chart, compose stack, CI image | `false` pins the feature **off**, `true` pins it **on**, unset or empty lets the database decide. The admin toggle then shows as locked and names the variable. |
| SQL on `BCONFIG` | automation that already talks to the database | `INSERT … ON DUPLICATE KEY UPDATE BVALUE = '0'` on the `BOWNERID = 0` row. |

Precedence is **environment → per-user row → group policy → global row → code
fallback**, the same order `REGISTRATION_ENABLED` and `GUEST_CHAT_ENABLED`
use. An unrecognised environment value (anything that is not a boolean
spelling such as `true`, `false`, `1`, `0`, `on`, `off`, `yes`, `no`) is
ignored rather than guessed.

The variable name is derived from the `BCONFIG` key: `IAM.SHARING_ENABLED`
becomes `FEATURE_IAM_SHARING_ENABLED`, `MODULES.GATE_WHATSAPP` becomes
`FEATURE_MODULES_GATE_WHATSAPP`. The same name is the field key in the admin UI.

Example for a Kubernetes values file that ships an instance without the
Synaplan Desktop and without group policies:

```yaml
env:
  FEATURE_DESKTOP_AGENT_ENABLED: "false"
  FEATURE_IAM_GROUP_POLICIES_ENABLED: "false"
```

The self-hosted stack (`deploy/compose.yaml`) forwards every fixed
`FEATURE_*` variable from `selfhost.env` to the backend and worker with an
empty default, exactly like `REGISTRATION_ENABLED`. Module gates
(`FEATURE_MODULES_GATE_<ID>`) are one variable per module and are added in a
compose override when a deployment needs one
([the recipe](CONFIGURATION_SELFHOST.md#a-variable-the-stack-does-not-read)). The local dev stack loads
`backend/.env` as an `env_file`, so any `FEATURE_*` line there applies
directly.

## Features switched on in the last waves

Everything below merged to `main` between 2026-09-03 and 2026-09-11 and is
now on by default — except user search in the share picker, which is
deliberately off by default ([#2060](https://github.com/metadist/synaplan/issues/2060)).
"What users see" is what disappears when the flag is off.

| Wave | Feature | What users see | `BCONFIG` key | Environment variable | Default | Shipped in |
| ---- | ------- | -------------- | ------------- | -------------------- | ------- | ---------- |
| 1 | Users & groups | **Admin → Users** (users, groups, audit); **Account → My groups**; group API | `IAM.GROUPS_ENABLED` | `FEATURE_IAM_GROUPS_ENABLED` | on | [#1708](https://github.com/metadist/synaplan/pull/1708), [#1742](https://github.com/metadist/synaplan/pull/1742) |
| 1–2 | Sharing | **Share** on folders, chats, agents, saved tasks and widgets; "Shared with me" filters and pills | `IAM.SHARING_ENABLED` | `FEATURE_IAM_SHARING_ENABLED` | on | [#1713](https://github.com/metadist/synaplan/pull/1713), [#1714](https://github.com/metadist/synaplan/pull/1714), [#1717](https://github.com/metadist/synaplan/pull/1717) |
| – | User search in share picker | Finding user accounts by name or email in the share dialog; when off, only groups (and Everyone, per policy) can be picked | `IAM.USER_SEARCH_ENABLED` | `FEATURE_IAM_USER_SEARCH_ENABLED` | **off** ([#2060](https://github.com/metadist/synaplan/issues/2060)) |
| 2 | Directory groups | Groups filled from the company login (OIDC groups claim); Users → Audit | `IAM.DIRECTORY_SYNC_ENABLED` | `FEATURE_IAM_DIRECTORY_SYNC_ENABLED` | on | [#1718](https://github.com/metadist/synaplan/pull/1718) |
| 2 | Group policies | **Users → Policies**: default and allowed models, feature switches and rate-limit tier per group; locked defaults | `IAM.GROUP_POLICIES_ENABLED` | `FEATURE_IAM_GROUP_POLICIES_ENABLED` | on | [#1719](https://github.com/metadist/synaplan/pull/1719), [#1722](https://github.com/metadist/synaplan/pull/1722) |
| 2–3 | Agents | The agent builder (instructions, knowledge folders, tools, publish as widget), `/api/v1/agents`, shared knowledge folders | `AGENTS.ENABLED` | `FEATURE_AGENTS_ENABLED` | on | [#1738](https://github.com/metadist/synaplan/pull/1738), [#1763](https://github.com/metadist/synaplan/pull/1763), [#1769](https://github.com/metadist/synaplan/pull/1769) |
| 3 | Agents in routing | The message sorter may answer with an agent marked "reachable from chat" | `AGENTS.ROUTABLE_ENABLED` | `FEATURE_AGENTS_ROUTABLE_ENABLED` | on | [#1769](https://github.com/metadist/synaplan/pull/1769) |
| 3 | Export / import bundles | Move agents, instructions and saved tasks between installs (`/api/v1/bundles`) | `BUNDLE.ENABLED` | `FEATURE_BUNDLE_ENABLED` | on | [#1769](https://github.com/metadist/synaplan/pull/1769) |
| 3 | AI plugs: extraction, web search, rerank, model import, plugin adapters | **Admin → AI infrastructure** (Document reading, Knowledge search → Reranking) and **Admin → System configuration → Web search**; Docling and SearXNG providers | – (provider configuration; optional module gates below) | – | on | [#1750](https://github.com/metadist/synaplan/pull/1750), [#1756](https://github.com/metadist/synaplan/pull/1756), [#1758](https://github.com/metadist/synaplan/pull/1758), [#1760](https://github.com/metadist/synaplan/pull/1760), [#1761](https://github.com/metadist/synaplan/pull/1761), [#1762](https://github.com/metadist/synaplan/pull/1762) |
| 3 | Watched pages (URL watch) | **Saved Tasks → Watched pages**: one saved copy per address, scheduled compare and diff mail; "get this URL" in chat | `MULTITASK.URL_FETCH_ENABLED` | `FEATURE_MULTITASK_URL_FETCH_ENABLED` | on | [#1754](https://github.com/metadist/synaplan/pull/1754), [#1813](https://github.com/metadist/synaplan/pull/1813) |
| 3 | Linked platforms | Nextcloud / ownCloud / OpenCloud users link their existing Synaplan account; **Admin → Users → Platform instances**, **Account → Linked platforms** | `PLATFORM_LINKS.ENABLED` | `FEATURE_PLATFORM_LINKS_ENABLED` | on | [#1745](https://github.com/metadist/synaplan/pull/1745) |
| 4 | Tool registry | One registry of callables (MCP, custom HTTP, built-in) for the AI and Saved Tasks | `TOOLS.REGISTRY_ENABLED` | `FEATURE_TOOLS_REGISTRY_ENABLED` | on (kill switch) | [#1774](https://github.com/metadist/synaplan/pull/1774) |
| 4 | Approvals | Ask before a tool that changes or deletes something runs; unattended Saved Tasks pause under **Approvals** | `TOOLS.APPROVALS_ENABLED` | `FEATURE_TOOLS_APPROVALS_ENABLED` | on | [#1774](https://github.com/metadist/synaplan/pull/1774) |
| 4 | Custom tools | Users declare their own HTTP / OpenAPI tools under **Connections** | `TOOLS.CUSTOM_HTTP_ENABLED` | `FEATURE_TOOLS_CUSTOM_HTTP_ENABLED` | on | [#1774](https://github.com/metadist/synaplan/pull/1774) |
| 5 | Saved Tasks Steps editor & webhook trigger | **Steps** on a saved task (tool step, condition, outbound webhook, ask-before-run); webhook trigger | `WORKFLOWS.BUILDER_ENABLED` | `FEATURE_WORKFLOWS_BUILDER_ENABLED` | on | [#1821](https://github.com/metadist/synaplan/pull/1821) |
| 5 | Synaplan Desktop | **Channels → Synaplan Desktop**: pairing codes and connected computers. There is no installer yet; the app is built from [synaplan-desktop](https://github.com/metadist/synaplan-desktop). When off, that page is hidden, pairing stops, a paired computer cannot chat, and waiting tasks are not picked up. | `DESKTOP_AGENT.ENABLED` | `FEATURE_DESKTOP_AGENT_ENABLED` | on | [#1669](https://github.com/metadist/synaplan/pull/1669), [#1808](https://github.com/metadist/synaplan/pull/1808) |
| – | Office document tools | The AI builds and revises Word, Excel and PowerPoint files step by step. Changing the text of an uploaded `.docx` or `.pptx` makes a copy that keeps its formatting, pictures, headers and footers; a change that is not about text (a new table, a picture, a slide) builds the copy anew, and a note under the answer says so | `DOCUMENT_TOOLS.ENABLED` | `FEATURE_DOCUMENT_TOOLS_ENABLED` | on | [#1685](https://github.com/metadist/synaplan/pull/1685) |
| – | AI help in search | **Ctrl/Cmd+K**: for a question in plain words, the tools model picks the best result from the list and says why in one sentence (Best action card). It never changes anything by itself. Off = keyword and meaning search only, no "Ask the AI" row. Also absent while no tools model is configured. | `SEARCH.AI_ENABLED` | `FEATURE_SEARCH_AI_ENABLED` | on | Smart Search S5 |
| 5 | Secure compute (file work) | Chat card for short Python or Node file work. `/v1` gateways offer `code_execution` only with the `compute:run` API-key grant. Agents stay opted out until `code_run` is listed. Needs `COMPUTE_URL` + `COMPUTE_TOKEN` **and** this flag. Off = absent, no teaser. Local compose starts the sidecar and pins this on. | `COMPUTE.ENABLED` | `FEATURE_COMPUTE_ENABLED` | **on** (local compose / seed when sidecar env is set) | Wave 5 A3/B1, B2 |
| 5 | File-work workspace | **Files → Workspace** and **Open workspace** on a finished run. One folder per user between runs. Off = B1/B2 ephemeral behaviour, no tab, no chip. Needs file work itself. | `COMPUTE.WORKSPACES_ENABLED` | `FEATURE_COMPUTE_WORKSPACES_ENABLED` | **on** (same rule as ENABLED) | Wave 5 B3 |
| 5 | File-work websites | A run may fetch from a short, pinned list of public websites. Off = every run stays offline. Private addresses are always refused. Can only be switched on when the sidecar reports `features.egress: true`, which it does when `COMPUTE_EGRESS_ENABLED` is on. A default sidecar leaves that off. | `COMPUTE.EGRESS_ENABLED` | `FEATURE_COMPUTE_EGRESS_ENABLED` | **off** | Wave 5 B3 |
| Intermezzo | Optional module gates | While a module with its own API routes is not configured (Collabora, WhatsApp, Telegram, Stripe, mobile IAP, compute, federation, live voice, Free API, capacity, projects, research, cloud files, openDesk transcription), those routes answer 404 `feature_not_configured` instead of failing when used. A configured module is never gated. Which cards the interface shows follows `configured` alone, not the gate. Modules without routes of their own (Tika, Docling, SearXNG, Piper TTS, office conversion, local AI, Google AI, Higgsfield, TheHive, C2PA signer, chat artifacts) have no switch on the Features tab. | `MODULES.GATE_<ID>` | `FEATURE_MODULES_GATE_<ID>` | **On for new installs** for ids in `ModuleGateSeeder` (`DEFAULT_ON`); others **off**. Existing rows are never overwritten. | [#1815](https://github.com/metadist/synaplan/pull/1815), [#1816](https://github.com/metadist/synaplan/pull/1816), [#1817](https://github.com/metadist/synaplan/pull/1817) |
| – | Mails as files | `.eml` and `.msg` files can be uploaded to Files, a project or a chat, and the mail and its attachments are read. Off = both endings are refused like any unknown file type. No switch on the Features tab. | `FILES.MAIL_ENABLED` | `FEATURE_FILES_MAIL_ENABLED` | **on** | [#3776](https://github.com/metadist/synaplan/pull/3776) |

Two related switches keep their previous defaults on purpose:

- `DOCUMENT_TOOLS.ALLOW_UPLOAD_EDIT` stays **off** — editing files a user
  uploaded is a separate, opt-in decision (Features → Office documents only
  switches the tools themselves). The chat makes a changed copy of an
  uploaded file also while it is off; the upload itself is never overwritten.
- `SAVEDTASKS.ENABLED` was already on; it is listed under **Routing** and is
  unchanged.

## Switches that start off

| Feature | What it shows | `BCONFIG` key | Environment variable | Default |
| ------- | ------------- | ------------- | -------------------- | ------- |
| Sales partners | The pages that show the partner registry: who brought which account, and under which distributor ([Sales partners](PARTNERS.md)). The registry itself is written either way, so switching it on later loses no history | `IAM.PARTNERS_ENABLED` | `FEATURE_IAM_PARTNERS_ENABLED` | off |
| Coding clients | `POST /v1/messages` for coding clients such as Claude Code, and the setup steps on the Coding clients page. Six more switches of the same group and its other settings are in [CONFIGURATION.md](CONFIGURATION.md#messages-gateway-messages_gateway) | `MESSAGES_GATEWAY.ENABLED` | `FEATURE_MESSAGES_GATEWAY_ENABLED` | off |
| AI in the office editor | The AI sidebar of Collabora works with the person's own Synaplan models, without any setup ([Configuration](CONFIGURATION.md#ai-in-the-editor)). Collabora has to allow AI too | `DOCUMENT_TOOLS.EDITOR_ASSISTANT_ENABLED` | `FEATURE_DOCUMENT_TOOLS_EDITOR_ASSISTANT_ENABLED` | off |

`deploy/compose.yaml` forwards the coding-client variables (all seven
switches and the eleven `CONFIG_MESSAGES_GATEWAY_*` values), so a line in
`deploy/.env` sets one. It does not forward the partner switch and the one
for the office editor: the single-machine stack carries no partner settings
and opens no editor. Set those in the Helm values or in `backend/.env`.

## Where each flag lives in the admin UI

| Features tab section | Flags |
| -------------------- | ----- |
| Users & sharing | `FEATURE_IAM_GROUPS_ENABLED`, `FEATURE_IAM_SHARING_ENABLED`, `FEATURE_IAM_USER_SEARCH_ENABLED`, `FEATURE_IAM_GROUP_POLICIES_ENABLED`, `FEATURE_IAM_DIRECTORY_SYNC_ENABLED`, `FEATURE_IAM_PARTNERS_ENABLED` |
| Agents | `FEATURE_AGENTS_ENABLED`, `FEATURE_AGENTS_ROUTABLE_ENABLED`, `FEATURE_BUNDLE_ENABLED` |
| Saved tasks & watched pages | `FEATURE_WORKFLOWS_BUILDER_ENABLED`, `FEATURE_MULTITASK_URL_FETCH_ENABLED` |
| Tools & approvals | `FEATURE_TOOLS_REGISTRY_ENABLED`, `FEATURE_TOOLS_APPROVALS_ENABLED`, `FEATURE_TOOLS_CUSTOM_HTTP_ENABLED`, `FEATURE_TOOLS_HUB_ENABLED` |
| Office documents | `FEATURE_DOCUMENT_TOOLS_ENABLED`, `FEATURE_DOCUMENT_TOOLS_EDITOR_ASSISTANT_ENABLED` |
| Search | `FEATURE_SEARCH_AI_ENABLED` |
| Desktop & partner platforms | `FEATURE_DESKTOP_AGENT_ENABLED`, `FEATURE_PLATFORM_LINKS_ENABLED` |
| Processing → File work | `FEATURE_COMPUTE_ENABLED`, `FEATURE_COMPUTE_WORKSPACES_ENABLED`, `FEATURE_COMPUTE_EGRESS_ENABLED` |
| Optional modules | `FEATURE_MODULES_GATE_<ID>` for every declared module that owns API routes |

The non-boolean companions (directory claim path, group display names,
everyone-shares policy, tool policies per class, approval expiry) stay on the
**Access → Sharing** and **Routing → Tool policies** tabs.

`IAM.EVERYONE_SHARES` is one of those companions, not a boolean flag. It is
`any_owner`, `admins_only`, or `disabled`. `disabled` is what a public
instance runs: anyone can sign up, so "everyone" would be every registered
account. With `disabled`, new shares to all accounts are refused, and shares
people created earlier grant nothing until an operator picks another value;
they are kept, listed to the owner as not in effect, and come back when the
value changes. A missing row fails closed while sign-up is open. Invite-only
and SSO-only installs keep `any_owner` unless an operator changes it (a fresh
install reads `REGISTRATION_ENABLED` at first start; turning sign-up off later
does not move this setting). System agents and plugin-pack agents
are the platform's own shares and stay shared with every account on every
value; a share a person created does not.

## Research

Research is **on**. `RESEARCH.ENABLED` is seeded as `1` on a new install,
and migration `Version20261028110000` turned it on for existing installs
once. An administrator can turn it off again on AI infrastructure → Research;
a later upgrade does not change that choice. `RESEARCH_ENABLED=1` pins it on and
`RESEARCH_ENABLED=0` pins it off; an empty variable follows the database row.
This is a module switch, not one of the flags the September waves turned on.
The **Automatic research** switch under it (`RESEARCH.AUTO_ENABLED`, same tab)
is a different thing: it decides whether the chat starts a research on its own,
not whether research exists. It has no environment pin and needs Research on.

See `docs/RESEARCH.md`.

## Hub

The hub is **on** (`TOOLS.HUB_ENABLED`, `FEATURE_TOOLS_HUB_ENABLED`). A new
install seeds the row as `1`; an existing install has no row and reads the code
fallback, which is on too, so no migration is involved. It is a kill switch:
off hides **Apps → Hub** and the hub choice on the API key form,
`/api/v1/hub/*` answers 404, and the MCP server lists no hub tools. Turning it
on shares nothing by itself: each person still chooses what their apps may
use, and every key needs a `hub:read` or `hub:write` scope. A group policy can
switch it off for a group. See [HUB.md](HUB.md).

## For developers

- `App\Service\Feature\FeatureFlagEnv` derives the variable name
  (`FeatureFlagEnv::envVarFor($group, $setting)`) and reads the pin. Every
  `*Config` resolver (`IamConfig`, `AgentConfig`, `ToolsConfig`,
  `WorkflowsConfig`, `PlatformLinksConfig`, `DesktopAgentConfig`,
  `DocumentToolsConfig`, `BundleConfig`, `MultitaskRoutingConfig`,
  `SavedTaskConfig`, `ModuleGateConfig`, `MailFilesConfig`) checks it before
  the BCONFIG layers.
- The admin schema (`App\Service\Admin\SystemConfig\Tab\FeaturesTab`) keys
  every Features-tab field by that same variable name;
  `SystemConfigServiceTest::testFeatureTabKeysAreTheirOwnEnvironmentVariable`
  asserts the two never drift.
- Seeders under `backend/src/Seed/` insert the global row as `'1'` when it is
  missing and never overwrite an operator's value. A new flag therefore needs
  three things: a seeder row, a `FEATURE_*` field on the Features tab, and —
  when existing installs must pick up the new default — a raw, idempotent
  `UPDATE` migration like `Version20260911090000`.
- The code fallback when **no row exists at all** stays `false` for most
  flags, so unit tests and the routing characterization snapshots run with
  the features off unless they opt in.
- Agents, routable agents, bundle export, the workflow builder, Saved
  Tasks, the MCP client, multitask routing and async media all resolve the
  per-user row first. Writing the global switch from System configuration
  therefore also deletes the acting administrator's own row for that flag.

See also [CONFIGURATION.md](CONFIGURATION.md), [ADMIN.md](ADMIN.md),
[DESKTOP.md](DESKTOP.md) and [COMPUTE.md](COMPUTE.md).

---

> **[Main README](../README.md)** · **[Documentation Index](README.md)** · **Track 1: Getting Started & Deployment (4/9)**  
> **← Previous:** [1.3 Configuration & AI Providers](CONFIGURATION.md) · **Next:** [1.5 Runtime & Outbound Options →](RUNTIME_OPTIONS.md)

# Synaplan roadmap

**Updated** 2026-12-17 · **Owner** product owner · one page, edited in place.
The long version (order-of-work tables, every archived track with its
evidence, the decision log up to 2026-12-08) is frozen in
[`2026-archive/20261208_roadmap/`](./2026-archive/20261208_roadmap/20261208_roadmap.md).

## Synaplan at a glance

Synaplan is an open-source AI workspace you run on your own server. People
chat with the models the administrator allows, cloud or local, over their
own files; build agents that run on a schedule or when mail arrives; and
connect the tools they already use: Nextcloud, OpenCloud, Notion, Outlook,
MCP servers, Telegram, WhatsApp, Jitsi and OpenTalk. It installs from one
compose file, on Kubernetes, Coolify, Umbrel or the AWS Marketplace
([`docs/INSTALLATION.md`](../../docs/INSTALLATION.md)).

## Timeline

```mermaid
timeline
    title Synaplan, shipped and coming
    section Shipped
        Sep 2026 : Code runs in an isolated sandbox
                 : Meeting notes for Jitsi
        Oct 2026 : Ctrl+K search over everything
                 : Live voice conversations
                 : Research with cited sources
                 : Notion and cloud folders in chat
        Nov 2026 : AI Act labels on AI content
                 : Agents from a template gallery
                 : Approve or block each MCP tool
                 : OpenTalk subtitles
        Dec 2026 : Connection hub for API and MCP clients
                 : MCP calls that correct themselves
                 : Projects collect their files, off by default
                 : OpenRouter and TensorX models
                 : EDU, CORE and PRO seats
    section Coming
        Now : The chat loop, then projects on
            : Views from MCP servers in chat
            : Cloud files, the Nextcloud release
        Next : Work on files like an IDE assistant
             : Simpler agent creation
             : Meeting notes in Nextcloud Talk
        Later : SAML, SCIM and two-factor
              : Audit export to a SIEM
              : Teams and Slack
              : AgentMemory
```

## Recently shipped

- **On `main` since 6.3.0:** projects are on
  ([#3778](https://github.com/metadist/synaplan/pull/3778)) and the chat
  loop runs for everyone by default; an install that sets `LOOP_ENABLED`
  keeps its audience ([#3807](https://github.com/metadist/synaplan/pull/3807)).
  A web search reads its hits and its sources become links
  ([#3808](https://github.com/metadist/synaplan/pull/3808)): a Claude model
  with real tools cites through Anthropic's own citations
  ([#3811](https://github.com/metadist/synaplan/pull/3811)), every other
  model cites numbered sources
  ([#3826](https://github.com/metadist/synaplan/pull/3826)); a pasted PDF or
  Office link is read as its text ([#3832](https://github.com/metadist/synaplan/pull/3832)).
  Dictation goes through the server first and never sends by itself
  ([#3827](https://github.com/metadist/synaplan/pull/3827)). Content
  reports get a review flow that also closes shares
  ([#3783](https://github.com/metadist/synaplan/pull/3783)), a plan reaches
  frontier models by provider instead of by price
  ([#3795](https://github.com/metadist/synaplan/pull/3795)), a provider can
  carry a fee on the cost of its calls
  ([#3828](https://github.com/metadist/synaplan/pull/3828)), and the
  Hetzner Inference API is a provider hosted in Germany and Finland
  ([#3813](https://github.com/metadist/synaplan/pull/3813)). Also: the
  document tools open only the person's own files, indexing leaves no
  short time limit behind, and Symfony 8.2.2. A review sweep fixed the
  small faults of these changes before the deploy
  ([#3833](https://github.com/metadist/synaplan/pull/3833)). After it:
  with `BILLING.SEAT_MODEL_RULES` on (off by default), an account the
  seat rule limits sees the models of a higher plan locked in the
  picker, with the plan that opens them
  ([#3834](https://github.com/metadist/synaplan/pull/3834)), a replayed
  answer tells the model which tools it used
  ([#3831](https://github.com/metadist/synaplan/pull/3831)), and the model
  chip shows the reasoning level as a brain that fills up instead of a
  word people read as the price
  ([#3845](https://github.com/metadist/synaplan/pull/3845)). A lone
  knowledge query is answered by the chat with its memories
  ([#3839](https://github.com/metadist/synaplan/pull/3839)), and the
  planner learns which folders a linked cloud lets it read
  ([#3846](https://github.com/metadist/synaplan/pull/3846)).
  `feat(moderation)` landed after 6.3.0, so the next release is 6.4.0.
- **[6.3.0](https://github.com/metadist/synaplan/releases/tag/v6.3.0), 2026-12-16:**
  EDU, CORE and PRO seats with a usage budget
  that a person reloads by hand, Pro kept as Legacy Pro, and model
  classes per seat behind `BILLING.SEAT_MODEL_RULES` (off by default).
  The chat loop runs with every model, with files, documents, mail,
  calendars, media and code, in incognito chats and for guests, and only
  the monthly budget ends a run (`LOOP.ENABLED` still 0). OpenRouter and
  TensorX are providers, OpenRouter calls are billed at what OpenRouter
  charged, and a catalog model is found by its key column
  (`BMODELS.BCATALOGKEY`) on every install. The public API checks keys,
  models, budgets and request values (row 54, PA1–PA6). The catalog hands
  back the model rows an old migration had frozen, so the seeder updates
  them again. Approval texts follow the account language. A live voice
  call no longer points to a memories page it cannot open. The chat model
  runs the whole turn, research reads and checks with the topic model,
  and the sorter and planner calls are cached. A person who pays first is
  signed in after the payment, the plan cards say what each plan
  includes, and partner referrals reach Dub when `DUB_API_KEY` is set.
- **[6.2.0](https://github.com/metadist/synaplan/releases/tag/v6.2.0), 2026-12-09:**
  projects get a Files tab where files sort themselves into groups, and
  their chats keep to the project; the switch can turn projects on for
  administrators only (off by default). A chat
  run can be read and stopped by its id and shows a run card with plan,
  steps and Stop; its steps are kept with their details and shown above
  the answer (`LOOP.ENABLED` still 0). Pictures and videos made in a live
  call show large on the phone. Chat prompts keep a stable prefix so
  provider caches hit. A published agent can be paused without archiving
  it. Guided tours end with their page, status chips and badges pass AA in
  every theme, knowledge folders show their owner's name instead of a
  key, headings are larger than the text they head, and the Agents
  sidebar groups Agents, Automations and Settings.
- **[6.1.0](https://github.com/metadist/synaplan/releases/tag/v6.1.0), 2026-12-06:**
  the connection hub (your connected services from any API or MCP client);
  MCP calls that read the tool's schema and correct themselves once;
  OpenTalk meeting notes with install kits; mails stored as files;
  prompt-injection screening for anonymous mail and WhatsApp; Desktop
  connects from the browser; any admin setting can be pinned from the
  environment.
- **[6.0.0](https://github.com/metadist/synaplan/releases/tag/v6.0.0), 2026-11-27:**
  OpenTalk subtitles and saved transcripts; edit or delete a memory from
  the chat; current OpenAI and Google model lists; picture analysis billed
  as vision usage.
- **[5.10.0](https://github.com/metadist/synaplan/releases/tag/v5.10.0), 2026-11-23:**
  the Coolify service file and update guide; approve or block each MCP
  tool; agent examples framed as outcomes; task results mailed without an
  approval; the Server load page; new installs start with sign-up off.

Older releases: [GitHub releases](https://github.com/metadist/synaplan/releases).

## To do

One line per open plan. The number is the plan's row; plans cite it, so it
never changes.

### Now: in work on `main`

| # | Plan | State and next step |
| - | ---- | ------------------- |
| 46 | [Projects and shared chats](./20261116-projects-and-shared-chats/00_master_plan.md) | Projects are on ([#3778](https://github.com/metadist/synaplan/pull/3778)) and the chat loop is on for everyone ([#3807](https://github.com/metadist/synaplan/pull/3807)); production keeps `LOOP_ENABLED=admins` until that release is rolled out. Before them on `main`: PJ8–PJ10, PJ76–PJ84, PJ86, PJ87 and PJ79 part 1 ([#3784](https://github.com/metadist/synaplan/pull/3784)). PJ88, sources the model can quote: a search reads its hits ([#3808](https://github.com/metadist/synaplan/pull/3808)), Claude with native web tools cites the pages it read ([#3811](https://github.com/metadist/synaplan/pull/3811)), numbered sources for every other model, Claude given its tools as text included ([#3826](https://github.com/metadist/synaplan/pull/3826)). R2 started with the board: PJ29 part 1 merged ([#3840](https://github.com/metadist/synaplan/pull/3840)), PJ29 part 2 is next, then PJ31, PJ32 and the rest of the board. PJ79 part 3, which removes the flag and the classic web chat path, waits for the rollout and the owner's word. Current state: the folder's `HANDOFF.md` §0 |
| 51 | [MCP tool calls and views](./20261202-mcp-tool-calls/00_sprint.md) | Self-correcting calls (S1) and the view-aware client (S4.1) shipped. Next: S3 sound and pictures on the card, then the views host (S4.2–S4.10) |
| 9 | [Cloud file sharing](./20261013-cloud-file-sharing/00_master_plan.md) | Copy, pickup and watches on `main`, `cloud_files` off. Next: watch templates and tab (CF5.2, CF5.3), watch files in the run (CF5.7), contract v1 (CF5.10), the Nextcloud release |
| 22 | [Architecture update](./20261021-architecture-update/00_master_plan.md) | S0–S4, the stream pump and watchdog (S5) and Server load on `main`; pump and relay off, `EGRESS.MODE` off, `AI.USAGE_HOOK` legacy. Next: soak, AU32 on by default, AU34 in `synaplan-charts`, AU35 sizing guide |
| 53 | [Model library: consolidators, personal models and backups](./20261209-model-library/00_master_plan.md) | On `main`: ML0 a catalog model is found by its key ([#3630](https://github.com/metadist/synaplan/pull/3630), [#3640](https://github.com/metadist/synaplan/pull/3640), [#3740](https://github.com/metadist/synaplan/pull/3740)) and, since 2026-12-15, by the key column `BMODELS.BCATALOGKEY` with one reader of stored model settings ([#3745](https://github.com/metadist/synaplan/pull/3745)); ML1 model sources ([#3633](https://github.com/metadist/synaplan/pull/3633)); TX1 and TX2 TensorX ([#3631](https://github.com/metadist/synaplan/pull/3631), [#3641](https://github.com/metadist/synaplan/pull/3641)); OR1 and OR2 OpenRouter ([#3632](https://github.com/metadist/synaplan/pull/3632), [#3643](https://github.com/metadist/synaplan/pull/3643)); OR3 billing at OpenRouter's charged cost ([#3648](https://github.com/metadist/synaplan/pull/3648)). Next: ML2 after §0 #11–#13, the schema spikes OR4 and TX3. The release after #3745 stops writing the `__catalog_id` mark. State and results: the folder's `STATUS.md` |
| 49 | [Meeting notes in Talk and OpenTalk](./20261126-meeting-notes-talk-opentalk/00_master_plan.md) | OpenTalk subtitles, transcripts and install kits shipped. Next: §0, then Nextcloud Talk (MN8–MN12) |
| 54 | [Public API hardening](./20261210-public-api-hardening/00_master_plan.md) | PA1–PA6 on `main`: least-privilege keys ([#3642](https://github.com/metadist/synaplan/pull/3642), [#3652](https://github.com/metadist/synaplan/pull/3652)), the group allow-list on every API route ([#3660](https://github.com/metadist/synaplan/pull/3660)), server tools only on request ([#3665](https://github.com/metadist/synaplan/pull/3665)), spend admission on every paid route ([#3673](https://github.com/metadist/synaplan/pull/3673), [#3676](https://github.com/metadist/synaplan/pull/3676), [#3678](https://github.com/metadist/synaplan/pull/3678)), honest errors ([#3680](https://github.com/metadist/synaplan/pull/3680)) and strict request parsing ([#3684](https://github.com/metadist/synaplan/pull/3684), [#3693](https://github.com/metadist/synaplan/pull/3693)). Open: weighted units for embeddings and pictures (PA4, needs a usage-units column), PA7–PA9 after §0 D3, D4, D8 and D6, the key page PA10, PA11 and the docs PA12 |
| 56 | EDU, CORE, PRO seats | Step 1 on `main` since 2026-12-13 and in 6.3.0: billing settings from the environment ([#3686](https://github.com/metadist/synaplan/pull/3686)), one registry of account levels ([#3687](https://github.com/metadist/synaplan/pull/3687)), reload credit across months ([#3692](https://github.com/metadist/synaplan/pull/3692)), the seats and Legacy Pro ([#3695](https://github.com/metadist/synaplan/pull/3695)), the reload by hand ([#3699](https://github.com/metadist/synaplan/pull/3699)), "a paid plan" texts ([#3700](https://github.com/metadist/synaplan/pull/3700)), model classes per seat ([#3701](https://github.com/metadist/synaplan/pull/3701), `BILLING.SEAT_MODEL_RULES` off by default) and only the plans an app store sells ([#3707](https://github.com/metadist/synaplan/pull/3707)). Also in 6.3.0: the buyer who pays first is signed in ([#3768](https://github.com/metadist/synaplan/pull/3768)) and the plan cards say what each plan includes ([#3773](https://github.com/metadist/synaplan/pull/3773)). After 6.3.0 on `main`: each frontier model has a lowest plan instead of a price class (`BILLING.PLAN_MODELS`, [#3795](https://github.com/metadist/synaplan/pull/3795), [#3799](https://github.com/metadist/synaplan/pull/3799)), and since 2026-12-17 the lock in the picker ([#3834](https://github.com/metadist/synaplan/pull/3834)): an account the seat rule limits (EDU or CORE, and PRO for a model no seat includes while Team is on sale) sees the chat models it cannot use below its own. Each row names the lowest plan that includes the model and that the caller can buy in this channel (PRO on the web, Legacy Pro in the app). It links to the plans page only when that page offers the plan to the account and the client allows upgrades; otherwise, as in the app for an account Stripe bills or in a native app on a custom server, it names the plan without a link. In review since 2026-12-27: each plan starts on default models of its own, with the seat rule on or off, and the AI Models page resets to them ([#4177](https://github.com/metadist/synaplan/pull/4177)); one local test account per plan for hosting development ([#4176](https://github.com/metadist/synaplan/pull/4176)). Also in review since 2026-12-27, the reload without a click (step 3): the backend, with a monthly cap, a mail for every reload and every failed attempt, and the invoice and card endpoints ([#4178](https://github.com/metadist/synaplan/pull/4178)); the page a seat was missing, Settings → Billing, with the budget in euros, the reload amount from 10 to 100 euros, the automatic reload with its consent and the invoices, and the same budget on the usage page and the plan page ([#4179](https://github.com/metadist/synaplan/pull/4179)); and the wording a seat still read wrongly ([#4180](https://github.com/metadist/synaplan/pull/4180)). `BILLING.AUTO_RELOAD` stays off until the owner switches it on. Open: an admin page for the plans with their budgets; a change of seat that does not charge the full price again; the owner's decisions on the reload range, the monthly cap, the count limits of a seat and the reload for Legacy Pro, Team and Business. The plan is kept outside this repository |
| 58 | [Chat dictation that works](./20261214-chat-dictation/00_master_plan.md) | D1, D2 and D7 approved 2026-12-16. DI1 merged ([#3827](https://github.com/metadist/synaplan/pull/3827)): the microphone records for the server, which detects the language, whenever the server can transcribe; the browser engine is only the fallback, and nothing is sent after a pause. Next: DI2 takes dictation out of the `TRANSCRIPTION` count quota (needs D3); DI0 measures German before the default model changes |

### Started: partly on `main`

| # | Plan | State and next step |
| - | ---- | ------------------- |
| 5 | [Secure Compute](./20260903_secure_compute/STATUS.md) | Sandbox, workspaces, the egress proxy and the reapers on `main`. Open: signing and a release job for the compute images (CP29, a CI change), the T2 gVisor node and the staging rehearsal (operations), CS24 and CS25 (other repositories) |
| 21 | [Research quality](./20261017-research-quality/00_master_plan.md) | Engine, web chat and Desktop shipped; research is on by default. Open: tool parity on the OpenAI chat-completions API, the live walks. A pasted PDF or Office link is read as its text ([#3832](https://github.com/metadist/synaplan/pull/3832)); PDFs among search hits stay behind `WEB_SEARCH.READ_DOCUMENTS` |
| 43 | [Hosted plugins](./20261104-hosted-plugins/00_master_plan.md) | Synamail, synafastbill and Synaform are in `plugins/`. Next: HP1–HP3, the Synaform split (HP8), a translated plugin header (from row 24) |
| 44 | [Assistant onboarding UX](./20261106-assistant-onboarding-ux/00_master_plan.md) | Scheduled search and the delivery choice shipped. §0 D1–D3 open |
| 52 | [Agent creation made simple](./20261120-agent-creation-made-simple/00_master_plan.md) | S1, S4 and S5 shipped. Next: S2 after §0 D1; S6 the sentence on the agent card |
| 25 | [Agent handling](./20261023-agent-handling/00_master_plan.md) | Run kernel and `BRUNS` shipped (AH8a, AH8b). Not ordered |
| 4 | [Community test round 5.2.0](./20261007-community-test-findings-5.2.0/README.md) | Paused. Waves 1–3 shipped; 16 issues and 3 leftovers open as drafts, not filed on GitHub |
| 7 | [Federation](./20260929-synaplan-federation/00_master_plan.md) | Paused. Partners shipped ([#2265](https://github.com/metadist/synaplan/pull/2265)). Next: the knowledge link (M2) |
| 10 | [Backend integrations](./20260917-backend-integrations/README.md) | Meeting notes shipped as `plugins/synascriber`. The integrations page waits for §0 |
| 13 | [Collabora](./20260902-collabora-integration/STATUS.md) | WOPI host and the CODE sidecar on `main`. Next: the editor view (epic 0.2) |
| 41 | [Governance and privacy](./20261102-governance-and-privacy/00_master_plan.md) | Review before an agent goes to everyone shipped (GV5). Next: GV1, needs D1 |
| 35 | [Enterprise identity](./20261102-enterprise-identity/00_master_plan.md) | Accounts keyed on the OIDC subject exist (part of EI0). Next: EI1 two-factor, needs D7 |
| 34 | [Enterprise readiness](./20261102-enterprise-readiness/00_master_plan.md) | Umbrella, no code. ER1 trust center drafted; the DPA is not countersigned |

### Planned: not started, order is the owner's call

| # | Plan | Note |
| - | ---- | ---- |
| 8 | Prompting flow: work on files like an IDE assistant | First in the owner's queue; `20261014-prompting-flow/` reserved, plan not written |
| 11 | [Decision routing](./20261003-decision-routing/00_master_plan.md) | D1–D2 spike and go / no-go first |
| 12 | UX and walk leftovers | `UX1` tool sharing and the unwalked journeys; no folder, see the frozen roadmap |
| 14 | [App accounts](./20261004-app-accounts/00_master_plan.md) | Plan only |
| 15 | [Config pyramid](./20260907-config-pyramid/00_master_plan.md) | §0 unticked |
| 18 | [Out-of-process plugins](./20261016-out-of-process-plugins/00_master_plan.md) | §0 unticked; OP-S1 and OP13 moved to row 51 |
| 23 | [Per-user budget](./20261021-per-user-budget/00_master_plan.md) | Plan only |
| 37 | [Audit and usage reporting](./20261102-audit-and-usage-reporting/00_master_plan.md) | §4 unticked |
| 38 | [Service desk](./20261102-service-desk/00_master_plan.md) | §4 unticked |
| 39 | [Teams and Slack](./20261102-workplace-channels/00_master_plan.md) | WC0 spike first |
| 40 | [Permission-aware connectors](./20261102-permission-aware-connectors/00_master_plan.md) | Phase B after row 35 |
| 45 | [Developer backend](./20261109-coding-backend/00_master_plan.md) | §8 unticked. Waits behind CA1–CA5 of row 61 (owner, 2026-12-22, its D5); the client's name, the model list's window and the setup blocks move to row 61 |
| 50 | [AgentMemory](./20261208-agentmemory/00_master_plan.md) | §0 open; spike done |
| 55 | [Agent loop quality: the right tool at the right time](./20261211-agent-loop-quality/00_master_plan.md) | §0 open. Next after row 46 (owner, 2026-12-11). An eval of tool choice and search decisions comes first (LQ0–LQ4, tests only), then the loop prompt, the knowledge cutoff, tool descriptions and concurrent reads, each compared before and after |
| 57 | [Unified storage layer: keep, link and move files](./20261213-unified-storage-layer/00_master_plan.md) | §0 open (53 rows). Vectors already point at the file id, so a move needs no vector write; the path is the public address and stays. One door to bytes first (no behaviour change, 74 classes), then locations from the environment (a second directory, S3) and verified moves with a 7-day "Move back". Revised 2026-12-22 for cloud files ([`04_cloud_file_reads.md`](./20261213-unified-storage-layer/04_cloud_file_reads.md)): one read per file on the worker that keeps the version before until the new one is complete, temporary copies with a keep time instead of a second copy, three ways of following the source, live states in the Library. SL16.1–SL16.5 need no other step of the plan; keeping no second copy (SL16.6, SL16.7) needs the file store and a pickup by file id from row 9. Added 2026-12-22: a person connects their own storage under Preferences → Storage and adds files from it in one storage browser in the Library ([`05_connect_and_browse.md`](./20261213-unified-storage-layer/05_connect_and_browse.md), SL20.1–SL20.6). SL0 (audit), SL16.1 and SL20.1 first |
| 59 | [OIDC login partners](./20261217-oidc-login-partners/00_master_plan.md) | In work since 2026-12-18 for a first partner on 2026-12-20. D2, D3, D5, D6, D7, D9 and D10 decided; D4 decided 2026-12-21 (OP5, who pays for a partner's people, in review on `feat/partner-paid-plan`); D1 and D8 open. OP0 (pin the main provider, [#3927](https://github.com/metadist/synaplan/pull/3927)), OP1 (one registry, [#3928](https://github.com/metadist/synaplan/pull/3928)) and OP2 (issuer-scoped identities, [#3932](https://github.com/metadist/synaplan/pull/3932)) merged on 2026-12-18, OP3 (partners from `OIDC_PARTNER_ISSUERS`, [#3934](https://github.com/metadist/synaplan/pull/3934)) and OP4 (partner realms in the E2E stack, [#3935](https://github.com/metadist/synaplan/pull/3935)) on 2026-12-19. OP5 to OP8 wait for D1, D4 and D8 |
| 60 | [Partner hierarchy: distributors, partners, customers and main groups](./20261218-partner-hierarchy/00_master_plan.md) | Decided on 2026-12-19: H1–H12 as proposed, with H6 changed (a partner's managers see the partner's customers, read-only; managers and distributors are named by email, or by a role at the partner), and the tables `BPARTNERS` and `BPARTNERCUSTOMERS` approved. Operator > distributor > partner > customer > main group, every layer optional. A partner brings customers through its sign-in (row 59), a Dub link, an imported list or the admin; a distributor sees only numbers per partner. PH1 (the registry and the sign-in door) in review; PH2 and PH3 (the admin page "Sales partners", the distributor's numbers, the partner's customer list) in work behind `FEATURE_IAM_PARTNERS_ENABLED`; PH4 needs the sprint plan's step 3 and its own schema go. State: [`STATUS.md`](./20261218-partner-hierarchy/STATUS.md) |
| 61 | [Coding agents: four clients on one backend](./20261222-coding-agents/00_master_plan.md) | Decided on 2026-12-22: D1–D13 as proposed; D14 (the two dropped betas) and D15 (the title of `docs/DESKTOP.md`) are open. Synaplan is the backend for the coding agents developers already use, and is not one itself. Four first-class clients: Claude Code and Grok Build, Kilo Code and OpenCode. Each gets a setup block, its name on sessions and usage, the Hub as its MCP server, and a policy file an organisation installs to pin the client to Synaplan (documented for Claude Code; CA2 walks the other three). No proxy that opens TLS, and no VS Code extension of our own. CA1 is merged (#4064): each of the gateway's 18 settings has an environment variable that wins, and `deploy/compose.yaml` forwards them. Next: a walk of the four clients (CA2), which needs a Grok Build sign-in and a provider key. Then names and setup blocks (CA3), the model list's window (CA4), the policy file (CA5) and a full session log that an organisation switches on and the developer sees (CA6) |

### Waiting on others

| # | Plan | Waiting for |
| - | ---- | ----------- |
| 48 | [Coolify service](./20261118-coolify-service/00_master_plan.md) | The file works today through Docker Compose Empty (CF0–CF6). The upstream template (CF8) waits for Coolify to accept outside contributions again |

Reference, not a plan: [use-case research](./20260913-use-case-research/README.md),
the ten jobs and the Q-list (Q2–Q9).

## How this file works

- One page, edited in place. A plan folder holds the detail; its
  `STATUS.md` is the step log.
- A plan moves to [`2026-archive/`](./2026-archive/readme.txt) the day its
  last step in this repository lands, with a dated note at the top. Work
  left for other repositories or for operations is named in that note.
- A new plan or a change of order is one dated line below.

## Decisions

| Date | Decision |
| ---- | -------- |
| 2026-12-08 | **One short page.** At the owner's request the roadmap is an overview, a timeline, the last releases and one line per open plan. The previous text, its archive tables and the decision log up to 2026-12-08 are frozen in [`2026-archive/20261208_roadmap/`](./2026-archive/20261208_roadmap/20261208_roadmap.md). Every live folder was checked against `main` (`3f2e81f04`). Archived as shipped: i18n split ([#2032](https://github.com/metadist/synaplan/pull/2032)), Notion in chat ([#2625](https://github.com/metadist/synaplan/pull/2625)), connection hub ([#3396](https://github.com/metadist/synaplan/pull/3396)), the agents naming list ([#3053](https://github.com/metadist/synaplan/pull/3053)). Registered: row 51 MCP tool calls and views, row 52 agent creation made simple; their place in the order is the owner's call. Plugin platform quality (row 24) is down to its last step, PQ4. Secure Compute (row 5) stays live: CP29, signing the compute images in CI, never landed; the 1.0.0 run images were published once by hand ([#2021](https://github.com/metadist/synaplan/pull/2021)). |
| 2026-12-09 | **Row 46 follows the loop-first order** (owner, §0 #164–#171): PJ8 → PJ9 → PJ76 → PJ77 → PJ78 → PJ80 → PJ10 → PJ79, then PJ53. G33 finding 5 is closed by the loop, not by a fix on the classic path. The row's live state is the folder's `HANDOFF.md` §0; its `STATUS.md` step table does not yet log #3551, #3553, #3554, #3560, #3561, #3580, #3586, #3592 and #3593. **Row 26 is finished next** (UP3, D8, UP5, UP8), one pull request at a time, then archived. |
| 2026-12-09 | **Row 26: D8 merged, UP5 in review.** English labels use sentence case; product names, keys and pages named after Open / Go to / Back to keep their capitals. Every label was converted, so the gate in `localeParity.spec.ts` has no ledger. UP8 (Desktop) is the last step before the folder is archived. 6.2.0 is out; "Recently shipped" lists it. |
| 2026-12-09 | **Row 53 registered** as "OpenRouter and TensorX". Plan only. Synaplan's cascade keeps the topic and the catalog model; OpenRouter's provider routing picks the host, and `openrouter/auto` is one chat row. TensorX is an EU chat provider. Place in the order is the owner's call. §0 is open. The owner set `TENSORX_API_KEY` and `OPENROUTER_API_KEY` in `backend/.env` (gitignored; no value in the plan). |
| 2026-12-09 | **Row 53 grows into the [model library](./20261209-model-library/00_master_plan.md)** (owner): people add models from consolidators at the source's live price, administrators set the limits and can offer a model to everyone, and every purpose gets up to two backups. The folder moved from `20261209-openrouter-and-tensorx/` to `20261209-model-library/`. Found while planning: OpenRouter's model list answers without a key, so the key check moves to `GET /api/v1/key`; `BMODELS`' next auto-increment id equals the next free catalog id, so a hand-added model can take the id of a future catalog row (ML0 fixes it first); older app builds parse `unavailableReason` as a closed list, so new model states go into a new field. TensorX's 14 ids and prices are recorded (STATUS W2). §0 is open. |
| 2026-12-09 | **Row 53 in work** (owner's go to implement the plan). Four pull requests in review: ML0, TX1, OR1 and ML1, one step each; TX2 and OR2 wait for TX1 and OR1. The spikes are done (STATUS OR0, TX0). OpenRouter's `zdr` follows the account's Safety Retention choice, so the zero-retention rule holds only with "ZDR only" set in the OpenRouter account's privacy settings; the help text says so. TX1 and OR1 declare no vision until their rows ship, and the ranks become 15 and 16. Rows 46 and 26 moved today without a roadmap line: PJ8 is complete with [#3609](https://github.com/metadist/synaplan/pull/3609), and UP5 merged ([#3619](https://github.com/metadist/synaplan/pull/3619)), so row 26 has only UP8 left. |
| 2026-12-10 | **Row 54 registered: [public API hardening](./20261210-public-api-hardening/00_master_plan.md).** Started from an outside integration whose unknown model id ran on the account default without an error. The full read of `main` (`4a9a97725`) found 59 findings in nine areas, seven of them high: default keys with full account access (they can create new keys), MCP and web search injected into plain chat calls, the group allow-list missing on every API route, no budget check on research, media and speech. Twelve steps, PA1 first. Plan only; place in the order is the owner's call. |
| 2026-12-08 | **Plugin platform quality archived** (row 24). PQ4 landed: a test compares every manifest's `routes[]` with the router, and every plugin with PHP has tests under `backend/tests/Plugin/<Namespace>/`. J-PQ-1, J-PQ-4 and J-PQ-6 are walked in its [STATUS](./2026-archive/20261022-plugin-platform-quality/STATUS.md). The J-PQ-1 walk found the plugin page header and menu entry English in every language; that follow-up goes to row 43. |
| 2026-12-11 | **Row 55 registered: [agent loop quality](./20261211-agent-loop-quality/00_master_plan.md).** The owner asked how the chat reaches the level of Cursor, Claude Code and Codex in calling tools and deciding on a web search. A read of the leaked-prompt repository `x1xhlol/system-prompts-and-models-of-ai-tools` (commit `162db92f5`), the vendors' guidance and the loop on `main` (`02f426e81`) found: no eval scores the answering model's tool choice, the loop prompt has one sentence on tool use, the model is not told its knowledge cutoff although the catalog holds it for 20 rows, tool descriptions do not say when not to use a tool, and tool calls of one reply run one after another. The plan measures first and compares every change before and after. It builds on row 46's loop and starts changing `src/` after PJ79 and PJ53; row 8 moves behind it unless the owner folds it in (§0 #1, #2). |
| 2026-12-11 | **Row 56 registered: EDU, CORE, PRO seats.** Paid plans become seats with a usage budget that can be reloaded; the feature tiers stay for the people who have them. Partners install with the Helm chart and configure the instance from env files only, so every setting of this work gets an environment variable that wins over the stored value. The rule is in `AGENTS.md`, "Configured from the environment". |
| 2026-12-11 | **Row 56: reload credit carries over.** A reload is credit of its amount excluding tax, kept in two new tables. It does not end with the billing month: a month that ended takes from it only what its usage went over the included budget and that month's top-ups. A plan with an included budget of 0 has no limit, whatever was topped up or reloaded; until now a top-up limited such an account for its month. Automatic reloads stay off until `BILLING.AUTO_RELOAD` is switched on. |
| 2026-12-11 | **Row 56: the seats exist, and Pro becomes Legacy Pro.** The levels `EDU`, `CORE` and a new `PRO` are sold through one price slot per level. One migration renames the Pro plan of before to `LPRO`, shown as "Legacy Pro": its accounts, grants, sign-up codes and plan row move, its price and budget stay, and it is never sold again. A payment is mapped to its level by the slot its price is in, so an install that bills through Stripe moves its Pro price to `STRIPE_PRICE_LPRO` before the update. The default markup drops from 10 % to 2.5 %; `CONFIG_BILLING_MARKUP_PERCENT` pins another. `app:seed` no longer writes a budget back into a plan row: a budget of 0 means no limit and stays 0. |
| 2026-12-11 | **Row 56: a reload is one invoice, started by a person.** A click on "Reload" creates one Stripe invoice for the person's reload amount, finalizes it with automatic collection off, and pays it once with the saved card. The credit is the invoice amount excluding tax and is written once, whether the app or the webhook sees the payment first. A declined card is not tried again until the person retries; without a saved card, or when the bank asks, the person pays on the page of the invoice. An account that never paid gets its Stripe customer at the first reload; an account an app store bills is refused. A reload invoice never changes the plan and never sets or clears the failed-payment mark of the subscription. Nothing reloads without a click yet. |
| 2026-12-11 | **Row 56: the app says "a paid plan".** Every paid level opens the features that asked for PRO or Team, so their gates say "a paid plan" and "Upgrade your plan" in all five languages; `es` and `tr` gain the twelve keys they lacked. The widget chat summary was the one feature only Team and Business had: it opens for every paid level now. The recommended plan is CORE, read from one constant, and marked only where CORE is for sale. "The highest plan" is the highest plan the install sells. `GET /api/v1/subscription/plans` gains `includedBudget` from the plan row, so a seat's card names its included usage without an amount in a locale file; "reloads itself" shows only where the automatic reload is on. Team's card spells out its lines in place of "Everything in Pro". `/start` with a plan that is missing, unknown or not for sale lists the plans that are, each as a link. The assistant links the plan page, `/subscription`. The limit dialog speaks of the usage budget when a euro budget is used up. |
| 2026-12-11 | **Row 56: a seat reaches its classes of model.** Every chat and vision model has a class: frontier from $20.00 per million output tokens, basic up to $1.00, regular between them and for a row without a price; an install can name a model's class itself. EDU may use the basic class, CORE the basic and the regular one; every other level keeps every model. The rule acts only where Stripe billing is on and `BILLING.SEAT_MODEL_RULES` is switched on, and it is off by default: an install without billing never limits a model. It sits in the two methods every model list and every default goes through and in the guard of the `/v1/*` routes, so the picker, the chat, a default an administrator locked and an API key follow it alike; a group's allow-list narrows it further. A named model outside the plan answers 403 with `model_not_in_plan` and the plan it is available on. Nothing is written at signup: an EDU account starts on its seat's default model at run time and gets every model back the moment it moves up. A setting that cannot be read gives the default of the code, never "everything" and never "nothing". The plans answer names the classes of each plan, and a seat's card takes its model line from them. |
| 2026-12-13 | **Row 57 registered: [unified storage layer](./20261213-unified-storage-layer/00_master_plan.md).** The owner asked for one storage layer, local or in a cloud, with references to files, and for moves of locally hosted files that keep the vector references right. A read of `main` (`9df0c351b`) and of the Helm chart (`c195f09eb`) found: vectors, the Ctrl+K index and every other table refer to a file by its id, never by a location, so a move needs no vector write; the location is the relative path in `BFILEPATH`, which is also the public address `/api/v1/files/uploads/{path}`, stored in messages and on other websites, so it stays as the key; 74 classes build paths under `var/uploads` themselves; every import from the clouds ends as a local copy, and `retain_source=0` drops the bytes with no way to read them again; the chart asks for a `ReadWriteMany` volume as soon as there is a second pod. Also found by reading: plugin links in the upload directory make the self-host backup refuse to run, and meeting transcripts live in `var/meeting-notes`, which no compose file mounts. Twenty steps, SL0 (audit) first. Plan only; place in the order is the owner's call. |
| 2026-12-14 | **Row 58 registered: [chat dictation](./20261214-chat-dictation/00_master_plan.md).** The owner dictated German with the UI in English; the browser offered an 800 MB download and returned four unrelated English words. The browser engine is the primary path and only knows the UI language. Cursor, VS Code, ChatGPT and Claude offer dictation without a charge, so the plan takes dictation out of the count quota and keeps its cost in the budget. Plan only |
| 2026-12-15 | **Rows 53, 54 and 56 brought up to `main`.** Row 53: every pull request the row listed as in review merged on 2026-12-10, with OR2, OR3, TX2 and the moved-model follow-up #3640; today #3745 adds `BMODELS.BCATALOGKEY`, a unique key column that every catalog row carries, and `ModelRepository::findIdByStoredReference()` as the one reader of a stored model setting. No id ranges and no negative ids (owner, 2026-12-10 and 2026-12-15). The seeder still writes the `__catalog_id` mark on a model under another id for one release, so nodes of the release before find it during a rolling update; a model that leaves the catalog keeps its key in its `RETIREMENTS` record. Row 54 moves from Planned to Now: PA1–PA6 merged on 2026-12-10 and 12-11; its `STATUS.md` still shows PA6 part 2 in review, merged as #3693. Row 56: step 1 merged on 2026-12-13. Row 46 moved too: PJ83, PJ84, PJ78, PJ87 and PJ80 merged, PJ10 is in review; `HANDOFF.md` §0 still shows PJ80 in review (#3744 merged). |
| 2026-12-16 | **Row 56: a plan reaches models by provider, not by price** (owner). OpenAI, Anthropic, Google, Meta and xAI are the frontier services (`BILLING.FRONTIER_SERVICES`). Each of their models has a lowest plan (`BILLING.PLAN_MODELS`: EDU, CORE, PRO or none), a higher plan has the models of the plans below, and a model nobody assigned is for PRO only. The models of every other service are open to every plan; each plan's budget limits what they cost. The price classes and their four settings go. The starting plans keep what each seat reached: EDU the 3 models that were basic, CORE 14 more, PRO the other 11. The plans answer sends each plan's frontier models instead of its classes. An admin page for the plans, with their budgets, follows. 6.3.0 shipped today with #3768 and #3773. |
| 2026-12-16 | **Row 58 in work** (owner): D1, D2 and D7 approved as proposed; DI1 is built and walked (the folder's `STATUS.md`). Row 46 brought up to `main`: projects and the loop are on since #3778 and #3807, PJ88 parts 1 and 2 merged. |
| 2026-12-16 | **Row 26 archived** to [`2026-archive/20261023-ux-polish-and-naming/`](./2026-archive/20261023-ux-polish-and-naming/STATUS.md). Every step in this repository is on `main`; UP8, the Desktop strings that still say "Assistant", is left for `synaplan-desktop`, and the note at the top of its STATUS names the follow-ups the owner parked. Rows moved today: DI1 of row 58 ([#3827](https://github.com/metadist/synaplan/pull/3827)), the PDF and Office links of row 21 ([#3832](https://github.com/metadist/synaplan/pull/3832)) and the numbered sources of row 46 ([#3826](https://github.com/metadist/synaplan/pull/3826)) merged. The plans in `synaplan-platform/planning/` were checked the same day: none is finished, each has open steps, decisions or owner to-dos, so nothing there moved to its archive. |
| 2026-12-17 | **Row 56: the lock in the picker merged** ([#3834](https://github.com/metadist/synaplan/pull/3834)). With `BILLING.SEAT_MODEL_RULES` on, a locked chat model names the lowest plan that includes it and that the caller can buy in this channel (the web sells PRO, the app's store Legacy Pro), and links to the plans page only when that page offers the plan to the account and the client allows upgrades. Otherwise, as in the app for an account Stripe bills or in a native app on a custom server, it names the plan without a link. Row 58: DI1 merged ([#3827](https://github.com/metadist/synaplan/pull/3827)). |
| 2026-12-17 | **The reasoning level on the model chip is a brain that fills up** ([#3845](https://github.com/metadist/synaplan/pull/3845), owner's request from field tests; no row). People read "· Medium" after picking a model with the badge "High cost" as the price. The brain is solid in the brand colour up to the level: empty when off, a third at medium, two thirds at high, full at maximum; the tooltip still names the level. One brand colour instead of the red, blue, green and gold suggested, because the fill height carries the level and colour alone does not help colour-blind people. Also merged today: #3839 (a lone knowledge query goes to the chat), #3846 (the planner's folder line follows the cloud's read setting) and the live Dropbox check #3844; row 26's archive and this roadmap's corrections #3835. |
| 2026-12-17 | **Row 59 registered: [OIDC login partners](./20261217-oidc-login-partners/00_master_plan.md).** The owner asked to manage more than one OIDC login partner. A read of `main` (`4db0ce002`) found: one provider per install, bound as constructor strings; the `oidc_provider` cookie already names a session's provider, but the token service ignores it; the session lookup finds an account by `oidc_sub`, email or user name without the issuer, which a second issuer must not inherit (F5); every released client builds the sign-in address from the provider id, so a partner id `partner/<slug>` needs no app release. Nine steps, OP0 (tests that pin today's sign-in) first. The hosted platform's operations for partners stay in its private repository. Plan only; place in the order is the owner's call. |
| 2026-12-18 | **Row 59 in work.** The owner wants a first partner sign-in deployed on Sunday, 2026-12-20, and takes the plan's proposals for D2, D3, D5, D6, D7, D9 and D10. Installs with one provider (Helm, openDesk, vSAP, the cloud roll-outs) must keep working unchanged: OP0 pins the main provider first. A second realm in the local Keycloak stands in for the partner. |
| 2026-12-18 | **Row 59: OP0 and OP1 merged** ([#3927](https://github.com/metadist/synaplan/pull/3927), [#3928](https://github.com/metadist/synaplan/pull/3928)). The main provider's behaviour is pinned by tests, and every OIDC call reads its provider from one registry. Installs with one provider are unchanged. OP2 to OP4 are rebased on `main` and in review. |
| 2026-12-18 | **Row 60 registered: [Partner hierarchy](./20261218-partner-hierarchy/00_master_plan.md).** The owner set the goal: an operator with optional distributors, partners under them, customers under partners, and at most one main group per customer. OIDC is not a must for a partner, but a main group bound to a sign-in takes only that sign-in's accounts, and a distributor sees only numbers per partner. Partners and distributors get tables of their own because a group is a sharing circle. Row 59's D1 and D4 point to H10 |
| 2026-12-22 | **Row 57 revised: how a cloud file is read.** The owner asked for a cache and a solid process: a file in a connected Nextcloud or OpenCloud is copied over when it is embedded and embedded again, and is not kept twice. A read of `main` (`6c67d0cc3`) found: a new version removes the old text and vectors before it is read; reading runs inside the upload request with no retry; no cloud app asks for "do not keep the file"; Synaplan cannot ask an app for one file; and a cloud file that changed at its source empties the Library list of its owner (reproduced on the dev stack; it gets its own fix, first). The answer is [`04_cloud_file_reads.md`](./20261213-unified-storage-layer/04_cloud_file_reads.md): one read per file on the worker with a ledger, a switch that replaces text and vectors in one step, temporary copies in the default store that are deleted 24 hours after their last use, events plus a check on open plus a full comparison, and one plain state per file in the Library. SL16 became SL16.1–SL16.8; §0 has 14 new rows, among them a schema ask and a scheduler ask, and row 9 is asked for a pickup by file ids before CF5.10. Plan only. |
| 2026-12-22 | **A Skills page merged** ([#4014](https://github.com/metadist/synaplan/pull/4014), owner's request; no row). Automations → Skills lists every skill. For the four that send or save (a calendar entry, a mail to me, save to a folder, save to Notion) a person chooses "Ask first", "Always allow" or "Off". The choice is one `BCONFIG` row per person (`TOOLS.SKILL_POLICY`), `CONFIG_TOOLS_SKILL_POLICY` pins it for an install, and an instance default of "block" still wins. A skill that is off is not offered to the planner, and a call to it is refused with a link to the page. |
| 2026-12-22 | **Row 57: a person connects and browses their own storage.** The owner asked for a page where each person connects their own storage, reachable from the preferences and from the Library ("Connect your storage"), and for listing a cloud's files and adding them straight into knowledge folders. A read of `main` (`5a439778f`) and a look at the dev stack found: connecting exists under Apps as a place to save results; nothing lists a connected storage; no sign-in may read files, and the Apps page says so; a failed first test keeps the connection. New part [`05_connect_and_browse.md`](./20261213-unified-storage-layer/05_connect_and_browse.md): Preferences → Storage, a read permission per connection, one storage browser with a check before a large add, "Keep up to date" as row 9's watch on a connection (CF6.1), WebDAV first, then Dropbox, row 40's personal sources on the same dialog. §0 #39–#53, steps SL20.1–SL20.6; SL20.1 and SL20.2 need no other step. |
| 2026-12-22 | **Row 61 registered: [Coding agents](./20261222-coding-agents/00_master_plan.md).** The owner asked whether OpenHands should be integrated, then whether Synaplan can take over Claude Code as its backend "so everything is logged and handled via synaplan? Maybe even as a mitm proxy?", and set the focus: two frontier clients, two open-source ones, VS Code as a possible first place, "We are a small team and we need to be focussed!" A read of `main` (`1d6bf23fe`) and of the vendors' pages found: the gateway cannot be switched on from the environment (`MESSAGES_GATEWAY` is not an overridable group), so a partner on the chart cannot offer it; a session keeps 1,500-character excerpts and no tool calls; every client is titled "Claude Code"; Claude Code, Grok Build, Kilo Code and OpenCode each read a policy file from a system directory, and Claude Code's can refuse every other backend; Pi and Goose have no such file; VS Code removes the host under extension-contributed models by February 2027 and is adding a gateway policy of its own. So: four clients, the pin through each client's own policy file, a full session log as a setting of the organisation with a notice to the developer, no proxy and no extension. OpenHands and every other framework stay outside (connect, do not embed). On the hosted service a coding client runs on the developer's own key until a lawyer has read Anthropic's sentence on reselling (D11). Nothing was run against a live client yet; CA2 does that. Row 45 is proposed to wait behind CA1–CA5 |
| 2026-12-22 | **Row 61 decided.** The owner took D1–D13 of [Coding agents](./20261222-coding-agents/00_master_plan.md) as proposed, in a questionnaire of ten questions. The four clients are Claude Code, Grok Build, Kilo Code and OpenCode. No VS Code extension of our own, and no proxy that opens TLS. An organisation can switch on a full session log; the developer is told and reads their own session, and an administrator's export is recorded. Its table is approved, with the columns to come in CA6's pull request. On the hosted service a coding client runs on the developer's own key until a lawyer has read Anthropic's sentence on reselling. Row 45 waits behind CA1–CA5. D14 and D15 were not ticked and stay open. CA1 is next |
| 2026-12-22 | **Row 61: CA1 merged** ([#4064](https://github.com/metadist/synaplan/pull/4064)). A partner on the Helm chart could not switch coding clients on. Now each of the 18 settings of the `MESSAGES_GATEWAY` group has a variable that wins over the stored value and over a person's own row: `FEATURE_MESSAGES_GATEWAY_<SETTING>` for the seven switches, `CONFIG_MESSAGES_GATEWAY_<SETTING>` for the eleven values. The Coding clients page locks a pinned setting and names the variable, and a write to it is refused. `deploy/compose.yaml` forwards all 18 with an empty default, on the owner's word the same day, and a root test fails when a new setting of the group is not forwarded. The chart accepts the group in `synaplan-charts` #167 (open), which also holds the list of every environment variable. Next is CA2, the walk of the four clients; it needs a Grok Build sign-in and a provider key |
| 2026-12-27 | **Row 56: every plan reaches every model, and the plans differ in the models they start on** (owner). EDU starts on the cheapest model for each job (chat on `groq:openai/gpt-oss-120b`), CORE on a mid-priced set, PRO on the best one, for chat, reading documents, vision, images, video, speech and transcription (`BILLING.SEAT_DEFAULT_MODELS`, [#4177](https://github.com/metadist/synaplan/pull/4177)). The sets act wherever Stripe billing is on, with `BILLING.SEAT_MODEL_RULES` on or off. A person's own choice and the default of their group go before the model of the plan, and "Reset to <plan> defaults" on the AI Models page removes the person's own choices. The model of the plan also answers for what runs for the account without a named model: its widgets, its API keys, a transcription, research. A PRO account's widget therefore answers its visitors on the PRO chat model, on the budget of that account, unless the widget has a model of its own. Nothing is stored per account, so a change of plan changes the defaults at once. For the rollout: an install that pins `CONFIG_BILLING_SEAT_MODEL_RULES` to `true` keeps the plan limits, so "every model for every plan" holds on the hosted platform once that pin is off (the owner's step). For testing the plans as a user, a development install with billing on has `edu@`, `core@` and `pro@synaplan.com` ([#4176](https://github.com/metadist/synaplan/pull/4176)); they are refused on every install that does not run in `dev`. Both pull requests are in review |

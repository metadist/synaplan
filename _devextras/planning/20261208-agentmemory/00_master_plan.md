# AgentMemory: an optional memory service in a standard install

**Status:** 2026-12-08. Plan only, no code. §0 is open. See [`STATUS.md`](./STATUS.md).
**Owner:** product owner.
**Roadmap:** row 50. Steps `AM0`–`AM12`.
**Binding:** root [`AGENTS.md`](../../../AGENTS.md),
[`docs/UX_CONTRACT.md`](../../../docs/UX_CONTRACT.md).
**Facts taken on:** 2026-12-08, Synaplan `main` @ `594bd44ab`,
rohitg00/agentmemory `main` @ `041527b4c` (release `v0.9.35`, 2026-12-06),
image `ghumarerohit/agentmemory:0.9.35@sha256:f544ccb019c8d6bd84b1a2d76032396ebb62bd29b87356cced27508ecc8d88d4`,
iii engine `0.25.1`. Every statement about AgentMemory names its source in
§10. W1, W2 and W3 are the walks in [`STATUS.md`](./STATUS.md). What was not
verified is listed in §9 and is not stated as fact anywhere else.

## Goal

A person who installs Synaplan answers one question, *Add AgentMemory?*, and
gets a working memory service without filling in anything else. From then on:

1. An administrator decides on one admin page who uses it: everyone, chosen
   groups (company-login groups included), or no one.
2. An administrator opens AgentMemory's own console from that page with the
   Synaplan sign-in. There is no second password, and the service secret never
   reaches a browser.
3. A person's coding agents (Claude Code, Cursor, Codex, any MCP client) save
   and recall memories through Synaplan, under that person's account.
4. Synaplan chat uses those memories as a source and shows which ones it
   used. The person sees, exports and deletes them under Memories.

An operator who already runs an AgentMemory server answers *connect* instead
and gives its address and secret once; everything above then uses that server
(§4.6).

An install that answered *no* has none of it: no container, no setting, no
menu entry, and every new route answers 404.

## §0 Decisions

| # | Decision | State |
| - | -------- | ----- |
| 1 | **License.** AgentMemory is Apache-2.0 (S2). The engine it runs on, iii, is Elastic License 2.0 (S6): source-available, not OSI open source. That license forbids providing the software "to third parties as a hosted or managed service" that gives users "any substantial set of the features or functionality of the software". The AgentMemory image contains the engine (S4). Recommended: opt-in on the developer stack, self-hosted servers and the chart; the install question and the docs name the license; the openDesk and sovereign values never enable it; the hosted service waits for a legal review (§9 U7). | ☐ open |
| 2 | **Image.** Recommended for AM1–AM9: the upstream image by tag and digest (S3), updated by Renovate pull requests that run the AgentMemory journeys. Before any air-gapped or production Kubernetes use (AM10): our own build from the release tag as `ghcr.io/metadist/agentmemory`, with an SBOM, a signature, the two runtime workers built in (first start without network) and a start that does not need root. The upstream image comes from a personal Docker Hub account. A new image pipeline is CI configuration and needs the owner. | ☐ open |
| 3 | **Default answer and first state.** Recommended: the question defaults to *no*. After *yes*, everyone may use agent memory. The store starts empty, and the administrator narrows access to groups when wanted. | ☐ open |
| 4 | **What fills the store.** (a) Tools on Synaplan's MCP server for a person's coding agents. (b) Automatic session capture from coding-agent hooks through a Synaplan gateway. (c) A copy of Synaplan's own memories. Recommended: (a) in this plan; (b) later, after a spike on which endpoints honour `agentId` (AM11); (c) never, because one fact would live in two stores. | ☐ open |
| 5 | **Chat recall.** Recommended: on every turn, like Synaplan memories, capped at three entries and 1,200 tokens, with its own chip, and an administrator switch that turns it off. Alternative: only when the person asks for it. | ☐ open |
| 6 | **Search.** Keyword search (BM25) works without a key (S1). Vectors need an embedding provider; `local` downloads a model from Hugging Face on first use (S7). Recommended: BM25 in this plan. Vectors and consolidation go through Synaplan's own `/v1` API later (AM12), so the install's models and egress rules apply. | ☐ open |
| 7 | **Console.** Recommended: administrators only, each opening audited, and an administrator switch that turns it off. The admin page says that administrators can read every person's agent memory there. | ☐ open |
| 8 | **Install paths in this plan.** Recommended: the developer stack (`make up`, `install.sh` try mode), self-hosted servers (`install.sh` server mode, `deploy/`) and the `synaplan` chart. Quickstart, Coolify, Umbrel and CasaOS come later. | ☐ open |
| 9 | **API key scopes.** Recommended: `agentmemory:read` and `agentmemory:write`. Legacy full-access keys do not inherit them, as with `hub:*` and `compute:run`. | ☐ open |
| 10 | **CI.** The journeys need AgentMemory in the E2E stack. Recommended: a profile in `docker-compose.test.yml` that only the `@agentmemory` specs start. `@minimal` keeps proving that nothing is there without it. CI configuration needs the owner. | ☐ open |
| 11 | **Where Synaplan keeps its servers and the deletions it still owes** (§6.5). AgentMemory holds the only copy of these entries. So Synaplan must remember every server it has stored entries on, and every deletion still owed there, across failures and server changes. (a) Two small tables, written in transactions: `BAGENTMEMORYSERVERS` (address, encrypted secret reference, first use, last use, retired at) and `BAGENTMEMORYPURGES` (scope, server, requested at, attempts). It is a schema change, so the owner decides. (b) No new table: the server list as BCONFIG rows with the secret encrypted, and each deletion as an audit entry `agentmemory.erase_requested` that the sweep closes with `agentmemory.erased`. Recommended: (a); BCONFIG stays settings, and the audit log stays a log. | ☐ open |
| 12 | **A server the operator already runs.** Synaplan reaches AgentMemory only through an address and a secret, so an existing server can replace the container (§4.6, W3). Recommended: allowed on all three install paths and from the admin tab; `https://` required off the machine; every person's scope carries an installation id, so two installs on one server never mix; the admin tab names the server and says that everyone with its secret can read the entries Synaplan stores there; the console only where that server's viewer is reachable. | ☐ open |

## 1. What AgentMemory is

| Topic | Fact | Source |
| ----- | ---- | ------ |
| Purpose | A memory server for coding agents. Hooks and plugins capture sessions; agents save and recall decisions, fixes and lessons; one store serves many tools. | S1 |
| Project | Apache-2.0, 30,815 stars, 80 contributors, owned by a personal account (`rohitg00`). `v0.9.35` on 2026-12-06. The image tags show `0.9.32` on 2026-11-04: four releases in five weeks. | S2, S3 |
| Runtime | The iii engine 0.25.1 starts three workers: `state` 0.22.22 and `http` 0.22.8 from iii's registry, and AgentMemory itself (Node 24). | S4, S5 |
| Ports | 3111: REST, MCP over Streamable HTTP at `/agentmemory/mcp`, live events. 3113: the viewer. 49134: the engine, internal only. | S5, S11 |
| Store | One file-backed store under `/data` (`state_store.db`), or Redis. One instance; it does not scale out. | S5 |
| Access | One bearer secret (`AGENTMEMORY_SECRET`) for everything. No accounts, no roles. | S1 |
| Scoping | `agentId` on a request tags what it writes and filters `smart-search`, `memories`, `observations` and `sessions`. The README names no other filtered endpoint. A request without `agentId` sees every agent's entries. | S1, W1 |
| Search | BM25 without a key. Vectors only with an embedding provider. Summaries, consolidation and the graph only with an LLM provider. A key alone never chooses a provider. | S1, S7 |
| Privacy | The README says API keys, bearer tokens, private keys and credentials in URLs are redacted on every write path, `remember` included. The pinned code does not do it there: `POST /agentmemory/remember` calls `mem::remember`, which stores `content: data.content` as given and imports no privacy helper. Synaplan redacts before it saves (§6.4). | S1, S13, S14 |
| Interface | 148 REST endpoints. 48 MCP tools by default (W1), 54 with slots on. | S1, S8, W1 |
| Telemetry | `III_TELEMETRY_ENABLED=false` in the image and in its worker file. | S4, S5 |
| First start | Downloads the `http` and `state` workers from `api.workers.iii.dev` once and keeps them on the volume. | S12, W2 |
| Footprint | Image 605 MB compressed (amd64, arm64). About 176 MiB of memory when idle. 28 MB on `/data` when empty. | S3, W2 |
| Process | Starts as root, takes ownership of `/data`, then runs as `node` (uid 1000) through `gosu`. | S5 |
| Kubernetes | No Helm chart and no manifests. The repository ships a Dockerfile, a compose file and templates for Fly, Railway, Render and Coolify. | S2 |
| Web UI | Yes: the viewer. Tabs: Overview, Memories, Lessons, Crystals, Graph, Sessions, Actions, Replay, Activity, Profile, Health, Audit. It edits entries (as a new version), forgets one or many, exports, runs consolidation, rebuilds the graph, replays sessions, and filters by project and by agent. | S10, W2 |

### 1.1 The console and its secret

- Inside a container the viewer listens on `0.0.0.0`. It then refuses to start
  without `AGENTMEMORY_SECRET` and an explicit `VIEWER_ALLOWED_HOSTS` (S9,
  lines 229–240).
- A request whose `Host` is not on that list gets 403 (S9, 259–263).
- Every request except the page and its icon needs
  `Authorization: Bearer <secret>`. The viewer forwards it to the REST API with
  the secret (S9, 326–339 and 415–508).
- The page sends a bearer only when the browser has one stored, and shows the
  secret form only after a 401 (S10, 2075–2088).
- The page calls the origin it was loaded from (S10, 1529–1542).

A proxy that checks the Synaplan sign-in and adds the bearer on the server
therefore opens the console without the form, and the secret stays on the
server. W2 proved it (§2).

## 2. What the spike proved

W2 put the pinned image behind a Caddy stand-in for Synaplan's edge:
`forward_auth` on a session cookie, bearer and `Host` added, `Origin` and
`Cookie` removed. Commands and output are in [`STATUS.md`](./STATUS.md).

| Check | Result |
| ----- | ------ |
| Console page without a session | 401 |
| Console page, an API call and live events with a session | 200, 200, `counts.changed` events |
| Write from the same origin / from another site | 201 / 403 |
| Viewer without the bearer / with a foreign `Host`, from inside the network | 401 / 403 |
| REST with / without the bearer | 200 / 401 |
| Browser through the stand-in | Console loads and goes live; no secret form; nothing stored in the browser |
| Search with `agentId: "user:1"` | That person's entry only; without `agentId`, everyone's (W1) |
| Caddy's proxy log | `Authorization` logged as `REDACTED` |
| `POST /agentmemory/search` / `POST /agentmemory/smart-search` | Full entries within a token budget / titles only |

## 3. Design

### 3.1 Picture

```
Admin's browser
  Open console ── POST /api/v1/admin/agentmemory/console/session ──► PHP: admin? sets the console cookie
  new tab /agentmemory/viewer ──► Caddy (backend container), handle /agentmemory/*
                                    forward_auth ──► PHP /api/v1/admin/agentmemory/console/authorize
                                    reverse_proxy, + Bearer, + Host, − Cookie, − Origin
                                       ──► agentmemory:3113 (viewer) ──► agentmemory:3111 (REST)

Person's browser, chat turn ──► PHP AgentMemoryClient ── Bearer, agentId = user:<id> ──► agentmemory:3111
Coding agent ── API key ──► /mcp ──► PHP (same client)
```

### 3.2 Rules for every step

1. With the bundled container, Synaplan holds the only key. The container
   publishes no port; the app reaches it on the compose network or through the
   cluster Service. A server the operator already runs has other key holders
   (§4.6).
2. Every request Synaplan makes for a person carries
   `agentId = synaplan:<install>:user:<id>` from the signed-in account
   (§3.3). A client cannot choose or override it. A delete reads the entry
   first and refuses one with another `agentId`.
3. People reach five operations through Synaplan: save, search, list, delete
   their own, export their own. Graph, lessons, profile, audit, import, mesh
   and the rest stay in the console, because the README lists no per-agent
   filter for them (§1, §9 U2).
4. The console is the only way to everything: administrators only, each
   opening audited.
5. AgentMemory down changes nothing else. Chat answers without the block, the
   Memories tab says so in one sentence, a tool call returns a tool error.

### 3.3 Names

| Thing | Name |
| ----- | ---- |
| Compose profile, service, volume, module id | `agentmemory`, `agentmemory`, `agentmemory_data`, `agentmemory` |
| Choice in the project `.env` | `SYNAPLAN_AGENTMEMORY=yes`, `connect` or `no` |
| App environment | `AGENTMEMORY_URL`, `AGENTMEMORY_SECRET`, `AGENTMEMORY_CONSOLE_UPSTREAM_ADDR`, `AGENTMEMORY_CONSOLE_HOST` |
| Settings, BCONFIG group `AGENTMEMORY` | `ENABLED` (who may use it; a group policy key), `CHAT_RECALL`, `CONSOLE_ENABLED` |
| Environment pin | `FEATURE_AGENTMEMORY_ENABLED` (`FeatureFlagEnv`) |
| API key scopes | `agentmemory:read`, `agentmemory:write` |
| A person's scope | `agentId` = `synaplan:<install>:user:<id>`. `<install>` is a random id written once (BCONFIG `AGENTMEMORY.INSTALL_ID`, insert-if-missing), so two installs on one server never share a scope. `project` = the client's project name, `synaplan` for chat |
| Copy | "Agent memory" for people; "AgentMemory" for the product in admin and install text |

## 4. Installation

### 4.1 Developer stack and `make up` (AM1)

What the developer sees, once:

```
$ make up
AgentMemory keeps what your coding agents and chats should remember, in its
own container next to Synaplan (about 600 MB to download, about 200 MB of
memory). Its engine is licensed under the Elastic License 2.0.
Change this later with `make agentmemory-on` or `make agentmemory-off`.
Add AgentMemory? y = add it here, c = connect a server you already run [y/c/N] y
AgentMemory added. Its secret is in .env and it starts with the stack.
Administrators find it under Admin → AI infrastructure → Agent memory.
```

With `c`, the script asks for the address and the secret instead (§4.6).

- The question lives in `scripts/optional-services.sh`, which
  `scripts/compose-up.sh` sources, so a root test can drive it without Docker.
- It is asked only when all of these hold: the compose file defines the
  service (`docker compose --profile agentmemory config --services` lists it);
  `SYNAPLAN_AGENTMEMORY` is set neither in the shell nor in the project `.env`;
  stdin and stdout are a terminal; `CI` is unset.
- The answer goes to the project `.env` (ignored by git) as
  `SYNAPLAN_AGENTMEMORY=yes`, `connect` or `no`. With yes, `agentmemory` joins
  `COMPOSE_PROFILES` (existing profiles kept, no duplicate), and
  `AGENTMEMORY_SECRET` is generated with `openssl rand -hex 32` when missing.
  The secret is never printed.
- A run without a terminal (CI, a pipe) never asks and never writes a choice;
  the next interactive `make up` asks.
- `SYNAPLAN_AGENTMEMORY=yes make up` (or `no`) answers without the question.
  `make agentmemory-on` and `make agentmemory-off` change the choice later and
  recreate backend, worker and scheduler. Off keeps the volume;
  `make agentmemory-purge` deletes it after a typed confirmation.
- A `COMPOSE_PROFILES` exported in the shell wins over `.env` (Compose rule).
  The script says so and prints the line to add.
- Whenever the profile is active and the secret is missing (for example
  `COMPOSE_PROFILES=agentmemory make up`), the script writes the secret first.
  Without a secret the container refuses to start anyway (§1.1).

`docker-compose.yml`:

```yaml
agentmemory:
  image: ghumarerohit/agentmemory:0.9.35@sha256:f544ccb0…   # full digest in the file
  container_name: synaplan-agentmemory
  profiles: [agentmemory]
  restart: unless-stopped
  environment:
    AGENTMEMORY_SECRET: ${AGENTMEMORY_SECRET:-}
    AGENTMEMORY_VIEWER_HOST: 0.0.0.0
    VIEWER_ALLOWED_HOSTS: agentmemory:3113
    III_TELEMETRY_ENABLED: "false"
  volumes:
    - agentmemory_data:/data
  # No ports: Synaplan is the only way in. Health check: the image's own
  # GET /agentmemory/livez.
```

- Compose uses the project `.env` only to fill `${…}` in the compose files;
  the app services load `backend/.env`. So backend, worker and scheduler get
  all four values explicitly: `AGENTMEMORY_URL: ${AGENTMEMORY_URL:-}`,
  `AGENTMEMORY_SECRET: ${AGENTMEMORY_SECRET:-}`,
  `AGENTMEMORY_CONSOLE_UPSTREAM_ADDR: ${AGENTMEMORY_CONSOLE_UPSTREAM_ADDR:-}`
  and `AGENTMEMORY_CONSOLE_HOST: ${AGENTMEMORY_CONSOLE_HOST:-}`. The *connect*
  answer (§4.6) writes them to the project `.env` and reaches the app this way.
- For the bundled service, the start command exports
  `AGENTMEMORY_URL=http://agentmemory:3111` when `COMPOSE_PROFILES` contains
  `agentmemory` and `AGENTMEMORY_URL` is empty, the way `local-ai` sets
  `OLLAMA_BASE_URL` (`docker-compose.yml`, lines 485–487). An address given
  explicitly always wins.
- The boot page lists the companion (`agentmemory=agentmemory:3111` in
  `BOOT_STATUS_COMPANIONS`) with a block that names the on and off commands
  (`_docker/frontend/boot-status/`).
- `.env.example` gets `SYNAPLAN_AGENTMEMORY` and the four values, empty. That
  also keeps `scripts/check-project-env.sh` quiet about them: it never reports
  a name listed there. The CI overlay
  (`docker-compose.minimal.yml`, `backend/.env.minimal`,
  `scripts/minimal-module-env.sh`) keeps `AGENTMEMORY_URL` empty, so
  `app:modules:list --assert-none-configured` stays green.

### 4.2 `install.sh` (AM1 try mode, AM2 server mode)

- New flags `--agentmemory` and `--no-agentmemory`. With a terminal, the same
  question through the script's `ask()`, which reads `/dev/tty`, so
  `curl … | bash` works. `--yes` alone keeps the default *no*;
  `--yes --agentmemory` adds it.
- Try mode passes `SYNAPLAN_AGENTMEMORY` to `compose-up.sh`, which writes it.
  There is no second question.
- Server mode adds `agentmemory` to `COMPOSE_PROFILES` in `deploy/.env`.

### 4.3 Self-hosted server (AM2)

- `deploy/compose.yaml` gets the service under the profile.
  `x-app-environment` passes the four values of §4.1 to every app role.
  `x-app-command` exports the bundled `AGENTMEMORY_URL` from the profile list
  only when no address is set, as it does for `compute`.
- `deploy/scripts/lib.sh` gets `ensure_agentmemory_secret` next to
  `ensure_compute_token`: `openssl rand -hex 32` into
  `deploy/data/agentmemory.secret` (mode 0600), read by the app and the
  sidecar.
- Backups take the volume at the same recovery point as SQL, Qdrant and the
  uploads, restores put it back, and updates keep it (`docs/ADMIN.md`,
  Backups, Restore, Updates).

### 4.4 Chart (AM9, synaplan-charts)

AgentMemory ships no chart (§1). The `synaplan` chart gets an optional block,
off by default. The only value an operator sets is `agentmemory.enabled: true`.

```yaml
agentmemory:
  enabled: false
  image:
    repository: ghumarerohit/agentmemory
    tag: "0.9.35@sha256:f544ccb0…"   # full digest in the file
  persistence:
    size: 5Gi
    storageClass: ""
    existingClaim: ""
  secretRef:            # optional; otherwise generated once and kept
    name: ""
    key: ""
  resources:
    requests: { cpu: 100m, memory: 256Mi }
    limits: { memory: 1Gi }
```

- A Deployment with one replica and `strategy: Recreate` (the volume is
  ReadWriteOnce), a ClusterIP Service for 3111 and 3113, and a PVC, as `tts`
  does (`templates/tts-*.yaml`).
- The Secret is generated once with `lookup` and `randAlphaNum` and kept with
  `helm.sh/resource-policy: keep`, as `c2paSigner` does
  (`templates/c2pa-token-secret.yaml`).
- `synaplan.env` gives web, worker and scheduler `AGENTMEMORY_URL`,
  `AGENTMEMORY_SECRET` (a `secretKeyRef`), `AGENTMEMORY_CONSOLE_UPSTREAM_ADDR`
  and `AGENTMEMORY_CONSOLE_HOST`. The keys join `$managed`
  (`templates/_helpers.tpl`, line 736), so a raw `env` entry cannot set them a
  second time. The sidecar gets `VIEWER_ALLOWED_HOSTS=<fullname>-agentmemory:3113`.
- No Ingress change: the console is served through the web pod's Caddy on the
  same host.
- The image starts as root and drops to uid 1000 (§1); the pod sets
  `fsGroup: 1000`. A namespace that enforces `runAsNonRoot` needs our own
  image (§0 #2).
- Tests: `charts/synaplan/tests/agentmemory_test.yaml` (off: no documents; on:
  the four documents and the four keys on web, worker and scheduler; an
  existing `secretRef` is used; `external`: the keys and no sidecar), lint
  values with the block on, `make all`.
- Helmfile: `technical.synaplan.agentmemory.enabled: false`, the mapping in
  `helmfile/apps/synaplan/values-synaplan.yaml.gotmpl`, and `images.agentmemory`.
  The `opendesk` environment keeps it off (§0 #1, #2).

### 4.5 What is set where

| Value | Developer stack | Self-hosted server | Chart |
| ----- | --------------- | ------------------ | ----- |
| The choice | `.env` `SYNAPLAN_AGENTMEMORY` and `COMPOSE_PROFILES` | `deploy/.env` `COMPOSE_PROFILES` | `agentmemory.enabled` |
| Secret | `.env` `AGENTMEMORY_SECRET` | `deploy/data/agentmemory.secret` | Secret `<fullname>-agentmemory` |
| `AGENTMEMORY_URL` | from the profile | from the profile | `http://<fullname>-agentmemory:3111` |
| Console upstream and host | default `agentmemory:3113` | default `agentmemory:3113` | `<fullname>-agentmemory:3113` |
| Who may use it | seeded: everyone (§0 #3) | same | same |
| Chat recall, console | seeded: on | same | same |
| An existing server instead (§4.6) | `.env` `AGENTMEMORY_URL`, `AGENTMEMORY_SECRET` | `deploy/.env` `AGENTMEMORY_URL`, `deploy/data/agentmemory.secret` | `agentmemory.external.url`, `agentmemory.external.secretRef` |

### 4.6 A server the operator already runs (AM1–AM3, AM9)

Synaplan reaches AgentMemory only through `AGENTMEMORY_URL` and
`AGENTMEMORY_SECRET`. A server that already runs, on the same machine or
elsewhere, can therefore replace the container for chat recall, the tools for
coding agents, the Memories tab and account deletion. W3 used the server from
W1 this way, from a container.

- **Choosing it.** The install question gets a third answer, `c` for
  *connect a server you already run*. It asks for the address and the secret
  once, reads the secret without echo, and writes `AGENTMEMORY_URL` and
  `AGENTMEMORY_SECRET` instead of the profile: to `.env` on the developer
  stack, to `deploy/.env` and `deploy/data/agentmemory.secret` on a server.
  `install.sh` takes `--agentmemory-url` and reads the secret from the
  environment. The chart takes `agentmemory.external.url` and
  `agentmemory.external.secretRef` instead of `agentmemory.enabled`.
- **Later, in the admin area.** An install that answered *no* has no Agent
  memory tab (§5.2), but Admin → System status lists AgentMemory as not
  installed, and that row offers **Connect a server you already run**: address,
  secret, **Test connection**. The secret is stored encrypted in BCONFIG and
  counts without a restart, as `FeatureModuleInterface::isConfigured()`
  allows; the tab of §5.2 appears and keeps the form. A value in the
  environment wins, and the form then shows it read-only.
- **Reachable from the backend.** The address is what the backend container
  dials. W3: a server bound to `127.0.0.1` on a developer's machine answered
  from a container through `host.docker.internal` (Docker Desktop). On a Linux
  server that bind is expected not to be reachable from containers (§9 U9);
  there AgentMemory runs in Docker on Synaplan's network, or behind HTTPS.
- **HTTPS.** The secret travels with every call. Synaplan refuses `http://`
  except for the bundled service, loopback and `host.docker.internal`, as
  AgentMemory's own clients refuse to send the secret over plain HTTP to a host
  that is not loopback (S1).
- **A shared store.** Everyone who holds that server's secret (the operator's
  own coding agents, other tools) can read the entries Synaplan stores there.
  The entries already on the server stay invisible to people, because every
  request carries a Synaplan scope, and they show in the console. The admin tab
  names the server and says so. The installation id in each scope (§3.3) keeps
  two Synaplan installs on one server apart.
- **Version.** Synaplan does not pin an external server. The status row shows
  its version and warns when it is outside the versions the contract test
  covers (§8).
- **Console.** It works when that server's viewer is reachable from Synaplan's
  edge and accepts the `Host` Synaplan sends, set with
  `AGENTMEMORY_CONSOLE_UPSTREAM_ADDR` and `AGENTMEMORY_CONSOLE_HOST` in the
  environment. W3: the viewer of a server bound to loopback refuses the dialed
  host (403) and answers `Host: localhost:3113` without asking for a secret,
  because a loopback viewer adds the secret itself. Every caller that reaches
  such a viewer can read everything: acceptable on a developer's machine, not
  on a server. Deployments that keep the viewer private (the Railway and Render
  templates, S12) get no **Open console**. Neither does a server connected only
  through the admin form, because Caddy reads the environment.
- **License.** Synaplan ships no part of the Elastic License engine in this
  mode; whoever runs the server runs it under that license (§0 #1).
- **Changing the server.** Entries stay on the server that holds them;
  Synaplan does not move them. The previous server stays on Synaplan's list of
  servers with its secret reference (§6.5), so a later account deletion still
  reaches it. The status row lists every earlier server that may still hold
  entries. An administrator retires one, with an audit entry, after its
  entries are purged or when it is gone for good.
- **Deletion and backups.** The purge of §6.5 is the same. The server's own
  backups and retention are the operator's.

## 5. Administration

### 5.1 Status (AM1)

`AgentMemoryModule` (`App\Module\Sidecar`, shaped like `SearxngModule`) is
configured when `AGENTMEMORY_URL` and `AGENTMEMORY_SECRET` are set, in the
environment or through the admin form (§4.6). `status()`
asks `GET /agentmemory/livez`, then with the bearer `/agentmemory/health`
(version) and `/agentmemory/counts`, two seconds each. Admin → System status
(`FeatureStatusView`) shows the row with version, health and whether the
server is the bundled container or an external host, and the docs link
`modules/agentmemory`. `routeNames()` lists the people routes
(`api_agentmemory_*`), so they answer 404 `feature_not_configured` when the
module is absent and its gate is on. The runtime configuration gains
`modules.agentmemory` and `features.agentMemory`, the latter resolved for the
signed-in person.

### 5.2 Who can use it (AM3)

Admin → AI infrastructure → **Agent memory**, a tab next to Research
(`frontend/src/constants/operateSettings.ts`), shown only when the module is
configured:

```
┌ AI infrastructure → Agent memory ─────────────────────────────────────┐
│ AgentMemory 0.9.35 · Running · 1,204 memories          [Open console] │
│                                                                       │
│ Who can use agent memory                                              │
│  ( ) No one            Nothing is saved or recalled. Entries stay.    │
│  (•) Everyone                                                         │
│  ( ) Selected groups   [ Engineering · company login × ] [+ Add group]│
│      Members save and recall from their coding agents and in chat.    │
│                                                                       │
│ [x] Use agent memory as a source in chat                              │
│ [x] Console for administrators                                        │
│     Administrators can read every person's agent memory there.        │
│     Each opening is recorded in the audit log.                        │
└───────────────────────────────────────────────────────────────────────┘
```

- The page writes through existing pieces: the instance row
  `AGENTMEMORY.ENABLED` (owner 0), and group rows in `BGROUPCONFIG` through
  `GroupPolicyService`, which audits `policy.set`. *No one* is `0` and locked,
  because a locked instance row wins over groups. *Everyone* is `1`.
  *Selected groups* is `0` plus `1` on each chosen group; booleans merge with
  OR (`PolicyAllowList::mergeRule`).
- `AGENTMEMORY.ENABLED` joins `PolicyAllowList::FEATURE_KEYS`, so People →
  Policies shows the same switch per group, and both pages write the same
  rows. The page reads the rows back; a mix it did not write shows as *Custom,
  set in People → Policies* with a link.
- Resolution is `LayeredConfigResolver`'s: environment pin, then the person's
  row, then the merged group rows, then the instance row. It applies to every
  way in: password session, company-login session, OIDC bearer and API key.
- Company login: the token's group claim (`IAM.DIRECTORY_GROUPS_CLAIM`,
  default `groups`) becomes directory groups at every sign-in
  (`DirectoryGroupSync`). The group picker offers them next to manual groups.
  Administrator rights come from `OIDC_ADMIN_ROLES` as today
  (`OidcUserService::syncRoles`), so a company-login administrator opens the
  console the same way.
- *Selected groups* needs groups and policies switched on
  (`IamConfig::isGroupPoliciesEnabled`). Otherwise the option says so and links
  to People.
- `FEATURE_AGENTMEMORY_ENABLED=0` pins it off for the whole install.
- A person who loses access keeps the stored entries. The memories export and
  account deletion still cover them, and an administrator can delete them in
  the console.
- Failure copy: "The change was not saved. Agent memory stays available to
  everyone. Try again." (with the state that was kept).
- The dev realm (`_docker/keycloak/setup.sh`) gets a group
  `synaplan-agentmemory` with `testuser`, and the group-membership mapper if
  the realm lacks it, so `npm run test:e2e:oidc` walks the group path.

### 5.3 Console with the Synaplan sign-in (AM4)

The access token lives five minutes (`TokenService::ACCESS_TOKEN_TTL = 300`).
A console that checked it would show AgentMemory's secret form after five
minutes, so the console gets a session of its own:

1. **Open console** calls `POST /api/v1/admin/agentmemory/console/session`.
   The endpoint checks the signed-in session, administrator rights, the module
   and `CONSOLE_ENABLED`; writes a random id to Redis for eight hours; sets
   the cookie `synaplan_agentmemory_console` (HttpOnly, `Path=/agentmemory/`,
   `SameSite=Strict`, Secure outside development); records
   `agentmemory.console.opened`; and the page opens `/agentmemory/viewer` in
   a new tab.
2. Caddy (`_docker/backend/Caddyfile`, next to `/connection/*` and
   `/voice/ws*`):

   ```
   handle /agentmemory/* {
   	forward_auth 127.0.0.1:80 {
   		uri /api/v1/admin/agentmemory/console/authorize
   	}
   	reverse_proxy {$AGENTMEMORY_CONSOLE_UPSTREAM_ADDR:agentmemory:3113} {
   		header_up Host {$AGENTMEMORY_CONSOLE_HOST:agentmemory:3113}
   		header_up Authorization "Bearer {env.AGENTMEMORY_SECRET}"
   		header_up -Origin
   		header_up -Cookie
   		flush_interval -1
   	}
   }
   ```

   `/agentmemory/viewer/events` joins `@not_streaming`, so live events are not
   buffered by compression. Vite proxies `/agentmemory` in the developer stack.
3. `GET /api/v1/admin/agentmemory/console/authorize` answers 204 only when the
   console cookie names a live Redis entry, its account is still an active
   administrator, the module is configured and `CONSOLE_ENABLED` is on. For a
   method other than GET, HEAD or OPTIONS it also needs
   `Sec-Fetch-Site: same-origin`. Otherwise Caddy forwards nothing: the page
   itself (`X-Forwarded-Uri` = `/agentmemory/viewer`) gets a redirect to the
   admin tab, every other request 401, a missing module 404.
4. The authorize path needs a firewall of its own. The `api` firewall
   (`backend/config/packages/security.yaml`, lines 53–68) knows only the
   existing authenticators, and the access rule for `^/api` demands full
   authentication. Without its own firewall, an expired access cookie would
   end the request before the Redis check, and the eight-hour session would
   be worth five minutes. AM4 adds a stateless firewall for exactly this path,
   placed before `api` like `wopi`, whose only authenticator reads the console
   cookie, with an access rule for administrators. The session endpoint of
   step 1 stays on `api` and accepts the browser session only, no API key and
   no query token.
5. The console session ends when the account signs out
   (`AuthController::logout`), uses *Log out everywhere*
   (`AuthController::revokeAll`, which today revokes refresh tokens and cloud
   grants), resets its password (`AuthController::resetPassword`), is locked or
   deleted, or loses administrator rights. The store keeps the session ids per
   account, so each of these paths removes them in one call. `authorize` also
   runs `AccountStatusChecker` and the administrator check on every request.

`{env.AGENTMEMORY_SECRET}` is read per request, so the secret is not part of
Caddy's configuration, and Caddy logs `Authorization` as `REDACTED` (W2). The
native app hides **Open console**: it has no browser session.

### 5.4 Audit

| Event | When |
| ----- | ---- |
| `agentmemory.settings.updated` | Who may use it, chat recall or the console changed (old → new) |
| `policy.set` | A group row changed (existing event) |
| `agentmemory.console.opened` | **Open console** |
| `agentmemory.erased` | An account's entries were deleted (count) |

## 6. People

### 6.1 Journeys

Every `ota-candidate` step names its journey and meets the five exit points
of `docs/UX_CONTRACT.md` §6: walked in the browser; found in ten seconds;
consequence copy in all five locales; empty, error and flag-off states; dark,
V2 and 320 px.

**J-AM-1, a person (AM5–AM7).** Ada uses Claude Code and Synaplan.

1. Apps → API & developers: she creates a key with *Agent memory: read and
   write* and *MCP server*. Apps → Claude Code shows the MCP address and a
   copy block.
2. In Claude Code she says: "Remember that invoices are exported on the third
   working day." The agent calls `agentmemory_save`; Synaplan stores it under
   her account.
3. A week later she asks Synaplan chat when invoices are exported. The answer
   uses the entry, and an *Agent memory* chip opens it.
4. Account menu → Memories → **Agent memory**: the entry with its source
   (agent and project) and date, **Delete** with an Undo toast, **Export**.
5. Stopping has three different meanings, and the copy says which one a
   control does:
   - **Her entries.** **Delete** or **Delete all** removes what is stored. Her
     agents can still save new entries.
   - **One agent.** Revoking its key stops that agent at its next call. Chat
     recall, her other keys and the tab stay.
   - **The feature.** An administrator removes her group or turns agent memory
     off. Chat recall, the tools and the tab stop at the next call. Stored
     entries stay until she or an administrator deletes them, and the memories
     export still includes them.

   Her memories switch in the settings stops recall in chat only; her agents
   can still save.

**J-AM-2, an administrator (AM1, AM3, AM4).** Install with *yes* → Admin →
System status shows AgentMemory running → AI infrastructure → Agent memory →
*Selected groups* → Engineering (company login) → a member sees the tab, a
non-member does not → **Open console** → the console opens without a secret
form → People → Audit shows the opening.

**J-AM-3, a developer (AM1).** `make up` asks once; `make agentmemory-off`
removes it and keeps the volume; `make agentmemory-on` brings it back with the
same entries.

### 6.2 Memories page (AM5)

- Account menu → Memories gets a tab **Agent memory** when
  `features.agentMemory` is true. It is a new component; `MemoriesView.vue`
  (616 lines) only mounts it. It shows a list (newest first, 50 per page),
  search, source, date, **Delete** (Undo toast), **Delete all** (`useDialog`
  confirmation) and **Export** (JSON).
- Routes, with OpenAPI annotations and generated Zod schemas:
  `GET /api/v1/user/agentmemory`, `POST /api/v1/user/agentmemory/search`,
  `DELETE /api/v1/user/agentmemory/{memoryId}`,
  `DELETE /api/v1/user/agentmemory`, `GET /api/v1/user/agentmemory/export`.
  `{memoryId}` gets a `RouteAccessProbe` test: another account's id answers
  404.
- Empty state: "Nothing saved yet. Your coding agents save here through
  Synaplan." with one button, **Connect a coding agent** (Apps → Claude Code).
- AgentMemory unreachable: "Agent memory cannot be reached right now. Nothing
  was changed. Try again in a minute."

### 6.3 Chat (AM6)

- `AgentMemoryContextLoader` runs in
  `ChatTurnContextLoader::withPersonalContext()` next to memories, feedback and
  digests. It runs when the module is configured, `AGENTMEMORY.ENABLED` and
  `CHAT_RECALL` are true for the person, and the person's memories are on. It
  stays off where `ChatMemoryContextLoader::loadMemories()` stays off: the
  widget channel, the `disable_memories` option and the project wall.
- One `POST /agentmemory/search` (full entries within a budget) with the
  person's `agentId` and a timeout of 800 ms. A failure or timeout leaves the
  block out and is logged.
- The prompt block `## From your agent memory` numbers the entries of the turn
  as `[AgentMemory:n]`. The message stores which entry each number names, so
  the chips look the same after a reload, as the `[eN]` web sources do.
- SSE event `agentmemory_loaded` and a processing-timeline chip. The marker
  chips come from a new `frontend/src/components/chat/refs/AgentMemoryRef.ts`;
  `MessageText.vue` (1,330 lines) only calls it, as it calls `DocRefPill.ts`.
- No classifier or sorter change, so the routing snapshots do not drift.

### 6.4 Coding agents (AM7)

- MCP tools `agentmemory_save`, `agentmemory_search`, `agentmemory_list` and
  `agentmemory_delete`, listed when the person may use agent memory and the key
  holds the scope (§0 #9). The REST routes of §6.2 serve scripts.
- `McpServerFactory` is frozen in `backend/tests/Architecture/sizeRatchetBaseline.json`
  (1,128 lines, 21 constructor parameters). AM7a adds a tagged tool-contributor
  interface and moves one existing tool family behind it, so the constructor
  does not grow. AM7b adds the agent memory tools as a new contributor.
- Every save is redacted in Synaplan before it reaches AgentMemory, because
  the pinned `remember` stores what it gets (§1, Privacy). One redactor masks
  provider keys, bearer and basic credentials, private-key blocks, credentials
  in URLs and `key=value` secrets. It is built from the patterns that
  `App\Service\Tool\ApprovalArgsRedactor` and `App\Observability\EventScrubber`
  already use, and AM7b tests it with one corpus of credential shapes.
- Limits: rate limiter `agentmemory_writes` at 60 per minute per person, 8 KiB
  per entry, 5,000 entries per person (checked on save through the list total),
  `project` at most 100 characters. AM7b may adjust the numbers.
- Synaplan's own `memory_search` and `memory_add` stay. The tool descriptions
  say which store each one uses.

### 6.5 Account deletion and export (AM5)

- AgentMemory holds the only copy of these entries. A failed Qdrant purge
  "only leaves orphaned vectors" (`MemoryEraser`); a failed purge here would
  leave a deleted person's memories behind. An after-commit message alone is
  not enough: `UserDeletionService::runCleanups()` logs and swallows a failure
  after the commit, and the Messenger transports are Redis, outside the
  database transaction.
- Synaplan keeps a list of every server it has stored entries on: the bundled
  container or an external address, each with a reference to its secret
  (stored encrypted, like the secret of the admin form) and the dates of first
  and last use (§0 #11). When the address changes, through the form or in the
  environment (noticed at start), the previous server stays on the list.
  An administrator retires a server, with an audit entry, after its entries
  are purged or when it is gone for good.
- `AgentMemoryEraser` (`UserDataEraserInterface`, `covers(): []`) writes one
  purge intent per server on the list that is not retired, inside the deletion
  transaction. Each intent names the person's scope (`agentId`) and its
  server. After the commit the eraser dispatches
  `PurgeAgentMemoryForUser(intentId)`, and a scheduler sweep every ten minutes
  picks up every intent still open. The handler purges on the intent's own
  server, never on the server connected now: it pages through
  `GET /agentmemory/memories?agentId=…` and forgets each id. It is
  idempotent, closes the intent only when that list is empty, and then records
  `agentmemory.erased`. A server that is down delays the purge; it does not
  skip it. The status row lists open intents.
- Without the list, two orders of events would leave entries behind: entries
  saved on server A, a switch to server B, then the deletion (nothing would
  point at A); or a deletion while A is down, then a switch to B (B's empty
  list would close the intent).
- AM5 tests the recovery: the dispatch after the commit fails, and the sweep
  still purges; entries saved on A, a switch to B, then the deletion, and A is
  purged; a deletion while A is down, then a switch to B, and the intent stays
  open until A is purged. `UserErasureCoverageTest` gets the eraser in its
  order.
- The memories export (`GET /api/v1/user/memories/export`) gains an
  `agentMemory` section.
- Whether `forget` also removes earlier versions, audit entries and index terms
  is not verified (§9 U1). AM5 checks it on a store dump before it ships.

## 7. Steps

Every step is one branch and one pull request in the named repository, green
before the next starts (root `AGENTS.md`). Docs change in the same pull
request as the code they describe.

| Step | Pull request | Repository | Release class | Gate beyond `make ci-local` and `make test-e2e-scope` | After |
| ---- | ------------ | ---------- | ------------- | ----------------------------------------------------- | ----- |
| AM0 | Decisions in §0; spike done (W1–W3) | — | — | — | — |
| AM1 | `feat: optional AgentMemory sidecar in the developer stack` — service, question with *connect* (§4.6), `make` targets, `.env.example`, boot page, `AgentMemoryModule` and its status row, `install.sh` try mode | synaplan | `no-app-impact`, `backend-only` | root test of the question (terminal, CI, preset, *connect*, existing profiles, secret never printed); `@minimal` unchanged; J-AM-3 walked, also against an existing server | §0 #1–#3, #8, #12 |
| AM2 | `feat: optional AgentMemory on self-hosted servers` — `deploy/compose.yaml`, secret file, `install.sh` server mode with *connect*, backup, restore, update | synaplan | `no-app-impact` | deploy tests; a fresh server install walked | AM1 |
| AM3 | `feat: choose who can use agent memory` — settings and seeder (installation id included), `PolicyAllowList`, admin tab with the form for an existing server and **Test connection**, routes, audit, runtime flag, Keycloak dev group | synaplan | `ota-candidate` | `FeatureFlagChainTest`, `AdminSwitchReachesMembersTest`, `AdminRoutesRequireAdminTest`; the `http://` rule of §4.6; Vitest; J-AM-2 up to the group; `npm run test:e2e:oidc` | AM1 |
| AM4 | `feat: open the AgentMemory console from the admin area` — console session, Caddy route, authorize endpoint, Vite proxy, button | synaplan | `ota-candidate` | PHPUnit: authorize with an expired access cookie and a live console cookie answers 204; without the console cookie, or with an API key or query token, 401; the console session ends on sign-out, *Log out everywhere*, password reset, lock, deletion and loss of administrator rights. E2E: the console opens without a secret form; a non-administrator gets 403 from **Open console** and no console; an install without the module answers 404. `make test-e2e-full` (the Caddyfile ships in the image) | AM3, §0 #7 |
| AM5 | `feat: see, export and delete your agent memory` — client, routes, tab, eraser, export | synaplan | `ota-candidate` | `RouteAccessProbe`, `UserErasureCoverageTest`; a failed dispatch after the commit is still purged by the sweep; entries on an earlier server are purged whether the switch came before or after the deletion; E2E; U1 checked | AM3, §0 #11 |
| AM6 | `feat: agent memory as a chat source` | synaplan | `ota-candidate` | E2E chip journey; Vitest for the marker | AM5, §0 #5 |
| AM7a | `refactor: tool contributors for the MCP server` | synaplan | `backend-only` | size ratchet does not grow | — |
| AM7b | `feat: agent memory tools for coding agents` — tools, scopes, Apps → Claude Code copy | synaplan | `ota-candidate` | MCP and scope tests; redaction corpus (no credential reaches AgentMemory); J-AM-1 walked | AM5, AM7a, §0 #4, #9 |
| AM8 | `docs: agent memory module page` | synaplan-docs | — | — | AM7b |
| AM9 | `feat: optional AgentMemory sidecar` — `agentmemory.enabled` or `agentmemory.external` | synaplan-charts | — | `make all` | AM2 |
| AM10 | Our own image (§0 #2) | synaplan | — | SBOM, signature, first start without network, start without root | §0 #2 |
| AM11 | Later: session capture from coding-agent hooks through a Synaplan gateway | synaplan | — | spike first (§9 U2) | §0 #4 |
| AM12 | Later: vectors and consolidation through Synaplan's `/v1` API | synaplan | — | — | §0 #6 |

New paths are already classified in `.github/mobile-impact-policy.json`
(`_docker/**`, `scripts/**`, `deploy/**`, `docker-compose*.yml`, `install.sh`
and `**/Makefile` are `no-app-impact`). New UI keys land in all five locale
files.

## 8. Risks

| Risk | Effect | Answer |
| ---- | ------ | ------ |
| One store, one key | A scoping bug in Synaplan shows one person another's entries | §3.2 rules 1–3; ownership checked on delete; scope tests on every route and tool; the console is admin-only |
| 0.x releases, about one a week | The endpoints Synaplan uses change shape | Digest pin; Renovate pull requests run the `@agentmemory` journeys; a contract test of the calls Synaplan makes |
| Personal Docker Hub account | Supply chain | Digest pin now; our own image (AM10) |
| Elastic License 2.0 engine | Sovereign editions and the hosted service | §0 #1 |
| First start needs network | Air-gapped installs fail on first start | Our own image with the workers built in (AM10) |
| Store growth | Disk | Per-person limit; PVC size; counts on the admin tab |
| A server the operator already runs | Other holders of its secret read people's entries; its version is not ours | The admin tab names the server and says so; installation id in every scope; version warning (§4.6) |

## 9. Not verified

| # | Question | Where it is answered |
| - | -------- | -------------------- |
| U1 | Does `forget` remove earlier versions, audit entries and index terms of an entry? | AM5, on a store dump |
| U2 | Which endpoints besides the four in §1 honour `agentId`? | AM11 spike |
| U3 | Does the store survive upgrades between 0.x releases? | Each Renovate pull request, with a populated volume |
| U4 | The request fields of `POST /agentmemory/search` (budget, limit) | AM6, from the generated REST reference (S8) |
| U5 | No outbound traffic after the first start while no provider is named | AM1, with a capture on the container's network |
| U6 | Search latency and memory with 10,000 entries | AM6 |
| U7 | Does offering agent memory on a hosted service fall under the hosted-service limitation of the Elastic License 2.0? | Legal review (§0 #1) |
| U8 | Does the image start under a restricted Pod Security Standard? Expected: no (§1, Process) | AM9 |
| U9 | Is a server bound to `127.0.0.1` on a Linux Docker host unreachable from Synaplan's containers, as expected? (W3 ran on Docker Desktop, where it was reachable) | AM1, on a Linux host |
| U10 | Which AgentMemory versions answer Synaplan's calls the same way (the range the version warning uses) | The contract test, AM5 |

## 10. Sources

All read on 2026-12-08.

| # | Source |
| - | ------ |
| S1 | AgentMemory README, `main` @ `041527b4c`: <https://github.com/rohitg00/agentmemory> |
| S2 | `gh api repos/rohitg00/agentmemory` (license, stars, owner type), its contributors and its file tree (`deploy/`, no chart) |
| S3 | Docker Hub tags of `ghumarerohit/agentmemory`: `0.9.35` digest `sha256:f544ccb0…`, 605 MB, amd64 and arm64; `0.9.32` on 2026-11-04 |
| S4 | `deploy/Dockerfile`: engine from `iiidev/iii:0.25.1`, `III_TELEMETRY_ENABLED=false`, health check |
| S5 | `deploy/runtime/entrypoint.sh` and `deploy/runtime/worker-compose.yaml`: root start and `gosu`, viewer on `0.0.0.0`, workers from `api.workers.iii.dev`, file store, Redis option |
| S6 | iii-hq/iii: README, License section; `engine/LICENSE` (Elastic License 2.0); `LICENSE.spdx` (`Apache-2.0 AND Elastic-2.0`, Motia LLC) |
| S7 | `.env.example`: providers off unless named, `EMBEDDING_PROVIDER=local` downloads its model, telemetry off unless set |
| S8 | `plugin/skills/agentmemory-rest-api/REFERENCE.md`: 148 REST endpoints, MCP routes |
| S9 | `src/viewer/server.ts`, lines as cited |
| S10 | `src/viewer/index.html`, lines as cited |
| S11 | `INSTALL_FOR_AGENTS.md`: ports, first boot, data directories |
| S12 | `deploy/README.md`: prebuilt image, `/data`, network on first start, the generated secret |
| S13 | `src/functions/remember.ts` @ `041527b4c`: the stored memory takes `content: data.content` (line 165); the file imports no privacy helper |
| S14 | `src/triggers/api.ts` @ `041527b4c`: `POST /agentmemory/remember` calls `mem::remember` (lines 1794, 1814) |

Synaplan facts cite their paths in place.

## 11. Not in this plan

- Agent memory on the hosted service: a separate decision after §0 #1.
- Quickstart, Coolify, Umbrel and CasaOS templates.
- Importing Claude Code transcripts, team sharing, mesh sync between
  instances, the Obsidian export.

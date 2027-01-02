> **[Main README](../README.md)** · **[Documentation Index](README.md)** · **Track 5: Developer & Contributor Guide (1/11)**  
> **← Previous:** [4.11 Meeting subtitles in Jitsi](OPENDESK_MEETING_NOTES.md) · **Next:** [5.2 Backend Architecture & Request Lifecycle →](ARCHITECTURE.md)

# Local Development Workflow

> **In this guide:** How to start and manage the local Synaplan development stack (`make up`), understand the Messenger `worker` and optional `FeatureModule` containers, run backend and frontend quality gates (`make ci-local`), and debug routing and async media jobs.

**On this page:**
- [Where a Change Goes](#where-a-change-goes) · [Service Management](#service-management) · [The `worker` Service (Async Jobs)](#the-worker-service-async-jobs)
- [Optional Feature Modules](#optional-feature-modules) — [Secure Compute](#secure-compute) · [Office Conversion](#office-conversion) · [Docling](#docling-extraction-optional) · [SearXNG](#searxng-web-search-optional) · [Keycloak OIDC](#keycloak-and-the-cloud-apps-optional) · [Redis](#redis-cache-sessions-locks-messenger-realtime)
- [Runtime Benchmarks (`make perf-runtime`)](#runtime-benchmarks) · [Code Quality, Backend, Frontend & Database Commands](#code-quality)
- [Git Workflow](#git-workflow) · [Useful URLs & Test Users](#useful-urls-development) · [Message Routing (Multi-Task)](#message-routing-multi-task)

---

## Where a change goes

| I want to… | Open |
| ---------- | ---- |
| Add an AI provider | [PROVIDERS.md](PROVIDERS.md). One class. One command for an OpenAI-compatible API. |
| Change a tool call | [ARCHITECTURE.md](ARCHITECTURE.md#tool-path). Chat, the APIs, Saved Tasks and MCP all use `ToolInvoker`. |
| Change a screen a person sees | [UX_CONTRACT.md](UX_CONTRACT.md). |

## Service Management

```bash
# Start all services: status page, then chat, then the remaining images
make up
# equivalent: ./scripts/compose-up.sh
# A plain `docker compose up -d` pulls every image before :5173 answers.
# `make up` pulls database, Redis and the backend before memories, spoken
# answers, office files and the dev tools.
# It also warns when the project .env (next to docker-compose.yml) replaces
# Docker defaults or holds app settings Compose never reads. That file is only
# for SYNAPLAN_*_PORT and compose overrides (.env.example); app settings go in
# backend/.env.

# Stop all services
docker compose down

# View logs (follow mode)
docker compose logs -f
docker compose logs -f backend    # specific service
docker compose logs -f worker     # async job consumer (Messenger)

# Restart a service
docker compose restart backend
docker compose restart frontend
docker compose restart worker
```

### The `worker` service (async jobs)

Async jobs — chat `ProcessMessageCommand`, re-vectorization, plugin installs, widget crawling, and the background media-render advancer (`AdvanceMediaJobCommand`) — run in the dedicated `worker` container, which consumes the Redis Streams transports (`async_ai_high`, `async_extract`, `async_index`, `async_project_files`, `async_project_files_bulk`) via `messenger:consume`. Without it, queued work never executes and the UI hangs on any "running in background" flow (including async video generation).

The worker boot script (`docker-compose.yml`) is **fail-fast**:

- If the `./backend` bind-mount is broken (no `bin/console`), it exits with `64` instead of looping forever on a silenced error (this used to hang the worker for hours unnoticed).
- The DB-ready wait is bounded to ~3 minutes and prints the actual SQL error every 10 retries.
- It logs the resolved `APP_ENV` on boot.
- It starts only once the backend is healthy, so `cache:warmup` never reads a `vendor/` that the backend's `composer install` is still writing.
- A Docker `healthcheck` probes for the live `messenger:consume` process every 30 s — `docker compose ps` reports `(unhealthy)` immediately if the consumer ever dies.

The worker **MUST run in the same `APP_ENV` as the backend container**. The `RedisService` prefixes every key with `synaplan:{env}:`, so a mismatch (e.g. backend `dev` / worker `prod`) silently splits the system in two: the worker consumes `AdvanceMediaJobCommand` messages but `findByKey()` reads the wrong namespace and returns `null`, leaving the job stuck in `queued` until the reaper times it out 20 min later. Local dev pins `APP_ENV=dev` for both in `docker-compose.yml` and `docker-compose-minimal.yml` (a host or project `.env` `APP_ENV` cannot change it); production uses `prod` for both (see `synaplan-platform/docker-compose.yml`).

After switching branches a `docker compose restart worker` is enough to pick up code changes (the entrypoint clears and re-warms the cache).

### Optional feature modules

Everything below this heading that is marked *optional* (Collabora, Docling,
SearXNG, the local TTS service, Ollama, the Higgsfield / Google AI / TheHive
providers, Stripe billing, mobile IAP, the WhatsApp channel) is a **feature
module**: a declared, self-describing part of the platform that the core must
run without. Each module declares the environment variables that configure it
(`backend/src/Module/**`), and the platform reports it in three places from
that one declaration — the admin feature-status page, the self-aware
capability inventory, and this command:

```bash
docker compose exec backend php bin/console app:modules:list           # table
docker compose exec backend php bin/console app:modules:list --json    # same shape as /api/v1/config/features → modules
docker compose exec backend php bin/console app:modules:list --assert-none-configured   # exit 1 if any module is configured
```

*configured* means the module's declaration is satisfied (e.g. `OFFICE_CONVERT_URL`
is set and not `disabled`); *healthy* means the configured service also
answered its health endpoint. Absent modules are never probed, so the command
is safe on a minimal stack — the `--assert-none-configured` flag is what the
minimal CI lane uses to prove the core carries no optional feature.

The CI overlay `docker-compose.minimal.yml` (on top of `docker-compose.test.yml`)
and `backend/.env.minimal` empty every decisive module env and pin
`FEATURE_MODULES_GATE_<ID>=true` so an absent module's routes answer the
uniform `404 feature_not_configured`. Apply the env as a **real process
environment** (`source scripts/minimal-module-env.sh`); Symfony dotenv will
not override keys already set by `.env.test`. Do not confuse this overlay
with `docker-compose-minimal.yml`, which is the product "cloud AI only"
install file.

To add a module: one descriptor in `backend/src/Module/`, the decisive env
keys in both overlay files (the architecture test fails if either is
missing), and never a second hand-written `isEnabled()` + feature-status
block.

### Secure compute

Short Python or Node file work for the AI. `make up` starts
the sidecar, builds the Python/Node runtimes from this repo, and turns the
feature on. PHP never talks to Docker. Never publish port 8080.

Hide it with `COMPUTE_URL=disabled` or `FEATURE_COMPUTE_ENABLED=false`.
Website fetches stay off (`COMPUTE.EGRESS_ENABLED`). See
[COMPUTE.md](./COMPUTE.md) and
[docs.synaplan.com — Secure compute](https://docs.synaplan.com/modules/compute).

### Office conversion

Office thumbnails, “Download as PDF”, inline preview, officemaker PDF output,
legacy-format analysis, and “Combine as PDF” need a **Collabora CODE** sidecar
(`collabora/code`). `make up` starts it with the stack (about 2 GB RAM).
`OFFICE_CONVERT_URL` defaults to `http://collabora:9980` (see
`backend/.env.example`). Override that for an external CODE, or set
`OFFICE_CONVERT_URL=disabled`. Stop the container with
`docker compose stop collabora`.

The lean file and the self-host file still keep it behind the `office` profile:

```bash
docker compose -f docker-compose-minimal.yml --profile office up -d
COMPOSE_PROFILES=office docker compose -f deploy/compose.yaml up -d
```

`GET /api/v1/config/runtime` then reports `features.officeConvertEnabled: true`.
The same sidecar can also open files in the editor. Dev compose publishes
Collabora on `127.0.0.1:9981` and sets `OFFICE_PUBLIC_URL` plus
`OFFICE_WOPI_URL`, so runtime config reports `features.officeEditorEnabled`
and a Word file in the Library has an **Edit document** button.
Leave either URL empty (or `disabled`) and the editor stays hidden;
conversion keeps working. The small stack gets the editor with three lines
in `.env`, and a Collabora you already run (Nextcloud, OpenCloud, your own
server) with two:
**[Edit Office Files in the Browser](OFFICE_EDITOR.md)**. Self-host does not
publish the editor until you set both URLs and an `aliasgroup1` that names
the WOPI host Collabora is allowed to call.
Admin **Settings → Features** (`/api/v1/config/features`) pings
`/hosting/capabilities`. Umbrel / AWS Marketplace / Elestio stay off unless
the operator opts in the same way.

If convert-to answers **HTTP 403**, the compose subnet is outside CODE’s
default `net.post_allow.host` list. Add
`--o:net.post_allow.host[0]=<compose subnet regex>` to the service
`extra_params` (do not publish port 9980).

This is **not** host `apt install libreoffice` and **not** the LibreOffice
binary Desktop looks for on the user’s PC. The PHP app talks only to
`OFFICE_CONVERT_URL` over HTTP.

### Docling extraction (optional)

PDFs with tables and two-column layouts extract more cleanly when the
**Docling** sidecar is running. It is **off by default**
(`profiles: [docling]`). Compose sets `DOCLING_BASE_URL=http://docling:5001`;
leave that empty in `.env` to keep Docling off. A down sidecar never fails
an upload — Tika stays the fallback. Enable Docling in
**Admin → AI infrastructure → Document reading** (add `docling` to the
document chain). URL, timeout and **Test connection** match Tika under
**Reading services → Docling** on the same tab. Then:

```bash
docker compose --profile docling up -d
```

The CPU image is about 4.4 GB and needs a few GB of RAM during OCR. There
is no `mem_limit` in this compose file (cgroup limits break some
sandboxes). GPU variants belong in `synaplan-platform`.

### SearXNG web search (optional)

Chat can use a **self-hosted SearXNG** instead of Brave. It is **off by
default** (`profiles: [searxng]`). Compose sets
`SEARXNG_BASE_URL=http://searxng:8080`; leave that empty in `.env` to
keep SearXNG off. Health is “URL set”, not a live probe — a down
sidecar fails that provider and the configured fallback (or an empty
result set) is used. Enable SearXNG in
**Admin → System configuration → Web search**. Then:

```bash
docker compose --profile searxng up -d
```

There is no published host port. JSON search is on in the tracked
`_devextras/searxng/settings.yml` (upstream defaults it off).

#### Troubleshooting stuck media jobs

The chat bubble for an async video shows `Auftrag läuft noch / Job still running` indefinitely:

1. **Is the worker healthy?** `docker compose ps worker` must show `(healthy)`. If not, check `docker compose logs worker` for the FATAL line.
2. **Did the message reach the queue?** `docker compose exec -T redis redis-cli XLEN async_index` should be ≥ 1 right after the request, then drop to 0 within a second when the worker picks it up.
3. **Is the job actually in Redis?** `docker compose exec -T redis redis-cli --raw KEYS 'synaplan:*:mediajob:*'` lists every active job and tells you which environment prefix is being used. A backend/worker env mismatch is visible here as two different prefixes.
4. **Re-arm a stuck job** without waiting for the reaper:
   `docker compose exec -T backend php bin/console app:media:advance-jobs <job_id>` (or `--all` for every active job).
5. **The reaper backstop** (`app:media:reap-jobs`) drives every stale / past-deadline job to `timed_out` with a localized error so no bubble hangs forever. The local `scheduler` service runs it every tick; `docker compose exec -T backend php bin/console app:media:reap-jobs` still works if you need it immediately.
6. **Saved Task schedules** (`app:saved-tasks:tick`) claim due tasks with a compare-and-set and a cross-node Redis lock (`saved-tasks-tick`). The local `docker-compose.yml` `scheduler` service (`SYNAPLAN_ROLE=scheduler`) runs it every minute in its own lane, so a long task run never holds up the reapers — same loop as self-host and production (see [Background jobs](ADMIN.md#background-jobs-scheduler)). Fire a due task by hand with `docker compose exec -T backend php bin/console app:saved-tasks:tick` if you do not want to wait for the next cycle. A due task whose owner has Saved Tasks off (per user, group policy or the global `SAVEDTASKS / ENABLED` row) moves to its next slot without running. Overview UI: **Channels → Saved Tasks**.

### Keycloak and the cloud apps (optional)

Organisation login (OIDC) and the local Nextcloud and OpenCloud stacks use the
**Keycloak** of the `oidc` profile. It is **off by default**:

```bash
docker compose --profile oidc up -d keycloak_certs keycloak keycloak_setup
```

`keycloak_setup` (`_docker/keycloak/setup.sh`) creates the realm `synaplan`
once per Keycloak container: the clients `synaplan-app`, `opencloud`,
`synaplan-opencloud` (token exchange) and `nextcloud`, and the users
`testuser`, `admin`, `demo`, `ada` and `bob`. Synaplan accepts the realm's
tokens with these lines in `backend/.env` — the values `docker-compose.test.yml`
uses — followed by `docker compose up -d backend worker scheduler`:

```bash
OIDC_CLIENT_ID=synaplan-app
OIDC_CLIENT_SECRET=test-oidc-secret
OIDC_DISCOVERY_URL=http://host.docker.internal:8080/realms/synaplan
```

Browsers reach Keycloak at `https://host.docker.internal:8443`: accept its
self-signed certificate once, and let `host.docker.internal` resolve to
`127.0.0.1` on the host. The Nextcloud stack (`make dev-up` in
`synaplan-nextcloud`) and the OpenCloud stack (`make docker-up` in
`synaplan-opencloud`) sign in through this realm. Check both with:

```bash
_devextras/testing/cloud-apps/env-check.sh --cloud nextcloud,opencloud --oidc
```

**Sign-in partners.** The same script adds three partner realms for
[sign-in partners](OIDC_PARTNERS.md): `alpha`, `beta` and `gamma`, each with
a confidential client `synaplan` (secret `test-partner-<realm>-secret`). The
users, all with the password `testpass123`, are `alice`, `arno` and `amy`
with the realm role `synaplan-partner-admin` (alpha), `bob` with the realm
role `administrator` and `carol` with the email of the seeded
`demo@synaplan.com` (beta), and `gina` (gamma). The partner realms are added
on a Keycloak that already has the realm `synaplan` too:
`docker compose --profile oidc up -d --force-recreate keycloak_setup`. Their
issuers are on Keycloak's HTTP port (`KC_PARTNER_FRONTEND_URL`), because a
partner's issuer must be the address the backend reads. Synaplan signs in
through alpha (a button on `/login`) and beta (only its link) with:

```bash
OIDC_PARTNER_ISSUERS='[{"slug":"alpha","name":"Alpha","issuer":"http://host.docker.internal:8080/realms/alpha","clientId":"synaplan","listed":true},{"slug":"beta","name":"Beta","issuer":"http://host.docker.internal:8080/realms/beta","clientId":"synaplan"}]'
OIDC_PARTNER_ALPHA_CLIENT_SECRET=test-partner-alpha-secret
OIDC_PARTNER_BETA_CLIENT_SECRET=test-partner-beta-secret
```

The journeys run with
`cd frontend && npm run test:e2e:oidc -- oidc-partners.spec.ts`.

**The partner hierarchy.** To try the [sales partner](PARTNERS.md) roles
locally, give alpha a manager role, put both partners under a distributor,
and switch the registry on. Add `"managerRole":"synaplan-partner-admin"` to
the alpha entry above, and:

```bash
PARTNERS='[{"slug":"alpha","name":"Alpha Schools","distributor":"demo@synaplan.com"},{"slug":"beta","name":"Beta Works","distributor":"demo@synaplan.com","managers":["bob@beta.example"]}]'
FEATURE_IAM_PARTNERS_ENABLED=true
```

Recreate the backend, the worker and the scheduler
(`docker compose up -d backend worker scheduler`). Then:

| Sign in as                                  | Role                         | Sees                                                 |
| ------------------------------------------- | ---------------------------- | ---------------------------------------------------- |
| `admin@synaplan.com` (password)             | Operator                     | Every partner, its people, its numbers               |
| `demo@synaplan.com` (password)              | Distributor of alpha and beta | Both partners with customer numbers, no account      |
| `amy` through Alpha                         | Manager by the role at alpha | Alpha's customers, read only                         |
| `bob` through `…/auth/partner/beta/login`   | Manager by email             | Beta's customers, read only                          |
| `alice` or `arno` through Alpha             | Customer                     | Nothing of the registry                              |

Take the role from `amy` in Keycloak (`http://localhost:8080`, realm alpha)
and the page is gone with her next token.

### OpenCloud and its MCP server (optional)

For `PLATFORM_LINKS_OIDC_CLOUD_MCP_URL`: a person signed in to Synaplan
through Keycloak asks in the chat and Synaplan looks into their OpenCloud,
without a second sign-in. The `opencloud` profile adds an OpenCloud and its
MCP server ([opencloud-mcp](https://github.com/opencloud-eu/opencloud-mcp),
built from a commit of its main branch: Keycloak needs a version after 0.2.0
that takes a token naming its client, opencloud-eu/opencloud-mcp#38) to the Keycloak of the
`oidc` profile:

```bash
docker compose --profile oidc --profile opencloud up -d --build \
  keycloak_certs keycloak keycloak_setup opencloud opencloud-mcp
```

`keycloak_setup` creates the client `opencloud-mcp` and sets the realm up
strictly, like a production one: no audience mappers for the MCP server, and
no client that sees every role of a person (Full Scope Allowed off for
Synaplan's client, OpenCloud's and the MCP server's). The roles
`opencloud/user` and `opencloud-mcp/user` (default roles here) reach a client
through the client scopes `opencloud` and `opencloud-mcp`, and Keycloak names
their clients as audiences by them. OpenCloud takes only tokens for itself
(`PROXY_OIDC_AUDIENCES`). A realm from before has none of this, so remove the
Keycloak container first. Then, besides the OIDC lines above, in
`backend/.env`, followed by `docker compose up -d backend worker scheduler`:

```bash
PLATFORM_LINKS_OIDC_CLOUD_TYPE=opencloud
PLATFORM_LINKS_OIDC_CLOUD_URL=https://host.docker.internal:9200
PLATFORM_LINKS_OIDC_CLOUD_CLIENT_ID=synaplan-opencloud
PLATFORM_LINKS_OIDC_CLOUD_MCP_URL=http://opencloud-mcp:8090/mcp
```

When that variable is empty, an administrator can save the same address on
**Manage → Connections → MCP Servers**. The saved address is used on the next
call, with no restart. A non-empty variable is shown there and cannot be
changed on the page.

OpenCloud is at `https://host.docker.internal:9200` (self-signed, like
Keycloak; `SYNAPLAN_OPENCLOUD_PORT` moves it, before `keycloak_setup` runs).
OpenCloud makes a person's account at their first request, also one that
comes through the MCP server; that very first call can fail while the account
and its personal space are made, the next one works. Upload a few albums as
MP3 into the personal space: Synaplan's Tika reads their tags into OpenCloud's
index. The stack of the `synaplan-opencloud`
repository uses the same port, so run one of the two.

Use a hosted model (a key in `backend/.env`: `ANTHROPIC_API_KEY`,
`OPENAI_API_KEY`, `GOOGLE_GEMINI_API_KEY`, `GROQ_API_KEY`, `CEREBRAS_API_KEY`;
the chat then offers that provider's model mix) or qwen3.8:27b on Ollama. The
planner (default model PLAN) writes the tool arguments: Qwen 3.8 27B gets the
nested aggregations right, gpt-oss-120b often plans a word search instead.

Name "OpenCloud" in the first question of a chat. A follow-up in the same chat
does not need to: a turn after one that used a connection is planned with it,
and the planner reads the calls that answered the turn before.

- "Which artists do I have in OpenCloud, and how many songs of each?" is one
  `search` call with an aggregation on `audio.artist`.
- "Which artist has the longest playing time in OpenCloud? Which has the most
  albums?" needs a nested aggregation. When the planner gets an argument
  wrong, OpenCloud names the mistake; the model for tool work (default model
  TOOLS, else PLAN) corrects the arguments once and the call runs again. The
  card shows "Searching again…", its details show the call that ran.
- "And sorted by playing time?" in the same chat lists every artist.

The same question without Synaplan in between, with the tools in full and a
tool loop (an app token: `POST /auth-app/tokens?expiry=2h` at OpenCloud,
signed in as the person):

```bash
MCP_URL=http://localhost:8090/mcp \
MCP_AUTH="Basic $(printf '%s' 'demo:<app token>' | base64 -w0)" \
OLLAMA_URL=http://localhost:11434 MODELS=qwen3.8:27b \
node _devextras/mcp-tool-loop-probe.mjs "Which artist has the longest playing time in OpenCloud? Which has the most albums?"
```

When it does not work:

- Synaplan plans with a server's tool list of the last five minutes; a refused
  call or a tool the list does not have reads it again. To plan with changed
  descriptions at once: `docker compose exec backend php bin/console cache:pool:clear cache.app`.
- `opencloud-mcp` does not start, "port is already allocated": another stack
  uses 8090 on this machine. Set `SYNAPLAN_OPENCLOUD_MCP_PORT=8091` in the root
  `.env`; Synaplan still reaches it as `http://opencloud-mcp:8090/mcp`.
- 401 from the MCP server: decode the `oidc_access_token` cookie. Its `aud` has
  to hold `https://host.docker.internal:9200/mcp` and `opencloud-mcp`.
- "OpenCloud refused the sign-in": the exchanged token lacks `openid`
  (`OPENCLOUD_MCP_OIDC_EXCHANGE_SCOPE`).
- The connection is there, a chat does not use it: **Apps → MCP Servers**
  lists "OpenCloud" for everyone signed in through Keycloak, and its test
  lists the server's tools. If that works, the rest is the planner.
- A search finds nothing: `docker compose exec opencloud opencloud search index --all-spaces`.

### Redis (cache, sessions, locks, messenger, realtime)

The backend uses **Redis** (`redis` service in Compose) as the canonical cross-node platform store. One Redis instance, five concerns:

| Concern | Where it's wired | Why Redis (vs alternative) |
|---------|------------------|----------------------------|
| Symfony Cache (`cache.app` + `cache.provider_status` / `cache.model_config` / `cache.user_config`) | `backend/config/packages/cache.yaml` | A node-local filesystem cache silently desyncs when ≥3 backend nodes are behind a load balancer (production setup). Redis keeps Stripe idempotency, WhatsApp dedupe, JWKS, CircuitBreaker, etc. consistent across the cluster. |
| **Native PHP sessions** (`Symfony\Component\HttpFoundation\Session\Storage\Handler\RedisSessionHandler`) | `backend/config/packages/framework.yaml` + `backend/config/services.yaml` | File-based sessions force sticky routing or silently log users out as they bounce between backend nodes. Prefix `synaplan_sess_`, TTL 7 days. |
| `LOCK_DSN` (cron-style commands, WhatsApp dedupe) | `backend/.env.example` | Cluster-wide mutex; `flock` would only synchronise one node. |
| **Async Messenger** transports (`async_ai_high`, `async_extract`, `async_index`, `async_project_files`, `async_project_files_bulk`, `failed`) | `backend/config/packages/messenger.yaml` | Redis Streams give blocking consumers + at-least-once delivery without amplifying writes across the Galera cluster. |
| Centrifugo realtime engine (logical separation through Centrifugo's own key prefix) | `_docker/centrifugo/config.json` | Cross-node WebSocket fan-out. |
| **Embedding cache** (`AiFacade::embed()` and `AiFacade::embedBatch()` share `embed.v1.*` keys, TTL 7 days) | `backend/src/AI/Service/AiFacade.php` | Same `(text, provider, model)` tuple is deterministic. `embedBatch()` looks up every input text individually against the same pool, sends only the misses to the provider as one batch call, and writes the new vectors back so a later `embed()` (or another batch) reuses them. The fallback path is intentionally NOT cached under the primary key — different model spaces must never mix. The chunks of a file are not cached: their vectors are in the index already. |

**phpredis (`ext-redis`)** is required by `symfony/redis-messenger` (the messenger consumer speaks the binary Redis protocol). Cache, sessions, locks, and the platform `App\Service\Infrastructure\RedisService` use **Predis** (pure PHP) and do **not** need it. The backend Docker image installs phpredis via `pecl install redis`. After pulling Dockerfile changes, **rebuild the backend image** so dev containers pick it up:

```bash
# Rebuild after Dockerfile changes
docker compose build backend && docker compose up -d backend

# Quick connectivity check inside the stack
docker compose exec redis redis-cli ping       # expects PONG

# Public health probe — reports `redis: { available, ... }`; returns 503
# in dev/prod if Redis is unreachable. PHPUnit reports `skipped: true`.
curl -sf http://localhost:8000/api/health | jq .redis
```

If you run PHP on the host without Compose, install Redis yourself (e.g. `brew install redis && brew services start redis`) and set `REDIS_DSN=redis://127.0.0.1:6379` in `backend/.env`. Without phpredis on the host, `composer install` will refuse to run unless you pass `--ignore-platform-req=ext-redis`; that's only safe if you do **not** plan to run `messenger:consume` from the host (cache + sessions still work via Predis).

**Production cutover note:** jobs that already sit in the legacy MariaDB `messenger_messages` table will **not** be auto-moved to Redis. Drain the queue (`messenger:consume … --limit=…`) or schedule a maintenance window before flipping `REDIS_DSN` in production.

### Connecting to services on the host

The backend container exposes **two** aliases for the Docker host (via `extra_hosts` in `docker-compose.yml`):

- `host.docker.internal` — Docker's standard cross-platform alias.
- `docker-host` — platform-compatible alias matching `synaplan-platform/docker-compose.yml`, so production-style env vars like `QDRANT_URL=http://docker-host:6333` work unchanged in dev.

Both resolve to the host gateway (`host-gateway`). Use `docker-host` in `backend/.env` if you want the same value to work in both dev and prod; use `host.docker.internal` if you're copy-pasting from generic Docker docs.

### Vector database (Qdrant)

Qdrant ships with the main compose file and starts automatically with `make up`.
The backend reaches it via `QDRANT_URL=http://qdrant:6333` (or `http://docker-host:6333` for production parity).
No extra repo or external service needed.

---

## Runtime benchmarks

`make perf-runtime` measures the running dev stack: health latency and runtime-config throughput on a temporary FrankenPHP worker (`:8090`), a slow `test-model` stream (`SYNAPLAN_TEST_PROVIDER_CHUNK_MS`, default 50), and the phase table from `app:perf:chat-stream` when that account's chat model is the test provider. It does not call a paid provider unless you pass `--with-providers`. The target prints a table, writes `backend/var/perf/runtime-<date>.json`, and exits non-zero when an in-force budget in `_devextras/perf/runtime/budgets.json` is missed. On the way out — including after a failure — it stops the extra FrankenPHP, deletes `var/cache/prod`, and revokes the temporary API key.

## Code Quality

```bash
# Run all checks (backend + frontend)
make lint

# Fix backend formatting (PSR-12)
make format

# Run all tests
make test

# Security audit
make audit
```

The bundled plugins are inside this gate. For a change under `plugins/`,
`make ci-local` runs php-cs-fixer, PHPStan and PHPUnit (`backend/tests/Plugin/`)
on their PHP, and ESLint, Prettier and the locale parity test on their
JavaScript, as CI does. [`plugins/README.md`](../plugins/README.md#checks-and-tests)
names the CI job for each check.

---

## Backend (PHP/Symfony)

```bash
# Enter backend shell
make -C backend shell

# Run migrations
make -C backend migrate

# Load fixtures
make -C backend fixtures

# Clear cache
make -C backend console -- cache:clear

# Static analysis
make -C backend phpstan

# Run specific test
docker compose exec backend php bin/phpunit tests/Controller/SomeTest.php
```

`make -C backend test` runs the full suite with ParaTest in four worker
processes, as CI does. Each worker gets its own copy of the test database
(`synaplan_test1` … `synaplan_test4`, rebuilt by
`scripts/clone-test-databases.sh` on every run), so tests do not see each
other's rows. Anything else a test writes is shared between workers: a file
under `var/` or `/tmp`, a Redis key, a port. Give such a resource a unique
name per test (`tempnam()`, `uniqid()`) instead of a fixed one. A single
file or a `--filter` still runs with `bin/phpunit` on `synaplan_test`. If a
test fails only in the full run, `TEST_PROCESSES=1 make -C backend test`
shows whether the order or the parallelism is the cause.

---

## Frontend (Vue/TypeScript)

All commands run inside Docker:

```bash
# Build app + widget
make -C frontend build

# Build widget only
make -C frontend build-widget

# Type checking
make -C frontend lint

# Run tests
make -C frontend test

# Regenerate API schemas (after backend changes)
make -C frontend generate-schemas
```

---

## Database

```bash
# Reset database (deletes all data!)
docker compose down -v
make up

# Run migrations
docker compose exec backend php bin/console doctrine:migrations:migrate

# Create migration
docker compose exec backend php bin/console doctrine:migrations:diff

# Access phpMyAdmin (login: synaplan_user / synaplan_password)
open http://localhost:8082
```

---

## Widget Development

```bash
# Build widget
cd frontend && npm run build:widget

# Test widget locally
# Open frontend/widget-test.html in browser
```

---

## Git Workflow

### Branch Naming
- `feat/description` - New features
- `fix/description` - Bug fixes
- `refactor/description` - Code improvements
- `docs/description` - Documentation

### Commit Format
```bash
feat: add new feature
fix: resolve bug in widget
refactor: simplify API client
docs: update installation guide
```

### Before Committing
```bash
make lint    # Check formatting
make test    # Run tests
```

---

## Useful URLs (Development)

| Service | URL |
|---------|-----|
| Frontend | http://localhost:5173 |
| Backend API | http://localhost:8000 |
| API Docs (Swagger) | http://localhost:8000/api/doc |
| phpMyAdmin | http://localhost:8082 (login `synaplan_user` / `synaplan_password`) |
| MailHog | http://localhost:8025 |
| Ollama | http://localhost:11435 |
| Collabora CODE | convert-to `http://collabora:9980` (compose network); editor http://localhost:9981 |
| Docling (profile `docling`, no published port) | `http://docling:5001` on the compose network |
| SearXNG (profile `searxng`, no published port) | `http://searxng:8080` on the compose network |

### GPU Support for Local AI Models

To use Ollama with your NVIDIA GPU, create a `docker-compose.override.yml`:

```yaml
services:
  ollama:
    runtime: nvidia
    environment:
      NVIDIA_VISIBLE_DEVICES: all
    deploy:
      resources:
        reservations:
          devices:
            - driver: nvidia
              count: all
              capabilities: [gpu]
```

Requires NVIDIA driver 550+ (for CUDA 13 compatibility with current Ollama images).

### Ollama model retention

`OLLAMA_KEEP_ALIVE` (default `24h`, set for the `ollama` service in
`docker-compose.yml`) controls how long models stay loaded in memory. Without
it, Ollama unloads `bge-m3` after 5 idle minutes and the next file search pays
a ~3.4s cold model load. Override it from the shell or root `.env`
(`backend/.env` is not read by compose interpolation); use `-1` to pin models
indefinitely at the cost of resident RAM.

---

## Test Users

These accounts are created by the database fixtures (`make -C backend fixtures`):

| Email | Password | Level | Verified |
|-------|----------|-------|----------|
| admin@synaplan.com | admin123 | ADMIN | Yes |
| demo@synaplan.com | demo123 | PRO | Yes |
| test@example.com | test123 | NEW | No |

### Hosting development: one test user per package

For work on the hosted edition (billing on, the packages EDU, CORE and PRO),
a development install has one account per package. Sign in as one of them to
see the package the way the person who holds it does.

| Email | Password | Package | Included budget per month |
|-------|----------|---------|---------------------------|
| edu@synaplan.com | edu123 | EDU | €3.00 |
| core@synaplan.com | core123 | CORE | €10.00 |
| pro@synaplan.com | pro123 | PRO | €20.00 |

- **Where they exist.** `app:seed` adds them at every start of the backend
  (`App\Seed\LocalTestAccountSeeder`), on an install that meets all four:
  it runs in `APP_ENV=dev`, `SEED_DEMO_DATA` is `true` (the development
  compose file sets it; `SEED_DEMO_DATA=false` keeps them out together with
  the demo users), billing is on (a Stripe key and at least one
  `STRIPE_PRICE_*` slot in `backend/.env`, see
  [Self-Hosted Billing](BILLING_SELFHOST.md)), and the database already has an
  account. Nothing is purged, so a database that is in use gets them too:
  `docker compose exec backend php bin/console app:seed`. Without billing
  every level has the same access, so they are not added.
- **Where they do not work.** Everywhere else, the live platform first of
  all. The seeder adds nothing outside `dev`. If a row reaches another
  database anyway (a restored dump, a wrong env file), two things close it
  there. `App\Security\LocalTestAccountGate` refuses every way to a session
  from the first request: no sign-in with the password, no token refresh, no
  API key, no impersonation by an administrator. At its next start the
  backend suspends the account (`app:seed` reports it), which also closes
  what runs without a session: its widget, its saved tasks, and mail or
  messages sent to it. The accounts are known by their origin (`system` /
  `localtest`; People → Users shows "Local test account"), not by their
  address, so a real account with the same address on another install is not
  affected.
- **Keep them test accounts.** Do not hand one to a person as a real
  account. Its origin stays with it, so it is refused and suspended on every
  install that is not a development install. A database that was started
  once outside `dev` comes back with the three accounts suspended: open them
  under People → Users, or delete them and run `app:seed`.
- **The budget.** It is the included usage budget of the package
  (`BSUBSCRIPTIONS.BCOST_BUDGET_MONTHLY`), read the same way as for a paying
  account. The table shows the values a new install is seeded with; a change
  to the plan row changes them. The account has no subscription, so its month
  is the calendar month. A chat turn is refused once the budget is used up
  while the budget gate is on (`CONFIG_SYSTEM_FLAGS_COST_BUDGET_GATE_ENABLED`,
  see [Configuration](CONFIGURATION.md)).
- **The default models.** Every account may use every model. The packages
  differ in the models they start on: EDU chats on `gpt-oss-120b` (Groq), CORE
  on GPT-6.1 Terra, PRO on Claude Opus 5.6, and each has its own models for
  images, video, speech and reading pictures (the table is in
  [Configuration](CONFIGURATION.md#seats-and-billing-billing), "Default models
  of a plan"). A package model is used when its provider key is set in
  `backend/.env`; without the key the default of the installation answers. On
  AI → Models a default that comes from the package is marked with its name,
  and "Reset to <package> defaults" removes the account's own choices.
- **No payment behind them.** The level is a grant from an administrator.
  There is no Stripe customer and no subscription. A checkout, a plan change
  or a budget reload started from one of them is a real call to the Stripe
  account of `backend/.env`: use a test-mode key before you click one.
- **Reset.** Delete the account under People → Users and run `app:seed`. It
  comes back with its package and its password.

`demo@synaplan.com` is not one of them: it is PRO on a new database and
Legacy Pro on a database from before the seats.

---

## Architecture

```
synaplan/
├── backend/           # Symfony PHP API
│   ├── src/
│   │   ├── Controller/   # API endpoints
│   │   ├── Entity/       # Doctrine entities
│   │   ├── Repository/   # Database queries
│   │   ├── Realtime/     # Centrifugo publisher, channels, authorizers, JWT minting
│   │   └── Service/      # Business logic
│   │       └── Message/  # Routing pipeline (classifier, sorter, Multitask/ planner + DAG)
│   └── tests/
├── frontend/          # Vue.js SPA
│   ├── src/
│   │   ├── components/   # Vue components (incl. multitask/ task-plan cards)
│   │   ├── views/        # Page views
│   │   ├── stores/       # Pinia state (incl. realtime connection store)
│   │   ├── services/api/ # API clients
│   │   └── services/realtime/ # Centrifugo WebSocket client + channel helpers
│   └── dist-widget/      # Built widget
├── _docker/           # Docker configs (backend, centrifugo, frontend)
└── docs/              # Documentation
```

---

## Message Routing (Multi-Task)

Inbound messages (chat, widget, WhatsApp, email, API) flow through a routing pipeline before any AI handler runs:

```
MessagePreProcessor → MessageClassifier ─┬→ rule-based routing (user task prompts)
                                         └→ MessageSorter (AI, tools:sort)
        → [MULTITASK enabled?] TaskPlanner (tools:plan) → DagExecutor → ResultAssembler
          [else / single-node]  InferenceRouter → ChatHandler | MediaGenerationHandler | FileAnalysisHandler
```

- **Multi-task plans**: for complex requests the planner decomposes the message into a small DAG of capability nodes (e.g. extract → summarize → text-to-speech → compose reply). Progress streams to the chat UI over the existing SSE channel as `plan` / `task_update` / `task_chunk` / `task_file` events, rendered as live task cards.
- **Feature flags** live in BCONFIG group `MULTITASK` (`ROUTING_ENABLED`, `SHADOW_MODE`, `PARALLEL_ENABLED`, `MAX_PARALLEL`, `NODE_TIMEOUT`) plus `CLASSIFIER.FAST_PATH_ENABLED` — see [CONFIGURATION.md](CONFIGURATION.md#multi-task-routing-bconfig).
- **Key classes**: `Service/Message/MessageProcessor`, `MessageClassifier`, `MessageSorter`, `InferenceRouter`, and `Service/Message/Multitask/` (`TaskPlanner`, `TaskPlanExecutor`, `Execution/DagExecutor`, `TaskPlanStore`).
- **Snapshot tests**: any change to the classifier/sorter contract drifts `tests/Characterization/RoutingCharacterizationTest.php` — re-record with `UPDATE_ROUTING_SNAPSHOTS=1` and review the diff (see [AGENTS.md](../AGENTS.md)).

**Streaming split**: AI chat tokens + task-plan progress use **SSE** (`/api/v1/messages/stream`); widget live-support events (takeover, typing, operator notifications) use **WebSockets** via Centrifugo (see [REALTIME.md](REALTIME.md)).

---

## More Resources

- **[Backend Architecture & Request Lifecycle](ARCHITECTURE.md)** — Layers, size ratchets, and how turns execute
- **[AGENTS.md](../AGENTS.md)** — Coding-agent rules and pre-push quality gates
- **[_devextras/planning/](../_devextras/planning/)** — Internal roadmap and track design docs

---

> **[Main README](../README.md)** · **[Documentation Index](README.md)** · **Track 5: Developer & Contributor Guide (1/11)**  
> **← Previous:** [4.11 Meeting subtitles in Jitsi](OPENDESK_MEETING_NOTES.md) · **Next:** [5.2 Backend Architecture & Request Lifecycle →](ARCHITECTURE.md)

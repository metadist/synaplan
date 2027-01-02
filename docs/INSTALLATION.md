> **[Main README](../README.md)** · **[Documentation Index](README.md)** · **Track 1: Getting Started & Deployment (2/9)**  
> **← Previous:** [1.1 Platform Capabilities & Mental Model](FEATURES.md) · **Next:** [1.3 Configuration & AI Providers →](CONFIGURATION.md)

# Installation & Deployment Guide

> **In this guide:** How to choose the right Synaplan deployment mode (one-file Quickstart, production Linux server, free Kubernetes charts, closed-network HTTPS, or local source checkout), how first-run administrator bootstrap works, and how to enable optional building blocks (Local AI, Collabora Office, Secure Compute).

**On this page:**
- [Choose the Right Deployment Path](#choose-the-right-deployment-path) — [Kubernetes](#kubernetes)
- [Production Self-Hosting (`deploy/`)](#production-self-hosting) — [First Administrator](#create-the-first-administrator) · [Local AI](#optional-local-ai) · [Collabora Office](#office-conversion-collabora) · [File Work](#file-work-secure-compute)
- [Local Development (`make up`)](#local-development) — [Quick Start](#quick-start) · [Connect an AI Provider](#connect-an-ai-provider) · [Test Accounts](#development-login-credentials)
- [Troubleshooting & Reference](#troubleshooting) — [Apple Silicon](#slow-performance-on-apple-silicon-mac) · [Port Conflicts](#port-conflicts) · [Service URLs](#development-service-urls)

---

## Choose the Right Deployment Path

Synaplan has separate development and production deployment contracts. Pick the one that matches your goal:

| Path | Compose File | Port | Data Location | Best For |
| ---- | ------------ | ---- | ------------- | -------- |
| **Quickstart (Published Image)** | `deploy/quickstart/compose.yaml` (or `compose.lite.yaml`) | `127.0.0.1:8000` | Named Docker volumes | Fastest evaluation or Docker GUI (Portainer, Dockge, NAS) with no git clone or `.env` required |
| **Production Self-Hosting** | `deploy/compose.yaml` + `deploy/.env` | `127.0.0.1:8000` (behind reverse proxy or `local-tls`) | `deploy/data/` bind mounts + `deploy/data/secrets.env` | Linux servers, closed networks, scripted backups, and pinned releases |
| **Local Development** | Root `docker-compose.yml` (`make up`) | `:5173` (UI), `:8000` (API) | Dev Docker volumes + source bind mounts | Developing Synaplan, running tests, and inspecting MailHog / phpMyAdmin |
| **Managed Cloud / Appliance** | `elestio.yml`, `deploy/aws/`, `deploy/umbrel/` | Platform HTTPS | Platform volume | One-click Elestio pipelines, AWS Marketplace AMI, or Umbrel OS |
| **Coolify** | `deploy/coolify/synaplan.yaml` | Coolify domain (HTTPS) | Named Docker volumes | A server you already run with Coolify; paste the file into a Docker Compose Empty resource |

- **Local development:** use the root `docker-compose.yml` or
  `docker-compose-minimal.yml`. These files build from source and include
  development tooling. They are not the supported production contract.
- **Quickstart from the published image:** download
  `deploy/quickstart/compose.yaml` into an empty folder and run
  `docker compose up -d`, or paste it into a Docker GUI (Portainer, Dockge,
  Synology). No git checkout and no `.env` are required; the optional settings
  are in `deploy/quickstart/.env.example`. See
  [Published image, no git checkout](PLATFORM_REFERENCE.md#published-image-no-git-checkout).
- **Production self-hosting:** use `deploy/compose.yaml` with a pinned Synaplan
  image version and secrets supplied through `deploy/.env`.
- **Coolify:** paste `deploy/coolify/synaplan.yaml` into a Docker Compose
  Empty resource and deploy. Coolify generates the secrets and the domain. See
  [deploy/coolify/README.md](../deploy/coolify/README.md).
- **Elestio evaluation:** import the repository as a custom Docker Compose
  CI/CD pipeline. The root `elestio.yml` delegates to the same production
  contract under `deploy/`.

The Elestio files make a custom import possible; they do **not** mean that
Synaplan has been accepted into Elestio's Fully Managed Catalog.

### Kubernetes

The Helm charts are free under Apache-2.0 in
[synaplan-charts](https://github.com/metadist/synaplan-charts). They deploy the
published Synaplan image on a cluster you run: the app, optional
speech-to-text, Jitsi meeting notes, and the Nextcloud and OpenCloud apps.
Values, neighbours, and the model backend are documented in that repository.
A partner sets the whole instance from the values file: every environment
variable, with the chart value that sets it, is in its
[docs/environment-variables.md](https://github.com/metadist/synaplan-charts/blob/main/docs/environment-variables.md).
ownCloud.online is installed into the ownCloud.online server; it has no chart
of its own.

## Production Self-Hosting

### Requirements

- Docker Engine and Docker Compose v2
- A Linux server with at least 4 vCPU, 8 GB RAM, and sufficient persistent disk
- HTTPS for anyone off this machine. A public name uses your own reverse proxy.
  A network with no public route uses the opt-in local-network certificate
  ([Closed network](PLATFORM_REFERENCE.md#closed-network)): any IPv4 address that network
  uses, including `10.0.0.0/8`, `172.16.0.0/12`, `192.168.0.0/16`,
  `100.64.0.0/10`, `169.254.0.0/16`, and any other block you do not announce.
- A released Synaplan version to pin instead of `latest`

How many people one server carries, and when to add one, is in
[Capacity and Sizing](CAPACITY.md).

By default the production stack exposes only the web service, on
`127.0.0.1:8000`. The opt-in `local-tls` profile also publishes ports 80 and
443. MariaDB, Redis, Centrifugo, Tika, and Qdrant remain on its internal network.

### Start the Cloud-AI Stack

Copy the production environment template, then set the required URL, version,
password, and secret values:

```bash
cp deploy/selfhost.env.example deploy/.env
# Edit deploy/.env and replace every required placeholder. The image version
# must already be published and immutable.
deploy/scripts/prepare.sh
docker compose --env-file deploy/.env -f deploy/compose.yaml pull
deploy/scripts/validate-release.sh
docker compose --env-file deploy/.env -f deploy/compose.yaml up -d
deploy/scripts/smoke-test.sh
```

Keep `deploy/.env` outside version control, restrict its permissions,
and preserve the same secret values across updates and redeployments.

Cloud AI is the production default. Ollama and Whisper are not started, model
downloads are disabled, and an AI provider key can be added after login under
**Admin → AI Providers**.

### Configure the Stack

Everything else is a line in `deploy/.env` as well: who can sign up, single
sign-on, the limits, feature switches, coding clients, billing. The stack
passes on a fixed list of variables, and a name that is not on it is ignored
without a message.
[Settings of a Self-Hosted Install](CONFIGURATION_SELFHOST.md) has the whole
list with what each variable does, the two lines an install behind a reverse
proxy needs, the way to set a variable that is not on the list, and the steps
to switch coding clients on.

### Create the First Administrator

There are three ways to get the first administrator, and you only need one of
them.

**In the browser.** Leave `BOOTSTRAP_ADMIN_EMAIL` and `BOOTSTRAP_ADMIN_PASSWORD`
empty and open the instance in a browser after the first start. A production
installation without an administrator serves a short setup wizard at `/setup`:
create the administrator, optionally paste an AI provider key, and decide whether
strangers may sign up or chat as guests. Everything else is closed while that is
pending — the API answers `503 SETUP_REQUIRED` for every other route — so there
is no half-configured state to stumble into.

The wizard asks for a **setup token** first. The backend prints it to its log
on every start while no administrator exists, so only someone who can read
that log can create the account:

```bash
docker compose logs backend | grep "Setup token" | tail -n 1
```

A restart prints a new token and the earlier one stops working, so the last
line is the one that counts. To get a new
one without a restart:

```bash
docker compose exec backend php bin/console app:setup:token
```

The token is removed once the administrator exists. To skip the browser
entirely, use the bootstrap variables below.

A hosting panel that generates secrets can supply the token in `SETUP_TOKEN`
instead; the setup page then asks for the value of that variable and nothing
is printed. See [First-Run Setup](CONFIGURATION.md#first-run-setup).

Set `SETUP_WIZARD_ENABLED=false` to switch the wizard off entirely. An instance
without an administrator then has no way in through the browser, which is what
you want when the account is only ever created by automation or by an identity
provider.

**Through an identity provider.** For an OIDC/SSO deployment there is no local
administrator to create at all: accounts appear on first sign-in, and an
administrator is whoever carries a matching role claim. Switch the wizard off,
point the instance at the provider, and leave the bootstrap variables empty —
the empty database is then a normal steady state, not a pending setup. See
[SSO-only instances](CONFIGURATION.md#sso-only-instances-no-local-accounts) for
the full variable set and how the admin role mapping behaves.

**Through the deployment environment.** Preferable for automated and
platform-managed installs, because no browser step is involved. Before the first
start, set a unique email and strong password:

```dotenv
BOOTSTRAP_ADMIN_EMAIL=admin@example.com
BOOTSTRAP_ADMIN_PASSWORD=REPLACE-ME
```

`REPLACE-ME` is rejected by the checks below on purpose, so a copied example can
never become a working administrator account.

The email must be a valid address of at most 128 characters. Very long or unusual
addresses can still be refused: the part before the `@` may not be longer than 64
characters or contain a dot at the start, at the end, or twice in a row, and each
part of the domain name may not be longer than 63 characters or start or end with
a hyphen. If your own address is refused, put a different valid address in
`BOOTSTRAP_ADMIN_EMAIL`, or leave both bootstrap variables empty and use the
setup wizard instead.

The password must be 8 to 64 characters long; below 16 characters it must also
contain at least one uppercase letter, one lowercase letter, and one number. A
password of 16 characters or more has no character requirements.

Following [NIST SP 800-63B](https://pages.nist.gov/800-63-3/sp800-63b.html),
composition rules apply only to short passwords, because length already provides
the entropy they are meant to enforce. This also means a long generated password
from a managed platform is accepted as-is: the application never shortens or
rewrites it.

> **The `deploy/.env` file itself can change a password before the application
> ever sees it.** Docker Compose reads that file with its own rules: it cuts a
> value off at the first `$`, removes one matching pair of surrounding quotes,
> drops everything after a space followed by `#`, and trims leading and trailing
> spaces. A password containing those characters is therefore stored in a changed
> form, and the password you typed no longer opens the account. Use only letters,
> digits, `-` and `_`, or generate the value like the other secrets with
> `openssl rand -hex 32` — 64 characters, the longest length allowed above, and
> safe in this file. A deployment that finds such a value in `deploy/.env` stops
> with a message naming the variable, instead of creating an administrator whose
> password nobody knows. Values that a hosting platform passes in directly as
> environment variables are used exactly as given and are not affected. For a
> value you cannot choose freely — your SMTP provider's password inside
> `MAILER_DSN` — percent-encode the special characters instead, as described in
> [Outgoing Email](EMAIL.md#outgoing-email-smtp).

**Set both variables together, or leave both empty.** Leaving both empty is a
valid choice: no administrator is created automatically, and the setup wizard
described above takes over. Setting only one of the two is a configuration error.

> **A half-configured pair stops the container on purpose.** Each application
> container checks the pair first and, when only one value is set, prints which
> variable is missing and exits with code `78` before it touches the database.
> Because the production stack restarts containers automatically, the deployment
> keeps restarting until you either supply the missing value or clear both. This
> is intended fail-fast behavior, not a bug — read the container log to see
> which variable is missing.

#### Passwords the deployment generated

An image that invents a per-instance password and hands it over through a
parameter store or a boot log has to treat that password as one-time use. Set

```dotenv
BOOTSTRAP_ADMIN_FORCE_PASSWORD_CHANGE=true
```

and the bootstrap account is created in a state where signing in is all it can
do: the UI opens the password form, and every other request is answered with
`403` — the JSON API, the MCP endpoint and the OpenAI-compatible gateway alike,
so an API key is no way around it. The default is `false`, which is right
whenever a person chose the password themselves.

The production bootstrap creates or promotes this account only when no
administrator exists. If an administrator is already present, it changes nothing,
so it is safe on every start. Later restarts do not reset an existing
administrator's password or role.

On the deployment path shown above, `deploy/scripts/validate-release.sh` checks
both values **before the stack starts**. An unusable value fails that command
once, with a message naming the problem, and nothing is deployed. Only a value
that reaches the containers anyway — because it was changed after the check, or
because the check was skipped — is rejected by the application itself, within
seconds of container start and before it waits for the database, applies
migrations, or seeds anything; that container then exits with code `1`.

In short: exit code `78` means the pair is half-configured, exit code `1` means
the email or the password does not meet the rules above.

Remove both bootstrap variables from platform-visible configuration after the
first login when the platform permits it — always both, never only one — and
store the credentials in a password manager. Changing the variables later does
not change the password of the administrator that already exists; if you no
longer have those credentials, see
[Lost Administrator Password](ADMIN.md#lost-administrator-password).

### Optional Local AI

The optional `local-ai` Compose profile adds Ollama and Whisper. It requires an
explicit redeploy, at least 16 GB RAM, and substantially more disk than the
Cloud-AI stack:

```bash
COMPOSE_PROFILES=local-ai \
  docker compose --env-file deploy/.env -f deploy/compose.yaml up -d
```

Enabling the profile installs the local AI services; a local chat model remains
an additional opt-in. Leave `COMPOSE_PROFILES` empty to keep the Cloud-AI
default.

### Office conversion (Collabora)

Office thumbnails, “Download as PDF”, inline preview, officemaker PDF output,
legacy / Apple format conversion, and “Combine as PDF” need a **Collabora CODE**
sidecar (`collabora/code`). Chat, Tika RAG and officemaker DOCX / XLSX / PPTX
work without it. `make up` starts Collabora with the standard compose file
(`OFFICE_CONVERT_URL=http://collabora:9980` in `backend/.env.example`). It
uses about 2 GB of RAM. Stop it with `docker compose stop collabora`.
The standard compose file also publishes the editor on `127.0.0.1:9981`
(`OFFICE_PUBLIC_URL` / `OFFICE_WOPI_URL`). Conversion does not need that
port. Leave either URL empty to hide the editor. The small stack, a
Collabora you already run beside Nextcloud or OpenCloud, Kubernetes and a
self-hosted server are in
**[Edit Office Files in the Browser](OFFICE_EDITOR.md)**.

The lean file, `deploy/compose.yaml`, Umbrel, AWS Marketplace and Elestio
stay off unless you opt in, so the official 8 GB Cloud-AI floor stays valid.

```bash
# Lean file
docker compose -f docker-compose-minimal.yml --profile office up -d

# Production (deploy/) — env, not backend/.env
# in deploy/.env:  COMPOSE_PROFILES=office
docker compose --env-file deploy/.env -f deploy/compose.yaml --profile office up -d

# Already running CODE (Nextcloud, OpenCloud, another compose)
OFFICE_CONVERT_URL=http://<existing-collabora-host>:9980 make up
```

The deploy entrypoint sets `OFFICE_CONVERT_URL=http://collabora:9980` when
`office` is in `COMPOSE_PROFILES`.

`backend/.env.example` shows `OFFICE_CONVERT_URL=http://collabora:9980`.
Compose injects that URL, so a copy in `backend/.env` does not replace it.
Set `OFFICE_CONVERT_URL=disabled` in the project `.env` next to
`docker-compose.yml` to turn the engine off.

**Collabora never sees Synaplan users.** Convert-to is a server-to-server POST
of a file; identity stays in Synaplan (login + file ownership). No Collabora
accounts, no WOPI token on this path. HTTP 403 is usually CODE’s
`net.post_allow.host` rejecting the compose subnet.

Full operator guide: [docs.synaplan.com/office-documents](https://docs.synaplan.com/index.php/office-documents).
Development notes: [Development Guide](DEVELOPMENT.md#office-conversion).
Kubernetes / reuse in other projects:
[synaplan-charts `docs/collabora-office-engine.md`](https://github.com/metadist/synaplan-charts/blob/docs/collabora-office-engine/docs/collabora-office-engine.md).

### File work (secure compute)

The AI can run a **short Python or Node program** on *copies* of files
you already picked and hand the result back as files — a chart from a CSV, a
merged spreadsheet, a renamed folder of PDFs. The program runs in an isolated
sidecar. PHP never talks to Docker.

`git clone` and `make up` start it. Compose builds the sidecar and
the Python/Node runtimes from this repo, wires a local token, and turns the
feature on. No profile, no image pin, no extra `.env`.

The local token is fixed. Do not change it:

```text
synaplan-dev-compute-token-change-me-32b
```

Compose uses that value for the app and the sidecar whenever `COMPUTE_TOKEN`
is unset, and the nightly load uses the same value. A developer install
must not depend on a newly generated secret. A production or shared host
sets its own `COMPUTE_TOKEN` (`openssl rand -hex 32` in `deploy/.env`).
`prepare.sh` writes one when that value is empty. Never reuse the demo
token there, and never publish port `8080`.

To hide it: `COMPUTE_URL=disabled make up` (or
`FEATURE_COMPUTE_ENABLED=false`). Production `deploy/compose.yaml` adds the
sidecar when `COMPOSE_PROFILES` includes `compute`. Cloud uses a **separate**
gVisor box, not this T1 sidecar on the web nodes.

Full guide: [COMPUTE.md](COMPUTE.md) ·
[docs.synaplan.com — Secure compute](https://docs.synaplan.com/modules/compute).

### Evaluate on Elestio

Use Elestio's custom Docker Compose import for evaluation:

1. Start the free three-day trial, note its exact expiry time, disable
   Auto-Refill immediately, and confirm the current trial terms. Elestio
   currently requires a payment card.
2. Create an isolated target with at least 4 vCPU and 8 GB RAM.
3. Import this repository as a custom CI/CD pipeline. Keep
   `COMPOSE_PROFILES` empty for the initial Cloud-AI deployment and use the
   generated HTTPS domain.
4. Sign in with the generated first-administrator credentials, configure a
   cloud AI provider, and test chat, file/RAG search, widgets, realtime
   connections, restart, and redeploy.
5. Trigger a backup and restore it into a separate pipeline or clone. Confirm
   database records, uploads, and Qdrant-backed search results.
6. Before the trial expires, delete every pipeline, target, service, and backup,
   choose immediate backup deletion, verify Auto-Refill is still disabled, and
   confirm that no billable resource remains.

Test `local-ai` only when the selected machine and remaining trial credit are
sufficient. Do not publish credentials, deployment logs containing secrets, or
private endpoint details.

See [Administration Guide](ADMIN.md) for backups, restore, and cleanup, and
[Update a Self-Hosted Deployment](UPDATE_SELFHOST.md),
[Update on Elestio](UPDATE_ELESTIO.md), or
[Update on AWS (Marketplace AMI)](UPDATE_AWS.md) for version upgrades.

---

## Local Development

The remaining instructions are for a source checkout used for development and
local evaluation. Do not use this root Compose stack as the production
deployment contract.

### Prerequisites

- **Docker** & **Docker Compose** (v2.0+)
- **Git** (the one-line installer also works with `curl` + `tar` when git is missing)
- 8GB RAM minimum (16GB recommended once you add the `local-ai` profile)
- ~4GB disk space (includes file work + spoken answers). Add ~1GB for the `local-ai` profile, and ~14GB more if you
  also enable the local chat model (`ENABLE_LOCAL_GPT_OSS=true`, see
  [Local AI Profile](#local-ai-profile))

> **Apple Silicon (M1–M4) Macs — build the backend image, don't pull it.** The
> Quick Start below already does: `make up` builds the backend and
> worker locally from a multi-arch base, so PHP runs natively on `arm64` with no
> emulation tax. That is the fastest setup and needs no extra steps. Released
> production images support both `linux/amd64` and `linux/arm64`. See
> [Troubleshooting](#slow-performance-on-apple-silicon-mac).

### Quick Start

```bash
git clone <repository-url>
cd synaplan
make up
```

`make up` starts the status page on `:5173` first, then pulls and starts the
rest — open <http://localhost:5173> immediately and it walks you through the
boot. (A plain `docker compose up -d` starts the same stack but `:5173` stays
silent until every image is pulled.)

That's it! The first start takes 5–15 minutes on a cold cache (backend image
build + `npm ci` + migrations; ~2 minutes warm, seconds on restart). Log in as
`admin@synaplan.com` / `admin123`, and connect a provider under
**Admin → AI infrastructure → Providers & keys** (see [Connect an AI Provider](#connect-an-ai-provider)).

---

## Local Development Modes

### Standard Development Stack

Full-featured installation on cloud AI — no model weights are downloaded.

| Component | Size | Description |
|-----------|------|-------------|
| Base services | ~4 GB | Backend, frontend, worker, scheduler, database, Redis, Centrifugo, Tika, Qdrant, file work, spoken answers |
| Whisper `tiny` | ~75 MB | Local audio transcription, no key needed |
| **Total** | **~4 GB** | Chat works as soon as you add one provider key |

```bash
make up
```

**What's included:**
- Full web app and REST API
- Document processing (Apache Tika)
- MariaDB database with VECTOR support
- Redis (cache, sessions, locks, message queues, realtime engine)
- Centrifugo WebSocket gateway (live chat takeover, realtime events)
- Background worker (Symfony Messenger consumer for async AI/indexing jobs)
- Scheduler (saved tasks, media reaping, periodic cleanup — same role as production)
- File-work sidecar (short Python/Node runs on copies of files you pick)
- Spoken answers (Piper TTS, five baked voices)
- Whisper audio transcription
- Cloud AI support (Groq, OpenAI, Anthropic, Gemini, xAI, …)
- Qdrant vector database (AI memories, RAG, feedback)
- Dev tools (phpMyAdmin, MailHog)

### Local AI Profile

Adds an Ollama server and the `bge-m3` embedding model, so RAG and semantic
search run on your own hardware with no provider key.

| Component | Size | Description |
|-----------|------|-------------|
| Ollama + `bge-m3` | ~1 GB | Embeddings for RAG / semantic search |

```bash
COMPOSE_PROFILES=local-ai make up
```

`COMPOSE_PROFILES` is the same switch a self-hosted install uses in
`deploy/.env`, so the development stack and production behave identically.
Combine profiles with a comma (`local-ai,office` or `local-ai,office,compute` on `deploy/`).

**Local chat model is opt-in on top of that.** A local chat model
(`gpt-oss:20b`, another ~14 GB, needs a GPU or a strong CPU box) is pulled only
when you ask for it:

```bash
COMPOSE_PROFILES=local-ai ENABLE_LOCAL_GPT_OSS=true make up
```

Until then — or while the download runs — chat needs a cloud provider key
(see [Connect an AI Provider](#connect-an-ai-provider)).

> `docker compose exec` sessions do not inherit the URL the profile exports, so
> add `OLLAMA_BASE_URL=http://ollama:11434` next to `COMPOSE_PROFILES=local-ai`
> in `./.env` when console commands must reach the local models too.

---

## Connect an AI Provider

After `make up`, log in as `admin@synaplan.com` / `admin123` and open
**Admin → AI infrastructure → Providers & keys** (`http://localhost:5173/admin/setup`).

- Paste a cloud key (free tier: [console.groq.com](https://console.groq.com)) — it is
  tested live, stored encrypted in the database, and works immediately (no restart).
- Or run chat on local Ollama — start the stack with `ENABLE_LOCAL_GPT_OSS=true` and
  wait for the model download to finish (progress is shown in the app and in
  `docker compose logs -f backend`).
- Optional: put keys in `backend/.env` for scripted deploys. The backend reads `.env`
  at container start and imports the key into the encrypted store on first use, so
  restart the container after editing the file.

```bash
# Optional env bootstrap (UI is preferred)
echo "GROQ_API_KEY=your_key_here" >> backend/.env
docker compose restart backend worker
```

> An optional interactive helper lives at `_devextras/_1st_install_linux.sh`. It
> asks the same questions and then does exactly what this guide describes; the
> manual path above stays the reference.

---

## What Happens Automatically

On first start, the system:

1. Touches an empty `backend/.env` if missing (compose provides the defaults; the file only overrides them)
2. Installs dependencies (Composer, npm)
3. Signs session cookies with `APP_SECRET` from `backend/.env`, or with a random one it writes to `backend/.env.local` if none is set — no keypair to generate; keep the value stable so sessions survive restarts ([details](ADMIN.md#sessions-survive-restarts))
4. Creates database schema
5. Loads test fixtures (if database is empty)
6. Downloads the Ollama embedding model in the background — only with the
   `local-ai` profile, which is what sets `AUTO_DOWNLOAD_MODELS=true`
7. Points chat at a provider that has a usable key, if the default one has none
8. Starts all services

**First startup:** 5–15 minutes on a cold cache (image build + `npm ci` + migrations), ~2 minutes warm
**Subsequent restarts:** seconds

## Development Login Credentials

After the local development stack starts for the first time, the following test
accounts are available. They are development fixtures and are never the
production first-administrator mechanism:

| Email | Password | Level |
|-------|----------|-------|
| admin@synaplan.com | admin123 | ADMIN |
| demo@synaplan.com | demo123 | PRO |
| test@example.com | test123 | NEW (unverified) |

Log in at http://localhost:5173 with any of these accounts. The admin account has full access to all settings.

---

## Line Endings (Windows Users)

This project enforces LF (Unix-style) line endings. If you cloned before `.gitattributes` was added:

```bash
git rm --cached -r .
git reset --hard
```

---

## Troubleshooting

### Services won't start
```bash
# Check logs
docker compose logs -f

# Restart everything
docker compose down
make up
```

### Database connection issues
```bash
# Wait for MariaDB to be ready
docker compose logs db

# Reset database completely
docker compose down -v
make up
```

### Model download stuck
```bash
# Check Ollama logs
docker compose logs ollama

# Manually pull model
docker compose exec ollama ollama pull bge-m3
```

### Slow performance on Apple Silicon (Mac)

On Apple Silicon (M1–M4) the fastest setup is to **build the backend image
locally**, which is what both compose files do by default (`pull_policy: build`
on the `backend` and `worker` services). The base image is published for
`linux/amd64` *and* `linux/arm64`, so a local build produces a native `arm64`
backend — no emulation.

If PHP still feels slow, check what you are actually running:

```bash
docker compose exec backend uname -m   # expect: aarch64
```

- `x86_64` means the local development container is running under emulation.
  Rebuild with `docker compose build --pull backend worker`, then run
  `make up`.
- phpMyAdmin uses the official multi-arch image and runs natively. MailHog
  uses an amd64-only upstream image and stays emulated. Enable **Docker
  Desktop → Settings → General → "Use Rosetta for x86/amd64 emulation on
  Apple Silicon"** (macOS 13+) — much faster than the default QEMU — or drop
  MailHog if you don't need it. The `requested image's platform (linux/amd64)
  does not match ...` warning refers to MailHog and is safe to ignore.
- The first `make up` is slower because the image is built; every
  later start is a cache hit.

### Port conflicts

These host ports must be free for the development stack:

| Port | Service |
|------|---------|
| `5173` | Frontend (Vite) |
| `8000` | Backend API |
| `8082` | phpMyAdmin |
| `8025` and `1025` | MailHog web UI and SMTP |
| `3307` | MariaDB |
| `6333` | Qdrant |
| `9999` | Apache Tika |
| `11435` | Ollama, `local-ai` profile only |
| `10200` | Text-to-speech, localhost only (`SYNAPLAN_TTS_PORT`) |
| `8080` and `8443` | Keycloak, `oidc` profile only |

Each one is a `SYNAPLAN_*_PORT` value in `.env` (see `.env.example`). Spoken answers stay bound to `127.0.0.1`.

Redis, Centrifugo, the worker, and the scheduler are internal-only services — they expose no host ports and cannot conflict.

Change a host port in `.env`. Do not edit the port mappings in `docker-compose.yml`.

### Development service URLs

| Service | URL |
|---------|-----|
| App | http://localhost:5173 |
| API | http://localhost:8000 |
| API Docs | http://localhost:8000/api/doc |
| phpMyAdmin | http://localhost:8082 |
| MailHog | http://localhost:8025 (SMTP on `:1025`) |
| Qdrant | http://localhost:6333 |
| Tika | http://localhost:9999 |
| Ollama | http://localhost:11435 (`local-ai` profile only) |
| TTS | http://127.0.0.1:10200 (localhost-only, no UI — `GET /health`; host port is `SYNAPLAN_TTS_PORT`) |

The development stack answers on this machine only: every published port binds
to `127.0.0.1`. It ships fixed development passwords, so keep it that way on any
network you do not control. To reach it from another device on a network you
trust (a phone on your Wi-Fi, for example), set `SYNAPLAN_BIND=0.0.0.0` in the
`.env` next to `docker-compose.yml` and run `make up` again. On a remote machine,
forward the ports instead: `ssh -L 5173:localhost:5173 -L 8000:localhost:8000 <host>`.
Keycloak (profile `oidc`) is the one exception and listens on every address,
because the backend reaches it through the host gateway; on Docker Desktop
`SYNAPLAN_KEYCLOAK_BIND=127.0.0.1` closes that as well.

phpMyAdmin asks for the database login: `synaplan_user` / `synaplan_password`.

### Worker / queue issues
Async jobs (AI processing, document indexing) run in the `worker` container:

```bash
# Worker logs — should show "messenger:consume" processing messages
docker compose logs -f worker

# Realtime gateway logs
docker compose logs -f centrifugo

# Redis connectivity
docker compose exec redis redis-cli ping   # expects PONG
```

---

## Next Steps

- **[Configuration & AI Providers](CONFIGURATION.md)** — API keys, OIDC/SSO, worker pools, and `BCONFIG` settings
- **[Feature Flags & Module Gates](FEATURE_FLAGS.md)** — Toggling or pinning platform capabilities
- **[Day-2 Operations & Governance](ADMIN.md)** — Backups, user management, and background jobs
- **[Local Development Workflow](DEVELOPMENT.md)** — Contributing, Make targets, and testing

---

> **[Main README](../README.md)** · **[Documentation Index](README.md)** · **Track 1: Getting Started & Deployment (2/9)**  
> **← Previous:** [1.1 Platform Capabilities & Mental Model](FEATURES.md) · **Next:** [1.3 Configuration & AI Providers →](CONFIGURATION.md)

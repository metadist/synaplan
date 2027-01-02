# Synaplan production deployment

This directory is the portable, single-node production contract. It uses published
images only and does not include Vite, MailHog, phpMyAdmin, source bind mounts, or
other development services.

## Requirements

- Docker Engine with Docker Compose v2
- Cloud-AI profile: at least 4 vCPU, 8 GB RAM, and 30 GB free disk
- Optional `local-ai` profile: at least 16 GB RAM and substantially more disk
- Optional `office` profile (Collabora CODE sidecar): about +2 GB RAM; off by
  default so the 8 GB Cloud-AI floor stays valid
- HTTPS for anyone off this machine: your own reverse proxy, or the opt-in
  [local network](#local-network) certificate when the network has no public route

All database, cache, vector, upload, model, and backup data lives below
`deploy/data/`. Back up that directory only through the lifecycle hooks so the
database and vector snapshots are consistent.

## First installation

The shortest start is [`quickstart/compose.yaml`](quickstart/compose.yaml): one
file, no git checkout, no `.env` required, and it pastes as-is into a Docker GUI
such as Portainer or Dockge. Everything has a default, the secrets are generated
on the first start, and all data lives in named volumes. Exact commands: root
README "Published image, no git checkout"; backup and rollback:
[Quickstart volumes](../docs/UPDATE_SELFHOST.md#quickstart-volumes).

This directory's `compose.yaml` is the full contract: optional profiles
(office, local AI, file work), the closed-network TLS proxy, `./data` bind
mounts, and the lifecycle scripts. Copied with `selfhost.env.example` (as
`.env`) into an empty directory, it starts with `docker compose up -d` as well;
keep `SYNAPLAN_VERSION` on a release tag and leave the eight secrets commented
out. The first start generates them into `data/secrets.env` and refuses a
`replace-with-*` example value without creating anything. Back
`data/secrets.env` up with the database. Open `http://127.0.0.1:8000` unless
`SYNAPLAN_HTTP_BIND` or `SYNAPLAN_HTTP_PORT` changed. On macOS and Windows,
keep that directory on a Linux filesystem or use the quickstart: MariaDB
cannot run its migrations on a case-insensitive bind mount. The steps below are
the same contract from a clone of this repository, plus prepare, validate, and
smoke-test. `prepare.sh` writes `data/secrets.env`
first; the one-shot in `compose.yaml` then only copies that file.

```bash
cp deploy/selfhost.env.example deploy/.env
# Replace every required placeholder, including SYNAPLAN_VERSION.
deploy/scripts/prepare.sh
docker compose --env-file deploy/.env -f deploy/compose.yaml pull
deploy/scripts/validate-release.sh
docker compose --env-file deploy/.env -f deploy/compose.yaml up -d
deploy/scripts/smoke-test.sh
```

`deploy/.env` is intentionally ignored. Keep a secure external copy of it.
`APP_SECRET`, both MariaDB passwords, and all `REALTIME_*` secrets must
remain stable across every redeploy and restore. `TOKEN_SECRET` is still
accepted so an older file loads, and it is not read: session cookies are
signed with `APP_SECRET`. Keep a configured
`BOOTSTRAP_ADMIN_PASSWORD` unchanged as well: a later start never rotates the
administrator account, so a regenerated value would no longer match the password
that account actually has.

### Generated secrets: `deploy/data/secrets.env`

Those eight secrets do not have to be configured at all. Every lifecycle script
calls `ensure_deployment_secrets`, which resolves each of them once:

- A value you configured — in `deploy/.env` or as an environment variable — is
  adopted unchanged, so an installation that already runs keeps exactly the
  credentials it has.
- A secret with no value is generated with 32 bytes of randomness, independently
  of every other secret, but only while the stack has never been initialised.
- The resolved set is written to `deploy/data/secrets.env` with mode `0600`. From
  then on that file is authoritative and is never rewritten, so a value once in
  use stays in use, and exported before Compose runs, because Compose prefers a
  real environment variable over any `--env-file` entry.
- If a secret has no value and `deploy/data/mariadb` already holds a database,
  the deployment stops and names the variable. Generating a new one is not an
  option: the MariaDB user still authenticates with the old password, so a new
  `MARIADB_PASSWORD` would lock the application out of its own data permanently.
  Restore the variable in your configuration, or write the known value into
  `deploy/data/secrets.env`.

A plain `docker compose up` runs the same rules in the `secrets-init` one-shot,
without `prepare.sh`. An existing `data/secrets.env` is never rewritten. Every
secret must already be in that file; a value set only in `.env` is not used
once the file exists. A missing value is generated only while the file does
not exist yet and `data/mariadb` is still empty. A `replace-with-*` example
value stops the start before anything is created. The application, the
database, and the realtime service each receive only the secrets they use.
The web container does not receive the database root password or the realtime
admin password. The application reads `DB_PASSWORD`, so its start command
copies `MARIADB_PASSWORD` onto `DB_PASSWORD` before the entrypoint builds the
database URL.

Because the file is authoritative and is exported before Compose runs, editing
one of these eight variables in `deploy/.env` no longer changes the running
deployment. To rotate one deliberately, change it in
`deploy/data/secrets.env` — and only together with the state it belongs to:
`MARIADB_PASSWORD` and `MARIADB_ROOT_PASSWORD` must be changed in MariaDB itself
in the same step, and a new `APP_SECRET` makes the provider API keys stored in the
database undecryptable (see
[AI Providers](../docs/CONFIGURATION.md#ai-providers)).

**`deploy/data/secrets.env` is part of this deployment's secret material and MUST
be included in every backup and disaster-recovery record.** A database restored
without it is a database nobody can open again — the password exists nowhere
else. Keep it private, never commit it (`deploy/data/` is gitignored), and change
a value in it only in the deliberate way described above.

This is also why a managed platform's generated values are not used directly:
Elestio's `random_password` placeholder is a single draw per deployment,
substituted into every variable that names it, so the database password, the
secret that signs every application token and the Centrifugo admin password were
all the same string. See [`elestio/README.md`](elestio/README.md).

Docker Compose reads `deploy/.env` with its own rules and would change a value
containing `$`, surrounding quotes, ` #`, or leading and trailing spaces.
Generate secrets with `openssl rand -hex 32`, or restrict a value you type
yourself to letters, digits, `-` and `_`. `MAILER_DSN` is the one value you
cannot simply regenerate, because it carries your SMTP provider's password:
percent-encode the special characters inside it (`$` as `%24`) as described in
[Outgoing Email](../docs/EMAIL.md#outgoing-email-smtp). A value that the file
would alter fails the deployment with a message naming the variable instead of
being stored in altered form — for the administrator password that would mean
being locked out of your own instance with no way back. Values that a platform
passes in as environment variables are used exactly as given.

The bootstrap administrator is created only when no administrator exists. A
restart must not rotate this account. `BOOTSTRAP_ADMIN_EMAIL` and
`BOOTSTRAP_ADMIN_PASSWORD` must be set together or left empty together; leaving
both empty is valid and skips the bootstrap, in which case the stack serves the
first-run setup wizard at `/setup`. The wizard asks for the setup token the
backend prints to its log on every start (`docker compose logs backend | grep
"Setup token"`; a new one: `docker compose exec backend php bin/console
app:setup:token`), so only someone with access to the host can create the
administrator. A deployment may supply that token in `SETUP_TOKEN` instead (at
least 20 letters and digits); it is then never printed. `SETUP_WIZARD_ENABLED=false` closes the browser route entirely. See
[First-Run Setup](../docs/CONFIGURATION.md#first-run-setup), and
[SSO-only instances](../docs/CONFIGURATION.md#sso-only-instances-no-local-accounts)
for a deployment whose administrator comes from an identity provider instead.

The email must be a valid address of at most 128 characters. The
password must be 8 to 64 characters, and below 16 characters it must also contain
an uppercase letter, a lowercase letter, and a number; from 16 characters there is
no character requirement. `validate-release.sh` checks both values before the
stack starts, so an unusable value fails the deployment once with a fixable
message instead of crash-looping it. Should only one of the two still reach the
containers, every application container exits with code `78` before it touches
the database, and the restart policy retries until the value is corrected. Full
explanation:
[Create the First Administrator](../docs/INSTALLATION.md#create-the-first-administrator).

Set `BOOTSTRAP_ADMIN_FORCE_PASSWORD_CHANGE=true` when the password was generated
by the deployment rather than typed by a person — a marketplace image that
writes a per-instance password to a parameter store, for example. That
credential then works exactly once: the account can sign in and do nothing but
set its own password, enforced server-side, until it does. Leave it at `false`
when you chose the password yourself.
Configure a cloud AI key after login under Admin > AI Providers, or provide a
bootstrap provider key in `deploy/.env`.

The checked-in version value is deliberately non-deployable. Replace it only
after an immutable SemVer image has been published that contains the
`SYNAPLAN_ROLE=web|worker|scheduler` and `/usr/local/bin/container-healthcheck`
contracts. `prepare.sh` rejects placeholders and mutable tags;
`validate-release.sh` checks the pulled image itself. Catalog submissions must
pin an actually published compatible version, never `latest` or an anticipated
future tag.

## Settings

This stack is configured with lines in `deploy/.env`. After a change, run
`docker compose --env-file deploy/.env -f deploy/compose.yaml up -d` again.

`compose.yaml` passes a fixed list of variables on to the backend, the worker
and the scheduler: the names under `x-app-environment`. A line in `deploy/.env`
with any other name is ignored, and nothing tells you so. `selfhost.env.example`
shows the lines most installs touch. The whole list, with what each variable
does, is in
[Settings of a Self-Hosted Install](../docs/CONFIGURATION_SELFHOST.md).

A switch or setting that also has a field in the admin pages follows one rule:
a value in `deploy/.env` wins and the field is shown as locked, and an empty
line leaves the setting to the app.

What people look for here:

- **Coding clients** (Claude Code and others on `POST /v1/messages`) are off
  by default. `FEATURE_MESSAGES_GATEWAY_ENABLED=true` switches them on:
  [the steps](../docs/CONFIGURATION_SELFHOST.md#switch-coding-clients-on).
- **Single sign-on** takes three lines: `OIDC_DISCOVERY_URL`, `OIDC_CLIENT_ID`
  and `OIDC_CLIENT_SECRET`.
  [The variables](../docs/CONFIGURATION_SELFHOST.md#single-sign-on).
- **A reverse proxy in front**, or the `local-tls` profile, needs two lines.
  Without them every visitor arrives from the proxy's address and shares one
  sign-up limit:
  [Behind a reverse proxy](../docs/CONFIGURATION_SELFHOST.md#behind-a-reverse-proxy).
- **A variable this stack does not pass on** goes through a second Compose
  file, so `compose.yaml` stays untouched and an update does not undo the
  change:
  [the recipe](../docs/CONFIGURATION_SELFHOST.md#a-variable-the-stack-does-not-read).

## Local AI profile

Cloud AI is the default. To add Ollama, the embedding model, and Whisper:

```dotenv
COMPOSE_PROFILES=local-ai
```

Redeploy after changing the value. This enables Ollama and the Whisper model
download and points the app roles at Ollama. The large local chat model remains
off unless `ENABLE_LOCAL_GPT_OSS=true`. To return to Cloud AI, empty
`COMPOSE_PROFILES`, set the desired cloud provider in the UI, and redeploy. Model
files remain in `deploy/data/` until deliberately removed.

## Office profile (Collabora CODE)

Office thumbnails, PDF export, inline preview, and combine need Collabora CODE.
The profile is **off by default**. Set it in `deploy/.env` (Compose env — not
`backend/.env`):

```dotenv
COMPOSE_PROFILES=office
```

The entrypoint then sets `OFFICE_CONVERT_URL=http://collabora:9980`. Combine
profiles with a comma (`local-ai,office`). To use an **existing** CODE instance
instead, leave the `office` profile off and set:

```dotenv
OFFICE_CONVERT_URL=http://<existing-collabora-host>:9980
```

Convert-to is server-to-server: Collabora never sees Synaplan users. Identity
stays in the app (login + file ownership). `OFFICE_CONVERT_URL=disabled` turns
the engine off. Details:
[Office documents](https://docs.synaplan.com/index.php/office-documents).

Editing Word, Excel and PowerPoint files in the browser is separate: it
needs a Collabora that browsers reach over `https`, and the two lines
`OFFICE_PUBLIC_URL` and `OFFICE_WOPI_URL` in `.env`. See
[Edit Office Files in the Browser](../docs/OFFICE_EDITOR.md#self-hosted-server).

## File work (secure compute)

Spoken answers start with the stack. File work stays a one-line profile
because it mounts the host Docker socket:

```dotenv
COMPOSE_PROFILES=compute
```

`prepare.sh` writes the token to `data/compute.token` (and creates the
scratch dirs) when `COMPOSE_PROFILES` includes `compute`, including when
that line exists only in this env file. It does not print the token and
does not write it back into `.env`. Re-running the deploy keeps the same
token. That generated value is the production token. Do not copy the local
demo token from
`docker-compose.yml` (`synaplan-dev-compute-token-change-me-32b`); that
default exists so a developer clone starts without a new secret. Combine
profiles with a comma (`local-ai,office,compute`). Never publish port
`8080`. A multi-node cluster must use a separate gVisor box — never T1 on
the web nodes. Details: [docs/COMPUTE.md](../docs/COMPUTE.md).

## Network and persistence

By default only the web service binds a host port. The opt-in `local-tls` profile also publishes 443 and 80. MariaDB, Redis, Centrifugo, Tika, Qdrant,
Ollama, Whisper, and Collabora (when the `office` profile is on) remain on the Compose network. The default bind is
`127.0.0.1:8000`. A managed platform whose HTTPS proxy runs in its own container
cannot reach that address and needs `SYNAPLAN_HTTP_BIND` set to the host
interface the proxy connects to — the Docker bridge gateway, usually
`172.17.0.1`, which is what `elestio.yml` uses. Do not use `0.0.0.0`: Docker
publishes ports through its own iptables rules, which a host firewall such as
ufw does not close, so the app would be reachable as plain HTTP from the
internet and the HTTPS proxy could be bypassed.

## Local network

Opt-in. Off until `deploy/scripts/local-tls.sh` runs.

Use it on a network with no route to the public internet, when people open the app by the machine's address. Any IPv4 address on that network is accepted: `10.0.0.0/8`, `172.16.0.0/12`, `192.168.0.0/16`, `100.64.0.0/10`, `169.254.0.0/16`, and any other block you assigned and do not announce.

```bash
deploy/scripts/local-tls.sh 10.0.0.15
docker compose --env-file deploy/.env -f deploy/compose.yaml up -d
```

The command writes `deploy/data/tls/` (`key.pem` mode `0600`), adds `local-tls` to `COMPOSE_PROFILES`, and sets `APP_URL`, `FRONTEND_URL` and `REALTIME_ALLOWED_ORIGINS` to `https://10.0.0.15`. Colleagues open that URL. The browser warns once. Ports 80 and 443 must be free. `SYNAPLAN_HTTP_BIND` stays `127.0.0.1`.

Synaplan then sees every colleague at the proxy's address. Add `SYMFONY_TRUSTED_PROXIES=PRIVATE_SUBNETS` and `SYMFONY_TRUSTED_HEADERS=x-forwarded-for` to `deploy/.env`, so that the limits per connection count each colleague: [Behind a reverse proxy](../docs/CONFIGURATION_SELFHOST.md#behind-a-reverse-proxy).

A further address on another interface is another argument (`deploy/scripts/local-tls.sh 10.0.0.15 192.168.1.20`). Back up `data/tls` with the rest of `deploy/data`. Creating the certificate again makes every browser warn again.

A public name keeps your own HTTPS proxy. Leave `local-tls` out of `COMPOSE_PROFILES` for that install.

Walkthrough: [Local network](https://docs.synaplan.com/local-network).

Persistent paths:

- `data/mariadb`: relational data
- `data/redis`: durable Redis append-only file
- `data/qdrant`: vector collections
- `data/uploads`: uploaded and generated files shared by web and worker
- `data/ollama`, `data/whisper`: optional local models
- `data/backups`: restricted MariaDB dumps and Qdrant collection snapshots
- `data/secrets.env`: the deployment's generated secrets, mode `0600` — required
  to open the restored database, so it must be in every backup
- `data/tls`: the opt-in local-network certificate and its private key. Back it
  up with the rest of `data/` so browsers keep the exception they already stored

`deploy/data/` must never be committed.

### Docker Desktop validation

The production bind mounts target Linux servers. MariaDB cannot safely use a
macOS bind mount because the host filesystem's case behavior differs from the
Linux database contract. For local Docker Desktop validation, add the supplied
named-volume override:

```bash
docker compose --env-file deploy/.env \
  -f deploy/compose.yaml \
  -f deploy/compose.docker-desktop.yaml up -d
```

Pass the same override to lifecycle scripts with an absolute path:

```bash
SYNAPLAN_COMPOSE_OVERRIDE="$PWD/deploy/compose.docker-desktop.yaml" \
  deploy/scripts/smoke-test.sh
```

The override is for local validation only. Elestio and Linux self-hosting use
the bind-mounted production paths from `deploy/compose.yaml`.

## Backup and restore

The scripts are non-interactive and safe to invoke more than once:

```bash
deploy/scripts/pre-backup.sh
# Capture deploy/data with the platform backup system.
deploy/scripts/post-backup.sh
```

Whatever captures `deploy/data` must include `deploy/data/secrets.env`. It holds
the database, realtime and application secrets, and without it the restored
database cannot be authenticated against.

`pre-backup.sh` first pauses web writers, the worker, and scheduler; while the
data stores remain online it creates a single-transaction MariaDB dump, one
snapshot per Qdrant collection, and a checksummed upload archive. It then stops
every stateful service that was running, including optional Ollama, before the
platform captures `deploy/data`. If preparation fails, it removes the
incomplete backup and resumes exactly the services it stopped.
`post-backup.sh` resumes that recorded service set and keeps seven completed
portable backups by default (`BACKUP_RETENTION_COUNT` changes this).

For restore:

```bash
deploy/scripts/pre-restore.sh
# Restore deploy/data with the platform backup system.
deploy/scripts/post-restore.sh
```

By default, the post hook uses the MariaDB and Qdrant data directories restored
by the platform, repairs upload permissions, lets the web role apply migrations,
starts background roles, and runs the smoke test. Set
`RESTORE_PORTABLE_BACKUP=true` only when restoring the generated SQL dump and
Qdrant snapshots and the uploaded-file archive into fresh, empty storage. The
archive checksum, paths, link types, and restored file checksums are verified
before it replaces `data/uploads`. Do not replay portable artifacts on top of
data directories that the platform already restored. Test restores in a
separate stack before relying on them.

For the portable import path, invoke the post hook explicitly:

```bash
RESTORE_PORTABLE_BACKUP=true deploy/scripts/post-restore.sh
```

## Update

Step-by-step instructions:
[Update a Self-Hosted Deployment](../docs/UPDATE_SELFHOST.md), or
[Update on Elestio](../docs/UPDATE_ELESTIO.md) for a pipeline on that platform.
Only a tested, concrete `SYNAPLAN_VERSION` may be deployed.

The releases in between do not have to be installed. Any release since 2.6.4
moves to any later one in one step, and the web role migrates the data on its
first start: [Upgrade Path & Long-Term Compatibility](../docs/UPGRADE_PATH.md).

The pre hook enforces a successful backup and pulls the pin. The post hook waits
for every role and dependency, then verifies health and reports the running image
reference and image ID. Roll back by restoring the previous version pin and the
matching pre-update backup.

## Platform adapters

Platform-specific adapters must call the scripts in this directory rather than
reimplementing operations. `deploy/elestio/` is the first thin adapter. Future
CapRover or Railway definitions should preserve the same role, persistence,
backup, restore, and health contracts.

`deploy/coolify/` is the Coolify service file, installed as a Docker Compose
Empty resource until Coolify's catalog lists it. Like Umbrel it cannot call
these scripts: Coolify generates the secrets as environment variables, routes
the generated domain to the web role through its own Traefik, and keeps the
data in named volumes. Install, secrets, update and backup are in
[`coolify/README.md`](coolify/README.md). Its release pin is raised by
`scripts/set-release-version.mjs` with the others.

`deploy/aws/` is the AWS Marketplace AMI adapter and follows the same rule one
layer further out: there is no managed platform on an EC2 instance, so systemd
and the `synaplan-update` / `synaplan-snapshot` commands call these scripts
directly. Its additions are the parts only AWS has — a Packer build, a first boot
that configures itself from instance metadata, Caddy as a host TLS terminator,
and CloudFormation templates.
[`scripts/tests/test-lifecycle.sh`](scripts/tests/test-lifecycle.sh) enforces the
contract for both adapters. Details in [`aws/README.md`](aws/README.md).

`deploy/umbrel/` is the Umbrel App Store package and the one adapter that cannot
call these scripts: umbrelOS installs an app from a self-contained directory and
offers no lifecycle hook to run them from. It reproduces the role, persistence
and health contracts in its own `docker-compose.yml`, and keeps its secrets in
the app's data directory for the same reason this deployment does — a database
restored without its password cannot be opened. Its deviations, including the
absent local-AI services and the missing consistent-backup hook, are listed in
[`umbrel/README.md`](umbrel/README.md).

The release pin for that package (store `version`, `APP_VERSION`, and the
`tag@sha256:…` image) is raised automatically together with `elestio.yml` and
`deploy/selfhost.env.example` by `scripts/set-release-version.mjs` after every
published release. `.github/workflows/umbrel-store-sync.yml` then carries the
raised package into `getumbrel/umbrel-apps`; Umbrel reviews and merges it.

## What "automatically updated" covers, and what it does not

Every release raises the version pins in this directory, and
`.github/workflows/release-rollout.yml` merges that change as soon as the
proposal's checks are green. The effect is precise and worth stating plainly:

- **New deployments** install the current release. Whoever clicks the Elestio
  template, copies `selfhost.env.example`, installs from the Umbrel App Store, or
  launches the AWS AMI after that merge gets what was just released.
- **Existing installations are never touched.** They keep the version their
  operator pinned. Nothing here reaches into a running deployment, and nothing
  here should: an update runs database migrations, and the backup that makes those
  survivable is the operator's to take. `validate_release_pin()` in
  `scripts/lib.sh` rejects a mutable tag for the same reason.

Updating a running installation is the operator's decision, documented per
platform in [`../docs/UPDATE_ELESTIO.md`](../docs/UPDATE_ELESTIO.md) and
[`../docs/UPDATE_SELFHOST.md`](../docs/UPDATE_SELFHOST.md). The application says
the same thing in the admin area: it reports a newer version and never installs
one.

For the complete deployment and day-2 administration learning tracks, see the
[Documentation Index (`docs/README.md`)](../docs/README.md).

> **[Main README](../README.md)** · **[Documentation Index](README.md)** · **Track 2: Administration, Security & Billing (1/9)**  
> **← Previous:** [1.9 Updating on Coolify](UPDATE_COOLIFY.md) · **Next:** [2.2 Health Probes & Uptime Monitoring →](HEALTH_MONITORING.md)

# Administration & Governance Guide

> **In this guide:** Day-2 operations for self-hosted Synaplan deployments—secrets and first-admin recovery, health probes, the 5-lane background scheduler, consistent backups and restores, session persistence, signup abuse protection, user/group governance (`IAM`), sharing policies, self-awareness sync, linked platforms, and AI plugs.

**On this page:**
- [Production Setup & Admin Password Recovery](#production-setup) — [Secrets](#environment-and-secrets) · [First Administrator](#first-administrator) · [Lost Administrator Password](#lost-administrator-password)
- [Monitoring & Background Scheduler](#monitoring) — [Health Endpoints](#health-check-endpoint) · [Recent Errors](#recent-errors) · [Background Jobs (Scheduler)](#background-jobs-scheduler)
- [Backups, Restore & Updates](#backups) — [Restore](#restore) · [Updates](#updates) · [Elestio Cleanup](#elestio-trial-cleanup)
- [Security, Sessions & Signup Protection](#security) — [Token Rotation](#token-rotation) · [Sessions Survive Restarts](#sessions-survive-restarts) · [Signup Limits & Human Check](#account-creation-limits-human-check-kill-switch) · [Open vs. Admission Mode](#who-may-create-an-account-open-or-admission)
- [User Management & The Admin Area](#user-management) — [Admin Navigation](#the-admin-area) · [Users and Groups](#users-and-groups) · [Sharing](#sharing) · [Group Policies & Locked Defaults](#group-policies-and-locked-defaults)
- [Self-Awareness (`SELF_AWARE`)](#self-awareness-self_aware) · [Integrations, Linked Platforms & AI Plugs](#integrations) · [Troubleshooting](#troubleshooting)

---

## Production Setup

Production operations use `deploy/compose.yaml` and the lifecycle scripts under
`deploy/scripts/`. The root `docker-compose.yml` and
`docker-compose-minimal.yml` build a development environment and must not be
treated as the production deployment contract.

### Environment and Secrets

Generate a separate value for every secret, never the same one twice:

```bash
openssl rand -hex 32
```

Copy `deploy/selfhost.env.example` to `deploy/.env`, restrict access to
it, and set all required production variables:

```bash
SYNAPLAN_VERSION=<released-version>
APP_SECRET=<output from above>
APP_URL=https://your-domain.com
FRONTEND_URL=https://your-domain.com
```

`deploy/compose.yaml` sets `APP_ENV=prod` itself, so the production stack needs
no entry for it.

Set every other password and token marked as required in the template. Secrets
must remain stable across container recreation, updates, backup, and restore.
Never commit the populated environment file.

`APP_SECRET`, both MariaDB passwords and the four `REALTIME_*` secrets may
also be left unset. The lifecycle scripts then generate an independent value
for each on the first start and record the set in `deploy/data/secrets.env`
(mode `0600`), which is authoritative from then on and never rewritten. A
value you configure yourself is adopted unchanged. `TOKEN_SECRET` may still
be generated for an older install; session cookies are signed with
`APP_SECRET`, and realtime tokens use `REALTIME_TOKEN_SECRET`. Details:
[deploy/README.md](../deploy/README.md#generated-secrets-deploydatasecretsenv)
and [Who can sign in](IDENTITY.md#variables-that-look-like-switches-and-are-not).

With `APP_ENV=prod` the application refuses to start while `APP_SECRET` is
empty or still an example value (one that starts with `changeme` or
`change_me`, as in `backend/.env.example`). The container log then says so.
Set a random value and start again. If the installation already ran with the
example value, provider keys stored in the database were encrypted with it:
enter them again afterwards. Everyone signs in again.

See [Configuration Guide](CONFIGURATION.md) for all environment variables.

### Starting Services

```bash
deploy/scripts/prepare.sh
docker compose --env-file deploy/.env -f deploy/compose.yaml pull
deploy/scripts/validate-release.sh
docker compose --env-file deploy/.env -f deploy/compose.yaml up -d
```

The production stack starts in Cloud-AI mode by default. Configure a provider
after login under **Admin → AI Providers**. Models of a key-based provider
stay hidden from users, and greyed in the admin catalog, until that key is
saved. Ollama depends on the model being pulled; Whisper and Piper depend on
the local install, not a key. See
[CONFIGURATION.md — Availability](CONFIGURATION.md#availability).

To add Ollama and Whisper on a host with at least 16 GB RAM and sufficient disk,
enable the optional profile and redeploy:

```bash
COMPOSE_PROFILES=local-ai \
  docker compose --env-file deploy/.env -f deploy/compose.yaml up -d
```

The profile adds local AI services; the local chat model remains a separate
opt-in. Remove the profile and redeploy to return to the Cloud-AI footprint.

### First Administrator

Provide `BOOTSTRAP_ADMIN_EMAIL` and a strong `BOOTSTRAP_ADMIN_PASSWORD` before
the first production start, or leave both empty and promote an administrator
yourself later (see [User Management](#user-management)). Set both variables
together, or leave both empty: `deploy/scripts/validate-release.sh` refuses to
pass an unusable pair before the stack starts, and a container that receives only
one of the two refuses to start and keeps restarting until the configuration is
corrected. The bootstrap runs only while no administrator exists. It does not
overwrite an existing administrator on restart. The password must be 8 to 64
characters long; below 16 characters it must also contain at least one uppercase
letter, one lowercase letter, and one number.

Sign in immediately, verify access, and move the bootstrap credentials to your
password manager. Remove both bootstrap variables from platform-visible
configuration after bootstrap when your deployment platform permits it — always
both, never only one. Never reuse the development fixture credentials in
production.

See [Create the First Administrator](INSTALLATION.md#create-the-first-administrator)
for the password rules and the full bootstrap behavior, and
[Installation Guide](INSTALLATION.md) for full setup instructions.

### Lost Administrator Password

Changing `BOOTSTRAP_ADMIN_PASSWORD` later does not change the password of an
administrator that already exists. A new value — including one that a hosting
platform generates for you on a redeploy and shows in its dashboard — is ignored,
so the account keeps the password from the very first start. Always sign in with
the credentials of that first deployment.

If they are lost, there are three ways back in.

**1. On the server (recommended).** Anyone with shell access on the host can set
a new password directly. This needs no mailer and no SQL:

```bash
docker compose exec -T backend php bin/console app:admin:reset-password \
  admin@example.com --generate
```

The generated password is printed once and has to be replaced at the next
sign-in; that rule is enforced server-side, so an API key is no way around it.
Pass `--password='Str0ngPass'` instead to set a password you chose yourself. It
follows the same rules as `BOOTSTRAP_ADMIN_PASSWORD`: 8 to 64 characters, and
below 16 characters it must also contain at least one uppercase letter, one
lowercase letter, and one number.

If every administrator is gone — deleted, or demoted, so nobody can reach
**Admin → Users** anymore — add `--promote`. It makes the named account an
administrator and marks its address verified in the same step:

```bash
docker compose exec -T backend php bin/console app:admin:reset-password \
  someone@example.com --generate --promote
```

The setup wizard deliberately does *not* reopen in that situation: a wizard that
reappears on a running instance would let the next visitor claim it. Shell access
is the intended proof of ownership instead.

Accounts managed by an enterprise identity provider are refused — their password
lives in that provider, not here.

**2. Password reset by email.** Use *Forgot password?* on the sign-in page. This
only works when the deployment can send mail: `MAILER_DSN` must point at your
SMTP server. The production default is `null://null`, which silently discards
every message, so configure SMTP first (see [EMAIL.md](EMAIL.md)).

**3. Through the database.** Sign up in the app with an address you control, then
make that account the administrator with the SQL in
[User Management](#user-management), which also shows how to open the database
prompt. Without working SMTP the sign-up confirmation mail never arrives, so mark
the account as verified in the same step — otherwise it cannot sign in.

There is no other recovery path: passwords are stored as hashes and cannot be
read back out of the database.

---

## Monitoring

### Health Check Endpoint

Three addresses, three jobs:

| Address | Who can call it | What it tells you |
| ------- | --------------- | ----------------- |
| `GET /api/health` | anyone | Providers, local speech and Redis. A full picture, slower. |
| `GET /api/health/ready` | anyone | Only whether Redis answers. Use this when a load balancer asks "can this server take a request?". |
| `GET /api/health/probe` | an API key | Whether sign-in still works. This is the one for Uptime Robot. |

`GET /api/health/probe` exercises the auth stack (DB via API-Key lookup, email-verified gate, token generation) and returns `STATUS:OK` or `STATUS:ERROR`.

Protected by standard API-Key authentication (`X-API-Key` header). No sensitive details in the response — diagnostics are logged server-side only.

Quick smoke test:

```bash
curl -i -H "X-API-Key: sk_your-health-monitor-api-key" https://your-domain.com/api/health/probe
```

See [Health Monitoring](HEALTH_MONITORING.md) for full setup: monitor user creation, API-Key generation, Uptime Robot configuration.

### Recent Errors

`GET /api/v1/admin/logs` returns a redacted feed of recent `warning`-and-above events (`mode=summary` for counts by level/route, `mode=recent` for individual events). Every field is allow-listed and free text is scrubbed, so it never carries chat content, user emails, document text or secrets.

The same feed is available to the in-chat AI through the admin-only `recent_errors` MCP tool. See [Observability](OBSERVABILITY.md) for the field list, retention and the `X-Request-Id` correlation flow.

### Recommended Uptime Robot Settings

| Setting | Value |
|---------|-------|
| Type | Keyword |
| Keyword | `STATUS:OK` |
| Alert when | Keyword does NOT exist |
| Interval | 5 min |
| Alert threshold | 2 consecutive failures |

### Background jobs (scheduler)

The `scheduler` service (`SYNAPLAN_ROLE=scheduler`) runs every periodic job.
Jobs run in five lanes, so a slow job never holds up the others:

| Lane | When | Jobs |
|------|------|------|
| Every minute | each tick | unconfirmed copy clean-up, media reaper, stuck chats, desktop jobs, file-work runs, inbound mail handlers, automated budget reloads (`app:reloads:sweep`, which does nothing while `CONFIG_BILLING_AUTO_RELOAD` is off) |
| Saved Tasks | each tick | `app:saved-tasks:tick` |
| Hourly | once an hour | expired temporary files, expired approvals, new-model discovery, Synaplan Demo maintenance, unpaid sign-ups older than 7 days |
| Daily | once a day at `SYNAPLAN_SCHEDULER_DAILY_AT` (UTC, default `03:30`) | update check, model availability, message digest, documentation sync, approval digest, idle file-work workspaces, what is left of deleted chats (`app:runs:prune`, see [Leftovers of deleted chats](UPGRADE_PATH.md#leftovers-of-deleted-chats)) |
| Model health | every 15 minutes | `app:model:health-check` |

Every job has a time limit except Saved Tasks, whose runs must not be cut off
halfway. The hourly, daily and model-health lanes claim their slot in the
database before they run: a restart does not repeat them, and a slot that
never ran (a fresh install) runs at once. Two daily runs are at least 12 hours
apart, so a first start shortly before the daily time does not run them twice.
Every-minute jobs hold a cross-node lock that outlasts their time limit, so
one scheduler per web node is safe when the nodes share the database and
Redis.

A Saved Task does not start again while its previous run is still going; that
occurrence is skipped. A run cut off by a restart is marked failed after 30
minutes with a message telling the owner to use **Run now**, instead of
showing "running" forever.

A Saved Task that is turned off, or that was paused after three failed runs in
a row, starts only by **Run now**. That run executes the steps of the task and
counts like any other: a failed one keeps the task paused, a successful one
clears the failure count, and the task stays off until its owner turns it on.
Nothing else starts a task that is turned off: not a schedule, a webhook or a
mailbox, and not a watched Notion page or cloud folder. A watched Notion page
then says that its task did not start, and starts it at the first check after
the task is turned on. A watched cloud folder lists the file as failed, like a
file whose run broke, and does not run it later: turn the task on before the
files arrive. A watch can be set on a task that is turned off, and a copied or
imported task starts turned off.

A schedule or a mail rule of a published agent is a Saved Task of the agent's
owner. The tasks page turns it on and off; when it runs is set on the agent. It
stays the agent's task when its trigger is changed through the API: its runs
still count for the agent, the next publish updates the same task and adds no
second one, and archiving the agent turns the task off. A publish writes the
agent's own schedule or mail rule into the task again and turns it on, so
another trigger, or a task turned off, lasts until the next publish. A publish
that would change nothing is refused and leaves the tasks as they are.

Deleting the task on the tasks page turns the schedule or mail rule off on the
agent too, and the page says so before it deletes. No later publish or restore
makes the task again until the schedule is turned on again on the agent's page.
Where the result goes is one choice as well: changed on the task, it is changed
on the agent. A schedule that was removed on the agent leaves its task turned
off with its run history, and the task says that the agent no longer uses it.

Restoring an archived agent does the same with what its published version
says: every schedule and mail rule that is on there runs again, also one that
was off on the tasks page before the agent was archived. Before it publishes or
restores, the app names the tasks that do not run now and are turned on again.
To keep a schedule off, turn it off on the agent's page and publish. Until that
publish its task stays on, and the page says so. Next to each schedule and mail
rule the page shows how its task is right now: on, off, or paused after failed
runs.

A task that a watched cloud folder starts keeps its agent, but it is no longer
the agent's schedule: the next publish leaves it alone and writes a new task
for the schedule. Archiving the agent turns it off like the others. A copy of
an agent's task is a task of its own and runs with the agent; only a person
who may use the agent can copy it. A publish does not change a copy. Archiving
the agent turns off the copies its owner made, not those of other people.

Check that jobs run:

```bash
docker compose exec -T backend php bin/console app:scheduler:status
```

Exit code `0` means jobs are running, `2` that no every-minute job finished
in the last 10 minutes (`--max-age=<seconds>` to change), `1` that the check
itself failed. Point an external monitor at it.

Optional jobs, off by default. Set them, and `SYNAPLAN_SCHEDULER_DAILY_AT`, in
the scheduler service's `environment` (the self-host `deploy/compose.yaml` does
not pass them through from `deploy/.env`; a second Compose file adds them, see
[the recipe](CONFIGURATION_SELFHOST.md#a-variable-the-stack-does-not-read)):

| Variable | Adds |
|----------|------|
| `SYNAPLAN_SCHEDULER_SMART_MAILBOX=1` | `app:process-emails` every minute: the operator smart mailbox (`GMAIL_USERNAME` / `GMAIL_PASSWORD`; Gmail unless `SMART_MAILBOX_IMAP_HOST` points elsewhere, see [Email](EMAIL.md#smart-mailbox-poller-own-mailbox-and-domain)). It answers only senders the receiving server confirmed; see [Email](EMAIL.md#smart-mailbox-poller-which-emails-get-an-answer) |
| `SYNAPLAN_SCHEDULER_PRICE_SYNC=1` | `app:sync-model-prices` daily: writes LiteLLM prices into the model table; read [Pricing maintenance](PRICING_MAINTENANCE.md) first |

---

## Backups

For production, back up all four state classes together:

- MariaDB data
- uploaded files
- Qdrant collections and snapshots
- `deploy/data/secrets.env`, the deployment's generated secrets

The secrets file is as critical as the data itself: it holds the MariaDB
password the restored database expects, and it exists nowhere else. A recovery
point without it yields a database the application cannot open.

The portable lifecycle hooks under `deploy/scripts/` coordinate write
processes and prepare consistent artifacts in the deployment data paths:

1. Run `deploy/scripts/pre-backup.sh`.
2. After the hook has created SQL, Qdrant, and uploaded-file artifacts and
   stopped the running stateful services, capture the deployment data paths
   with the platform backup system.
3. Run `deploy/scripts/post-backup.sh`, including after a failed snapshot, so
   exactly the services paused by the pre hook resume.

Elestio maps these hooks through its lifecycle configuration. Trigger the
backup from Elestio and wait for it to complete before making changes or
updating.

Schedule daily backups and keep at least 7 daily and 4 weekly recovery points.
Store an encrypted copy outside the host and restrict access to generated dumps
and snapshots.

### Restore

Restore into an isolated deployment before using the procedure on the live
instance:

1. Verify the backup's timestamp, version, size, and integrity.
2. Run `deploy/scripts/pre-restore.sh`. It stops the scheduler, the worker,
   the web role, and the databases. If you restore without it, stop the
   `scheduler` service first and start it again only when every table is back:
   its nightly jobs compare tables with each other, and one that is half loaded
   looks as if its rows had been deleted.
3. Restore the complete data set through the platform: MariaDB dump/data,
   uploads, and Qdrant state must come from the same recovery point.
4. Run `deploy/scripts/post-restore.sh`. It repairs permissions, clears cache,
   applies required migrations, resumes services, and checks health.
5. Verify administrator login, representative database records, uploaded files,
   and a known Qdrant-backed RAG search.

Do not declare a backup strategy operational until this full restore has
succeeded on a fresh, separate stack.

---

## Updates

Follow the step-by-step guide for your platform:

- [Update a Self-Hosted Deployment](UPDATE_SELFHOST.md)
- [Update on Elestio](UPDATE_ELESTIO.md)
- [Update on AWS (Marketplace AMI)](UPDATE_AWS.md)
- [Update on Coolify](UPDATE_COOLIFY.md)

Production images must use a released, pinned `SYNAPLAN_VERSION`; never update
a production deployment by following `latest`. Read the release notes and the
[migration guidance](MIGRATIONS.md) before you start.

The web container applies migrations through its production startup contract.
Do not run `doctrine:schema:update --force`. Keep the pre-update recovery point
until login, chat, uploads/RAG, worker processing, scheduler execution, and
realtime connections have been verified. If verification fails, restore the
complete pre-update recovery point rather than restoring only the database.

---

## Elestio Trial Cleanup

An imported custom pipeline can incur charges even though the initial
three-day trial includes credit. Before the recorded trial expiry:

1. Delete the Synaplan pipeline and every target or service created for it.
2. Delete trial backups and select immediate deletion where offered.
3. Confirm Auto-Refill is disabled.
4. Check the Elestio resource and billing views for any remaining billable
   resource.
5. Retain only scrubbed test evidence; remove credentials, secret-bearing logs,
   and private endpoint details.

Custom import support does not imply acceptance into Elestio's Fully Managed
Catalog. Catalog submission is a separate partnership process and should happen
only after fresh-install, persistence, restore, update, rollback, and cleanup
tests pass.

---

## Security

### AI Act transparency

People who talk to Synaplan over mail, WhatsApp, Telegram, or a website widget are told they are talking to an AI. Generated images, audio, and video are marked. The optional reading "Using AI well" never blocks anyone. Roles, settings, and the content-credentials signer are in [AI_ACT.md](AI_ACT.md).

### Token Rotation

Rotate health monitor API-Key:

1. Log in as the health-monitor user, revoke old API-Key, create new one
2. Update Uptime Robot header with the new key

Rotate `APP_SECRET`:

1. Generate new secret: `openssl rand -hex 16`
2. Update ENV var, restart backend
3. Signed-in users stay signed in: only the 5-minute `access_token` cookies
   stop verifying, and the browser silently obtains new ones through
   `/auth/refresh` because the refresh tokens in `BTOKENS` do not depend on
   `APP_SECRET`. To force everyone out, clear `BTOKENS` as described under
   *Sessions survive restarts*. Provider API keys encrypted with the old
   secret become unreadable and must be re-entered. An action that waits for
   an approval does not run any more and has to be asked for again. Prompt cache keys are
   derived from the secret too: each chat misses the provider's prompt cache
   once and then caches again ([PROMPT_CACHING.md](PROMPT_CACHING.md)).

### Stored secrets after an update

Provider keys, mailbox passwords and connector tokens are stored encrypted.
Every value is bound to its owner and its field, so a value copied into
another account's row does not open there. Values saved by a release before
this binding stay readable, and are replaced the next time someone saves
them. To replace them all at once, run this once after the update:

```bash
docker compose exec -T backend php bin/console app:secrets:reencrypt --dry-run
docker compose exec -T backend php bin/console app:secrets:reencrypt
```

The first line only counts. The second rewrites the values; nobody has to
enter a key again or sign in again, and it can run while the application
serves requests. Take a database backup first. A row listed as unreadable
was written with another `APP_SECRET`: it is left as it is, and its value
has to be entered again in the application. A later release will stop
reading the older formats, so run the command before you update past it;
the release notes will name that release.

### CORS

`CORS_ALLOW_ORIGIN` is not read. The API allows any browser origin. The
session cookies are HttpOnly. Setting the unused variable does not restrict
which site can call the API.

### Sessions survive restarts

There is no JWT keypair to generate. Sign-in uses two HttpOnly cookies minted
by `App\Service\Auth\TokenService`:

| Cookie | Lifetime | Where it lives | What a restart does |
| ------ | -------- | -------------- | ------------------- |
| `access_token` | 5 minutes | HMAC-signed with a key derived from `APP_SECRET` for access tokens only, not stored | Nothing — the signature still verifies |
| `refresh_token` | 30 days, sliding on every refresh | `BTOKENS` in MariaDB | Nothing — the row is still there |

Restarting or redeploying the backend, worker, Redis or the whole compose
stack therefore keeps every browser and mobile-app session. Login is not a
Redis or PHP session — the API firewall is stateless. The browser keeps the
refresh cookie; MariaDB keeps the matching `BTOKENS` row; `/auth/refresh`
mints a new 5-minute access cookie and slides the refresh expiry forward
another 30 days.

**What ends a session, and what does not.** The web app and the mobile app
end a session only when Synaplan itself refuses the refresh: a `4xx` answer
whose JSON body carries one of these six values as `code`:
`INVALID_REFRESH_TOKEN`, `NO_REFRESH_TOKEN`, `OIDC_SESSION_EXPIRED`,
`IMPERSONATION_EXPIRED`, `USER_NOT_FOUND`, `ACCOUNT_SUSPENDED`. Everything
else leaves the person signed in and is tried again: no network, a `5xx`
during a restart or a rollout, `408`, `429`, and a `401` or `403` that a
reverse proxy, a web application firewall, a bot filter or a captive portal
answers with a page or with JSON of its own, whatever `code` that JSON
carries. A client build that meets a code it does not know shows the
Reconnecting screen, where the person can sign in again. A filter in front
of `/api/v1/auth/refresh` therefore cannot sign anybody out, and in the
mobile app it cannot delete the stored tokens. One older safety valve
remains: a request that is answered `401` again right after a successful
refresh signs the person out, whoever answered it.

While a stored session cannot be checked, the person sees a **Reconnecting**
screen (`/reconnect`) in place of the sign-in form. It asks again by itself
(after 2, 4, 8, 15 and then every 30 seconds, when the browser reports a
connection, and when the tab or the app comes back to the front) and goes on
to the page that was asked for. "Sign in again" on that screen is the way out.
The screen tells a device that holds a session that its sign-in is kept. A
browser that only could not rule a session out (no `sh` note yet) reads that
the page continues, and when the server then answers that nobody is signed
in, the person gets what a visitor always gets (guest chat, the landing page
or the sign-in form), without a "session expired" notice.

**What the client keeps.**

- *Browser.* The two cookies above, and `sh` in `localStorage`, a note for
  the app itself. `sh=1`: a session was seen here. `sh=0`: nobody is signed
  in here (a sign-out, a session the server ended, or a "no session" answer).
  The note decides nothing about the session. Browsers delete
  script-writable storage on their own (Safari after seven days without a
  visit) and keep the cookies, so a page that starts without the note asks
  `POST /api/v1/auth/refresh` once. With a valid refresh cookie the person is
  signed in again. A visitor who never signed in gets one `401` with the code
  `NO_REFRESH_TOKEN`, once per browser and not once per page: the answer is
  written down as `sh=0`. That one `401` is expected and shows in the browser
  console and the access log.
- *Signing out in the browser.* `POST /api/v1/auth/logout` deletes the refresh
  token on the server, and it answers only to a live access cookie. A tab
  that sat idle for more than five minutes renews the cookie once and signs
  out again, so the server ends the session there too. When the server cannot
  be reached at that moment (no network, a `5xx`, an answer that is not
  Synaplan's), the browser is signed out all the same (`sh=0`), but the
  refresh token stays valid on the server until it runs out after its 30
  days. The person is told so in a warning on the sign-in page: signed out on
  this device only, the session is still open on the server, sign in and out
  again once the connection is back. A browser that loses its `localStorage`
  in that time asks once, as described above, and is signed in again.
  `POST /api/v1/auth/revoke-all` from another session of the account ends it
  at once.
- *Mobile app.* No cookies. The access and the refresh token are in the
  iOS Keychain or the Android Keystore; the refresh token is the session. On
  iOS they are stored so that they can be read once the phone has been
  unlocked after a restart (`afterFirstUnlockThisDeviceOnly`), which is what
  CarPlay and a start from a notification need. iOS answers a read on a
  locked phone with "no item". The app therefore takes "no item" for a
  sign-out only while it is in front; behind a lock screen it shows the
  Reconnecting screen and reads again when the person opens it. It deletes
  from secure storage only tokens it has read or received itself; a change
  of server in the app is the exception and deletes the tokens of every
  server on purpose.
- *Signing out in the app.* The app has no cookie, so it names its refresh
  token in the JSON body of `POST /api/v1/auth/logout`
  (`{"refreshToken": "…"}`) and the server deletes it, as it deletes the
  cookie's token for a browser. The route answers only to a live access
  token; an app that sat idle for more than five minutes renews it once and
  signs out again. An app built before this change sends no body: its
  sign-out deletes the tokens on the phone and leaves the refresh token valid
  on the server until it runs out after its 30 days. The same holds for a
  sign-out without a connection, in every build. No warning is shown for it,
  because the phone keeps nothing the server would accept.
  `POST /api/v1/auth/revoke-all` ends every session of the account at once.
  The sign-out is written down in the WebView's `localStorage` before the
  tokens are deleted. When secure storage refuses the delete, or the app is
  closed before it is done, the next start is signed out all the same and
  deletes what is left.

`CookieTokenAuthenticator` must not claim `/auth/refresh` (or login). If it
does, a stale access cookie — expired during downtime, or signed with a
previous `APP_SECRET` — returns `401 AUTH_FAILED` before the controller can
read `BTOKENS`, and every user looks logged out after a restart.

Because refresh is public, the firewall `AccountStatusChecker` does not run
on that request. `TokenService::refreshTokens()` and the OIDC refresh branch
still refuse suspended or banned accounts and do not slide `BTOKENS`, so a
leftover 30-day refresh row cannot keep a blocked user signed in.

Two things must stay stable for that to hold:

- **`APP_SECRET`** — the self-hosted stack persists it in
  `deploy/data/secrets.env` (see `deploy/README.md`); Helm and other
  automated deployments must inject the same value on every rollout. A new
  secret invalidates every access cookie at once (sessions recover through
  `/auth/refresh`, see *Token Rotation*) and makes the provider API keys
  stored in the database unreadable.
- **The MariaDB volume** — `BTOKENS` holds the refresh tokens. Wiping the
  database signs everyone out.

To sign every user out deliberately, delete their rows from `BTOKENS`
(`DELETE FROM BTOKENS WHERE BTYPE = 'refresh'`). Rotating `APP_SECRET` alone
does **not** do that — the refresh tokens are plain database rows.

### HTTPS

Always run behind a reverse proxy (nginx, Caddy, Traefik) with TLS termination. Synaplan does not handle TLS directly.

### Account creation: limits, human check, kill switch

Every path that creates an account — the email form and the Google, GitHub
and Apple callbacks — goes through the same protection. Only *new* accounts are throttled here; for existing accounts see
[Wrong passwords on the sign-in form](#wrong-passwords-on-the-sign-in-form).

| Control | Where | Default |
| ------- | ----- | ------- |
| New accounts per client IP per hour | `SIGNUP_IP_LIMIT` | 5 |
| New accounts installation-wide per 10 minutes | `SIGNUP_GLOBAL_LIMIT` | 20 (tripping it mails the operator) |
| Stripe checkouts per client IP per hour | `CHECKOUT_IP_LIMIT` | 10 |
| Paid tiers for day-old accounts per hour before an alert | `PAID_SIGNUP_ALERT_LIMIT` | 10 |
| "Forgot password" requests per client IP per hour | `PASSWORD_RESET_IP_LIMIT` | 10 |
| "Forgot password" requests per address per hour | `PASSWORD_RESET_ADDRESS_LIMIT` | 3 |
| Wrong passwords per connection per 15 minutes | `LOGIN_IP_LIMIT` | 20 |
| Wrong passwords per account address per 15 minutes | `LOGIN_ADDRESS_LIMIT` | 10 |
| "Send the verification email again" per connection per hour | `VERIFICATION_RESEND_IP_LIMIT` | 20 (0 = off) |
| **Pause sign-up** | Admin → System configuration → Sign-in & registration (or `SIGNUP_PAUSED=true`) | off |
| Human check (sign-up, sign-in, "forgot password") | `TURNSTILE_SITE_KEY` + `TURNSTILE_SECRET_KEY` (Cloudflare Turnstile), else `RECAPTCHA_*` | none |
| Alert inbox | `APP_ADMIN_EMAIL` (fallback `APP_SENDER_EMAIL`) | — |

The per-IP windows need the real client address. Behind Cloudflare or a load
balancer set `SYMFONY_TRUSTED_PROXIES` (and `SYMFONY_TRUSTED_HEADERS=x-forwarded-for`);
without them every request looks like the proxy and the per-IP limit turns
into a second installation-wide one. `CF-Connecting-IP` counts only when a
Cloudflare edge in `SYMFONY_TRUSTED_PROXIES` handed the request to the
application. A local proxy that forwards the header, or a Cloudflare range not
listed in `SYMFONY_TRUSTED_PROXIES`, does not, so a visitor cannot pick a fresh
allowance by sending it.

### Public chats: guest trial and widgets

Two chats answer people who have no account: the guest trial on the sign-in
page and the chat widgets customers embed in their sites. Every answer costs
model usage, so each has a limit a script cannot step around by starting
again.

| Control | Where | Default |
| ------- | ----- | ------- |
| Guest trial messages per connection in 24 hours | `GUEST_IP_MESSAGE_LIMIT` | 5 |
| Guest trial messages for the installation per hour | `GUEST_MESSAGE_GLOBAL_LIMIT` | 1000 |
| Guest sessions open at once per connection | `GUEST_MAX_SESSIONS_PER_IP` | 5 |
| Widget messages per connection per minute | `WIDGET_MESSAGE_IP_LIMIT` | 120 |

`0` switches a message limit off. A connection is an IPv4 address or the /64
of an IPv6 address.

**Guest trial.** A trial is five messages. The budget per connection counts
over every session of that connection, so a new private window is not a new
trial. Visitors behind one shared address (an office, a school, a mobile
carrier) share that budget: when a campaign sends many such visitors, raise
`GUEST_IP_MESSAGE_LIMIT`. The installation limit is the ceiling on what a
flood from many addresses can cost. While it is full, every guest sees the end
of the trial and the way to an account, nobody sees an error, and every
refused turn is one warning in the log, `Guest message refused:
installation-wide limit reached`, with the setting's name. The window slides,
so the trial comes back by itself. A turn that is refused costs its session
nothing.

**Widgets.** A widget session has its own limits (messages per minute and in
total, set on the widget). The caller chooses the session id, so those limits
alone do not stop a script that takes a fresh session for every message. The
window per connection does, over all widgets and sessions, on both routes a
visitor's message can arrive by (the widget's own and the chat stream called
with the widget headers). It is sized for
many visitors behind one address, not for one person: at the default a
connection may send two messages a second for a whole minute. A full window
answers 429 with `reason: connection_limit_exceeded` and `retryAfter`, the
same shape as the session's own limit, and the log says `Widget message
refused: per-connection limit reached`.

Both need the real client address, as the sign-up limits do (see above).

### Wrong passwords on the sign-in form

The password form counts wrong passwords in two windows of 15 minutes. One
is per connection, so one machine cannot walk a list of accounts. One is per
account address, from any connection, so many machines cannot share the work
on one account. A sign-in that works is never counted, and a correct password
clears the window of its address.

While a window is full the form answers 429 with `LOGIN_RATE_LIMITED` and a
`Retry-After` header, before the password is looked at. The answer is the
same for an address with and without an account. The person sees "Too many
sign-in attempts. Please wait a few minutes and try again."

Someone who knows a person's address can fill that person's window on
purpose and keep the password form closed for them. Sign-in with Google,
GitHub, Apple, a one-time link or the company's own sign-in is not behind
this window. Raise `LOGIN_ADDRESS_LIMIT` when that matters more to you than
slow guessing; the human check stays in front either way.

For every per-connection limit on this page an IPv4 address counts as
itself and an IPv6 address counts as its /64, because one subscriber or one
server holds a whole /64.

The pause switch is the emergency brake during a flood of fake accounts: it
takes effect at once on all nodes (shared Redis + BCONFIG), refuses every new
account with a sentence that says so, and leaves sign-in untouched. The refused
person sees one of three sentences — too many sign-ups from this connection,
sign-up is paused, or "please start the sign-up from the website" when an
OAuth flow was started without the human check. The limits share one
rate-limiter cache, so they hold across a multi-node deployment.

Turnstile wins over reCAPTCHA when both are configured and fails closed:
Cloudflare unreachable means the sign-up is refused, not waved through. The
browser obtains a token before the redirect to Google, GitHub or Apple. The
native app cannot run the widget in its own document: that origin is
`capacitor://localhost` on iOS and `https://localhost` on Android, and
Turnstile only runs on an `http`/`https` page whose hostname is authorized
for the widget. The app therefore frames `GET /api/v1/auth/human-check` on
the real site (invisible until Cloudflare asks for a tap) and sends the
posted token on sign-in, sign-up and the system-browser start URL. Do not
add `localhost` to the widget to paper over this — a token minted on
localhost would be valid for the public API. The page's `frame-ancestors`
policy allows only the app origins, and the edge proxy must not put
`X-Frame-Options: SAMEORIGIN` on that one path. The callback refuses a new
account whose flow did not pass it. Adding `?native=true` to the start URL
does not skip that check — the flag only chooses where the answer is sent.

A solved check is taken only for the form it was solved for, and only when
it was solved on one of the installation's own host names. Cloudflare's
answer names both: the form (`login`, `register`, `signup`, `code_signup`,
`checkout_start`, `password_reset`) and the host name of the page. The own
names are the hosts of `FRONTEND_URL` and `APP_URL`; the app solves its
check on a page of the API host, which is why `APP_URL` counts. One widget
usually covers more than the app (the marketing site, every subdomain of
the same domain), and without this a check solved there would open the
app's forms too. An installation that people reach under more names lists
them in `TURNSTILE_HOSTNAMES`, comma separated; a lone `*` there stands for
every name and switches the host name comparison off, for an installation
whose names cannot be listed. An international name (`bücher.example`) may
be written with its own letters or as `xn--bcher-kva.example`: both count as
the second form, which is what a browser reports. A refused check is one
warning line in the log, `Turnstile: token was solved on a host name that
is not this installation`, with the name Cloudflare reported and the names
that count. Cloudflare's published test secret
(`1x0000000000000000000000000000000AA`) is not compared: its answer always
names `example.com` and no form.
An installed app that does not yet send the token cannot create a new social
account while a human check is configured; signing in to an existing account
still works. The iOS Sign in with Apple sheet is the one path without a
browser challenge, because Apple has already signed the identity token; it
still counts against the limits. One solved check authorises one OAuth
state: the state's nonce is spent on first use.

The alert mail (`[INCIDENT][Synaplan] Unusual account creation`) is sent once
per hour per signal and always logged at `critical`, so a log-based pager works
on an install without mail. Why this exists: `docs/PAYMENTS_CHANNELS.md`,
section "Stripe payment methods".

### Who may create an account: open or admission

`REGISTRATION_MODE` (or Admin → System configuration → Sign-in & registration) decides how a
visitor gets an account while self-registration is on:

| Mode | A new account needs |
| ---- | ------------------- |
| `open` (default) | nothing — anyone may sign up; a self-hosted install keeps this |
| `admission` | a paid plan or an invitation code; the hosted platform runs this |

In admission mode the register page offers the plans and an invitation-code
field. Create codes under **People → Invitation codes**: a label, the tier the
account gets, how long the code is valid and how often it may be used. The
list shows each code again on click, so you can copy it any time, and the
usage list shows who signed up with it.

A sign-up with a plan waits as `pending_payment` until the first invoice is
paid; one that never pays is deleted 7 days after sign-up by the hourly job
`app:signup:reap-pending` ([details](BILLING_SELFHOST.md#unpaid-sign-ups)).
Existing accounts are never affected by the mode.

---

## User Management

User levels: `NEW`, `PRO`, `TEAM`, `BUSINESS`, `ADMIN`.

### Running These Statements

The production stack publishes no database port, so open a database prompt inside
the stack:

```bash
docker compose --env-file deploy/.env -f deploy/compose.yaml \
  exec db sh -c 'mariadb -u"$MARIADB_USER" -p"$MARIADB_PASSWORD" "$MARIADB_DATABASE"'
```

On the local development stack (root `docker-compose.yml`) the variable names
inside the database container are different:

```bash
docker compose exec db \
  sh -c 'mariadb -u"$MYSQL_USER" -p"$MYSQL_PASSWORD" "$MYSQL_DATABASE"'
```

Either command opens a MariaDB prompt — `MariaDB [synaplan]>` with the default
database name. Keep the single quotes: the user name, password, and database name
are then read inside the container, so no password appears on your command line
or in your shell history. Enter the statements below one at a time, end each one
with `;`, and type `exit` when you are done. Development also offers phpMyAdmin
at http://localhost:8082.

Verify the user exists before changing their level:

```sql
SELECT BID, BMAIL, BUSERLEVEL, BEMAILVERIFIED FROM BUSER WHERE BMAIL = 'user@example.com';
```

Promote to admin only after confirming the correct user:

```sql
UPDATE BUSER SET BUSERLEVEL = 'ADMIN' WHERE BID = <id from above>;
```

An account that never confirmed its sign-up email cannot sign in, whatever its
level. If the query above returned `BEMAILVERIFIED = 0` — which is what happens
when the deployment has no working SMTP configuration — mark it as verified in
the same step:

```sql
UPDATE BUSER SET BUSERLEVEL = 'ADMIN', BEMAILVERIFIED = 1 WHERE BID = <id from above>;
```

List all admin users:

```sql
SELECT BID, BMAIL, BUSERLEVEL FROM BUSER WHERE BUSERLEVEL = 'ADMIN';
```

Always use `BID` (primary key) in UPDATE statements to avoid affecting the wrong account.

---

## The Admin area

Admin is grouped by topic. Each entry answers one question; the tabs
inside it are the sub-topics.

| Entry | Path | What it holds |
| ----- | ---- | ------------- |
| **Overview** | `/admin` | Server info, users and sign-ups, **Usage (all users)**, subscription plans |
| **System status** | `/admin/features` | Health of every service and optional module (badge: disabled services) |
| **AI infrastructure** | `/admin/setup` | Everything the AI needs — see below (badge: models that need attention) |
| **Users** | `/admin/people` | Users, groups, policies, platform instances, **Moderation**, audit log |
| **System configuration** | `/admin/config` | Platform settings — see below |

**AI infrastructure** tabs: **Providers & keys** (provider key cards, local
AI with its Ollama address, self-hosted AI, speech output), **Model health**,
**Document reading** (extraction chains plus the Tika, Docling, PDF rasterizer
and Whisper services), **Knowledge search** (embeddings, vector database,
search thresholds, reranking), **Chat behavior** (multi-step routing,
conversation summary, deep memory, background media generation) and
**System prompts**.

**System configuration** topics: **Access** (sign-in & registration, sharing &
audit), **Features & tools** (feature switches, web search, tools &
automation — saved tasks, tool approval rules, file work), **Channels &
apps** (email, channels & integrations, mobile app) and **Appearance**
(branding, interface, guest landing page). A setting the page cannot sort
into a topic appears under **More settings**.

Old links keep working: `/admin/model-status`, `/admin?tab=prompts`,
`/admin?tab=moderation`, `/admin/setup?tab=models|extraction|rerank|web-search`
and `/admin/config?tab=ai|processing|vectordb|routing` land on the new home.

## Content reports

People report content from the **More** menu of an answer, and visitors
report a public chat from the link in its footer. The server decides what a
report is, so a client cannot choose whom it flags:

- **AI answer** (`ai_output`): an answer in the person's own chat. It is
  feedback on models, prompts and safety filters. No account is flagged, and
  the operator marks it reviewed or dismisses it.
- **Shared content** (`shared_content`): a chat shared with the reporter or
  a public chat link. The owner of that content is recorded. A report on
  something the reporter cannot see answers like a missing item. A file with
  a public link can be reported through the API
  (`POST /api/v1/moderation/reports`, `contentType: file`) by a signed-in
  account; the public file page has no report link yet, so a visitor writes
  to the operator inbox.

Every report emails the operator inbox. A report for child sexual abuse
material carries `[URGENT]` in the subject. Reports are listed under
**Admin → Users → Moderation** with the reported text as it was at the time
of the report.

**Remove from sharing** (shared content only) ends the public link, every
share with people and groups, and the link preview, and blocks the chat or
file. A preview that a crawler or messenger fetched earlier may stay in its
cache for up to an hour. While blocked, the owner cannot make a public link, share it
with anyone, or let a chat tool make a file link; the share dialogs say why.
All open reports on the same content close with the decision. The owner gets
a statement of reasons and every reporter with an address hears the
decision; both mails answer to the operator inbox, which is where an owner
appeals. **Restore sharing** lifts the block; old links stay dead and the
owner shares again by hand. Suspending or banning the owner stays a separate
step for repeated or severe cases.

Visitors without an account may leave an address for the decision. Reports
are limited per account (`CONTENT_REPORT_USER_LIMIT`, 30 an hour) and per IP
address for visitors (`CONTENT_REPORT_IP_LIMIT`, 10 an hour). Copies made
before a removal (continue as copy) are not followed.

A report keeps a copy of the reported text. When an account is deleted,
the reports on its content, its feedback on AI answers and the blocks on
its content are deleted with it. A report it filed on someone else's
content stays for review, without the reporter.

## Users and groups

Groups, the Users page under Admin, and the group API are gated by
`IAM.GROUPS_ENABLED` (BCONFIG group `IAM`, owner `0`). The flag is **on by
default** (seeded `1`; a migration turns it on for existing installs). Operators
switch it in **Admin → System configuration → Features → Users & sharing**
(`/admin/config?tab=features`, field `FEATURE_IAM_GROUPS_ENABLED`) or pin it
for automated deployments with the environment variable
`FEATURE_IAM_GROUPS_ENABLED=false`. See [Feature flags](FEATURE_FLAGS.md) for
the full list.

When the flag is off:

- Admin **Users** (`/admin/people`) is still the user list. The tab bar
  is hidden only when Users is the sole enabled section (Groups, Policies,
  Platform instances and Audit stay flag-gated). `/admin?tab=users` redirects
  there.
- `/groups` is not routable and shows the not-found page.
- `/api/v1/admin/groups` and `/api/v1/groups/mine` return 404.

When the flag is on:

- Admin **Users** (`/admin/people`) shows **Users**, **Groups**, and
  **Audit**. **Policies** appears only when group policies are also on.
- An admin can create a manual group, add users by email, and set the role
  to member or manager.
- Groups that come from company login (`kind=directory`) can still receive
  extra users by hand; memberships that came from login update at the next
  sign-in.
- Sharing a folder or conversation with a group is gated separately by
  `IAM.SHARING_ENABLED` (effective only when groups are also on).

### Last active

**Last active** on the user list says when an account was last used and
how: the web app, the mobile app, Synaplan Desktop, the API (a key or a
connected cloud), MCP, or a mail, WhatsApp or Telegram message. A sign-in of
any kind, a token refresh, each call with the account's session or keys, and
those messages count. Calls an administrator makes while viewing as the user
do not. The time is stored at most once a minute per account
(`BUSER.BLASTACTIVE` and `BLASTACTIVEVIA`), so it can be up to a minute
behind. **Never** means no activity was recorded: an account not used since
the update that added the column reads **Never** until its next use.

The sort menu next to the search box lists the newest accounts first (the
default), the most recently active first, or the inactive accounts first
(never active, then the longest unused). The API takes the same choice as
`GET /api/v1/admin/users?sort=newest|lastActive|inactive` and returns
`lastActive` (Unix time, `null` for never) and `lastActiveVia`.

### Origin

**Origin** on the user list says how each account was created: sign-up,
by an administrator, the setup, the install's OIDC provider, a partner's
sign-in, an integration's provisioning, a channel (guest chat, mail,
WhatsApp), or the system. Under the pill the row names the door (Google,
the issuer, Nextcloud, the administrator's id) and the sign-in provider. The filter next
to the sort menu lists one origin; the API takes it as
`GET /api/v1/admin/users?origin=` and returns `origin` and `originRef`. See
[Where an account came from](IDENTITY.md#where-an-account-came-from).

**Linked sign-in** (shown while groups are on) lists the external identities
linked to an account, such as company login. It stays empty for an account
that signs in with email and password.

### Accounts the sign-in manages

An account that signs in with single sign-on (OIDC, provider `keycloak`)
gets its name, email, admin role and directory groups from the identity
provider, and its next sign-in may overwrite a change made here. Before
such a change (the level, removing the admin grant, marking it verified,
resending the verification mail, deleting it, or a status set under
**Content reports**), the dialog shows that warning and a box to tick:
**I understand. Change it anyway.** Confirm stays disabled until the box is
ticked, and it asks every time. Deleting such an account here does not
remove it at the identity provider, and its next sign-in may create a new,
empty account. Viewing as the user changes nothing on the account and asks
nothing more.

The API keeps the same rule. A change to such an account by a signed-in
administrator answers `409` with `"code": "MANAGED_ACCOUNT"` and changes
nothing, unless the request carries the header
`X-Synaplan-Confirm-Managed: <id of that account>`. A request with an API
key is a script: it keeps the answer it had before and needs no header.
Every change that goes through to such an account writes the audit row
`admin.managed_account_change`, with the change and `via` (`confirmed` or
`api_key`). A local account needs no header, and its answers are as before.
The user list returns `managed` for each account.

## Sharing

Sharing needs both `IAM.GROUPS_ENABLED` and `IAM.SHARING_ENABLED` set to `1`
(both are on by default; **Features → Users & sharing** or
`FEATURE_IAM_SHARING_ENABLED`). When they are on:

- An owner can share a knowledge folder, a conversation, an **agent**,
  a **saved task**, or a **chat widget** with a user, a group, or everyone
  on the instance.
- Conversation permissions are **Can view** and **Can use**. **Can use** lets
  a member continue the chat as their own copy (file binaries stay with the
  owner).
- RAG only includes another user's files when a share grants **Can use**
  or higher. A query never runs without an owner scope.
- `IAM.EVERYONE_SHARES` (`any_owner` | `admins_only` | `disabled`) is on the
  same Sharing page. It decides who may share with everyone who has an account.
  On an instance where anyone can sign up, that is every registered account,
  so a public instance runs `disabled`.
  - `any_owner` — every owner may share with all accounts.
  - `admins_only` — only administrators may create those shares. Shares that
    already exist keep working.
  - `disabled` — the share dialog does not offer "Everyone with an account",
    new shares are refused, and shares users created earlier grant nothing
    until you pick another value. The users they reached lose access without
    being told. Nothing is deleted: the owner still sees the share in the
    Share dialog, marked as not in effect, and can remove it; switching back
    to `any_owner` or `admins_only` restores it. System agents and
    plugin-pack agents are the platform's own shares and stay available
    to every account on every value.
  - Which value an install has: the upgrade sets `disabled` where sign-up is
    open (no `REGISTRATION_ENABLED=false`, no stored "off" under Access) and
    leaves invite-only and SSO-only installs at their stored value. A fresh
    install seeds `disabled` unless `REGISTRATION_ENABLED=false` is set before
    the first start. Turning sign-up off later does not change this setting —
    an install that is one organization picks `any_owner` here.
- **Can manage** on a folder lets that user re-share it; only the owner can
  delete it. Sharing an item with yourself is rejected.
- A copy made with "continue as copy" keeps the conversation text, but the
  owner's files are readable and searchable only while the share exists.
  Revoking the share closes them again on the next request.
- A shared conversation shows its media: the recipient plays its generated
  images, videos and audio and opens its attachments while the share exists.
  Revoking the share closes them again on the next request.
- The public link token of a conversation is only returned to its owner; a
  group share never exposes it.
- `IAM.DIRECTORY_SYNC_ENABLED` (seeded `1`) puts users into groups from the
  company login (OIDC groups claim) at sign-in. Role mapping is unchanged.
  Directory groups show **From your login** on Users; you can still add extra
  users by hand. Login-managed memberships update at the next sign-in.

### Directory groups

**Directory groups** is on by default; switch it under **Admin → System
configuration → Features → Users & sharing**
(`FEATURE_IAM_DIRECTORY_SYNC_ENABLED`). The claim settings live under
**Admin → System configuration → Access → Sharing & audit**. Optional settings:

| Setting | Default | Meaning |
| ------- | ------- | ------- |
| `IAM.DIRECTORY_GROUPS_CLAIM` | `groups` | Dotted claim path (same resolver as OIDC roles) |
| `IAM.DIRECTORY_GROUP_NAMES` | `{}` | JSON map of claim value → display name |

Acceptance script: `_devextras/testing/iam/directory-demo.sh`. OpenCloud
token-exchange check: `_devextras/testing/iam/opencloud-regression.md`.

### Audit

Users → **Audit** lists who shared what, group changes, login-group updates,
impersonation, changes to accounts the sign-in manages, and when an admin
opened another user's resource list. Rows
never include content. `app:iam:reap-audit` deletes rows older than
`IAM.AUDIT_RETENTION_DAYS` (default 365; `0` keeps them forever).

### Admin privacy and impersonation

Administrators can share, unshare and delete (manage) but they cannot read
another user's chats, files or agents unless those items are shared with
them. **Admin → Users** has **View as user** for audited
impersonation (`IAM.ADMIN_IMPERSONATION` = `audited`). Set it to `disabled`
to hide that action.

It works in the browser and in the mobile app. In both, the administrator's
own session stays stored and comes back with **Exit**; no refresh token is
ever made for the viewed account. In-app purchases and restores are refused
meanwhile, because the store account on the phone is the administrator's.

A running view ends at once when the administrator is demoted, suspended or
banned. Setting `IAM.ADMIN_IMPERSONATION` to `disabled` ends it within five
minutes, when its access token would be renewed. In both cases the person has
to sign in again.

### Group policies and locked defaults

**Group policies** is switched under **Admin → System configuration →
Features → Users & sharing** (`FEATURE_IAM_GROUP_POLICIES_ENABLED`). Users &
groups must also be on. The seeder inserts the flag as `1`. Off means every
resolver reads only `[user, global]` and never touches `BGROUPCONFIG`.

When the flag is on, Users shows a **Policies** tab. Pick one group at a
time and set:

| Setting | What it does | Several groups |
| ------- | ------------ | -------------- |
| Default models (`DEFAULTMODEL.*`) | Suggested model per capability | First group by id |
| Allowed models (`MODELS.ALLOWED`) | Empty = every model; a list hides the rest | Union |
| Features (saved tasks, desktop agent, document tools, multi-step) | Inherit (no group row) uses the instance default. **On for this group** turns it on. **Off for this group** stores `0`, which sits ahead of the instance default, so members lose the feature even when the instance is on. Across a user's groups, any **on** wins | OR among group rows; merged group value precedes the instance default |
| Rate-limit tier (`RATELIMITS.TIER`) | Which limit table `checkLimit()` uses | Highest of NEW / PRO / TEAM / BUSINESS |

A personal setting still wins unless you lock the **instance** default.
Locked defaults live in **Users → Policies** in the **Locked instance
defaults** panel (always visible; not tied to the selected group). They flip
`BCONFIG.BLOCKED` on the global row, so the lock applies to every group and
every user. While a lock is on, the group value configured on the same page is
stored but not read. Unlock to use the group value again. Locked defaults show
**Set by your administrator** on the user's model settings; a group default
(when not locked) shows **Default from your group**. Changing a locked setting
on the user model page returns **409** `iam.settingLocked`.

Locking a key that has no global `BCONFIG` row is rejected (**422**
`iam.noInstanceDefault`); set the instance value first. The lock endpoint never
creates an empty global row.

Search embeddings (`VECTORIZE`) stay instance-wide: you can store a group
default, but the indexer and the user's Search dropdown still use the global
row.

Acceptance script: `_devextras/testing/iam/policy-demo.sh`.

The Users, sharing, and policy switches live under
**Admin → System configuration → Features → Users & sharing**. The page
reloads the runtime config so Users, Share, and Policies appear without a
restart. For automated deployments pin a flag with its `FEATURE_*` environment
variable (the toggle then shows as locked); SQL remains available too:

```sql
INSERT INTO BCONFIG (BOWNERID, BGROUP, BSETTING, BVALUE)
VALUES (0, 'IAM', 'SHARING_ENABLED', '1')
ON DUPLICATE KEY UPDATE BVALUE = '1';
```

### MCP tool permissions and group policy

Each MCP connection carries its own per-tool choice (Auto, Approve, Block;
see [Tool permissions](CONNECTIONS.md#tool-permissions-every-mcp-connection)).
For the tools of a connection that choice **replaces the instance default**
set under **Features & tools → tools & automation**. Group and agent
policies still apply on top and can only tighten: a tool a group blocks is
locked in the connection's list. With tool approvals switched off
(`TOOLS.APPROVALS_ENABLED`), Block still holds, Approve tools are refused and
Auto tools run. Existing connections moved to the new defaults (writes Auto,
destructive Approve) and show a one-time notice to their owner.

### The hub: connections used from other apps

People can reach their own MCP connections and custom tools from scripts and
AI clients through Synaplan ([Hub](HUB.md)). Each person decides what is shared
under **Apps → Hub**, one service at a time; an administrator cannot share a
service for someone. What an administrator controls:

- **The switch.** `FEATURE_TOOLS_HUB_ENABLED` (Features → Tools & approvals)
  is on by default and stops every hub call at once. A group policy can switch
  it off for a group.
- **The permissions.** Hub calls run through the same gate as chat, so the
  instance default, group policies, and Block on a connection hold for the
  hub too. While approvals are switched off, tools set to Approve are
  not offered through the hub at all.
- **The record.** Every call leaves the audit action `hub.tool_called` (Users
  → Audit) with the service, the way in (`api` or `mcp`), the client, and the
  outcome. Arguments are not written to the audit log.

Connections an organisation shares with people and the paired cloud are never
relayed through the hub. A key reaches the hub only with a `hub:read`,
`hub:write` or `*` scope.

### Publishing an agent to a group

1. Turn groups and sharing on (both flags above).
2. Create a custom agent under **AI → Agents** (**AI → Instructions**
   while `FEATURE_AGENTS_ENABLED` is off). System agents with owner `0`
   cannot be shared — everyone can already use them.
3. Open **Share** and grant **Can use** to the group (for example Sales).
4. Members of that group see the agent in their list and the classifier
   may pick it. Its knowledge folder `TASKPROMPT:{topic}` rides with the
   share. Users outside the group get **403** on `GET /api/v1/prompts/{id}`.
5. A shared **saved task** is run as the member's own copy
   (`POST /api/v1/saved-tasks/{id}/copy`) — trigger resets to manual. The
   agent on that task must also be usable (owned, system, or shared
   `use`), otherwise the copy returns **409** `iam.assistantNotShared`.
6. A shared **widget** can be opened read-only (`read`) or co-edited (`edit`).
   Embed code, visitor sessions, and transcripts stay with the owner.

Acceptance script (HTTP only): `_devextras/testing/iam/publish-demo.sh`.

### Plugin-declared kinds

A plugin `manifest.json` may declare shareable rows in `plugin_data`:

```json
{
  "provides": {
    "resourceKinds": [
      {
        "key": "synaform:form",
        "dataType": "form",
        "labelKey": "synaform.kind.form",
        "permissions": ["read", "use", "edit"]
      }
    ]
  }
}
```

`key` must be `{pluginId}:{name}`. Permissions are a subset of
`read`, `use`, `edit`, `manage`. An invalid field fails plugin load and names
the field. Shared rows are loaded with
`PluginDataRepository::findSharedWith($userId, $pluginId, $dataType)`.

Public token links are unchanged. Admins do not see other users' chats,
files, agents, tasks, or widget transcripts unless those items are shared
with them.

**Users & groups** is on by default (`FEATURE_IAM_GROUPS_ENABLED` on the
Features tab). Members see **Account → My groups**. Rollback is the same toggle
(or SQL with `'0'`, or `FEATURE_IAM_GROUPS_ENABLED=false`). Group rows stay in
the database.

API keys: a key reaches the Users routes only with `iam:read`, `iam:manage`,
`*` or `legacy` ([key scopes](OPENAI_COMPATIBLE_API.md#key-scopes)). The
[hub](HUB.md) needs `hub:read`, `hub:write` or `*`.

---

## Self-awareness (`SELF_AWARE`)

The AI can answer "what can you do here?" from a live capability
inventory, and "how do I …?" from a system-owned copy of
[docs.synaplan.com](https://docs.synaplan.com/). Both are gated by the
`SELF_AWARE` BCONFIG group (owner 0). Rows are insert-if-missing on
`app:seed` and are never overwritten.

### Flags

| Group / Key | Default | Effect when off |
|-------------|---------|-----------------|
| `SELF_AWARE / ENABLED` | `true` | No inventory block, `/help` falls through to ordinary chat, the `synaplan` topic is hidden from routing. Byte-identical to a pre-feature install. |
| `SELF_AWARE / INVENTORY_IN_GENERAL` | `true` | Inventory is injected only into the `synaplan` topic, not into everyday `general` chat. |
| `SELF_AWARE / DOCS_RAG_ENABLED` | `true` | No documentation retrieval and no `docs_loaded` citations. The corpus sync still runs. |
| `SELF_AWARE / DOCS_MANIFEST_URL` | `https://docs.synaplan.com/docs-manifest.json` | Empty string disables sync (air-gapped). Point at a mirror that serves the same three endpoints (`/docs-manifest.json`, `/raw/{slug}.md`, `/llms.txt`). |

Resolution for the boolean flags is per-user → owner 0 → built-in default.
`DOCS_MANIFEST_URL` is operator-only (owner 0).

### Commands

```bash
# Live capability block for a user (default user id 2)
docker compose exec -T backend php bin/console app:selfaware:inventory --user 2

# Refresh the SYSTEM:synaplan documentation corpus
docker compose exec -T backend php bin/console app:selfaware:sync-docs
docker compose exec -T backend php bin/console app:selfaware:sync-docs --dry-run
docker compose exec -T backend php bin/console app:selfaware:sync-docs --force

# Release spot-check (needs a live chat model; not part of `make test`)
docker compose exec -T backend php bin/console app:selfaware:eval --install=no_engine
```

`app:selfaware:sync-docs` also runs in the daily scheduler slot (after
`app:updates:check`) and is queued when a new published version is
recorded. It never runs at container boot. The corpus is owner 0 /
`SYSTEM:synaplan` and does not appear in any user's file list.

An unreachable manifest leaves the previous corpus in place. An empty
`DOCS_MANIFEST_URL` prints `skipped` and exits 0.

### Release checklist: `KNOWN_ABSENT`

There is no `docs/RELEASE.md`. Before every release that ships a capability,
review `PlatformCapabilityInventory::KNOWN_ABSENT`:

1. **Remove** any entry a shipped feature now provides.
2. **Add** an `alternative` (and an `adminHint` when an operator can enable
   the missing piece) for anything newly and deliberately unsupported.

This is the only hand-maintained list in the feature. Leaving a stale
entry makes the AI deny something the install can do; missing an
entry makes it invent a capability.

---

## Integrations

| Channel | Guide |
|---------|-------|
| Email | [EMAIL.md](EMAIL.md) |
| WhatsApp | [WHATSAPP.md](WHATSAPP.md) |
| Widget / Embed | [WIDGET.md](WIDGET.md) |
| OpenAI-compatible API | [OPENAI_COMPATIBLE_API.md](OPENAI_COMPATIBLE_API.md) |
| Anthropic-compatible API (Claude Code) | [ANTHROPIC_COMPATIBLE_API.md](ANTHROPIC_COMPATIBLE_API.md) |

### Linked platforms

A **linked platform** is a Nextcloud, ownCloud or OpenCloud server whose users
work with Synaplan from the cloud, with their own Synaplan account. No cloud
holds a credential of its own that reaches anyone's data: everything a cloud
does for a person, it does with that person's token. The Outlook add-in
(Synamail) uses its own bridge page and is always on.

Everything under `/api/v1/platform-links/*`, `/api/v1/me/platform-links*` and
`/oauth/*` is gated by `PLATFORM_LINKS.ENABLED` (on by default — **Features →
Platforms & desktop**, `FEATURE_PLATFORM_LINKS_ENABLED`); with the flag off
those routes answer **404** and nothing in the UI changes.

```sql
INSERT INTO BCONFIG (BOWNERID, BGROUP, BSETTING, BVALUE)
VALUES (0, 'PLATFORM_LINKS', 'ENABLED', '1')
ON DUPLICATE KEY UPDATE BVALUE = '1';
```

**Clouds with their own accounts (Nextcloud, ownCloud): OAuth2.** Synaplan is
an OAuth2 authorization server for them (metadata at
`/.well-known/oauth-authorization-server`). A cloud registers itself by
dynamic client registration (RFC 7591, `POST /oauth/register`) with its
address, redirect URIs, the public keys it signs with, and where Synaplan may
notify it. It authenticates with signed client assertions (`private_key_jwt`)
only: Synaplan stores public keys (RSA of 2048 bits or more, or EC P-256),
never a client secret. Each person connects once: the cloud's server pushes
the authorization request to Synaplan (RFC 9126, `POST /oauth/par`) and sends
the person's browser to Synaplan with the reference it got back; they sign in
and allow the cloud (`/connect/cloud`, which lists what the cloud may do), and
the cloud receives that person's access and refresh tokens (code flow with
PKCE, refresh tokens rotate). The code in between works once and for five
minutes, and a second request with it is refused. When that request is right
otherwise (the cloud's signature, the verifier and the address of the sign-in),
somebody else may have the code too: the tokens it gave end, and the person
connects the cloud once more. Registering grants no access to anyone's data.

Pushing the request is required, not optional: it names the cloud account
being linked (`external_id`), and Synaplan takes that from the cloud's server
only. A browser arriving at `/oauth/authorize` with parameters of its own is
shown that the request is unknown. A pushed request lasts ten minutes and is
decided once.

Who may register is set by `PLATFORM_LINKS_REGISTRATION`:

| Value | Effect |
| ----- | ------ |
| `pending` (default) | Anyone may register; the client waits until an administrator approves it under **Admin → Users → Platform instances** |
| `open` | Anyone may register and is active at once (every person still consents on their own) |
| `token` | Only with the initial access token in `PLATFORM_LINKS_REGISTRATION_TOKEN` |

A registration that presents `PLATFORM_LINKS_REGISTRATION_TOKEN` is active at
once in every mode. That token approves one client and is then spent; the
next cloud needs a new value. The token must be at least 32 characters, and
a wrong guess is limited to 10 per hour per address. Registrations without
it are limited to 10 per hour per address. Revoking an instance ends every
person's link and every token it holds.

**A cloud that shares Synaplan's identity provider (OpenCloud with the same
Keycloak)** needs no registration: `PLATFORM_LINKS_OIDC_CLOUD*` configure it
(see `backend/.env.example`). People's tokens are exchanged in Keycloak; a
person's link is created on their first call through the cloud. It names the
person by the token claim in `PLATFORM_LINKS_OIDC_CLOUD_USER_CLAIM` (default
`sub`) and follows the token: when that value changes, the link takes the new
one on the person's next call (audit action `platform_link.rebound`), unless
it is already another link. Change the claim for an identity provider where
`sub` is not stable, for example one whose operator recreates an account when
it changes (same login, same mail address): set it to the claim the cloud
itself knows its users by (one people cannot edit themselves), and have the
cloud app use the same claim. `email` counts only when the token carries
`email_verified: true`. The app
reports what it takes with `PUT /api/v1/platform-links/oidc-cloud`, using one
of those people's tokens (`azp` is `PLATFORM_LINKS_OIDC_CLOUD_CLIENT_ID`).
Names this Synaplan does not know are ignored, so a newer app and an older
core still work together. Until that report has arrived, Synaplan offers no
copy and no pickup: an older app is never left waiting for an answer. A
restart keeps the report. Changing the cloud type starts it again.

**The paired cloud's MCP server, for everyone, with nothing to set up.** Set
`PLATFORM_LINKS_OIDC_CLOUD_MCP_URL` to the MCP endpoint of that cloud
(opencloud-mcp, streamable HTTP) as Synaplan reaches it, for example
`http://opencloud-mcp.cloud.svc.cluster.local:8090/mcp`. When that variable is
empty, an administrator can save the same address on **Manage → Connections →
MCP Servers**, or under System settings → Inbound Channels → MCP servers. The
saved address is read on each call, so it applies with no restart. When the
variable is set, both pages show it and the field cannot be changed. Every
person signed in through the shared identity provider then finds the cloud
under **Manage → Connections → MCP Servers** as a built-in connection and can
ask in chat for their spaces and files. Empty is off; it only counts while
`PLATFORM_LINKS_OIDC_CLOUD_TYPE`, `_URL` and `_CLIENT_ID` are set.

- **Sign-in.** Synaplan sends the person's own identity provider access token
  (the one their browser holds for Synaplan) as the bearer. Nothing is
  registered, nothing is stored, and no other credential stands in for it. The
  MCP server validates the token and exchanges it for a cloud token itself. So
  the access tokens the identity provider issues to Synaplan's client
  (`OIDC_CLIENT_ID`) must carry what the MCP server asks for in `aud`: its own
  resource address (for example `https://cloud.example.com/mcp`) and, for the
  token exchange, its client id. In Keycloak these are two audience mappers on
  Synaplan's client; Keycloak does not act on the `resource` parameter.
  Synaplan's own audience (`OIDC_BEARER_AUDIENCE`, else `OIDC_CLIENT_ID`) must
  stay in `aud` as before.
- **Address.** The address is yours, so it may be plain http and may sit in a
  private network (same cluster, private ingress). Loopback and link-local
  addresses are refused, and Synaplan sends the token to exactly this address
  and follows no redirect. Servers that people add themselves keep the rule
  for public addresses. With outbound enforcement on (`EGRESS_*`), put the
  host on the allow list like the cloud's inbound address.
- **Where it works.** In the browser: chat, the connection test and the tool
  list run in the person's request, where the token is. Not in the background:
  Saved Tasks on a schedule, approvals resumed by a worker, API keys, channels
  (mail, WhatsApp, Telegram), people who signed in another way, and chat turns
  handed to the stream pump (`RUNTIME.STREAM_PUMP`) have no token. There the
  connection is not offered, or the call ends with "sign in again", and
  nothing else is tried. That includes a tool set to **Approve** (the default
  for destructive tools): the approved call is carried out by a worker, which
  has no token, so it does not run. A token that expires during a turn is renewed once
  with the browser's refresh token. A streamed chat answer cannot hand the
  renewed tokens back to the browser, so leave "Revoke Refresh Token" off in
  the Keycloak realm (its default) or people are signed out at their next
  refresh after such a turn.
- **What a person can change.** On or off, and the permissions of its tools.
  Not the address and not the sign-in; the connection cannot be deleted and is
  not part of an export. The list shows the cloud's public address, not the
  one Synaplan calls.
- **Switches.** The usual ones apply: `MCP.CLIENT_ENABLED`,
  `MULTITASK.MCP_FETCH_ENABLED` (and `MCP_ACTION_ENABLED` for writes), and the
  task's **MCP data sources** (on for General Chat on a new installation).
- **Turning it off.** Empty the variable. The built-in connections are then
  neither listed nor called; they come back, with the tool permissions people
  chose, when the variable is set again.

**What a user sees.** **Channels & integrations → Linked platforms** lists the
user's own links (platform, host, external id) with *Disconnect*, which ends
the link and the cloud's tokens for that person. A cloud ends a link the same
way when the person leaves there (RFC 7009 revocation).

**Security model.** Redirect URIs are matched exactly against the URIs the
client registered (HTTPS only outside dev, same host as the client, at most
ten). Only a signed-in person consents: no API key reaches the consent
endpoints. An address that fails client authentication 30 times in a minute
waits (HTTP 429) before it may try again on any OAuth endpoint. Every
register, approve, revoke, link and disconnect writes a Users → Audit row.
Linking a cloud account that already belonged to another Synaplan account ends
the old account's grant and moves the link to the new account
(`platform_link.linked` with the previous user id) — one external user is never
two Synaplan accounts at once.

A grant belongs to one person, one cloud and one cloud account. Disabling or
revoking one account leaves the person's other accounts on that cloud working.

Endpoint reference: [Swagger UI](http://localhost:8000/api/doc) → tag
*Platform Links*, and the server metadata.

### AI plugs (S1–S5)

Extraction, web search and rerank go through `App\Plug\` registries.
FileProcessor still runs today's built-in strategies (native → Tika →
vision → STT). Extra adapters whose keys are not built-in (today:
`docling`) run first when an admin adds them to a family chain, and fall
through if they fail, so a down sidecar never blocks an upload.

Web search is one switch on **Admin → System configuration → Web search**
(`WEB_SEARCH.ENABLED`, on when the row is missing). Off means chat does not
search. On means the admin picks one preferred engine — Brave, SearXNG,
Tavily, Exa, Firecrawl, SpecStream or Perplexity — plus an optional
fallback. Brave's API key and result count sit on the Brave card. The next
chat search uses the new engine with no restart. **Test query** shows up to
five titles. When two or more engines are ready, each person chooses in
**Preferences**; the admin's engine is the default until they do.

Rerank stays **off** by default (`RERANK.ENABLED=0`) until a live eval
shows recall@5 up and p95 latency inside the budget. An admin turns it
on under **Admin → AI infrastructure → Knowledge search → Reranking**: pick a catalog
rerank model (TEI / Jina / Cohere / Voyage), set how many extra
snippets to fetch and the millisecond budget, optionally allow the
summary model as a costly fallback, and run **Test order** on sample
snippets. Chat search is unchanged while rerank is off.

Importing models saves typing each row by hand. On **Providers & keys**,
an OpenAI-compatible endpoint card has **Import models** and the local
AI card has **Import pulled models**. The preview lists what the
endpoint offers with a guessed capability tag you can edit, and an
**already added** badge for rows the catalog has. **Import** creates
only the new rows; running it again says nothing changed, and it never
touches a model you switched off or made a default. The optional
**Check what each model can do** box sends two tiny requests per model
(one chat, one embeddings) and refines the guess — it uses a little
credit, so it is off by default. The scheduled model health check also
re-lists each import source: a model the endpoint no longer offers is
marked **not offered by endpoint** and (only when auto-disable is on)
switched off; it recovers by itself when the endpoint lists it again.
An **unreachable** endpoint marks nothing, so a brief outage never
retires a model. Native Ollama is not capability-probed this way.

Image generation on the same endpoint uses the OpenAI Images API
(`POST {base}/images/generations`), not the Responses API. Tick
**text2pic** on the endpoint, import or add a model whose id the
gateway already serves (for a local box, LocalAI's `flux.1-schnell`),
and set that model as the image default under Settings. `/pic` then
draws with that model. The endpoint does not edit an attached picture;
remove the attachment or pick another image model for edits.

Under Admin, **AI infrastructure** (`/admin/setup`) is the page. The
**Document reading** tab shows adapter health, lets an admin reorder a
family chain, and offers **Test with a file**; below it, **Reading
services** holds the URL, timeout and a connection test for Tika and
Docling (plus Docling max file size), the PDF rasterizer and Whisper.
**Providers & keys** holds the provider key cards (Perplexity included:
its key serves the Perplexity web search, and its Sonar chat models are
retired). **Knowledge search** holds embeddings, the
vector database, the search thresholds and the rerank settings and test.
The web search picker is a platform setting on **System configuration →
Web search**.

Settings table: [CONFIGURATION.md — AI plugs](CONFIGURATION.md#ai-plugs-plugs).

---

## Troubleshooting

### Logs

```bash
docker compose --env-file deploy/.env -f deploy/compose.yaml logs -f backend
docker compose --env-file deploy/.env -f deploy/compose.yaml logs -f db
docker compose --env-file deploy/.env -f deploy/compose.yaml \
  logs --tail=100 backend
```

### Restart Services

```bash
docker compose --env-file deploy/.env -f deploy/compose.yaml restart backend
docker compose --env-file deploy/.env -f deploy/compose.yaml up -d
```

### Full Reset (Development Only — Never in Production)

The following command **permanently destroys all data** including the database, uploads, and AI models. There is no recovery without a backup.

```bash
docker compose down -v
make up
```

**Do not run `docker compose down -v` on production systems.**

---

> **[Main README](../README.md)** · **[Documentation Index](README.md)** · **Track 2: Administration, Security & Billing (1/9)**  
> **← Previous:** [1.9 Updating on Coolify](UPDATE_COOLIFY.md) · **Next:** [2.2 Health Probes & Uptime Monitoring →](HEALTH_MONITORING.md)

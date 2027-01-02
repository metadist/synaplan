> **[Main README](../README.md)** · **[Documentation Index](README.md)** · **Track 1: Getting Started & Deployment (3/9)**  
> **← Previous:** [1.2 Installation & Deployment](INSTALLATION.md) · **Next:** [1.4 Feature Flags & Module Gates →](FEATURE_FLAGS.md)

# Configuration & AI Providers

> **In this guide:** How Synaplan's three configuration layers work (`backend/.env` boot variables, the encrypted database store for AI provider keys, and live `BCONFIG` runtime switches), how to set up first-run or SSO-only authentication, and how to configure AI providers, extraction chains, web search, and media jobs.

**On this page:**
- [Quick Reference](#quick-reference) · [First-Run Setup](#first-run-setup) · [SSO-Only Instances (OIDC)](#sso-only-instances-no-local-accounts)
- [Worker Pools](#worker-pools) · [Access Policy](#access-policy)
- [AI Providers & Availability](#ai-providers) · [Importing Models & Endpoint Rules](#importing-models-from-an-endpoint)
- [Database](#database) · [Redis (Required)](#redis-required)
- [Multi-Task Routing](#multi-task-routing-bconfig) · [Saved Tasks](#saved-tasks-bconfig) · [Research](#research-bconfig)
- [Connectors (M365 & Dropbox)](#microsoft-365-connector-bconfig) · [Async Media Jobs](#async-media-jobs-bconfig)
- [Audio (Whisper & Piper TTS)](#audio-transcription-whisper) · [Office Conversion (Collabora)](#office-conversion-collabora-code) · [WhatsApp](#whatsapp-integration) · [Email](#email-channel) · [Qdrant](#qdrant-vector-database)
- [Production Settings](#production-settings) · [Users, Sharing & Directory (`IAM`)](#users-sharing-and-directory-iam) · [Linked Platforms](#linked-platforms-platform_links) · [Messages Gateway](#messages-gateway-messages_gateway) · [AI Plugs (`PLUGS`)](#ai-plugs-plugs) · [Feature Flags](#feature-flags-feature_)

---

Synaplan reads configuration from three places, and it matters which one you reach for:

| Where | What belongs there | Takes effect |
|-------|--------------------|--------------|
| `backend/.env` (or `deploy/.env`) | Infrastructure and boot settings: database, Redis, public URLs, `APP_SECRET`, channel credentials, and `FEATURE_*` pins | When the container starts |
| **Admin → AI infrastructure → Providers & keys** (`/admin/setup`) | AI provider API keys — validated live, stored encrypted in the database | Immediately, no restart |
| **Admin → System configuration** (`/admin/config`), backed by `BCONFIG` rows | Behavior switches: multi-task routing, async media jobs, access policy, white-label branding | Immediately, no restart |

Provider keys are the common case and belong in the UI — see [AI Providers](#ai-providers) below. Environment variables remain supported for scripted and orchestrated deploys.

Which variables arrive depends on the install. The Compose stack in `deploy/` passes on a fixed list and ignores every other name in `deploy/.env`: the list, and the way to add to it, are in [Settings of a Self-Hosted Install](CONFIGURATION_SELFHOST.md). On Kubernetes the chart's values file decides ([its list](https://github.com/metadist/synaplan-charts/blob/main/docs/environment-variables.md)). The development stack loads all of `backend/.env`.

![Admin → AI Providers: every provider listed with a connection badge, a free-tier hint and a single field to paste the key into](images/tour/provider-setup.webp)

## Quick Reference

| Variable | Default | Description |
|----------|---------|-------------|
| `APP_ENV` | `dev` | Environment: `dev`, `prod`, `test` |
| `APP_URL` | `http://localhost:8000` | Public URL for widgets/embeds/OAuth |
| `FRONTEND_URL` | `http://localhost:5173` | Frontend URL for email links |
| `REDIS_DSN` | `redis://redis:6379` | **Required.** Cache, sessions, locks, queues, realtime engine ([details](#redis-required)) |
| `REALTIME_ENABLED` | `true` | WebSocket realtime layer (Centrifugo) — see [REALTIME.md](REALTIME.md) |
| `SETUP_WIZARD_ENABLED` | `true` | Serve the [first-run setup wizard](#first-run-setup) on an installation that has no administrator |
| `SETUP_TOKEN` | *unset* (a random token is printed to the log) | Setup token supplied by the deployment, at least 20 letters and digits ([details](#first-run-setup)) |
| `REGISTRATION_ENABLED` | *unset* (a new installation stores off) | Pins every self-sign-up door (email, Google, GitHub, Apple, setup wizards). An existing account still signs in. Does not govern OIDC. Overrides Admin → System Configuration ([Who can sign in](IDENTITY.md)) |
| `REGISTRATION_MODE` | `open` | `open`: a self-sign-up is active at `NEW`. `admission`: a new account needs a paid plan or an invitation code ([details](IDENTITY.md)) |
| `SIGNUP_PAUSED` | *unset* | Temporarily closes every self-sign-up door. The answer is `SIGNUP_PAUSED` (503) |
| `OIDC_ALLOW_USER_PROVISIONING` | `true` | The only switch that stops a first OIDC sign-in from creating an account. Independent of `REGISTRATION_*` |
| `SYMFONY_TRUSTED_PROXIES` | *unset* | The proxy that actually connects to Synaplan, so sign-up limits see the visitor and not the ingress. Trust only that hop |
| `LOGIN_IP_LIMIT`, `LOGIN_ADDRESS_LIMIT` | `20`, `10` | Wrong passwords on the sign-in form per 15 minutes: per connection (an IPv6 /64 counts as one), and per account address from any connection. A full window answers `LOGIN_RATE_LIMITED` (429) before the password is checked ([details](ADMIN.md#wrong-passwords-on-the-sign-in-form)) |
| `CONTENT_REPORT_USER_LIMIT`, `CONTENT_REPORT_IP_LIMIT` | `30`, `10` | Content reports per signed-in account per hour, and per client IP per hour from the public page of a shared chat. Each report emails the operator inbox ([details](ADMIN.md#content-reports)) |
| `TURNSTILE_SITE_KEY`, `TURNSTILE_SECRET_KEY` | *unset* | Human check in front of sign-up, sign-in, "forgot password" and the social doors. When set, reCAPTCHA is ignored. A solved check counts only for the form it was solved for, and only when it was solved on a host of `FRONTEND_URL` or `APP_URL` |
| `TURNSTILE_HOSTNAMES` | *unset* | More host names a Turnstile check may be solved on, comma separated (`app.example.com,chat.example.org`). Needed only when people reach the installation under a name that is neither the host of `FRONTEND_URL` nor of `APP_URL`; without it their check is refused with `SIGNUP_CHALLENGE_FAILED`. A lone `*` stands for every name and switches the host name comparison off ([details](ADMIN.md#account-creation-limits-human-check-kill-switch)) |
| `GUEST_CHAT_ENABLED` | *unset* | Pins the anonymous guest trial. A channel door, not a self-sign-up door ([details](IDENTITY.md)) |
| `GUEST_MAX_SESSIONS_PER_IP` | `5` | Guest trial sessions open at once per connection |
| `GUEST_IP_MESSAGE_LIMIT`, `GUEST_MESSAGE_GLOBAL_LIMIT` | `5`, `1000` | Guest trial messages: per connection in 24 hours over all of its sessions (an IPv6 /64 counts as one), and for the whole installation per hour. A guest at either limit sees the end of the trial and the way to an account. `0` switches one off ([details](ADMIN.md#public-chats-guest-trial-and-widgets)) |
| `WIDGET_MESSAGE_IP_LIMIT` | `120` | Visitor messages to embedded chat widgets per connection per minute, over all widgets and sessions. A full window answers 429 with `connection_limit_exceeded`. `0` switches it off ([details](ADMIN.md#public-chats-guest-trial-and-widgets)) |
| `VERIFICATION_RESEND_IP_LIMIT` | `20` | "Send the verification email again" per connection per hour, on top of the cool-down each address has. `0` switches it off |
| `PROJECTS_CALENDAR_FEED_LIMIT` | `120` | How often a calendar app may read one calendar subscription address of a project per hour. Counted per address, not per connection, because a calendar service reads for many people from the same one. A full window answers 429 with `Retry-After`. `0` switches it off ([details](PROJECTS.md#switches)) |
| `PROJECTS_TALK_LIMIT` | `60` | How many messages one person may write to the other people in project chats per minute, over all chats. Such a message gets no answer and counts against no allowance, so this window stops a script; by hand nobody reaches it. A full window stores nothing and says so. `0` switches it off ([details](PROJECTS.md#switches)) |
| `FEATURE_<GROUP>_<SETTING>` | *unset* | Pins one wave feature flag (`FEATURE_IAM_SHARING_ENABLED=false`, `FEATURE_DESKTOP_AGENT_ENABLED=false`, …); **overrides** the toggle on Admin → System Configuration → Features. All flags default **on**. Full list: [FEATURE_FLAGS.md](FEATURE_FLAGS.md) |
| `WEB_SPEECH_ENABLED` | `true` | Fallback for chat dictation when the server cannot transcribe: the browser's Web Speech API (cloud-backed, interface language only). Whenever the server can transcribe, the microphone records for the server, which detects the spoken language. Set `false` on air-gapped instances so the browser engine is never used; without a server path the microphone is then hidden |

---

## First-Run Setup

An installation that has no administrator — `APP_ENV=prod` without
`BOOTSTRAP_ADMIN_EMAIL`/`BOOTSTRAP_ADMIN_PASSWORD`, which is what Umbrel,
Elestio, AWS and a hand-rolled `deploy/` produce — serves a short wizard at
`/setup`:

1. **Create the administrator.** Email and password, signed in immediately. The
   address counts as verified, so a missing mailer cannot lock you out.
2. **Connect an AI provider** (skippable). The same provider cards as
   **Admin → AI Providers**, narrowed to the recommended ones.
3. **Decide who may in.** Self-registration and guest chat, both explained in
   plain words. A switch that an environment variable pins is shown as pinned
   rather than as an editable value that would do nothing.

While the wizard is pending, every other API route answers
`503 SETUP_REQUIRED`; only `/api/v1/setup/*`, the health probe and the runtime
config stay open. The frontend follows that and sends every route to `/setup`, so
there is no half-configured state to stumble into.

The wizard asks for a setup token that the backend prints to its log on every
start while no administrator exists (`docker compose logs backend | grep "Setup
token"`). `docker compose exec backend php bin/console app:setup:token` prints
a new one and retires the earlier one. Only someone who can read that log can
create the administrator; `BOOTSTRAP_ADMIN_*` creates it without the browser.

A deployment can supply the token itself in `SETUP_TOKEN`, so the operator
copies it from the hosting panel instead of a log. That value is then the only
token that works, it is never printed, and the setup page names the variable.
Where the panel keeps the generated value under a name of its own, the page
names that one: on Coolify, `SERVICE_PASSWORD_SETUPTOKEN`.
It needs at least 20 letters and digits (case and separators do not count); a
shorter value is ignored and the backend prints a random token as before. Let
the platform generate it — the Coolify template does — and never reuse a value
across installations: until the administrator exists, whoever knows it can
claim the server. Changing it takes effect on the next start.

`SETUP_WIZARD_ENABLED=false` switches the wizard off. An installation without an
administrator then has no browser route in at all, which is the right choice when
the account only ever comes from automation or from an identity provider — see
[SSO-only instances](#sso-only-instances-no-local-accounts).

Once an administrator exists the wizard is closed for good, and it does **not**
reopen if every administrator is later deleted or demoted — a wizard that
reappears on a running instance would let the next visitor claim it. Use
`app:admin:reset-password --promote` for that case, see
[Lost Administrator Password](ADMIN.md#lost-administrator-password).

**Dev and test installations never see the wizard**, because their fixtures seed
a demo account. To reopen it on a running dev stack, without touching the volume:

```bash
make -C backend setup-reset
```

That is `app:setup:reset`, which deletes every account and the completion flag,
then the next page load lands on `/setup` again. It refuses to run outside
`APP_ENV=dev` or `test`. Add `--keep-policy` to leave the registration and
guest-chat switches at the values the previous run stored.

The reset only holds until the backend container restarts: the entrypoint sees an
empty `BUSER` table and loads the demo fixtures again, and any account closes the
wizard. Start the stack with `SEED_DEMO_DATA=false` to keep it open across
restarts:

```bash
docker compose down -v
SEED_DEMO_DATA=false make up
```

---

## SSO-Only Instances (No Local Accounts)

An instance whose users all come from an identity provider does not need the
wizard: there is no local administrator to create, and everything the wizard
writes can come from the environment instead. Switch it off and let the IdP
decide who is an administrator:

```dotenv
SETUP_WIZARD_ENABLED=false
REGISTRATION_ENABLED=false
GUEST_CHAT_ENABLED=false

OIDC_DISCOVERY_URL=https://idp.example.com/realms/main
OIDC_CLIENT_ID=synaplan
OIDC_CLIENT_SECRET=…
OIDC_AUTO_REDIRECT=true
```

`OIDC_DISCOVERY_URL` is the issuer's address. Synaplan reads the discovery
document at `<issuer>/.well-known/openid-configuration`. The full discovery
address works as well: Synaplan removes the `/.well-known/openid-configuration`
part instead of adding it a second time.

The database then stays empty until the first person signs in, and that is a
normal steady state rather than a pending setup: the API serves requests as
usual, and the login page offers the identity provider instead of the wizard.

**Administrators come from claims.** On sign-in, the roles found at
`OIDC_ROLE_CLAIMS` are matched case-insensitively against `OIDC_ADMIN_ROLES`; a
match writes a directory grant of `ADMIN`. Losing the role removes that
grant. The level stays the highest grant that remains, so a tier Stripe still
grants is not dropped to `NEW`. Both variables have Keycloak-shaped defaults
and only need changing for a different provider:

| Variable | Default | Notes |
|----------|---------|-------|
| `OIDC_ADMIN_ROLES` | `admin,realm-admin,synaplan-admin,administrator` | Claim values that grant admin |
| `OIDC_ROLE_CLAIMS` | `realm_access.roles,resource_access.{client_id}.roles,groups` | Dot-notation paths; `{client_id}` expands to `OIDC_CLIENT_ID`. Azure AD: `roles`. Auth0: `https://myapp\.com/roles` |
| `OIDC_SCOPES` | `openid email profile offline_access` | Permissions requested at sign-in. `offline_access` is rewritten to `offline` when discovery lists `offline` and not `offline_access` (Kinde). A refused permission stops sign-in and names that permission. |
| `OIDC_PROVIDER_LABEL` | empty | Button text. Empty shows "Enterprise SSO" in the visitor's language. |

Two properties of that mapping are worth knowing before you rely on it:

- **A role change takes effect on the next sign-in.** The claims are read during
  the login callback and on every OIDC Bearer request, not on cookie-backed
  session requests or token refresh. Revoking admin in the IdP does not end a
  session that is already open.
- **A token that carries no role claim at all changes nothing.** An empty result
  is treated as "no information", so a misconfigured claim path cannot silently
  demote every administrator. Verify the path once against a real token rather
  than assuming the default fits your provider.

**Sign-in partners.** Next to the main provider, an install can sign people in
through more OpenID Connect providers, each with its own client and fixed
identity rules: the issuer and the subject are the account, an email that
another account has refuses the sign-in, and a partner's roles never make an
administrator. Without `OIDC_PARTNER_ISSUERS` nothing changes. The fields, the
addresses to register and the troubleshooting are in
[Sign-in partners](OIDC_PARTNERS.md).

| Variable | Default | Notes |
|----------|---------|-------|
| `OIDC_PARTNER_ISSUERS` | empty (no partners) | A JSON list of objects, one per partner: `slug`, `name`, `issuer` and `clientId` are required. `payer`, `level`, `accountUrl`, `levelClaim` and `accountUrlClaim` say that the partner pays for its people and which level they get ([Who pays](OIDC_PARTNERS.md#who-pays-for-a-partners-people)). A refused entry is skipped and logged as `OIDC partner entry refused`; the main provider and the other partners keep working. Read once per process, so a change needs a restart of the backend and the worker |
| `OIDC_PARTNER_<SLUG>_CLIENT_SECRET` | *unset* | The client secret of one partner, the slug in capitals with `-` as `_` (`acme` reads `OIDC_PARTNER_ACME_CLIENT_SECRET`). No other variable can hold it, and an entry without its secret is refused |

```dotenv
OIDC_PARTNER_ISSUERS='[{"slug":"acme","name":"ACME Cloud","issuer":"https://login.acme.example/realms/main","clientId":"synaplan","listed":true}]'
OIDC_PARTNER_ACME_CLIENT_SECRET=change-me
```

The partner registers the redirect URI
`{APP_URL}/api/v1/auth/partner/<slug>/callback`, and links its people to
`{APP_URL}/api/v1/auth/partner/<slug>/login`.

**Sales partners.** The partner registry records which partner brought an
account, under which distributor, and who manages a partner. Every sign-in
partner is a partner in it. Guide: [Sales partners](PARTNERS.md).

| Variable | Default | Notes |
|----------|---------|-------|
| `PARTNERS` | empty | A JSON list of objects, one per partner: `slug` and `name` are required; `distributor` (an account's email), `status` (`active` or `paused`), `affiliateRef` and `managers` (a list of emails) are optional. It wins over the stored row of the same slug. A refused entry is skipped and logged as `Partner entry refused`; the other entries and every sign-in keep working. Read once per process |
| `FEATURE_IAM_PARTNERS_ENABLED` | off | The switch for the pages that show the registry (`IAM.PARTNERS_ENABLED`). The registry is written either way |
| `CONFIG_IAM_PARTNERS_ACTIVE_DAYS` | `30` | For how many days after its last activity a customer counts as active, 1 to 365 (`IAM.PARTNERS_ACTIVE_DAYS`) |

```dotenv
PARTNERS='[{"slug":"acme","name":"ACME Cloud","distributor":"sales@reseller.example","managers":["it@acme.example"]}]'
```

**No AI provider step either.** The wizard's provider page is a convenience, not
the only way in: a key in the environment (for example `GROQ_API_KEY`,
`ANTHROPIC_API_KEY`, `OPENAI_API_KEY`) is picked up on start, so a fully
configured instance needs no browser step at all. See
[AI Providers](#ai-providers).

Recovery does not depend on the IdP. `php bin/console app:admin:reset-password
--promote` still creates or promotes a local administrator if the identity
provider becomes unavailable, see
[Lost Administrator Password](ADMIN.md#lost-administrator-password).

---

## Worker pools

Production worker mode (`APP_ENV=prod`) runs two PHP pools. `streams` serves
the long AI routes. `api` serves everything else, so a server full of
streams still answers a short request. Dev and the test stack do not use
worker mode.

| Variable | Default | Meaning |
| --- | --- | --- |
| `FRANKENPHP_WORKER_NUM` | `16` | Workers in the `api` pool |
| `FRANKENPHP_STREAM_WORKER_NUM` | the api pool's count | Workers in the `streams` pool. Project exports take at most a quarter of them, and at least one |
| `FRANKENPHP_MAX_WAIT_TIME` | `15s` | How long a request waits for a free worker before a 503 |
| `FRANKENPHP_NUM_THREADS` | unset | Total FrankenPHP threads. Leave unset unless you need to cap them |
| `FRANKENPHP_MAX_THREADS` | unset | Upper bound for threads. Leave unset unless you set it |

A 503 on a long route carries `Retry-After: 5` and a `server_busy` body. Chat
and the widget retry three times, then say the server is busy. A page on
another origin (the mobile app, an embedded widget) can read that answer too.

Before raising the stream pool on the web nodes, check that Galera
`max_connections` can take one more connection per stream worker, and change
one node first.

The capacity watchdog, usage recording and outbound mode sit next to these
pools. The operator guide is
[Runtime and outbound traffic](https://docs.synaplan.com/runtime-setup).
The keys are listed in [RUNTIME_OPTIONS.md](RUNTIME_OPTIONS.md).

## Access Policy

Who may create an account, who may sign in, and which switch controls it is
[Who can create an account, and who can sign in](IDENTITY.md). Read that page
before changing these variables. The rules that matter when you only have this
table open:

- `REGISTRATION_ENABLED=false` closes every self-sign-up door: the email form,
  Google, GitHub, Apple, and an integration setup wizard. An account that
  already exists still signs in through those doors.
- `OIDC_ALLOW_USER_PROVISIONING` is a different door. Registration does not
  stop the directory, and the directory does not stop registration.
- `SIGNUP_PAUSED=true` is the same close as registration off, temporary, and
  the runtime config shows it.
- `REGISTRATION_MODE=admission` requires a paid plan or an invitation code.
  Leave it at `open` until one of those exists.

Self-registration and guest chat are also switches in **Admin → System
Configuration**, stored in `BCONFIG` and effective without a restart. The setup
wizard writes the same two rows.

A new installation starts **closed**. When its first administrator is created,
through the setup wizard or `BOOTSTRAP_ADMIN_*`, Synaplan stores:

| Row | Value | Effect |
| --- | ----- | ------ |
| `ACCESS.REGISTRATION_ENABLED` | `false` | Nobody can sign up. The wizard's access step starts with sign-up off and stores what the administrator picks |
| `SYSTEM_FLAGS.PLAN_LIMITS_WITHOUT_BILLING` | `true` | The plan limits apply although billing is off, guest chat included (`RATELIMITS_ANONYMOUS`) ([details](BILLING_SELFHOST.md)) |
| `RATELIMITS_NEW.*` quotas | `0` | A Free-plan account (level `New`) has no usage until an administrator changes its level under **Users** |

An installation that had users before keeps its settings. So does the
development stack with demo data, which never creates its administrator
through these paths.

`REGISTRATION_ENABLED` and `GUEST_CHAT_ENABLED` act as a **pin**: when either
is set in the environment, it wins over the database and the admin UI marks
the field as overridden. Leave them unset unless a deployment has to guarantee
the setting, such as an SSO-only instance. Both accept `true`/`false`.
Unsetting the variable and restarting hands control back to the database.

`REGISTRATION_MODE` follows the same pin. See
[Who may create an account](ADMIN.md#who-may-create-an-account-open-or-admission).

---

## AI Providers

Synaplan supports multiple AI providers. Configure one or more.

**Recommended: the setup UI.** Log in as admin and open **Admin → AI Providers**
(`/admin/setup`). Keys entered there are validated with a live request, stored
**encrypted in the database** (`BCONFIG`, group `provider_keys`,
keyed off `APP_SECRET`), and take effect without a restart — web requests use the
new key at once, long-running processes (the messenger worker, FrankenPHP worker
mode) within a few seconds, because each memoizes resolved keys briefly. The
wizard can also apply the recommended default models for a provider in one
click (same as `php bin/console app:provider:apply-defaults <provider>`).

**Env variables still work** and are the right tool for scripted/orchestrated
deploys: a key found in the environment is imported into the encrypted store the
first time the backend resolves it ("transfer on first load"). Rotating the env
value rotates the stored copy; a key saved through the UI permanently wins over
the env var, so you can delete it from `.env` afterwards. Keys never appear in
migrations, seeders, or anything tracked by git.

Two caveats for the env path:

- **The environment is read when the container starts.** Editing `backend/.env`
  on a running stack changes nothing until you restart:
  `docker compose restart backend worker`.
- **Placeholder values are ignored.** Template text such as
  `your-api-key-here` is not imported and the provider stays unconfigured, so an
  untouched `.env.example` never looks like a working setup.

> **Back up `APP_SECRET`.** Stored keys are encrypted with a key derived from it.
> If `APP_SECRET` changes, existing rows can no longer be decrypted: the affected
> providers report as unconfigured and you have to re-enter their keys (or restore
> them from `.env` and restart). Rotate `APP_SECRET` only when you can re-enter
> every provider key afterwards.

### Availability

Every install seeds the full model catalog. Which rows a person can pick is decided when the list is read, from the same provider check the router already uses (`ChatReadinessService::providerAvailability()`). A provider counts as available when its API key or server URL is present. An Ollama model also has to be pulled on that server. Saving a key under **Admin → AI Providers** surfaces that provider's models immediately. The catalog does not need to be seeded again, and the container does not need a restart.

| Who | What they see |
| --- | --- |
| Regular users | Only models of available providers, from `GET /api/v1/config/models`. Everything else is hidden, including Ollama rows that are not pulled yet. |
| Administrators | The same picker, unless `includeUnavailable=1` is passed on that config endpoint (admins only). The catalog under **Manage → Agents → Models** is `GET /api/v1/admin/models`, which already returns every row and does not take that parameter. Unavailable rows stay in that list, greyed, with a badge: **Provider not configured** or **Not pulled**. |

**Select suggested models** recommends only within the providers this installation can reach. A new account does not get frozen per-user default rows; the install-wide defaults apply until that person chooses a model.

Local speech-to-text is a catalog row too (`service: Whisper`, tag `sound2text`). It is available when `WHISPER_ENABLED` is on and the whisper.cpp binary plus the `WHISPER_DEFAULT_MODEL` file are present, so an air-gapped install can bind SOUND2TEXT without a cloud key. Set `WEB_SPEECH_ENABLED=false` on those installs: Chrome's Web Speech API sends audio to Google.

Operators can inspect and narrow the catalog from the CLI. Disable is a soft deactivate (`BACTIVE=0`, `BSELECTABLE=0`). The row stays, so chat history that points at it still resolves, and the next `app:seed` does not turn it back on. There is no command that deletes catalog rows. A row that is actually missing is inserted again on the next seed, as a new id, which breaks chat history that still points at the old one. That is why a disable keeps the row.

```bash
php bin/console app:provider:list
php bin/console app:provider:list --fresh
php bin/console app:model:enable --provider groq
php bin/console app:model:disable --provider openai
php bin/console app:model:enable --only ollama --only piper --only whisper
```

`--only` is an allow-list: those providers are enabled and every other catalog provider is soft-disabled. A cloud provider added in a later release stays off until you extend the list. It cannot be combined with `--provider` or with per-model keys. Helm exposes the same switches as `models.providers.only`, `models.providers.enabled`, and `models.providers.disabled`.

### Groq (Recommended - Free Tier)

```bash
GROQ_API_KEY=gsk_your_key_here
```

Get a free key at [console.groq.com](https://console.groq.com)

### OpenAI

```bash
OPENAI_API_KEY=sk-your_key_here
```

Unlocks chat/vision (GPT-5.x / GPT-6) plus image generation. The catalog ships
[`gpt-image-2.5-flare`](https://developers.openai.com/api/docs/models/gpt-image-2.5-flare)
(everyday, lower latency) and
[`gpt-image-2.5-sunburst`](https://developers.openai.com/api/docs/models/gpt-image-2.5-sunburst)
(editing precision). Both bill the same token rates; Synaplan stores a
per-image estimate by quality × size because the generation path does not
capture usage tokens. `gpt-image-2.6-flare` and `gpt-image-2.6-sunburst` are
selectable too. They bill the same token rates, and Synaplan reuses the 2.5
per-image estimates for them. `gpt-image-1` and `gpt-image-1.5` are retired.

### Anthropic (Claude)

```bash
ANTHROPIC_API_KEY=sk-ant-your_key_here
```

### Google Gemini

```bash
GOOGLE_GEMINI_API_KEY=your_key_here
```

Also unlocks the Google media models (Nano Banana image generation, Gemini Omni video, Gemini 3.8 TTS).

### Mistral

```bash
MISTRAL_API_KEY=your_key_here
```

Chat and vision (Mistral Large 4, Mistral 5 Flash and Nano) plus the Voxtral audio pair (transcription + TTS).

### xAI (Grok)

```bash
XAI_API_KEY=your_key_here
```

Long-context chat and image understanding (Grok 4.7, 4.6 and 4.5, each with a 500K window), Grok Imagine for image and
video generation, and Grok voice for speech synthesis and transcription. Grok 4.7 accepts a reasoning
depth (`low` / `medium` / `high` / `xhigh`); Grok 4.5 and 4.6 always reason at a
fixed depth, so the Thinking toggle has no effect on them. Grok TTS reads its voice roster live from
xAI (default `eve`; the five core voices eve, ara, rex, sal and leo are also available offline) and
delivers the audio in one piece — xAI streams synthesis over a WebSocket only, which this backend
does not speak. The realtime Speech-to-Speech API is not supported. Get a key at
[console.x.ai](https://console.x.ai/) under **Team → API Keys**.

### TrustedTokens (sovereign, Germany)

```bash
TRUSTEDTOKENS_API_KEY=your_key_here
```

Open-weight models (GLM 5.3, GLM 5.3 Flash, Chimera, GPT OSS 120B) served from GPUs in Munich by TNG
Technology Consulting, under German jurisdiction with zero data retention. Synaplan talks to
its OpenAI-compatible API at `https://api.trustedtokens.eu/v1`. Get a key at
[trustedtokens.eu](https://trustedtokens.eu/) under **Account → API Access**.

### A2Agent (Chinese frontier models, gateway)

```bash
A2AGENT_API_KEY=your_key_here
```

Qwen, DeepSeek and MiniMax through the A2Agent gateway (`https://a2agent.me/v1`).
Prompts are processed by mainland-China model vendors; A2Agent serves users
outside mainland China. Operators handling EU personal data decide per their DPA.
Model ids are case-sensitive (MiniMax is `MiniMax-M3`). Use a pay-as-you-go key — daily-capped
subscription plans are unsuitable for a production platform key. Get a key at
[a2agent.me](https://a2agent.me/) under **dashboard → API keys**. Integration
guides: [a2agent.me/integrations](https://a2agent.me/integrations).

### Meta (Muse Spark and Muse Wonder)

```bash
META_API_KEY=your_key_here
```

Muse Spark 1.3, Muse Wonder (`muse-wonder-1.0`), Muse Image, and Muse Voice Transcribe
through the Meta Model API at `https://api.meta.ai/v1`. Spark and Wonder do chat and
image understanding with a 1M context. Spark stays the chat default: Wonder costs more
and is meant for complex, long-running work. Muse Image generates and edits pictures
at $0.01 per image. Muse Voice Transcribe turns a recording into text ($0.18 per hour,
up to 10 minutes). The live transcription WebSocket is not used.
Meta's own SDK reads `MODEL_API_KEY`; Synaplan stores the same secret as `META_API_KEY`.
Create a key at [dev.meta.ai](https://dev.meta.ai/) under **API keys → Create API key**
(the key is shown only once).
Docs: [dev.meta.ai/docs/models](https://dev.meta.ai/docs/models).

### Cerebras

```bash
CEREBRAS_API_KEY=your_key_here
```

Qwen 3.8 27B (chat with tools, image understanding) and GPT OSS 120B (text only) on
Cerebras Inference at `https://api.cerebras.ai/v1`, at roughly 2,000–3,000 tokens per
second. The Thinking toggle maps to `reasoning_effort`: off sends `none` on Qwen and
`low` on GPT OSS, which cannot switch reasoning off. Image requests to Qwen always run
without reasoning, and images must be PNG or JPEG. Prompts are processed by Cerebras in
the US. Create a key at [cloud.cerebras.ai](https://cloud.cerebras.ai/) under
**API Keys**; a free trial is available with a smaller context (65K) and rate limits.
Docs: [inference-docs.cerebras.ai](https://inference-docs.cerebras.ai/).

### LLMTR (sovereign, Turkey)

```bash
LLMTR_API_KEY=your_key_here
```

OpenAI-compatible chat at `https://llmtr.com/v1`. The catalog rows are the
models LLMTR hosts in Turkey: Gemma 4 (tools, images as base64), Qwen 3.8 27B
(tools and JSON schema, text only) and Muse Glimmer 30B (tools, images,
reasoning stays on).
The same key also reaches global providers; those are not seeded. Create a
key at [llmtr.com](https://llmtr.com/). Docs: [llmtr.com/docs/en](https://llmtr.com/docs/en/).

### TensorX (EU)

```bash
TENSORX_API_KEY=your_key_here
```

OpenAI-compatible chat at `https://api.tensorx.ai/v1`, hosted in the EU.
TensorX says it keeps no prompt data. A key allows 60 requests per minute and
2,000,000 tokens per minute, so a busy install should not point its sort
model here. The key is checked against `GET /v1/models`, which lists the
models only with a valid key. Prices come from TensorX's own list, not from
LiteLLM. The catalog has three rows: GLM 5.3 (chat, text only), GLM 5.3 Flash
(chat) and GLM 5.3 Flash (Vision). "Use as default" binds GLM 5.3 to chat and
GLM 5.3 Flash to image reading and to the routing summary model (`SUMMARIZE`).
Sorting, planning, tools and analysis stay with the provider that has them,
because TensorX accepts `strict` schemas without enforcing them. Document and
conversation summaries follow the analysis model, then the chat model. Create a key at [app.tensorx.ai](https://app.tensorx.ai). Docs:
[docs.tensorx.ai](https://docs.tensorx.ai/).

### Hetzner (Germany, Finland)

```bash
HETZNER_API_KEY=your_inference_token_here
```

OpenAI-compatible chat and embeddings at `https://inference.hetzner.com/v1`,
hosted by Hetzner in Germany and Finland. Hetzner keeps no prompts or answers
and trains on none; the regular Hetzner data processing agreement covers it.
The token is an Inference token (it starts with `hit_`), not a Hetzner Cloud
API token: create it in the [Hetzner Console](https://console.hetzner.com)
under your project → Inference. It is checked against `GET /v1/models`.

A token allows 100 requests per minute per model and has a monthly spending
cap (default €10 excl. VAT, adjustable in the Console). When the cap is
reached Hetzner refuses every request until it is raised; Synaplan says so
instead of retrying. Prices come from Hetzner's own list (EUR, converted to
USD in the catalog), not from LiteLLM. There is no SLA.

The catalog has six rows: GLM 5.3 (chat, text only), GLM 5.3 Flash (chat
and Vision), Bienenelfe 1 by Aleph Alpha (chat, German and English), Qwen4
35B (chat and images; in languages other than English it can slip in Chinese
words) and BGE M3 (embeddings, 1024 dimensions). "Use as default" binds GLM
5.3 to chat and GLM 5.3 Flash to image reading and to the routing summary
model (`SUMMARIZE`). Sorting, planning, tools and analysis stay with the
provider that has them. The search index (`VECTORIZE`) is not changed:
switching it to Hetzner's BGE M3 means indexing the files again. Every
request sends a reasoning level the model lists, so GLM does not fall back to
its most expensive level. Images go up inline: PNG, JPEG, GIF and WebP as
they are, other raster formats such as HEIC converted to PNG first. Hetzner
reads no image links, so the API refuses one before the call. Docs: [docs.hetzner.com/ai/inference-api](https://docs.hetzner.com/ai/inference-api/).

### OpenRouter

```bash
OPENROUTER_API_KEY=your_key_here
```

OpenAI-compatible chat at `https://openrouter.ai/api/v1`: one key for models
of many labs. Synaplan picks the model; OpenRouter picks the host for each
request. Every request asks for hosts with zero data retention
(`provider.zdr`), refuses hosts that may train on the data
(`provider.data_collection: deny`) and caps the price at $5 per million
input and $15 per million output tokens (`provider.max_price`), so a model
whose every host costs more is refused. `provider.zdr` follows the account's
Safety Retention choice: a self-serve account also allows hosts that keep
prompts for a while for abuse checks, until its privacy settings
([openrouter.ai/settings/privacy](https://openrouter.ai/settings/privacy)) say
"ZDR only" for Google and for all other models. No request field excludes
them, so set "ZDR only" for the zero-retention rule to hold. Hosts may be
outside the EU. The key
is checked against `GET /api/v1/key`, because the model list answers without
a key. LiteLLM does not price these rows.

The catalog has three rows: GLM 5.4 (chat), DeepSeek V4.1 Flash (chat) and
GLM 5.4 (Vision). **Use as default** binds GLM 5.4 to chat and image reading
and DeepSeek V4.1 Flash to the routing summary model (`SUMMARIZE`); sorting,
planning, tools and analysis stay with the provider that has them. A row's
price is the highest any zero-retention host listed for the model when the row
was written. It is the estimate before a call. After the call, usage is billed
at what OpenRouter charged (`usage.cost` of the answer, in US dollars), plus
the instance's markup: less when a cheaper host answered. OpenRouter takes a
fee when credit is bought by card (5.5 %, at least $0.80, in its FAQ on
2026-12-16) that this amount does not hold; set
`CONFIG_BILLING_PROVIDER_FEE_PERCENT={"openrouter":5.5}` so every call counts
it (see "Seats and billing"). When an answer names
no amount, the call is billed at the row's price, with cached input as input,
and the usage row's price snapshot says `cost_source: catalog`. Every other
OpenRouter model is added from the model library. Create a key at
[openrouter.ai/settings/keys](https://openrouter.ai/settings/keys).

### HuggingFace

```bash
HUGGINGFACE_API_KEY=hf_your_key_here
```

### Image & video generation

```bash
THEHIVE_API_KEY=your_key_here          # Flux Schnell, SDXL
HIGGSFIELD_API_KEY=your_key_here       # Soul, Reve, DoP, Kling 2.1
HIGGSFIELD_API_SECRET=your_secret_here # both halves are required
LOOPLING_API_KEY=your_key_here         # HappyWan, Seedance 2.6 (+ Flash), PixVerse V7
```

loopling renders text to video and image to video at `https://loopling.ai/v1`.
Create a key at [loopling.ai/developers/keys](https://loopling.ai/developers/keys);
it is checked against `GET /v1/me`. An uploaded first frame is sent to loopling
and named by its file id, so the installation needs no public address. The clip
is billed at what loopling charged; the catalog price is the estimate. A render
can take up to the deadline loopling names for it, and the job waits that long,
six hours at most.
Every request carries `metadata.client = synaplan` and nothing about the user.
With `EGRESS.MODE = enforce`, also put the host of the finished clips on
`EGRESS.ALLOW`, and a host that one redirects to.

A media job downloads a finished clip from loopling, Higgsfield or xAI without
the provider's key and over https only, also after a redirect. It does not
store a clip larger than 256 MiB.
Docs: [loopling.ai/developers](https://loopling.ai/developers).

### Cloudflare Workers AI (embeddings)

```bash
CLOUDFLARE_ACCOUNT_ID=your_account_id
CLOUDFLARE_API_TOKEN=your_token_here
EMBEDDING_FALLBACK_PROVIDER=cloudflare  # optional auto-failover
```

### Local Ollama

No API key needed. Models are pulled automatically.

```bash
# Disable auto-download if needed
AUTO_DOWNLOAD_MODELS=false
```

### Model prices

Every catalog entry carries the provider's own in/out rate, which drives the cost badges in
the model selector, the Statistics page, and the per-tier budgets. Adding a model, retiring
one, or changing a price is a catalog + migration job — see
[PRICING_MAINTENANCE.md](PRICING_MAINTENANCE.md).

### Importing models from an endpoint

An admin can import the models an OpenAI-compatible endpoint (vLLM, LiteLLM, TGI, …) or the
local Ollama already offers instead of adding each by hand — see
[ADMIN.md — AI plugs](ADMIN.md#ai-plugs-s1s5). Notes that affect configuration:

- **No flag, no new env var.** Import is an admin action; new rows are created selectable and
  active with no default binding, so nothing routes to them until you pick them.
- **Idempotent.** Re-importing only refreshes a `lastSeenAt` timestamp; operator toggles
  (selectable / active / default) and prices are never overwritten.
- **Capability probe cost.** The opt-in probe sends two tiny requests per model (one
  `chat/completions` with `max_tokens: 1`, one `embeddings` with a one-word input), capped at
  50 models per preview. It is off by default and never runs for native Ollama.
- **Scheduled re-check.** `app:model:health-check` re-lists each import source. A model missing
  from a **successful** listing is recorded offline (`not offered by endpoint`) and soft-disabled
  only when `MODELHEALTH.AUTO_DISABLE_ENABLED=1`; an **unreachable** endpoint changes nothing.

### Where an OpenAI-compatible endpoint may point

Every base URL an administrator saves, tests or imports from is checked before the server
connects to it ([GHSA-26f3-684h-hpjh](https://github.com/metadist/synaplan/security/advisories/GHSA-26f3-684h-hpjh)):

- Only `http://` and `https://` URLs. The probe does not follow redirects and connects to the
  address the hostname resolved to during the check, so a name cannot point somewhere else between
  the check and the request.
- **Your own network is allowed by default** — a LocalAI, vLLM or Ollama box on `10.x`, `172.16/12`,
  `192.168.x`, loopback, an IPv6 ULA or an overlay-VPN address (`100.64/10`) is the normal case for a
  self-hosted gateway. Link-local addresses (`169.254.0.0/16`, `fe80::/10` — where cloud metadata
  services answer) and the other reserved ranges are always refused.
- `OPENAI_COMPATIBLE_PUBLIC_UPSTREAMS_ONLY=1` switches to the public-only policy every
  user-supplied URL already gets: private networks are refused when an endpoint is saved or probed.
  Recommended for hosted and multi-tenant installations whose administrators are not the people
  who run the servers. Endpoints saved before the flag was set keep serving chat until they are
  edited; **Test** and **Import models** then name the flag in their error message.

---

## Database

```bash
DATABASE_WRITE_URL=mysql://user:password@db:3306/synaplan
DATABASE_READ_URL=mysql://user:password@db:3306/synaplan
```

Default Docker setup uses these internally. Only change for external databases.

---

## Redis (required)

```bash
REDIS_DSN=redis://redis:6379
LOCK_DSN=redis://redis:6379
```

Redis is **mandatory infrastructure** (no filesystem fallback): it backs the
Symfony cache pools, locks, rate-limiter, sessions, the Messenger queues
(Redis Streams) and the Centrifugo realtime engine. `/api/health` returns
**HTTP 503 while Redis is unreachable** so load balancers drop the node.

- All compose files ship a `redis` service — it must be running.
- Multi-node production: point every node at the same managed/HA Redis.
- Upgrading an existing install from the old Doctrine queue? Follow the
  cutover runbook in `_devextras/SYSADMIN-help.md`
  ("Upgrading: Doctrine → Redis queue cutover") — queued jobs are **not**
  migrated automatically.

Realtime (Centrifugo) secrets live next to it — `REALTIME_TOKEN_SECRET` and
`REALTIME_API_KEY` **must** be replaced in production: with `APP_ENV=prod`
the backend refuses to mint WebSocket tokens (and skips publishes) while
they still have the shipped `changeme_*` placeholders. See
[REALTIME.md](REALTIME.md).

---

## Multi-Task Routing (BCONFIG)

The multi-task routing pipeline (AI planner + task DAG, see
[DEVELOPMENT.md](DEVELOPMENT.md#message-routing-multi-task)) is configured via
**BCONFIG** database settings, not environment variables. Admins manage the
master switch in the UI (**Settings → Routing**); the rest can be set per
group in the `BCONFIG` table.

| Group / Key | Default | Description |
|-------------|---------|-------------|
| `MULTITASK / ROUTING_ENABLED` | `true` (new installs)¹ | Master switch: plan multi-step requests as a task DAG |
| `MULTITASK / SHADOW_MODE` | `false` | Generate + persist plans for analysis, but answer via the legacy path |
| `MULTITASK / PARALLEL_ENABLED` | `false` | Execute independent media nodes concurrently (subprocess offload) |
| `MULTITASK / MAX_PARALLEL` | `3` | Concurrency cap for parallel media nodes |
| `MULTITASK / NODE_TIMEOUT` | `120` | Per-node subprocess timeout (seconds) |
| `MULTITASK / EMAIL_SEARCH_ENABLED` | `true` (seeded)² | `email_search` DAG node and a chat run's `search_mail` tool: live read-only search over the user's IMAP accounts and Microsoft 365 connections. Off: neither is offered |
| `MULTITASK / URL_FETCH_ENABLED` | `true` | `url_fetch` DAG node, Watched pages, and a chat run's `web_fetch` tool (read a page by its address). Off: none of them; web search still works |
| `MULTITASK / MCP_FETCH_ENABLED` | `true` (seeded)² | Reading from MCP connections: the `mcp_fetch` DAG node and the tools of a connection that change nothing, in a chat run, a Saved Task step "Use a tool", the Hub, the Messages API and the OpenAI-compatible API, and a pasted Confluence, Jira or Notion link read through a connection (the person's own, or the organisation's shared Notion). Off: none of them offers or calls such a tool; a pasted Confluence or Jira link is left to the public page reader, and a `notion.so` link gets a note that it could not be read |
| `MULTITASK / MCP_ACTION_ENABLED` | `true` (seeded)² | Acting through MCP connections: the `mcp_action` DAG node, every other tool of a connection on the same paths, and `save_to_notion` in a chat run, a plan or a Saved Task's own steps. Off: none of them is offered or called; an approved call that has not run yet does not run, and a Saved Task step fails without asking for approval |
| `CLASSIFIER / FAST_PATH_ENABLED` | `false` | Skip the AI sorter for trivial chat messages (heuristic) |

¹ Existing installations are grandfathered to `0` by migration so behavior
doesn't change on upgrade — enable it per user or globally when ready.

² Seeded `1` insert-if-missing by `MultitaskConfigSeeder` (runs in `app:seed`
on container start); an operator's explicit `0` row survives every deploy.
The built-in code default stays `false` when no row exists. Mail search is
only offered when the user has a connected mail source. Each of these keys can
also be set per group (group policy) and from the environment
(`FEATURE_MULTITASK_<KEY>`).

`MCP_FETCH_ENABLED` and `MCP_ACTION_ENABLED` decide what the assistant reads
or does in a connection on its own. They do not cover what a person does with
their own clicks in the Notion app (connect, share the connection, add a file
to a page, watch a page); that follows `MCP.CLIENT_ENABLED` and
`MCP.OAUTH_CONNECTORS_ENABLED`.

## Saved Tasks (BCONFIG)

Pin a Task Prompt and run it on demand or on a schedule. Configured via
**BCONFIG**, not environment variables. Admins manage the master switch in
**Settings → Routing → Saved Tasks**. Resolution is per-user row → global row
(`BOWNERID=0`) → built-in code default (`false`). The seeder inserts a global
`1` for new and local-dev installs (insert-if-missing).

| Group / Key | Default | Description |
|-------------|---------|-------------|
| `SAVEDTASKS / ENABLED` | `true` (new / local-dev installs); code default `false` | Master switch: Saved Task APIs, AI Instructions chrome, and the Connections page. Widget chat never runs Saved Tasks. When the flag is off, `app:saved-tasks:tick` is a no-op. |

## Research (BCONFIG)

Long research runs. On unless an administrator turns them off. `RESEARCH_ENABLED=1`
pins the switch on and `RESEARCH_ENABLED=0` pins it off. See `docs/RESEARCH.md`.

| Group / Key | Default | Description |
|-------------|---------|-------------|
| `RESEARCH / ENABLED` | `0` | Master switch. Off means a new run cannot start. An existing run can still be read, stopped and deleted. |
| `RESEARCH / MAX_ACTIVE_RUNS` | `5` | How many of one person's runs may be going at once. |
| `RESEARCH / MAX_ACTIVE_THOROUGH_PER_USER` | `1` | How many thorough runs one person may have going at once. |

## Chat loop (BCONFIG)

A chat turn in the web app runs as a run: the model works in steps with its
tools (search, files, documents, media, connected tools) until it has an
answer. On for everyone. `LOOP_ENABLED=0` pins the classic single-call
path, `LOOP_ENABLED=admins` runs only the turns of administrators as runs,
and `LOOP_ENABLED=1` pins the loop on. Empty follows the stored row. Set
the variable on the backend and on the workers. The widget, agents and
saved tasks keep the classic path either way.

| Group / Key | Default | Description |
|-------------|---------|-------------|
| `LOOP / ENABLED` | `1` | `1`, `admins` or `0`. Env: `LOOP_ENABLED`. |

---

## Projects (BCONFIG)

One place per undertaking, with its files and chats. On for everyone.
`PROJECTS_ENABLED=1` pins projects on for everyone, `PROJECTS_ENABLED=paid`
for accounts on a paid plan, `PROJECTS_ENABLED=admins` for administrators
only, and `PROJECTS_ENABLED=0` pins them off. Empty follows the stored row.
See `docs/PROJECTS.md`.

| Group / Key | Default | Description |
|-------------|---------|-------------|
| `PROJECTS / ENABLED` | `1` | Master switch: `1`, `paid`, `admins` or `0`. Off means every project route answers `404 feature_not_configured`, and a chat in a project works as a plain chat. Env: `PROJECTS_ENABLED`. |
| `PROJECTS / MAX_SOURCES` | not set | A limit of your own for the files one project holds. Not set: as many as the person needs; only the storage and file quotas of the account hold. |
| `PROJECTS / MAX_ITEMS` | not set | A limit of your own for the board items (tasks, dates, decisions, costs, notes) one project holds; removed ones do not count. Not set: as many as the person needs. |
| `PROJECTS / CALENDAR_FILE_MAX_EVENTS` | `500` | Most dates a calendar file may hold. A file with more is refused as a whole; so is one of more than 1 MB. |
| `PROJECTS / INSTRUCTIONS_MAX_CHARS` | `4000` | Longest project instructions. |
| `PROJECTS / MAIL_MAX_ATTACHMENTS` | `25` | Most attachments taken from one mail. |
| `PROJECTS / MAIL_MAX_DEPTH` | `2` | How deep mails inside mails are opened. |
| `PROJECTS / BOARD_ITEMS_IN_PROMPT` | `40` | Most board items an answer in a project chat is told of: the open ones first, then the done ones. |
| `PROJECTS / BOARD_PROMPT_MAX_TOKENS` | `2000` | Most tokens those items take in the prompt of an answer, with their introduction (about 350 tokens). An item that no longer fits is counted, not shown. Below about 400 no item fits and the answer is told nothing of the board. |
| `PROJECTS / NOTES_PROMPT_MAX_TOKENS` | not set | A limit of your own, in tokens, for the project notes in the prompt of an answer, for example for the cost. Not set: every note goes along as long as they fit into what the model holds (at most half of its context window). Above a limit the newest go along, and the AI looks the others up with a tool. |
| `PROJECTS / EXPORT_ENABLED` | `0` | Taking a project along as one ZIP: `1`, `paid`, `admins` or `0`. Never reaches further than `PROJECTS / ENABLED`. Env: `PROJECTS_EXPORT_ENABLED`. |
| `PROJECTS / EXPORT_MAX_MB` | not set | A limit of your own, in megabytes of files, for one export. Above it the app offers the files group by group. Not set: no limit. |
| `FILES / MAIL_ENABLED` | `1` | `1` accepts `.eml` and `.msg` files and reads them. Off, a mail is refused like any unknown file type. |

---

## Connected tools / MCP client (BCONFIG)

Tools of a connected MCP server. Each key can be pinned from the environment as
`CONFIG_MCP_<SETTING>`, for example `CONFIG_MCP_NODE_TIMEOUT=90`.

| Group / Key | Default | Description |
|-------------|---------|-------------|
| `MCP / NODE_TIMEOUT` | `60` | How long one call to a connected server may stay quiet, in seconds (3–300). A tool call of a chat or a task runs in the worker, so a slow server delays its own step. The settings pages that list a server's tools wait the same time for it. A value that is no whole number counts as the default. |

---

## Microsoft 365 connector (BCONFIG)

Lets a user connect their Microsoft 365 account (currently delegated
`Mail.Read`) from **Manage → Connections**. The app registration is
**operator-owned and install-wide**: rows live under `BOWNERID=0` only, so a
user can never point the consent flow at an app registration the operator does
not control. Admins manage it in **Settings → Inbound Channels → Microsoft 365
(Graph)**; no restart is required.

| Group / Key | Default | Description |
|-------------|---------|-------------|
| `M365 / ENABLED` | `false` | Offer Microsoft 365 as a connection. The connect action stays hidden until client ID **and** secret are also set. |
| `M365 / CLIENT_ID` | — | Application (client) ID of the Azure app registration. |
| `M365 / CLIENT_SECRET` | — | Client secret, **stored AES-encrypted** (`APP_SECRET` derived) and masked in every API response. |
| `M365 / TENANT` | `common` | `common`, `organizations`, or a single tenant GUID. |
| `M365 / REDIRECT_URI` | `APP_URL` + `/api/v1/connections/m365/callback` | Override only when a proxy changes the public URL. Must match Azure exactly. |

**Azure app registration** — register a *Web* platform (not SPA) with the
redirect URI above, add the delegated permissions `offline_access`, `openid`,
`email`, `profile`, `User.Read`, `Mail.Read`, and create a client secret.
`offline_access` is not optional: without it Microsoft issues no refresh token
and every scheduled run stops working after an hour.

The same steps are shown inside the admin UI above the fields, with the
resolved redirect URI and the scope list as copyable values, so nobody has to
read this file to set the connector up.

Tokens are stored per user as one encrypted JSON blob in the credential vault
(`BCREDENTIALS`), never in `BCONNECTIONS`, and are refreshed automatically —
including from cron, with no user session. When Microsoft finally rejects the
grant (consent revoked, refresh token expired), the connection flips to
`reauth_required` instead of failing silently.

---

## Dropbox connector (BCONFIG)

Lets a user connect their Dropbox account as a file destination
(`save_to_folder`, channel `dropbox`) from **Manage → Connections**. Same
model as Microsoft 365: the Dropbox app is **operator-owned and install-wide**
(`BOWNERID=0`), tokens live per user in the encrypted credential vault, and a
rejected refresh flips the connection to `reauth_required`. Admins manage it
in **Settings → Inbound Channels → Dropbox**; no restart is required.

| Group / Key | Default | Description |
|-------------|---------|-------------|
| `DROPBOX / ENABLED` | `false` | Offer Dropbox as a connection. The connect action stays hidden until app key **and** secret are also set. |
| `DROPBOX / APP_KEY` | — | App key from the Dropbox App Console. |
| `DROPBOX / APP_SECRET` | — | App secret, **stored AES-encrypted** (`APP_SECRET` derived) and masked in every API response. |
| `DROPBOX / REDIRECT_URI` | `APP_URL` + `/api/v1/connections/dropbox/callback` | Override only when a proxy changes the public URL. Must match the App Console exactly. |

**Dropbox app** — create a *Scoped access* / *Full Dropbox* app at
[dropbox.com/developers/apps](https://www.dropbox.com/developers/apps), enable
the permissions `account_info.read` and `files.content.write`, and register
the redirect URI above. Switch on *Allow public clients (Implicit Grant &
PKCE)* in the app's OAuth 2 settings: the connect flow sends a PKCE
challenge with the app secret, and Dropbox answers `PKCE disallowed for
this app` while that option is off. The consent flow requests
`token_access_type=offline` — without it Dropbox issues no refresh token and
every scheduled run stops working after four hours.

The same steps are shown inside the admin UI above the fields, with the
resolved redirect URI and the permission list as copyable values.

---

## Async Media Jobs (BCONFIG)

Media generation (image, video, audio) can run as **background jobs** instead of
blocking the chat turn: the AI shows a live status banner, a completion
toast fires when the render is ready, and a global Jobs tray tracks everything.
Configured via **BCONFIG** (not env vars). Admins manage the master switch in the
UI (**Admin → AI infrastructure → Chat behavior → Background media generation**); the rest can be set per
group in the `BCONFIG` table. Resolution is per-user row → global row
(`BOWNERID=0`) → built-in code default.

| Group / Key | Default | Description |
|-------------|---------|-------------|
| `MEDIA / ASYNC_JOBS_ENABLED` | `true` (new installs)¹ | Master switch: chat/multitask media (image + video + audio) detaches to a background job vs running inline. A chat run's media always detaches, whatever this says |
| `MEDIA / JOB_POLL_INTERVAL_SECONDS` | `3` | Delay the advancer waits before re-dispatching itself for the next poll step (clamped 1–30) |
| `MEDIA / JOB_IMAGE_INLINE_FAST_MS` | `1500` | Grace window: a fast image render that finishes within this on the first advance resolves in the same turn (clamped 0–10000) |
| `MEDIA / JOB_HEARTBEAT_STALE_SECONDS` | `90` | Seconds without a heartbeat before the reaper presumes the worker died and times the job out (clamped 30–1800) |
| `MEDIA / JOB_MAX_ACTIVE_PER_USER` | `16` | Max concurrent in-flight media jobs per user (clamped 1–100). It bounds how many render at the same time, not how many a chat run makes: a run that meets it waits for a job to end and goes on. A run is held only by this and by the account's plan limits and budget |

¹ Existing installations are grandfathered to `0` by migration
(`Version20260629120000`) so behavior doesn't change on upgrade — each user
opts in via **Admin → AI infrastructure → Chat behavior → Background media generation** (or set the
group/per-user row directly).

> **Requires the `worker` container.** Async jobs are consumed by the dedicated
> `worker` service (Messenger over Redis Streams). Without it, jobs sit in
> `queued` and the chat bubble shows "Job still running" indefinitely. The worker
> **must** run in the same `APP_ENV` as the backend — see
> [DEVELOPMENT.md](DEVELOPMENT.md#the-worker-service-async-jobs).

---

## Audio Transcription (Whisper)

```bash
WHISPER_ENABLED=true
WHISPER_DEFAULT_MODEL=base          # tiny|base|small|medium|large
WHISPER_BINARY=/usr/local/bin/whisper
WHISPER_MODELS_PATH=/var/www/backend/var/whisper
FFMPEG_BINARY=/usr/bin/ffmpeg
```

Supported formats: mp3, wav, ogg, m4a, opus, flac, webm, aac, wma

---

## Text-to-Speech (Piper)

Speech **output** is a companion: [synaplan-tts](https://github.com/metadist/synaplan-tts)
(`ghcr.io/metadist/synaplan-tts`). The published image ships five voices that
match the UI locales — English, German, Spanish, French, Turkish. Local
`make up` starts it. Stop the `tts` container to hide spoken answers.

```bash
# backend/.env — only needed if TTS is not the compose service
SYNAPLAN_TTS_URL=http://tts:10200
```

**Frontend language selects the voice.** `ChatView` sends the active vue-i18n
locale with the chat request and later with each `/api/v1/tts/stream` call.
`PiperProvider` maps `en` / `de` / `es` / `fr` / `tr` to the baked voices
(`en_US-lessac-medium`, `de_DE-kerstin-low`, `es_ES-davefx-medium`,
`fr_FR-siwis-medium`, `tr_TR-dfki-medium`). If the backend detects a different reply language
(`meta.language`), that short code wins over the UI locale. An explicit
`voice=` query still overrides both. There is no separate voice dropdown.

Add further Piper models by mounting `.onnx` + `.onnx.json` files into
`EXTRA_VOICES_DIR` (`/voices-extra` on the container). Do not remount over
`/voices` — that hides the five baked models. Details:
[Adding more voices](https://github.com/metadist/synaplan-tts#adding-more-voices).

Prefer a cloud voice? Set `ELEVENLABS_API_KEY` instead (or use Gemini / Mistral /
xAI TTS models from the catalog). Whisper above is **input** only and does not
need this service.

---

## Office conversion (Collabora CODE)

Office thumbnails, PDF export, inline preview, officemaker PDF output, and
combine-as-PDF need Collabora CODE (`collabora/code`), reached over HTTP.
The standard compose file starts Collabora and defaults `OFFICE_CONVERT_URL`
to `http://collabora:9980` (`backend/.env.example`). Self-host, the minimal
file, Umbrel and AWS leave it empty unless you opt in with the `office`
profile. Set the env on the host or in the deployment compose — not in
`backend/.env` (Compose already injects the variable, so the file cannot
override it).

```bash
# Self-host and the lean file still need the profile
COMPOSE_PROFILES=office docker compose -f deploy/compose.yaml up -d

# External CODE already running (reachable from backend + worker)
OFFICE_CONVERT_URL=http://<existing-collabora-host>:9980 make up
```

```bash
# Deployment env (compose / platform), not backend/.env
OFFICE_CONVERT_URL=http://collabora:9980
OFFICE_CONVERT_TIMEOUT_MS=60000
# Turn the engine off even when the compose default would enable it:
# OFFICE_CONVERT_URL=disabled
```

Do **not** bind-mount host `/usr/bin/soffice` into the PHP container. The app
never execs LibreOffice; it only calls `OFFICE_CONVERT_URL`. Host
`apt install libreoffice` is unused by the containers. Desktop’s local
LibreOffice (Agent Skills) is a different binary on the user’s PC.

Opening a file in the editor is separate from conversion. It stays off until
both of these are set. **[Edit Office Files in the Browser](OFFICE_EDITOR.md)**
is the guide for every way to run it: the standard checkout, the small
stack, a Collabora you already run beside Nextcloud or OpenCloud, Kubernetes
and a self-hosted server.

```bash
# What the browser loads. In dev compose this is http://localhost:9981.
OFFICE_PUBLIC_URL=https://office.example.com
# What Collabora calls back. In dev compose this is http://backend:80.
OFFICE_WOPI_URL=https://app.example.com
# Optional: where the backend reads the editor's description
# (/hosting/discovery). Empty = OFFICE_PUBLIC_URL; or OFFICE_CONVERT_URL when
# OFFICE_PUBLIC_URL is on localhost, as in dev compose.
OFFICE_DISCOVERY_URL=
```

The editor and the converter may be two Collabora servers, also of different
versions: the backend asks each for itself.

With both set, **Edit document** appears in the Library and in the menu of a
file in a chat, for Word, Excel, PowerPoint, OpenDocument and RTF files. Only
the owner of a file can edit it, and a copy that is kept up to date from a
connected cloud is edited there, not here. Any other copy from a cloud becomes
a file of its own once it is edited: no later version from the cloud replaces
it. **New document** in the Library makes an empty Word, Excel or PowerPoint
file and opens it in the editor. The mobile apps do not offer the editor.

What has to be in place around it:

- Collabora's `aliasgroup1` lists the WOPI host (`OFFICE_WOPI_URL`'s scheme,
  host and port), and its `net.frame_ancestors` names the address people open
  Synaplan at. Dev compose does both. `net.frame_ancestors` takes one
  address; Collabora allows the host of `OFFICE_WOPI_URL` by itself.
- `OFFICE_PUBLIC_URL` is an address every browser can reach. It uses `https`
  when Synaplan does, and the proxy in front of it passes WebSockets on.
- `OFFICE_WOPI_URL` is an address the Collabora server can reach.
- A worker reads the `async_index` queue, as in every standard setup. It reads
  an edited file again after the editor is closed, so that chats and the
  knowledge search know the new text.

An editor that loads for a minute and then says that it does not answer is
most often one of the first two. A self-host that only wants thumbnails and
PDF export leaves the two URLs empty.

### AI in the editor

Collabora 26.04 has an AI sidebar: it answers questions about the open
document, writes and translates text, fills cells, adds slides and makes
pictures. With this switch it works with the person's own Synaplan models, and
nobody has to enter an address or a key:

```bash
# Synaplan, or Admin → System configuration → Features → Office documents
FEATURE_DOCUMENT_TOOLS_EDITOR_ASSISTANT_ENABLED=true
```

Collabora has a switch of its own, which is off as well. Add to the
`extra_params` of its container, with the address you set as `OFFICE_WOPI_URL`:

```text
--o:ai.enabled=true --o:ai.api_url=http://backend:80
```

`ai.api_url` also tells Collabora that it may call this address. Leave
`ai.api_key` and `ai.model` out: Synaplan sends both with each document.

How it behaves:

- **Model.** The person's default chat model. When that one takes no tool
  calls or its provider does not answer, the default model of the
  installation, and after that the best one that does. Pictures come from
  their default image model; the picture controls stay out while its provider
  does not answer.
- **Key.** The first document makes one API key for the person, named
  "Collabora editor". It has the scope `office:assistant`, which reaches chat
  completions, pictures and the list of models, and nothing else. Paused on
  **Apps → API & developers**, it turns the sidebar off for that person.
  Deleted, it stops at once, and the next document the person opens makes a
  new one.
- **While a document is open.** The key is answered only while its owner has a
  document open in the editor, and for up to an hour after the last one was
  closed. Copied out of an editor, it is of no use later. A key older than
  twelve hours is replaced when the person starts editing again. Only the
  person's signed-in page makes or replaces the key, never a call from
  Collabora.
- **Switched off.** Turning the switch off stops the keys that are already in
  open editors: the next question is refused with `403` and the code
  `editor_assistant_closed`.
- **Who gets it.** Every account that may hold API keys. Where plans are sold,
  that is a paid plan. Only a document opened in the browser carries the key,
  never one opened with an API key.
- **Permission.** The sidebar asks before it reads the document and before it
  changes something. What it reads goes to the provider of the model.
- **Usage.** Questions count as messages and cost what the model costs. Where a
  cost budget is enforced, a question with several steps counts once. Nothing
  of it is written into the person's chats.

A Collabora that belongs to another platform can use Synaplan too. Where that
Collabora has `ai.allow_user_settings` on and the platform keeps personal
settings, a person enters the address of Synaplan, an API key and a model in
the AI part of **File → Options**. The `id` of each model is on **Apps → API &
developers**, and a key made there with **API access** is enough.

---

## WhatsApp Integration

```bash
WHATSAPP_ENABLED=true
WHATSAPP_ACCESS_TOKEN=your_meta_access_token
WHATSAPP_APP_SECRET=your_meta_app_secret
WHATSAPP_WEBHOOK_VERIFY_TOKEN=your_verify_token
```

See [WhatsApp Integration Guide](WHATSAPP.md) for setup details.

---

## Email Channel

```bash
# SMTP for outgoing emails
MAILER_DSN=smtp://user:pass@smtp.example.com:587
```

See [Email Integration Guide](EMAIL.md) for full setup.

---

## Qdrant Vector Database

Qdrant is included in `docker-compose.yml` and starts automatically with Synaplan.
It powers AI memories (user profiling) and RAG document vector search.

Qdrant runs as an internal Docker service. The default `QDRANT_URL=http://qdrant:6333` in `backend/.env` is enough when Qdrant has no authentication. Set `QDRANT_API_KEY` to the same value as `QDRANT__SERVICE__API_KEY` on the Qdrant process (required for Qdrant Cloud). The key is sent as the `api-key` header. Leave it empty and no credential is sent.

The documents collection gets a full-text index on each chunk's text the first time it is used. Knowledge search on Qdrant then matches keywords and meaning, with the same owner scopes. A MariaDB vector store stays meaning-only; the vector storage screen says so.

**This is optional** — Synaplan works fully without it (memories and vector search will be disabled).

---

## Production Settings

For production deployments:

```bash
APP_ENV=prod
APP_SECRET=generate_a_random_32_char_string

# Public URLs (replace with your domain)
APP_URL=https://your-domain.com
FRONTEND_URL=https://your-domain.com

# Session cookies are signed with APP_SECRET. TOKEN_SECRET is not read.
# CORS_ALLOW_ORIGIN is not read either. The API allows any browser origin;
# the session cookie is HttpOnly. Do not treat that unused variable as a lock.
```

### Authentication cookies over plain HTTP

The `access_token`, `refresh_token`, and OIDC cookies are marked `Secure` when
`APP_URL` uses `https://`. A browser never sends a `Secure` cookie back over
plain HTTP, so a deployment that is reachable only over HTTP — a LAN appliance
such as umbrelOS, which serves every app from `http://<device>.local:<port>` —
would log in successfully and lose the session on the next request. Deriving the
flag from `APP_URL` keeps those deployments usable without weakening anything
that is served over HTTPS.

Set `AUTH_COOKIE_SECURE` only when the detection cannot work: `true` when TLS is
terminated by a proxy that `APP_URL` does not reveal, `false` to serve an
HTTPS-configured deployment over plain HTTP anyway. Leave it empty otherwise.
Only an explicit `http://` or `https://` scheme decides — if `APP_URL` is unset
or carries no scheme, production falls back to `Secure` cookies.

```bash
AUTH_COOKIE_SECURE=
```

---

## Users, sharing and directory (`IAM`)

The four feature switches live in **Admin → System configuration → Features
→ Users & sharing**, the remaining settings under **Access → Sharing & audit**
(`BCONFIG` group `IAM`, owner 0). They take effect immediately — no restart.
The switches are **on by default**; pin one off for an automated deployment
with its `FEATURE_*` environment variable (see
[Feature flags](FEATURE_FLAGS.md)).

| Setting | Default | Meaning |
| ------- | ------- | ------- |
| `IAM.GROUPS_ENABLED` | `1` | Users page, groups, audit tab (`FEATURE_IAM_GROUPS_ENABLED`) |
| `IAM.SHARING_ENABLED` | `1` | Share dialog and “Shared with me” (requires groups; `FEATURE_IAM_SHARING_ENABLED`) |
| `IAM.GROUP_POLICIES_ENABLED` | `1` | Users → Policies and group-layer defaults (requires groups; `FEATURE_IAM_GROUP_POLICIES_ENABLED`) |
| `IAM.EVERYONE_SHARES` | `disabled` when anyone can sign up, otherwise `any_owner` | Who may share with everyone who has an account (`any_owner` / `admins_only` / `disabled`). `disabled` removes that audience, including shares users created earlier, until you pick another value; those shares are kept and come back when you switch. A public instance (open self-registration) runs `disabled`. A missing row fails closed while sign-up is open. System agents and plugin-pack agents stay available to every account on every value. |
| `IAM.DIRECTORY_SYNC_ENABLED` | `1` | Put users into groups from the OIDC groups claim at sign-in (`FEATURE_IAM_DIRECTORY_SYNC_ENABLED`) |
| `IAM.DIRECTORY_GROUPS_CLAIM` | `groups` | Dotted claim path for directory groups |
| `IAM.DIRECTORY_GROUP_NAMES` | `{}` | JSON map of claim value → display name |
| `IAM.ADMIN_IMPERSONATION` | `audited` | `audited` writes an audit row; `disabled` blocks “View as user” |
| `IAM.AUDIT_RETENTION_DAYS` | `365` | Days to keep Users audit rows; `0` keeps them forever |
| `IAM.PARTNERS_ENABLED` | `0` | The pages that show the partner registry (`FEATURE_IAM_PARTNERS_ENABLED`); see [Sales partners](PARTNERS.md) |
| `IAM.PARTNERS_ACTIVE_DAYS` | `30` | For how many days after its last activity a customer counts as active in a partner's numbers, 1 to 365 (`CONFIG_IAM_PARTNERS_ACTIVE_DAYS`) |

Group policy rows live in `BGROUPCONFIG`. Only this allow-list is read from
the group layer (`IAM.GROUP_POLICIES_ENABLED` must be on):

| Key | Type | Merge across a user's groups |
| --- | ---- | ------------------------------ |
| `DEFAULTMODEL.{CHAT,VECTORIZE,PIC2TEXT,SOUND2TEXT,MEM,TOOLS}` | catalog key | First group by `BGROUPS.BID` |
| `MODELS.ALLOWED` | JSON list of catalog keys | Union; empty = no restriction |
| `SAVEDTASKS.ENABLED`, `DESKTOP_AGENT.ENABLED`, `DOCUMENT_TOOLS.ENABLED`, `MULTITASK.*_ENABLED` | bool | OR among group rows (`1` wins). A group `0` is not inherit: the merged group value sits ahead of the instance default, so members are forced off even when the global row is `1`. Delete the group row (`null` from the Policies tab) to inherit again |
| `RATELIMITS.TIER` | `NEW` / `PRO` / `TEAM` / `BUSINESS` | Highest |

A locked global row (`BCONFIG.BLOCKED = 1`) wins alone and is instance-wide —
the Users → Policies lock panel is not scoped to the selected group. Keys
outside this list never consult `BGROUPCONFIG`. See
[Group policies and locked defaults](ADMIN.md#group-policies-and-locked-defaults).

See [Users and groups](ADMIN.md#users-and-groups) in the admin guide.

---

## Research and checking models

Reading sources and fact-checking have no model setting of their own. Both
use the **Choosing a topic** model (`DEFAULTMODEL.SORT`), then the analysis
model, then the chat model; a model the person's group, seat or provider
policy does not allow, or one that is down, is skipped. If no allowed model
can fill a role, a research run stops and names the job.

A chat answer is not checked by a model before it is delivered. A fixed rule
reads the statements that link to a page of the run: a number, a price or a
date that is not in the text of the linked page moves the link to a page of
the run that holds it, and a figure no page of the run holds costs the
statement its link. Nothing is rewritten, no note is added, and there is
nothing to configure.

When the checker belongs to the same model family as the model that writes
a research report, the report keeps only statements backed by a verified
quote and says so.

`DEFAULTMODEL.READ`, `DEFAULTMODEL.VERIFY` and `RESEARCH.VERIFY_CANDIDATES`
from older versions are no longer read. The planner slot `DEFAULTMODEL.PLAN`
(set with a provider's default bindings) is an instance setting: a member's
own row from an older version is not read.

---

## Linked platforms (`PLATFORM_LINKS`)

Lets users of a registered Nextcloud / ownCloud / OpenCloud instance link the
Synaplan account they already have instead of getting a provisioned one
(`BCONFIG` group `PLATFORM_LINKS`, owner 0). On by default (**Features →
Platforms & desktop**, `FEATURE_PLATFORM_LINKS_ENABLED`); toggling needs no
restart. The Outlook add-in bridge is not affected by this flag.

| Setting | Default | Meaning |
| ------- | ------- | ------- |
| `PLATFORM_LINKS.ENABLED` | `1` | `/api/v1/platform-links/*`, `/api/v1/me/platform-links*`, the **Linked platforms** page and the admin tab. Off = those routes return 404 |

Fixed limits (constants, not settings): link codes expire after 300 s and are
single-use; 20 codes per user per hour; 10 anonymous instance registrations
per IP per hour. See [Linked platforms](ADMIN.md#linked-platforms).

---

## Files of a linked cloud (`CLOUD_FILES`)

What the [file apps](CONNECTIONS.md#file-apps-opencloud-nextcloud-owncloudonline)
for OpenCloud, Nextcloud and ownCloud.online build on: which of a person's
cloud files Synaplan can search, and the folders and files it watches. On by
default. Off, the routes under `/api/v1/cloud/` answer
`404 feature_not_configured`, and a file app that asks no longer offers
watching. No restart is needed for a stored value.

| Setting | Variable | Default | Meaning |
| ------- | -------- | ------- | ------- |
| `ENABLED` | `CLOUD_FILES_ENABLED` | `1` | Master switch. `1` pins it on and `0` pins it off. Empty follows the stored row, and a missing row is on |
| `WATCHES_PER_PERSON` | `CONFIG_CLOUD_FILES_WATCHES_PER_PERSON` | `20` | Folders and files one person may watch at the same time |
| `WATCHES_PER_INSTANCE` | `CONFIG_CLOUD_FILES_WATCHES_PER_INSTANCE` | `1000` | Folders and files all people of one linked cloud may watch at the same time |
| — | `CLOUD_FILES_GLYPH_BIRD` | empty | Address of your own sign for "Synaplan can search this file". Empty shows the bundled one |
| — | `CLOUD_FILES_GLYPH_EYES` | empty | Address of your own sign for "Synaplan watches this" |

A limit that is not a whole number above zero reads as its default. The
scheduler (`app:cloud-watches:sweep`) and the worker have to run, or a
watched file waits.

---

## Messages gateway (`MESSAGES_GATEWAY`)

Coding-client settings. What each mode does is in
[ANTHROPIC_COMPATIBLE_API.md](./ANTHROPIC_COMPATIBLE_API.md#feature-flags-bconfig-group-messages_gateway).
Admins edit them under **Manage → Developer & devices → Coding clients**.

Every setting can be set from the environment, so an installation by Helm
chart offers coding clients without a click on that page. A switch is pinned
with `FEATURE_MESSAGES_GATEWAY_<SETTING>` (`true` or `false`), every other
setting with `CONFIG_MESSAGES_GATEWAY_<SETTING>`. One setting has one
variable. The variable wins over the stored value and over a person's own
row. The page shows a pinned setting as locked and names the variable, and
the settings API refuses a write to it (`pinned` in
`GET /api/v1/messages-gateway` lists what is pinned). Unset or empty, the
stored value decides.

| Setting | Variable | Default | Meaning |
| ------- | -------- | ------- | ------- |
| `ENABLED` | `FEATURE_MESSAGES_GATEWAY_ENABLED` | `0` | Master switch. Off, `POST /v1/messages` and its token count answer 403 |
| `ALLOW_OPERATOR_KEY` | `FEATURE_MESSAGES_GATEWAY_ALLOW_OPERATOR_KEY` | `0` | A person without a provider key of their own runs on the installation's key, and their budget is charged |
| `MCP_TOOLS_ENABLED` | `FEATURE_MESSAGES_GATEWAY_MCP_TOOLS_ENABLED` | `0` | Offer the person's connected MCP tools and run them on the server. Also needs the MCP client (`MCP.CLIENT_ENABLED`) |
| `MCP_TOOLS_WITH_CLIENT_TOOLS` | `FEATURE_MESSAGES_GATEWAY_MCP_TOOLS_WITH_CLIENT_TOOLS` | `0` | Offer them also when the client sent tools of its own |
| `CONTEXT_INJECTION_ENABLED` | `FEATURE_MESSAGES_GATEWAY_CONTEXT_INJECTION_ENABLED` | `0` | Add the person's knowledge and memories as a system block |
| `BUDGET_NOTICE_ENABLED` | `FEATURE_MESSAGES_GATEWAY_BUDGET_NOTICE_ENABLED` | `1` | Tell the person once in the answer when 90% of the budget is used |
| `SESSION_SUMMARY_ENABLED` | `FEATURE_MESSAGES_GATEWAY_SESSION_SUMMARY_ENABLED` | `1` | Keep one chat per coding session, with its turns and a summary |
| `UPSTREAM_URL` | `CONFIG_MESSAGES_GATEWAY_UPSTREAM_URL` | `https://api.anthropic.com` | Where Anthropic-format requests are forwarded |
| `MODEL_ALIASES` | `CONFIG_MESSAGES_GATEWAY_MODEL_ALIASES` | `{}` | JSON object: the model name a client sends, and the model that answers |
| `MCP_MAX_ITERATIONS` | `CONFIG_MESSAGES_GATEWAY_MCP_MAX_ITERATIONS` | `8` | Rounds of tool calls on the server in one request. Range 1–32 |
| `WEB_SEARCH_MODE` | `CONFIG_MESSAGES_GATEWAY_WEB_SEARCH_MODE` | `auto` | Who answers a client's web search: `auto`, `synaplan`, `passthrough` or `off` |
| `WEB_SEARCH_MAX_ROUNDS` | `CONFIG_MESSAGES_GATEWAY_WEB_SEARCH_MAX_ROUNDS` | `4` | Web searches in one message before the AI must answer from the results and cite its sources. Range 1–6. A missing row uses the same default. Rows that still held the old seed of `2` were raised to `4` by `Version20261028130000`; a value an administrator chose (anything else) stays. The system prompt tells the model to scale its searches to the question, so the ceiling is rarely reached on a one-fact question. |
| `WEB_FETCH_MODE` | `CONFIG_MESSAGES_GATEWAY_WEB_FETCH_MODE` | `auto` | Who reads a page: `auto`, `passthrough` or `off` |
| `WEB_FETCH_MAX_PER_TURN` | `CONFIG_MESSAGES_GATEWAY_WEB_FETCH_MAX_PER_TURN` | `3` | Pages Synaplan may open in one message on a non-Anthropic route. Range 0–10. `0` opens none. Anthropic routes keep Anthropic’s own limit. A missing row uses 3. |
| `KNOWLEDGE_TOOLS` | `CONFIG_MESSAGES_GATEWAY_KNOWLEDGE_TOOLS` | `desktop` | Who can search a pinned knowledge folder from a coding client. `desktop` (paired desktop keys), `all`, or `off`. A missing row uses `desktop`. The folder still has to be pinned on the message. |
| `VISION_MODE` | `CONFIG_MESSAGES_GATEWAY_VISION_MODE` | `auto` | Which model reads an image: `auto`, `synaplan`, `passthrough` or `off` |
| `VISION_IMAGE_DETAIL` | `CONFIG_MESSAGES_GATEWAY_VISION_IMAGE_DETAIL` | `auto` | Resolution hint for upstreams that take one: `auto`, `low` or `high` |
| `VISION_MAX_IMAGES` | `CONFIG_MESSAGES_GATEWAY_VISION_MAX_IMAGES` | `0` | Images forwarded per request, newest kept. Range 0–100. `0` forwards all |
| `CODING_MODEL` | `CONFIG_MESSAGES_GATEWAY_CODING_MODEL` | `z-ai/glm-5.3` | The model a new session in [Kilo Code or OpenCode](KILO_CODE.md) starts with, as an id of `GET /v1/models`. When the person may not use it, or its provider has no key, their default chat model is used, then the best model marked for code. Works while the gateway is off. Set from the environment only: the page has no field for it |

A value the gateway cannot use never breaks a working installation:

- A switch variable that is neither a true nor a false spelling is ignored.
- A mode that is not on its list reads as the default. A number outside its
  range is brought into it. The same holds for a stored value.
- `CONFIG_MESSAGES_GATEWAY_MODEL_ALIASES` that is not a JSON object is
  ignored. The stored map applies and the backend logs a warning.
- `CONFIG_MESSAGES_GATEWAY_UPSTREAM_URL` is an absolute `http` or `https`
  address without a user name or password. It may name a private host, such
  as a service inside the cluster: the rule of the admin form against
  private hosts applies to an address typed into the page, not to one the
  operator sets. An address that cannot be used is ignored, the stored one
  applies, and the backend logs a warning.

`MESSAGES_GATEWAY_UPSTREAM_URL` (without a prefix) is older and stays: it
applies only while neither the variable above nor a stored address exists.

Example for a Kubernetes values file that offers coding clients on the
installation's key, without web search:

```yaml
env:
  FEATURE_MESSAGES_GATEWAY_ENABLED: "true"
  FEATURE_MESSAGES_GATEWAY_ALLOW_OPERATOR_KEY: "true"
  CONFIG_MESSAGES_GATEWAY_WEB_SEARCH_MODE: "off"
```

The self-hosted stack (`deploy/compose.yaml`) forwards all 19 variables to
the backend, the worker and the scheduler with an empty default, so a line
in `deploy/.env` is enough
([the steps](CONFIGURATION_SELFHOST.md#switch-coding-clients-on)):

```dotenv
FEATURE_MESSAGES_GATEWAY_ENABLED=true
FEATURE_MESSAGES_GATEWAY_ALLOW_OPERATOR_KEY=true
CONFIG_MESSAGES_GATEWAY_WEB_SEARCH_MODE=off
CONFIG_MESSAGES_GATEWAY_MODEL_ALIASES={"claude-sonnet-4-6":"claude-sonnet-4-5-20250929"}
```

Write the JSON of `CONFIG_MESSAGES_GATEWAY_MODEL_ALIASES` on one line and do
not wrap it in double quotes: Docker Compose refuses to read an env file in
which a double-quoted value holds double quotes of its own.

The install templates with a compose file of their own (`deploy/quickstart/`,
Coolify, Umbrel, CasaOS) do not forward these variables. There the settings
are managed on the Coding clients page, or a deployment adds the variables
it needs to that compose file. The local dev stack reads them from
`backend/.env`.

## AI plugs (`PLUGS`)

Instance-wide extraction, web-search and rerank settings (`BCONFIG` group
`PLUGS`, owner 0). Seeded to reproduce today's FileProcessor order and
Brave-only search. Changing a seeder value does **not** propagate — ship a
migration to roll out a new default.

| Setting | Default | Meaning |
| ------- | ------- | ------- |
| `EXTRACTION.CHAIN.text` | `native` | Plain-text / markdown / csv / html |
| `EXTRACTION.CHAIN.document` | `structured_office,office_convert,tika,pdf_vision` | Office + PDF path |
| `EXTRACTION.CHAIN.image` | `vision` | Vision describe / OCR |
| `EXTRACTION.CHAIN.audio` | `stt_cloud,whisper_local` | When a cloud STT provider is configured |
| `EXTRACTION.CHAIN.audio_no_cloud` | `whisper_local,stt_cloud` | Local Whisper first |
| `EXTRACTION.CHAIN.video` | `video_analysis` | Transcript + key-frame describe |
| `EXTRACTION.QUALITY.min_length` | `10` | PDF quality gate (bootstrap from `TIKA_MIN_LENGTH`) |
| `EXTRACTION.QUALITY.min_entropy` | `3.0` | PDF quality gate (bootstrap from `TIKA_MIN_ENTROPY`) |
| `EXTRACTION.QUALITY.apply_to` | `pdf` | Families / extensions the length and entropy gate runs on. PDFs, text documents and decks also pass a sense check that this setting does not switch off (see [RAG.md — Sense check and partial reads](RAG.md#sense-check-and-partial-reads)) |
| `WEB_SEARCH.ENABLED` | `1` when missing | Master switch. Off means chat does not search. On means the preferred provider is used, and each person chooses when two or more engines are ready |
| `WEB_SEARCH.PROVIDER` | `brave` | Preferred search adapter (`brave`, `searxng`, `tavily`, `exa`, `firecrawl`, `specstream`, `perplexity`, `you`) |
| `WEB_SEARCH.FALLBACK` | _(empty)_ | One-shot fallback when the active provider is down or errors |
| `WEB_SEARCH.USER_OVERRIDE_ALLOWED` | `0` | When `1`, Settings shows **Use my own search** |
| `WEB_SEARCH.TIMEOUT_MS` | `8000` | Per-provider HTTP timeout |
| `WEB_SEARCH.MAX_CONTENT_CHARS` | `4000` | Truncate full-page text (`tavily`, `exa`, `firecrawl`, `specstream`) |
| `WEB_SEARCH.READ_DOCUMENTS` | `0` | When `1`, web search may open PDF and Office links (`pdf`, `doc`, `docx`, `xls`, `xlsx`, `ppt`, `pptx`). A missing row stays off. The download is not saved to the person's library. Each download stops at 20 MB, at 15 seconds, or when the search's 25-second read budget runs out. A body that does not match the file type (for example an HTML login page behind a `.pdf` link) is skipped. Office files that unpack past 100 MB are skipped. Text is extracted locally only: a scanned PDF with no text layer is reported as unreadable and is never sent to a vision model. File upload is unchanged. This switch covers search hits only: a PDF or Office link the person pastes, or that a model opens with `web_fetch`, is always read this way, also when the link has no file extension and the server sends `application/pdf` or an Office type. |
| `RERANK.ENABLED` | `0` | Off until a live eval wins; chat search is unchanged while off |
| `RERANK.CANDIDATES_MULTIPLIER` | `4` | Fetch `topK × multiplier` (capped at 100) before rerank |
| `RERANK.LATENCY_BUDGET_MS` | `800` | Skip rerank if the adapter exceeds this; keep embedding order |
| `RERANK.LLM_FALLBACK` | `0` | When `1` and no rerank model is bound, listwise-rank with the summary model |
| `RERANK.MAX_CANDIDATE_CHARS` | `2000` | Truncate each candidate before the rerank call |

Unknown chain keys are skipped. Keys that FileProcessor does not already
implement (today: `docling`) run first, then the built-in strategies. A
down extra adapter never fails an upload. Fresh installs do **not** put
`docling` on the document chain — an admin adds it under **Admin →
AI infrastructure → Document reading**.

`DOCLING_BASE_URL` (empty = off) points at the optional `docling`
Compose profile (`docker compose --profile docling up -d`). The CPU
image needs about 4 GB during OCR; there is no `mem_limit` in dev.
`DOCLING_TIMEOUT_MS` defaults to `120000`; `DOCLING_MAX_BYTES` defaults
to 50 MB. Admins edit those the same way as Tika: **Admin → AI
infrastructure → Document reading → Reading services → Docling** (URL,
timeout, max bytes, then **Test connection**). Markdown from Docling is chunked heading-aware
(tables stay together; oversized tables repeat the header row).

Web search providers (admin picker on **Admin → System configuration →
Web search**, next to the Brave key and result count):

| Key | Sovereignty | Capabilities | Key / URL |
| --- | ----------- | ------------ | --------- |
| `brave` | US cloud | freshness, country, language | `BRAVE_SEARCH_API_KEY` (existing) |
| `searxng` | self-hosted | freshness, language, site filter | `SEARXNG_BASE_URL` (empty = off) |
| `tavily` | US cloud | freshness, full content | `TAVILY_API_KEY` or **plug_keys** |
| `exa` | US cloud | freshness, site filter, full content | `EXA_API_KEY` or **plug_keys** |
| `firecrawl` | US cloud | full content | `FIRECRAWL_API_KEY` or **plug_keys** |
| `specstream` | EU | freshness, country, language, site filter, full content | `SPECSTREAM_API_KEY` or **plug_keys** |
| `perplexity` | US cloud | freshness | `PERPLEXITY_API_KEY` |
| `you` | US cloud | (none listed) | optional `YDC_API_KEY` or **plug_keys**; keyless search works without a key |

`SEARXNG_BASE_URL` empty = off. Compose injects `http://searxng:8080`
when the backend starts; enable the sidecar with
`docker compose --profile searxng up -d` (no host port). Cloud keys
saved in the UI win over the env bootstrap. Health is “URL or key
present”, not a live probe — **Test query** is the live call.

Rerank models are catalog rows with tag `rerank` (TEI
`openaicompatible`, Jina, Cohere, Voyage). Bind one on
**Admin → AI infrastructure → Knowledge search → Reranking** (`DEFAULTMODEL.RERANK`).
Jina / Cohere / Voyage keys use `JINA_API_KEY`, `COHERE_API_KEY`,
`VOYAGE_API_KEY` or **plug_keys**. A TEI `/rerank` endpoint is an
OpenAI-compatible endpoint with the `rerank` capability. With rerank
off, storage `limit` stays exactly `k`. See [RAG.md](RAG.md#reranking)
and [AI plugs](ADMIN.md#ai-plugs-s1s5).

---

## Seats and billing (`BILLING`)

An installation that sells plans is configured from the environment, like
everything else: a partner who installs with the Helm chart sets every value
below in the values file and never opens an admin page. **Where a variable
and a stored setting disagree, the variable wins.** Setup, step by step, is
in [BILLING_SELFHOST.md](BILLING_SELFHOST.md); the app stores are in
[PAYMENTS_CHANNELS.md](PAYMENTS_CHANNELS.md).

| Variable | Default | What it sets |
|----------|---------|--------------|
| `STRIPE_SECRET_KEY`, `STRIPE_WEBHOOK_SECRET`, `STRIPE_PUBLISHABLE_KEY` | *empty* | Stripe billing. Billing is on once the secret key and at least one `STRIPE_PRICE_<LEVEL>` slot hold real values. Pass them from a Secret, never as plain text in a values file |
| `STRIPE_PRICE_EDU` | *empty* | The Stripe price id of the EDU seat. Empty: EDU is not sold |
| `STRIPE_PRICE_CORE` | *empty* | The Stripe price id of the CORE seat. Empty: CORE is not sold |
| `STRIPE_PRICE_PRO` | *empty* | The Stripe price id of the PRO seat. Empty: PRO is not sold |
| `STRIPE_PRICE_LPRO` | *empty* | The Stripe price id the Pro plan was sold at before the seats. A payment on it gives Legacy Pro, which no Stripe checkout offers again. Empty on an install that never sold Pro. While it is empty and an account still pays for that plan through Stripe, PRO is not sold |
| `STRIPE_PRICE_TEAM` | *empty* | The Stripe price id of Team. Empty: Team is not sold |
| `STRIPE_PRICE_BUSINESS` | *empty* | The Stripe price id of Business. Empty: Business is not sold |
| `STRIPE_PAYMENT_METHODS` | *empty* | Payment methods offered in Checkout, comma-separated. Empty: no list is sent, and Checkout offers every method the Stripe account has switched on. `backend/.env.example` sets `card,link,klarna` |
| `STRIPE_AUTOMATIC_TAX` | `false` | Stripe Tax calculates VAT in Checkout |
| `CONFIG_SYSTEM_FLAGS_COST_BUDGET_GATE_ENABLED` | *unset* | With billing on: a new chat turn is refused once the plan's usage budget is used up. Stored as `SYSTEM_FLAGS.COST_BUDGET_GATE_ENABLED` (Admin → Configuration → Authentication); `app:seed` stores it as on where no value is stored yet. This variable wins over the stored value, so set it to `false` to keep the gate off from an env file |
| `COST_BUDGET_GATE_ENABLED` | `false` | The older name of the same switch. It decides only while no value is stored: a stored value replaces it, and the variable above wins over both |
| `BILLING_PAY_FIRST` | *unset* | A person without an account pays first and gets the account afterwards. A plan picked on `/start` or on the plan step of `/register` goes straight to the payment page with an email address; an invitation code still leads to the register form. Unset: the stored setting `BILLING.PAY_FIRST` decides, and that is off by default |
| `IAP_PRODUCT_PRO`, `IAP_PRODUCT_TEAM`, `IAP_PRODUCT_BUSINESS` | *empty* | App-store product ids. Empty keeps in-app purchase off. `IAP_PRODUCT_PRO` is the product of the Pro plan of before the seats: a purchase or renewal on it gives Legacy Pro. The app lists exactly the plans that have a product here |
| `IAP_STORE_PRICE_PRO`, `IAP_STORE_PRICE_TEAM`, `IAP_STORE_PRICE_BUSINESS`, `IAP_PRICE_MARKUP_PERCENT` | see `backend/.env.example` | The price the mobile app shows before the store answers |
| `CONFIG_BILLING_MARKUP_PERCENT` | `2.5` | Percent added to the provider cost when a usage budget is read. Stored as `BILLING.MARKUP_PERCENT`. Between 0 and 1000; text that is not a number gives the default. One value for every service: a fee that only one service costs belongs in `PROVIDER_FEE_PERCENT` |
| `CONFIG_BILLING_PROVIDER_FEE_PERCENT` | `{}` | What the installation pays on top of a service's price, in percent: a JSON object, catalog service name → percent, upper and lower case the same, such as `{"openrouter":5.5}`. OpenRouter charges a fee when prepaid credit is bought by card, and neither its prices nor the amount it reports for a call hold it. The fee goes into the cost of every call of that service, the reported amount included, so the budgets, the month's bill and the usage statistics count it, and `MARKUP_PERCENT` comes on top. A service the object does not name has no fee; `{}` gives none. A change holds from the next request on, and after at most five seconds in a process that runs on without a request. A name the model catalog does not know still counts, with a warning in the log, so check the spelling there. JSON that does not parse, and a value that is no object or list (`5.5`), is skipped. A value that parses and holds a name with characters other than letters, digits, spaces, dots, dashes and underscores, one service twice, a percent that is no number or is below 0 or above 100, or is a list (`[]` included), gives no service a fee, with a warning in the log |
| `CONFIG_BILLING_APP_ONLY_PLANS` | *empty* | The plans that are sold in the mobile app and not on the web: level codes, comma-separated, upper and lower case the same, such as `TEAM,BUSINESS`. A plan named here has no Stripe checkout: no plan list outside the app shows it, and a request that asks for it is refused. Its `STRIPE_PRICE_*` stays filled, so the people who bought it on the web keep it and go on paying. The app lists it as before, by its `IAP_PRODUCT_*`; a plan without a store product is then sold nowhere. `NONE` names no plan and overrules a stored list. A code that is no paid plan withholds nothing: the plan it meant stays on sale on the web, and the billing module reports itself unhealthy and names this variable |
| `CONFIG_BILLING_PAY_FIRST` | `false` | The same switch as `BILLING_PAY_FIRST`, under the name every billing setting has. `BILLING_PAY_FIRST` wins when both are set |
| `CONFIG_BILLING_AUTO_RELOAD` | `false` | Whether the installation may reload a budget by itself. Off stops every new automated reload from the next request on, whatever a person chose. Stored as `BILLING.AUTO_RELOAD`. An install that wants "off" to stay one stored change leaves the variable unset. This switch fails closed: a variable that is set and is not readable as true or false switches automated reloads off, whatever is stored |
| `CONFIG_BILLING_RELOAD_TRIGGER_EUR` | `1.00` | The remaining budget in euros at or under which an automated reload starts, for a person who has no number of their own. A person chooses whole euros, at least 1 and less than their reload amount, and switching the automated reload on stores the value shown then as theirs. A value at or above an account's reload amount counts as that amount minus 1. Below zero gives the default |
| `CONFIG_BILLING_RELOAD_MAX_PER_PERIOD` | `5` | The most automated reloads one account may start in one billing month. A person chooses a number from 1 up to this one, and this one applies until they choose. `0` means none, for everybody, and the switch is not offered. A reload by hand does not count. A value that cannot be read, or is below zero, gives the default of 5 |
| `CONFIG_BILLING_RELOAD_MIN_EUR` | `10` | The smallest reload a person can choose, in whole euros. Under 1, or above `RELOAD_MAX_EUR`, counts as not set |
| `CONFIG_BILLING_RELOAD_MAX_EUR` | `200` | The largest reload a person can choose, in whole euros. Under 1, or below `RELOAD_MIN_EUR`, counts as not set. When the two contradict each other, both defaults apply. So a maximum that cannot be read, is under 1, or is below the minimum means 200, not a stricter limit. The default was 500 up to 6.4 |
| `CONFIG_BILLING_RELOAD_DEFAULT_EUR` | `{"EDU":10,"CORE":30,"PRO":50}` | The reload amount of a person who chose none: a JSON object, level code → whole euros. A level the object leaves out has no default: its accounts reload only after they stored an amount of their own. The value replaces the whole object: `{"EDU":20}` gives EDU 20 and no other level a default; `{}` gives no level a default. A default outside the two limits is moved to the nearer limit. JSON that does not parse is skipped. A value that parses and is a list (`[]` included), or holds an amount that is no whole number of at least 1, gives the default as a whole |
| `CONFIG_BILLING_RELOAD_TAX_BEHAVIOR` | `exclusive` | `exclusive`: tax comes on top of the reload amount. `inclusive`: tax is part of it. Any other text gives the default |
| `CONFIG_BILLING_SEAT_MODEL_RULES` | `false` | Whether a seat reaches only the models of its plan. Acts only with Stripe billing on; without it nothing is limited, whatever this says. Off lifts every model rule from the next request on. Stored as `BILLING.SEAT_MODEL_RULES`. This switch fails to off: a variable that is set and is not readable as true or false switches the rule off, whatever is stored, with a warning in the log. Off is the state in which nobody is refused a model |
| `CONFIG_BILLING_FRONTIER_SERVICES` | `openai,anthropic,google,meta,xai` | The frontier services: a comma-separated list of catalog service names, upper and lower case the same. A seat reaches a chat or vision model of a frontier service only when `PLAN_MODELS` gives it its plan or a cheaper one; the models of every other service are open to every plan. Spaces around a name do not count. A value that names no service, or a name with characters other than letters, digits, spaces, dots, dashes and underscores, gives the default as a whole, so no value opens every model to a seat by accident. A name that no model of the catalog has is kept, with a warning in the log: a misspelled name leaves the models of the service it meant open |
| `CONFIG_BILLING_PLAN_MODELS` | the plans of December 2026, see below | The lowest plan of each model of a frontier service: a JSON object, catalog key → `EDU`, `CORE`, `PRO` or `NONE`. A higher plan reaches the models of the plans below it; `NONE` is no plan. A model of a frontier service that the object does not name is for PRO only, so a new model never lands in a cheaper plan by itself. A key is written the way the catalog writes it: the service, a colon, the provider id (`openai:gpt-6-luna`); upper and lower case are the same, a tag at the end (`:chat`, `:pic2text`) is dropped because a model's chat and vision rows have one plan, and a colon inside the provider id may stay or be written as a dash (`ollama:gpt-oss:120b` and `ollama:gpt-oss-120b` are the same key). The value replaces the whole object; `{}` makes every model of a frontier service PRO only. JSON that does not parse is skipped. A value that parses and holds a plan other than these four, a key that is no catalog key, or is a list (`[]` included), gives the default as a whole |
| `CONFIG_BILLING_SEAT_DEFAULT_MODELS` | one set each for EDU, CORE and PRO, see below | The models a level starts on: a JSON object, level code → a JSON object of capability → catalog key, such as `{"EDU":{"CHAT":"groq:openai/gpt-oss-120b:chat","TEXT2PIC":"openai:gpt-image-2.5-flare:text2pic"}}`. Acts wherever Stripe billing is on, whether `SEAT_MODEL_RULES` is on or not. The capabilities are `CHAT`, `ANALYZE`, `PIC2TEXT`, `TEXT2PIC`, `PIC2PIC`, `TEXT2VID`, `IMG2VID`, `SOUND2TEXT` and `TEXT2SOUND`; sorting, memory, the embedding model and the live voice model are the same for every level and cannot be named. A key is written as in `PLAN_MODELS`, with its tag (`:chat`, `:text2pic`) or without it. The value replaces the whole object: a level it leaves out, and a capability a level leaves out, start on the default of the installation, and `{}` gives no level models of its own. JSON that does not parse is skipped. A value that parses and holds a level that does not exist, `ADMIN`, a capability that is not in the list, a level whose value is no object, a key that is no catalog key, or is a list (`[]` included), gives the default as a whole. A key that names no model here, or a model without a usable provider key, is passed over when a model is needed. So is a key that names a model that does not serve its capability (a chat row for images, a video model that needs a picture for text-to-video), with a warning in the log |
| `CONFIG_BILLING_SEAT_DEFAULT_CHAT` | `{}` | Older than `SEAT_DEFAULT_MODELS` and kept for the installs that set it. The chat model a level starts on: a JSON object, level code → catalog key, written as in `PLAN_MODELS` (a colon inside the provider id may stay or be a dash), with the tag `:chat` or without it. A level named here starts its chat on this model, whatever `SEAT_DEFAULT_MODELS` names for its chat; a level the object leaves out keeps the chat model of `SEAT_DEFAULT_MODELS`. JSON that does not parse is skipped. A value that parses and holds a level that does not exist, `ADMIN`, a key that is no catalog key, or is a list (`[]` included), gives the default as a whole. A key that names no model here, or a model without a usable provider key, is passed over when a model is needed. So is a key that names a model that is no chat model (an embedding row, an image row, a row that only reads pictures), for every level, with a warning in the log |

**How a billing setting is read.** Every setting stored in the `BILLING`
group has a variable named `CONFIG_BILLING_<SETTING>`. The order is: the
variable, then the stored setting, then the default in the table. An empty
variable does not count. A value that cannot be read (a word where a number
belongs, broken JSON) is skipped with a warning in the log and the next
source applies, so a typo never switches something on by accident. Two
switches fail to off instead and say so in their row: `AUTO_RELOAD` and
`SEAT_MODEL_RULES`. The Helm chart passes every variable of this table
through its `env:` list.

A setting whose value is JSON is a JSON object. `{}` is an object without
entries, and its row says what that means. A JSON list is no object, `[]`
included: it parses, so it is the value of its source and the next source
is not asked, and the default in the table applies with a warning in the
log. A list in the variable therefore gives the default and not the stored
setting.

The stored setting is read from the database at every read and not from a
row the process loaded earlier, so a change another process stored reaches
a worker that runs for hours.

**Models of a plan.** A seat is EDU, CORE or PRO. A chat or vision model
of a frontier service (`FRONTIER_SERVICES`) has a lowest plan
(`PLAN_MODELS`): EDU, CORE, PRO or none. A seat reaches it when the seat is
that plan or a higher one; no seat reaches a model of no plan. A model of a
frontier service that `PLAN_MODELS` does not name is for PRO only. A chat or
vision model of any other service (Groq, Mistral, Scaleway, OpenRouter, a
local Ollama, and so on) is open to every plan, also when it serves an
open-weight model of a frontier lab, such as `groq:openai/gpt-oss-120b`.
Each plan's usage budget limits what those models cost. The price of a
model does not decide its plan. Every level that is not a seat (NEW, Legacy
Pro, Team, Business, Admin) reaches every model.

The default of `PLAN_MODELS` is what each seat reached when plans replaced
the price classes in December 2026: EDU the models that were basic
(`openai:gpt-6-luna`, `anthropic:claude-haiku-5-5`, `google:gemini-3.8-flash`,
and `google:gemini-2.5-flash-lite`, which a person can no longer pick),
CORE the ones that were regular, PRO the rest. A later version at the same
price joins the plan of the version before it (Claude Sonnet 5.6 is CORE
like Sonnet 5.5). The full list is `BillingSetting::STARTING_PLAN_MODELS` in
the backend. An instance that sets its own `PLAN_MODELS` names a new model
there itself; until then it is for PRO only.

Image, video, speech, embedding, memory and reranking models have no plan:
the usage budget limits them, not this rule. A model without a plan is
reached for what it is, and not in place of a chat or vision model: an
account whose level is limited runs a chat, a sorting or an analysis step
only on a row tagged `chat` or `pic2text`, so naming the memory row of a
model in a chat does not reach past the plan of its chat row. A row an
admin or an import gave a tag of its own (`analyze`, `sort`) has no plan
either and is passed over for such an account; tag it `chat` to give it
one.

With `SEAT_MODEL_RULES` on and Stripe billing on, an account reaches only
the models of its plan. The picker, the desktop app, the model buttons of
the Telegram bot and `GET /v1/models` list only those models, and
`GET /v1/models` leaves out an `assistant:<slug>` whose chat model the
seat of the caller does not reach. A chat that asks for another model (a
model picked earlier, a widget's model, an assistant's, a prompt's)
answers with the default of the seat, the same way it does for a model
outside a group's allowed-models list. An API request that names another
model answers `403` `model_not_in_plan`, and so does one that names a
published assistant whose chat model the plan of the caller does not
include. A save that names such a model answers the same `403` and stores
nothing: a personal default, a planner or research model, the model of a
widget's setup interview or chat summary, the model of a task prompt.
Applying the recommended models
(`POST /api/v1/config/models/defaults/reset`) stores them as before and
answers with the model each capability will run on for the account, which
is what the defaults page shows afterwards. A model id that was stored
before the account changed its plan is not used; the step runs on the model
the account would get without it. Picture analysis asks about the model of
every provider it would try, and ends as a refused call when the seat
reaches none. A group's allowed-models list still narrows what the seat
reaches. A default an admin locked for a group is used past the
allowed-models list as before, and never past the seat. The default models
an installation sets for sorting, tool calls and summaries are chat models
too: an account whose seat does not reach one of them gets the best model
of its seat for that step. The plans answer
(`GET /api/v1/subscription/plans`) names the frontier models of each plan
as `frontierModels`, most capable first, and the plan cards show them;
while the rule does not act it names none and the cards show none. The
chat picker shows the chat models a plan on sale would add below the
models the account can pick, each locked with a plan that includes it
(`lockedChat` in `GET /api/v1/config/models`). They cannot be picked. A row
names the lowest plan that the plans page of the caller sells to the
account and opens that page: the web sells the plans with a Stripe price,
the app the plans with a store product, and the app sells nothing to an
account Stripe or a partner bills. When that page sells no plan that
includes the model, the row names the lowest plan on sale that does,
without a link (`purchasable` is false). A model the group's
allowed-models list leaves out, and a model that neither a plan of that
page nor a plan on sale includes, is not shown.

An installation can hold no usable chat model in the plan of a seat: an EDU
seat where no model of an open service and no model assigned to EDU has a
provider key. The account then has no default, and a chat call that names
no model would run on the model the provider picks by itself. Such a call
is sent only when the seat reaches that model; a model the catalog does not
list as a chat model has the plan `PLAN_MODELS` names for it, and is for
PRO only when it belongs to a frontier service that the setting does not
name. Otherwise it ends before the provider: no request is sent and
nothing is charged. The chat answers with one sentence, "No model of your
plan is available on this installation right now", in the language of the
person. A sorting, tool or summary step ends the way a refused model ends
in that step, and the turn goes on where it can. One warning per request
names the seat. The fix is a provider key for a model of an open service,
or a model of a frontier service assigned to the plan in `PLAN_MODELS`.

**Default models of a plan.** Wherever Stripe billing is on, each level
can start on models of its own (`SEAT_DEFAULT_MODELS`). This does not
depend on `SEAT_MODEL_RULES`: with the rule off every account may use every
model, and the plans differ only in the models they start on. The default
gives EDU the cheapest model that does each job, CORE a mid-priced one and
PRO the best one:

| Capability | EDU | CORE | PRO |
|------------|-----|------|-----|
| `CHAT` | `groq:openai/gpt-oss-120b` | `openai:gpt-6.1-terra` | `anthropic:claude-opus-5-6` |
| `ANALYZE` (files, summaries) | `groq:openai/gpt-oss-120b` | `openai:gpt-6.1-terra` | `anthropic:claude-sonnet-5-6` |
| `PIC2TEXT` (reading a picture) | `openai:gpt-6-luna` | `google:gemini-3.8-flash` | `anthropic:claude-sonnet-5-6` |
| `TEXT2PIC`, `PIC2PIC` (images) | `openai:gpt-image-2.5-flare` | `openai:gpt-image-2.6-flare` | `google:gemini-nano-banana-3` |
| `TEXT2VID` (video from text) | `google:gemini-omni-1.2-flash` | `google:gemini-omni-1.2-flash` | `google:gemini-omni-1.2-flash` |
| `IMG2VID` (video from a picture) | `higgsfield:higgsfield-ai/dop/lite` | `higgsfield:higgsfield-ai/dop/standard` | `higgsfield:kling-video/v2.1/master/image-to-video` |
| `TEXT2SOUND` (speech) | `google:gemini-3.8-flash-lite-tts` | `google:gemini-3.8-flash-tts` | `google:gemini-3.8-flash-tts` |
| `SOUND2TEXT` (transcription) | `groq:whisper-large-v3-turbo` | `groq:whisper-large-v3` | `openai:gpt-transcribe` |

The list in code is `BillingSetting::PACKAGE_DEFAULT_MODELS`; a test fails
when the catalog retires or renames one of these models. Every other level
(NEW, Legacy Pro, Team, Business) starts on the defaults of the
installation unless the setting names it. Admin cannot be named and always
starts on them. An installation that sells plans and wants one set of
defaults for everyone sets `CONFIG_BILLING_SEAT_DEFAULT_MODELS={}`. In a
YAML values file that is `'{}'` in quotes: unquoted, `{}` is an empty map
and not this text.

The model an account starts on is resolved when a model is needed, in this
order: the model the person chose, or else the default of their group, if
their seat reaches it; the model the settings name for the level and the
capability, if its provider key is set and the seat reaches it; the default
of the installation, if the seat reaches it; and, for a chat on a seat that
`SEAT_MODEL_RULES` limits, the cheapest chat model the seat reaches.
Nothing is stored for the account at sign-up, so an account that changes
its plan gets the defaults of the new level at once. A default an admin
locked comes first, in the place of the person's choice, and only the seat
can refuse it. The default of the installation is the stored
`DEFAULTMODEL.<CAPABILITY>` setting. No variable sets it, so
`SEAT_DEFAULT_MODELS` is how a level gets its models from the environment.

The model of a plan answers wherever the account runs without a named
model: in the chat, in a widget of the account that has no model of its
own, for a call with one of its API keys, a transcription, research and a
summary. They run on the budget of the account, so the widget of a PRO
account answers its visitors on the PRO chat model unless the widget is
given another one.

On the AI Models page such an account reads the name of its plan next to
each default that comes from it, and "Reset to <plan> defaults" removes the
person's own choices, so the account follows its plan again
(`POST /api/v1/config/models/defaults/reset`). The "Default model mix" of
the chat does the same. For an account whose level has no models of its
own, and on an installation where none of the models of its level can
answer (no provider key for any of them), the button stays "Select
suggested models".

With `SEAT_MODEL_RULES` off, or without Stripe billing, every level
reaches every model. With the rule off and billing on, a level still
starts on its default models. Without billing nothing of this applies.
These five settings have no admin page: set them by variable or as a
stored `BILLING` setting. A
setting changed in the database holds from the next request on, and after
at most five seconds in a process that runs on without a request, such as
a mail watcher.

Two settings are older than this rule and read their value themselves, so
an unreadable value is not skipped and nothing is logged. For
`MARKUP_PERCENT`, a value that is not a number, in the variable or in the
stored setting, gives the default in the table, not the stored value. For
`PAY_FIRST`, a value that is not a yes or no word (`true`, `false`, `1`,
`0`, `on`, `off`, `yes`, `no`) turns pay first off, also when the stored
setting is on; `BILLING_PAY_FIRST` is read the same way. Check these two
variables after you edit them.

**Price slots.** Each paid level has one slot, `STRIPE_PRICE_<LEVEL>`. A
level is offered when its slot holds a price id; a slot that is empty, or
still holds the placeholder of an env template (`price_xxx`, or
`price_<level>` with or without `_monthly`, of any level), sells nothing. A
payment is mapped back to its level by the same slots, on every webhook, every renewal
and every sync. The same price id in two slots is a configuration error: the
billing module reports itself unhealthy and names both variables, and no
plan is offered until the slots are fixed. There is no stored setting behind
a slot, so nothing but the environment can change it.

A payment on a price that maps to no level, because the price is in no slot
or in two, gives no level and takes none. An account that holds no level
from a Stripe subscription gets none. An account that holds one keeps it:
the level, its grant and the plan in its subscription record stay, the
record says the payment settled, and a warning is logged. So when you put a
new price id into a slot, the subscribers on the old id keep their level at
their next renewal.

The slot of Legacy Pro has a guard of its own. An install that sold the Pro
plan before the seats and did not move that price to `STRIPE_PRICE_LPRO`
still has it in `STRIPE_PRICE_PRO`, where it would mean the PRO seat. While
`STRIPE_PRICE_LPRO` is empty and at least one account holds Legacy Pro from
a Stripe subscription, PRO is not sold (no plan list entry, no checkout),
the billing module reports itself unhealthy and names `STRIPE_PRICE_LPRO`,
and a payment on the price in the PRO slot keeps Legacy Pro for an account
that holds it. EDU, CORE, Team and Business are not affected. The guard ends
when the slot is filled.

**Reload credit.** A reload is credit a person buys on top of the budget
their plan includes. The credit is the amount excluding tax, and it does not
end with the billing month: a month takes from it only what its usage went
over the budget that month included. A plan change at the turn of the month
does not change what the ended month used. When the billing day moves, a
month that was already recorded keeps its own end, and the running month
starts after it, so no usage counts twice. A usage row stored after its
month was closed is not counted by that close. The window is the time
between stamping one usage row and storing it, at the moment a month ends,
so at most the cost of the requests in flight then. When the close of a
month is lost, that budget read counts no credit and logs a warning with
the account id; the next read closes the month. The seven `RELOAD`
settings above are the operator's limits. A plan with an included budget of
0 has no limit and no reload, whatever was topped up or reloaded. These
settings have no admin page: set them by variable or as a stored `BILLING`
setting.

What a person chooses is their own data: the amount (`amount_eur`), whether
the budget may reload without a click (`auto`), at how much budget left such
a reload starts (`trigger_eur`), and how many of them one billing month may
have (`max_per_period`). It is stored with the account through
`PUT /api/v1/subscription/reload` and has no variable. Only the signed-in
person can call that route; an API key is refused, and an administrator
acting as the person can only switch the automated reload off and can name
none of the three numbers. The same
holds inside the mobile app, where a store sells. Switching
the automated reload on is the person's consent. It counts for the Stripe
subscription it was given under, while that subscription runs and its
payment is settled and did not fail, and for the amount they chose: an amount above
`RELOAD_MAX_EUR` is charged as the maximum, and an amount below a raised
`RELOAD_MIN_EUR` is not charged without a click until the person switches
the automated reload on again. A new amount, budget left or number of
reloads that is stored while the
automated reload does not apply (the payment is open or failed, the
subscription is another one, the old amount is below the minimum) switches
it off: the person saw it as off when they named that number, so it comes
back only when they switch it on.

The budget left at which a reload starts is a whole number of euros, at
least 1 and less than the reload amount, so one reload always lifts the
budget above it. Until a person has one, `RELOAD_TRIGGER_EUR` applies. A
line that is not under the amount, because the amount went down or the
operator's value is higher, counts as the amount minus 1. The number of
reloads is a whole number from 1 to `RELOAD_MAX_PER_PERIOD`.

The consent is to a rule, so the rule is stored with it. Switching the
automated reload on stores the line and the number the person is shown as
theirs, next to the amount. A value the operator changes later is then not
charged to someone who never saw it; an account that agreed while
`RELOAD_MAX_PER_PERIOD` was `0` holds the number 1. A limit the operator
lowers applies to everybody at once: a stored number above it counts as the
limit. The page sends the whole rule with every consent, so what is stored
is what the question named, and it sends `auto: false` with numbers it
stores while it shows the automated reload as off.
`GET /api/v1/subscription/reload` answers what applies to the account
(`trigger_eur`, `cap`) and what can be chosen (`limits`). An account that a partner or an
app store bills has no reload settings. A field sent with the value `null` is refused, not read as left
out.

**Reload by hand.** Where the limit dialog offers a top-up, an account on
EDU, CORE or PRO is offered "Reload" with its reload amount. The click calls
`POST /api/v1/subscription/reload/now`; `POST /api/v1/subscription/reload/retry`
tries an open reload once more. Both take the signed-in person only: an API
key is refused, and so are the mobile app and an administrator acting as the
person (`403`, code `IMPERSONATION`). A reload is one Stripe invoice
over the reload amount. Stripe never collects, retries or reminds for it by
itself: the app pays it once with the card of the subscription, and a
declined card is tried again only when the person retries. Without a saved
card, or when the bank asks for a confirmation, the person pays on the page
of the invoice. The budget gets the invoice amount excluding tax, once,
after Stripe reports the invoice as paid. `RELOAD_TAX_BEHAVIOR` decides
whether tax comes on top of the amount or is part of it, and
`STRIPE_AUTOMATIC_TAX` whether Stripe computes it, as for a subscription. An
account that never paid through Stripe gets its Stripe customer at its first
reload. An account an app store or a partner bills is refused with `409`
and the code `PAYER_NOT_STRIPE`, and a plan without a limit with
`RELOAD_PLAN_UNLIMITED`. A reload by hand has no setting of its own and
does not count against `RELOAD_MAX_PER_PERIOD`.

**Automated reload.** A person on EDU, CORE or PRO switches it on at the
top of the usage page, or under **Settings → Billing**, and chooses three
numbers there: at how much budget left it reloads, how much is added
(between `RELOAD_MIN_EUR` and `RELOAD_MAX_EUR`), and how often at most in
one billing month. It works only while all of this
holds: `AUTO_RELOAD` is on, the budget gate is on
(`CONFIG_SYSTEM_FLAGS_COST_BUDGET_GATE_ENABLED`), the account pays its plan
through Stripe with a subscription that runs and is settled, and the person
agreed under that subscription. `AUTO_RELOAD` is off by default, so an
install charges nobody without a click until its operator switches it on.

After each recorded usage of such an account the app reads its budget, on
the `async_index` queue and not in the request. It does the same once when
the person switches the automated reload on or changes one of its numbers,
because a budget that is used up already writes no usage. When the budget
left is at or under the person's number (`RELOAD_TRIGGER_EUR` while they
chose none), it starts one reload over the chosen amount: one Stripe
invoice, charged once to the saved card or Link, without the person
(`off_session`). The credit is added when Stripe reports the invoice as
paid, as for a reload by hand. One check runs per account at a time.

The scheduler asks the same question once a minute for every account that
has the automated reload switched on (`app:reloads:sweep`, in its
every-minute lane). So a reload starts within a minute also when a queue
message was lost, when the worker that consumes `async_index` was down, or
when an attempt was put off. The command ends at once while `AUTO_RELOAD`
or the budget gate is off, or `RELOAD_MAX_PER_PERIOD` is `0`, and reads no
account then. A run starts no new check after two minutes, and none after
the scheduler asked it to stop: the check that runs is finished first. With the worker
running, a reload starts right after the usage that made the budget low;
with the scheduler alone it starts at the next minute. One of the two has
to run.

What stops an automated reload:

- The person's number of reloads, at most `RELOAD_MAX_PER_PERIOD`, were
  already started in this billing month. The receipt of the last one says
  that it was the last. A `RELOAD_MAX_PER_PERIOD` of `0` allows none.
- A reload of the account is open. A declined card, a payment the bank wants
  confirmed, and an account without a saved card or Link leave the reload
  open: nothing is charged again by itself. The person is told by mail and
  on the billing page, and retries, pays the invoice on its page, or ends
  the reload there. A charge Stripe gave no answer to leaves the reload
  open as well, because the app cannot know whether the card was charged.
  The mail asks the person to check it on the billing page, where one click
  credits a payment that went through or charges once more.
- The last automated attempt was given up less than 15 minutes ago, because
  Stripe did not answer or could not work out the tax before any charge.
  Such an attempt is asked for again by itself after those 15 minutes.
- Three attempts of this billing month ended without a charge: given up, or
  ended by the person. The third tells the person by mail to reload by
  hand. The next billing month starts again.
- The account is not active. A suspended or banned account, and one that
  has not paid its plan yet, is never charged without a click: its person
  cannot sign in to switch the reload off.
- An automated reload of this billing month ended paid and not credited. A
  person has to look at that payment first.

**The mails of a reload.** Every reload that became credit sends the person
a receipt in their language (English, German, Spanish, French, Turkish),
with the credit, a link to the Stripe invoice and, for an automated reload,
which one of the month it was. The operator gets one line per credited
reload at `APP_ADMIN_EMAIL`, or at `APP_SENDER_EMAIL` when that is empty. An
automated reload that was not charged sends the person one mail. A mail
that cannot be sent is logged and changes nothing about the reload. The
invoice itself, with the tax, is Stripe's document; whether Stripe mails it
as well is a setting of the Stripe account.

**The billing page.** `GET /api/v1/subscription/reload/history` lists the
last 24 reloads of the account, `POST /api/v1/subscription/reload/invoice`
answers the page of one of their invoices (asked from Stripe at that
moment), and `GET /api/v1/subscription/reload/card` shows the saved method a
reload charges: network, last four digits and expiry of a card, or Link.
`POST /api/v1/subscription/reload/cancel` ends an open reload that was not
paid: its invoice is taken back, and one that was paid in the meantime is
credited instead. Ending a reload also switches the automated reload of the
account off, with its consent: the person took a charge back, so nothing is
charged again until they switch it on. All four take the signed-in person
only; an API key is refused.

**Where a person finds it.** The usage page (`/statistics`) shows an
account on a seat, at its top and without another click, what is left of
its budget in euros, what the plan includes every billing month, the reload
credit that stays, a reload by hand, the automated reload with its three
numbers and its consent, and the reloads so far with their invoices.
Settings → Billing (`/settings/billing`) shows the same panel: the mails
of a reload and the dialog of a used-up budget link there. The plan page
(`/subscription`) shows what is left and links there as well. The server
says who sees what in `GET /api/v1/subscription/reload`: `seat_budget` is
true for EDU, CORE and PRO with a usage limit on an install that bills, and
those accounts see the budget. Where `replaces_topup` is true as well, the
account also sees the reload button, the reload amount and its reloads; the
switch of the automated reload is shown where `AUTO_RELOAD` is on and
`RELOAD_MAX_PER_PERIOD` is at least 1, or the account still has it on. A seat that an app store or a partner bills sees
its budget and one sentence that it is not reloaded here. Inside the mobile
app the budget is shown and nothing is sold. An account that is not on a
seat keeps the pages it had.

Only a level that `RELOAD_DEFAULT_EUR` names has a reload amount from the start.
An account on any other level (Legacy Pro, Team, Business) reloads after it
stored an amount with `PUT /api/v1/subscription/reload`; until then
`reload/now` answers `409` with `RELOAD_AMOUNT_NOT_SET`, and no customer and
no invoice is created at Stripe.

The invoice of a reload is created without the customer's discount: a
coupon on the customer does not lower it, so the person pays the amount on
the button. An invoice counts as paid when Stripe reports its status as
`paid`, whoever paid it: the charge of the click, the person on the page of
the invoice, the customer's balance at Stripe, or an operator who marks it
as paid in the Dashboard. The credit is the invoice total excluding tax, and
never more than the amount of the reload. A paid invoice that carries
nothing to credit (a total of 0, or another currency) ends its reload
without credit and logs a critical line.

Money that arrives is credited, also for a reload the app gave up. A reload
is given up when Stripe does not answer, and its invoice is taken back. An
invoice that was paid by then stays paid: the customer's balance paid it
when it was finalized, or the person paid it on its page first. When Stripe
reports it as `paid`, that reload is credited once. It takes no open slot,
so a reload the person started in the meantime is not touched, and two
payments are two credits. A call that would answer that nothing was charged
reads the reload once more and answers `paid` when it is.

With `STRIPE_AUTOMATIC_TAX=true` Stripe needs to know where the customer
is. An account that never went through the checkout has no address at
Stripe. Its reload ends, the invoice is taken back, and the route answers
`409` with `RELOAD_TAX_LOCATION_MISSING`; the dialog asks for a billing
address and opens the customer portal. The portal has to allow customers to
change their billing address (Stripe Dashboard, customer portal settings).

A click that asks about a reload names it: `reload/retry` takes `reload_id`
and `amount_eur`. A reload that was paid in the meantime answers `paid`
with its credit and charges nothing. An open reload is charged the amount
it was started with, and a click that confirms another amount is refused
with `RELOAD_AMOUNT_CHANGED`.

A refund or a lost dispute of a reload invoice does not take the credit
back: the app does not act on those events. Correct the budget of that
account by hand with the command below.

**Adjusting one account.** Support moves what an account is charged in its
running billing month with
`php bin/console app:billing:usage-adjust --user=ID --eur=X --reason=TEXT --operator=NAME`.
A negative amount gives budget back. The command refuses to run without a
reason or without the name of the person who runs it, and logs both. The
row counts for the budget only: the admin usage figures leave it out, the
cost board with its breakdown and its list of requests included.

What a plan costs, what it includes and whether it is offered are rows of
the plan table, edited under **Admin → Subscriptions**
([BILLING_SELFHOST.md](BILLING_SELFHOST.md#adjusting-plans)).

---

## Partner referrals (Dub)

An installation that runs a partner programme on [Dub](https://dub.co) can
report which accounts came through a partner link. It is off unless the
variable below is set, and an install that does not run such a programme
leaves it empty: then no click id is read, nothing is stored on an account,
and nothing is sent.

| Variable | Default | What it sets |
|----------|---------|--------------|
| `DUB_API_KEY` | *empty* | A Dub workspace API key. Set: sign-ups that arrived through a partner link are reported to Dub as leads, and each paid subscription invoice of those accounts as a sale. Pass it from a Secret, never as plain text in a values file |

How a referral travels:

- A partner link redirects to the website with `?dub_id=<click id>`. The
  website passes the id on in the links to this app, and after the visitor
  opts in it keeps it in a first-party `dub_id` cookie for the parent domain.
- The app reads `dub_id` from its own address once, keeps it in memory, and
  sends it as `referralClickId` with the email sign-up, the pay-first
  checkout (`/start`) and the Google and GitHub sign-in. The backend also
  reads the `dub_id` cookie when the request carries one.
- A new account with a click id is marked in `BPAYMENTDETAILS.referral`. The
  first referral of an account stays. The lead is queued on `async_index`.
- Every paid subscription invoice of a marked account is queued as a sale:
  the amount without tax, the currency, and the invoice id, which Dub uses to
  count each invoice once. Reload invoices and invoices of zero are not sent.
- When the queue refuses a lead, the marker keeps it as pending
  (`leadQueued: false`) and the account's next paid invoice queues it again.
  When it refuses a sale, the Stripe webhook answers with an error, so Stripe
  sends the event again.

Dub receives the account id, the email address of the lead, and the invoice
amounts of referred accounts. Nothing about other accounts leaves the
installation. The outbound host `api.dub.co` is on the built-in egress list.

---

## Skills that send or save (`TOOLS.SKILL_POLICY`)

Each person decides on the **Skills** page (`/skills`, under Agents →
Automations) what a skill may do when it sends or saves something outside
the chat: a calendar entry, a mail, a file in a connected folder, a Notion
page. The choice is kept on their own `BCONFIG` row `TOOLS.SKILL_POLICY`
as a JSON map.

| Choice on the page | Stored value | What it does |
|---|---|---|
| Ask first | `approve` | The skill waits for approval in a chat and in a task. It runs without asking in a task set to run on its own, and in a chat that answers with a task plan, because a plan step cannot ask yet. |
| Always allow | `auto` | The skill runs without asking, in chats and in tasks. A task step set to "ask before" still asks, and so does a Notion connection set to ask. |
| Off | `block` | The skill never runs: not in a chat, not in a chat that answers with a task plan, not in a task, and not for a step approved before the switch. The answer says that the skill is off. |

| Variable | Example | Description |
|---|---|---|
| `CONFIG_TOOLS_SKILL_POLICY` | `{"calendar_event":"auto","save_to_folder":"block"}` | Decides for every account. Keys are `calendar_event`, `email_me`, `save_to_folder`, `save_to_notion`. The page shows the choices as locked. A skill the map leaves out follows `TOOLS.POLICY.write`. |
| `CONFIG_TOOLS_POLICY_WRITE` | `approve` | The default for a skill nobody decided on: `auto`, `approve`, or `block`. `block` wins over every person's own choice. |

"Ask first" needs approvals (`TOOLS.APPROVALS_ENABLED`). While they are
off, the page offers only "Always allow" and "Off".

**Who can switch a skill off.** Three settings do, and each holds on every
path, also while approvals are off: the person's own "Off", a `block` in
`CONFIG_TOOLS_SKILL_POLICY`, and an administrator's block (`TOOLS.POLICY.write`
set to `block`, or a group policy that blocks writes). The page shows the
last two as locked. Under an administrator's block a task's own mail step is
refused too.

**What "Always allow" on an approval does.** On the approval of one of these
four skills, the button reads "Always allow in chats and tasks" and sets the
skill to "Always allow" on the Skills page. The card offers it only while the
skill is on "Ask first" and the choice is the person's to make, so it never
switches a skill back on that is off.

**"Always allow" given before the Skills page existed.** Such a choice is
kept in the person's "Always allowed" list (`TOOLS.USER_OVERRIDES`) and still
lets the skill run unasked in their chats, not in tasks. The Skills page then
marks no choice as active and says so. Picking "Ask first" or "Off" removes
the entry. While `CONFIG_TOOLS_SKILL_POLICY` is set, these entries do not
count for any of the four skills, and Settings does not list them. They count
again when the variable is removed.

What each key covers:

- `email_me` is the mail a person asks for in a chat and the mail step of a
  plan or a task. `block` refuses that step. It does not stop the mail the
  task runner sends itself when the task stores `delivery: email`, and it
  does not stop system mails such as the pause notice. The task card shows
  both kinds of task as "Email to me".
- `calendar_event` is the entry in a connected calendar. With `block`, a chat
  can still hand over an invite file (`.ics`), which stays in the chat. A
  chat that answers with a task plan refuses the file as well.
- `save_to_folder` is the upload to a connected folder. That includes a
  generated picture or video the message asks to put into a folder: `block`
  stops that upload, and under "Ask first" it happens without asking.
- `save_to_notion` is a new Notion page. `block` holds everywhere. In a chat,
  whether the save asks first follows the permission of the tool on the
  Notion connection (see [CONNECTIONS.md](CONNECTIONS.md)), not this map. In
  a task both apply, and the stricter one wins.

---

## Feature flags (`FEATURE_*`)

Every feature from the September 2026 waves — people & sharing, agents,
tool registry and approvals, saved-task steps, watched pages, linked
platforms, Synaplan Desktop, office document tools, optional module gates — is a
`BCONFIG` flag that is **on by default** and editable under **Admin → System
configuration → Features**. Automated deployments pin a flag with
`FEATURE_<GROUP>_<SETTING>=false` (or `true`); the toggle then shows as locked.
The complete table with keys, defaults and shipping PRs is in
[FEATURE_FLAGS.md](FEATURE_FLAGS.md). For flags that resolve the per-user row
first (agents, bundle export, workflow builder, Saved Tasks, MCP client,
multitask routing, async media), a global write from the admin page also drops
the acting administrator's own row, otherwise they would not see their own
change.

---

## Projects and mails as files (`CONFIG_PROJECTS_*`, `FEATURE_FILES_MAIL_ENABLED`)

The settings of projects and of mails as files have no field in the admin
pages. An env file sets them; the variable wins over the stored value, and
the stored value wins over the default. Leave a variable unset or empty to
follow the stored value.

| Variable | Default | Description |
|----------|---------|-------------|
| `FEATURE_FILES_MAIL_ENABLED` | *unset* | `true` accepts `.eml` and `.msg` files and reads them; `false` refuses them. Stored as `FILES.MAIL_ENABLED`, which is on. A feature flag like the ones above: a value that is neither true nor false is passed over |
| `CONFIG_PROJECTS_MAX_SOURCES` | not set | A limit of your own for the files one project holds; not set, only the quotas of the account limit them |
| `CONFIG_PROJECTS_INSTRUCTIONS_MAX_CHARS` | `4000` | Longest project instructions |
| `CONFIG_PROJECTS_MAIL_MAX_ATTACHMENTS` | `25` | Most attachments taken from one mail. A higher value stays at `25` |
| `CONFIG_PROJECTS_MAIL_MAX_DEPTH` | `2` | How deep mails inside mails are opened. A higher value stays at `2` |
| `CONFIG_PROJECTS_MAX_ITEMS` | not set | A limit of your own for the board items one project holds; removed ones do not count. Not set, a project takes as many as the person needs |
| `CONFIG_PROJECTS_CALENDAR_FILE_MAX_EVENTS` | `500` | Most dates a calendar file may hold. A file with more, or of more than 1 MB, is refused as a whole |
| `CONFIG_PROJECTS_BOARD_ITEMS_IN_PROMPT` | `40` | Most board items an answer in a project chat is told of |
| `CONFIG_PROJECTS_BOARD_PROMPT_MAX_TOKENS` | `2000` | Most tokens those items take in the prompt of an answer, with their introduction; below about 400 nothing is told |
| `CONFIG_PROJECTS_NOTES_PROMPT_MAX_TOKENS` | not set | A limit of your own, in tokens, for the project notes in the prompt of an answer; not set, only the model's context window limits them |
| `CONFIG_PROJECTS_EXPORT_MAX_MB` | not set | A limit of your own, in megabytes of files, for one export of a project; above it the app offers the files group by group |

A limit is a whole number of at least 1. A variable that holds anything else
(a word, `0`, `2.5`) is passed over and the stored value applies, so a typo
never replaces a limit that is stored.

The projects switches keep their own names: `PROJECTS_ENABLED`,
`PROJECTS_BOARD_ENABLED`, `PROJECTS_CALENDAR_FEED_ENABLED` (dates of the
board as calendar files and as a calendar subscription, off by default), `PROJECTS_EXPORT_ENABLED` (a
project as a ZIP, off by default) and `PROJECTS_SHARING_ENABLED` (a
project is shared, and several people write in one of its chats, off by
default), each `1`, `paid`,
`admins` or `0`. `admins` turns
the feature on for accounts with the admin level only. `paid` turns it on
for accounts on a paid plan (EDU, CORE, PRO, Legacy Pro, Team, Business)
and for administrators; an account that pays nothing gets what `0` gives.
While Stripe billing is not set up (no `STRIPE_SECRET_KEY`, or no price in
any `STRIPE_PRICE_*` slot), every paid feature is open and `paid` is
everyone; that also holds for an install that sells only through the app
stores. The board and the export never reach further than projects: with
`PROJECTS_ENABLED=admins` they are for admins at most, with
`PROJECTS_ENABLED=paid` for paid plans at most. Calendar files and subscriptions never reach
further than the board in the same way, and writing together never further
than projects. `PROJECTS_SHARING_ENABLED` is asked for the owner of the
chat; the people they let in need no plan of their own for it.
`CONFIG_PROJECTS_ENABLED`, `CONFIG_PROJECTS_BOARD_ENABLED`,
`CONFIG_PROJECTS_CALENDAR_FEED_ENABLED`, `CONFIG_PROJECTS_EXPORT_ENABLED`,
`CONFIG_PROJECTS_SHARING_ENABLED` and `CONFIG_FILES_MAIL_ENABLED` do nothing.

---

## All Environment Variables

See `backend/.env.example` for the variables of an env file, with
descriptions.

[docs/environment-variables.md](https://github.com/metadist/synaplan-charts/blob/main/docs/environment-variables.md)
in synaplan-charts lists every variable the application reads: those of the
env file, the ones the image's start scripts read, every `FEATURE_*` switch
and every `CONFIG_*` setting. Each has a line on what it does, and the value
of the Helm chart that sets it. That list is generated from this repository:
the env template, the settings page schema, the tables in `docs/`, and the
names the code reads.
The comment above a variable in `backend/.env.example` is the line that list
shows, so write it for an operator.

---

## Next Steps

- **[Feature Flags & Module Gates](FEATURE_FLAGS.md)** — Pin or toggle individual capabilities across deployments
- **[Runtime & Outbound Options](RUNTIME_OPTIONS.md)** — Worker pools, capacity watchdog, and outbound HTTP switches
- **[Day-2 Operations & Governance](ADMIN.md)** — User management, group policies, backups, and scheduler lanes

---

> **[Main README](../README.md)** · **[Documentation Index](README.md)** · **Track 1: Getting Started & Deployment (3/9)**  
> **← Previous:** [1.2 Installation & Deployment](INSTALLATION.md) · **Next:** [1.4 Feature Flags & Module Gates →](FEATURE_FLAGS.md)

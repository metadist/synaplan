> **[Main README](../README.md)** · **[Documentation Index](README.md)** · **Track 1: Getting Started & Deployment**
> **See also:** [Installation & Deployment](INSTALLATION.md) · [Configuration & AI Providers](CONFIGURATION.md) · [Feature Flags & Module Gates](FEATURE_FLAGS.md) · [Update a Self-Hosted Deployment](UPDATE_SELFHOST.md)

# Settings of a Self-Hosted Install

> **In this guide:** Every variable the Docker Compose stack in `deploy/` reads from `deploy/.env`, what each one does, how to set a variable the stack does not read, and how to switch coding clients on. For Kubernetes, the same list for the Helm chart is in [synaplan-charts](https://github.com/metadist/synaplan-charts/blob/main/docs/environment-variables.md).

**On this page:**
- [How a setting reaches Synaplan](#how-a-setting-reaches-synaplan)
- [Variables the stack reads](#variables-the-stack-reads)
- [Behind a reverse proxy](#behind-a-reverse-proxy)
- [A variable the stack does not read](#a-variable-the-stack-does-not-read)
- [Switch coding clients on](#switch-coding-clients-on)
- [The other ways to install](#the-other-ways-to-install)

---

## How a setting reaches Synaplan

A self-hosted install has one settings file: `deploy/.env`, copied from [`deploy/selfhost.env.example`](../deploy/selfhost.env.example). Docker Compose reads it and fills in [`deploy/compose.yaml`](../deploy/compose.yaml).

**The stack passes on a fixed list of names.** The backend, the worker and the scheduler receive the variables that `compose.yaml` lists under `x-app-environment`, and no others. A line in `deploy/.env` with a name that is not on that list is ignored, and nothing tells you so. The tables below hold that list, together with the few variables that go to Compose itself or to the other containers. A name that is missing from them needs [one more file](#a-variable-the-stack-does-not-read).

**The file wins over the admin pages.** Many switches and settings also have a field in the app. When the variable has a value, that value applies and the field is shown as locked. When the variable is empty, the app decides: the value an administrator saved, or else the default. So leave a line empty to manage the setting in the app.

**A change needs a restart.** Edit the file, then start the stack again. Compose restarts only the containers whose settings changed:

```bash
docker compose --env-file deploy/.env -f deploy/compose.yaml up -d
```

To see what a container would receive, without starting anything:

```bash
docker compose --env-file deploy/.env -f deploy/compose.yaml config | grep REGISTRATION_ENABLED
```

Compose reads the file with its own rules. A value keeps its exact spelling when it has no `$`, no quotes around it, no ` #` and no space at either end. For the first administrator, the generated secrets, `MAILER_DSN` and the provider keys, the lifecycle scripts refuse a value that breaks one of these rules. Any other value is yours to check, the client secret of single sign-on included.

## Variables the stack reads

The default is what applies when the line is missing or empty. "App" in that column means the application decides, from the admin pages or its own default.

The variables for [single sign-on](#single-sign-on) and for a [reverse proxy](#behind-a-reverse-proxy) differ in one way: the stack passes them on only when the file holds the line. There, an empty line is an empty value and not the default. Leave the line out to keep the default.

### Release and address

| Variable | Default | What it does |
| -------- | ------- | ------------ |
| `SYNAPLAN_VERSION` | required | The release to run, as a version number such as `6.4.1`. `latest` and other moving tags are refused. [Updating](UPDATE_SELFHOST.md) |
| `SYNAPLAN_IMAGE` | `ghcr.io/metadist/synaplan` | Where the application image comes from, without the tag. Change it only for a registry mirror |
| `SYNAPLAN_PULL_POLICY` | `always` | When Compose pulls the application image: `always`, `missing` or `never` |
| `COMPOSE_PROJECT_NAME` | `synaplan` | Name of the Compose project: the prefix of its containers, network and volumes. Keep it once the stack runs |
| `SYNAPLAN_HTTP_BIND`, `SYNAPLAN_HTTP_PORT` | `127.0.0.1`, `8000` | Host address and port of the web service. Keep `127.0.0.1` behind a reverse proxy on the same machine |
| `SYNAPLAN_TLS_BIND` | `0.0.0.0` | Host address of ports 80 and 443 of the local-network proxy. Only with the `local-tls` profile ([Local network](../deploy/README.md#local-network)) |
| `APP_URL`, `FRONTEND_URL` | required | The address people open, with `https://`. Both carry the same value on this stack. Links in emails, widgets and sign-in redirects are built from them |
| `REALTIME_ALLOWED_ORIGINS` | the value of `APP_URL` | Origins that may open the live connection. Set it to the same address as `APP_URL`, or live chat stays disconnected |
| `AUTH_COOKIE_SECURE` | empty | Empty: sign-in cookies are marked "Secure" when `APP_URL` starts with `https`. `true` when TLS ends at a proxy that `APP_URL` does not show, `false` for an install served over plain HTTP |
| `SYNAPLAN_PLATFORM` | `selfhost` | Which update guide the update notice in the admin pages links to. Leave it alone on this stack |

### Secrets and the database

Leave the eight secrets unset: the first start generates them into `deploy/data/secrets.env`. After that, this file is the place they live, and a line in `deploy/.env` no longer changes them. [Generated secrets](../deploy/README.md#generated-secrets-deploydatasecretsenv)

| Variable | Default | What it does |
| -------- | ------- | ------------ |
| `APP_SECRET` | generated | Signs session cookies and encrypts the credentials stored in the database. Losing it makes the stored provider keys unreadable |
| `TOKEN_SECRET` | generated | Not used. Accepted so an older file still loads |
| `MARIADB_PASSWORD`, `MARIADB_ROOT_PASSWORD` | generated | Passwords of the application's database user and of the database root |
| `REALTIME_API_KEY`, `REALTIME_TOKEN_SECRET` | generated | The key the backend publishes live events with, and the secret that signs the browser's live-connection token |
| `REALTIME_ADMIN_PASSWORD`, `REALTIME_ADMIN_SECRET` | generated | Credentials of the realtime server's own admin interface, which is not published |
| `MARIADB_DATABASE`, `MARIADB_USER` | `synaplan`, `synaplan` | Name of the database and of its user. MariaDB creates them on the first start, so set them before it |
| `QDRANT_API_KEY` | empty | Key the application sends to the vector database. Empty for the bundled one, which has no authentication |

### First administrator and who can sign in

| Variable | Default | What it does |
| -------- | ------- | ------------ |
| `BOOTSTRAP_ADMIN_EMAIL`, `BOOTSTRAP_ADMIN_PASSWORD` | empty | Create the first administrator on the first start. Set both or neither. The password has 8 to 64 characters; below 16 it also needs an uppercase letter, a lowercase letter and a number. An existing administrator is never changed |
| `BOOTSTRAP_ADMIN_FORCE_PASSWORD_CHANGE` | `false` | `true`: that account must set a new password before it can do anything else |
| `SETUP_WIZARD_ENABLED` | App: on | With no administrator yet, the app opens a setup page that creates one. `false` switches it off; you then need the two variables above or single sign-on |
| `SETUP_TOKEN` | empty | The token the setup page asks for, at least 20 letters and digits. Empty: the backend prints a random one to its log on every start |
| `REGISTRATION_ENABLED` | App | `false`: nobody can create their own account. `true`: sign-up is open. Existing accounts sign in either way. [Who can sign in](IDENTITY.md) |
| `REGISTRATION_MODE` | App: `open` | `open`: anyone may create a free account. `admission`: a new account needs a paid plan or an invitation code |
| `GUEST_CHAT_ENABLED` | App | `false`: no chat without signing in |
| `SIGNUP_PAUSED` | App: off | `true`: sign-up is closed on every path until you remove it. For a flood of fake sign-ups. In `admission` mode an invitation code still opens an account |
| `WEB_SPEECH_ENABLED` | App: on | `false`: dictation never uses the browser's own speech recognition, which sends audio to the browser vendor. For closed networks |

### Single sign-on

Sign-in through an OpenID Connect provider such as Keycloak, Entra ID, Kinde or Auth0. The first three variables switch it on. At the provider, register `<APP_URL>/api/v1/auth/keycloak/callback` as the redirect address, whichever provider it is. The defaults fit Keycloak. [Configuration, single sign-on](CONFIGURATION.md#sso-only-instances-no-local-accounts)

| Variable | Default | What it does |
| -------- | ------- | ------------ |
| `OIDC_DISCOVERY_URL` | empty | The provider's issuer address, such as `https://idp.example.com/realms/main` |
| `OIDC_CLIENT_ID`, `OIDC_CLIENT_SECRET` | empty | The client you registered for Synaplan at the provider, and its secret |
| `OIDC_AUTO_REDIRECT` | empty | `true`: the sign-in page sends people straight to the provider |
| `OIDC_PROVIDER_LABEL` | empty | Text of the sign-in button. Empty: "Enterprise SSO" in the visitor's language |
| `OIDC_SCOPES` | `openid email profile offline_access` | What Synaplan asks the provider for at sign-in, separated by spaces. Keep `offline_access`, so the provider issues a refresh token |
| `OIDC_BEARER_AUDIENCE` | empty | The audience an access token must carry. Empty: the client ID. Kinde and Auth0 put an audience into the token only when this is set |
| `OIDC_ROLE_CLAIMS` | `realm_access.roles,resource_access.{client_id}.roles,groups` | Where in the token a person's roles are, comma separated. Entra ID and Kinde: `roles` |
| `OIDC_ADMIN_ROLES` | `admin,realm-admin,synaplan-admin,administrator` | The roles that make a person an administrator |
| `OIDC_ALLOW_USER_PROVISIONING` | `true` | `false`: a first sign-in no longer creates an account |
| `OIDC_REQUIRED_ROLE` | empty | Only people with at least one of these roles may use the install, comma separated |
| `OIDC_REQUIRED_PERMISSIONS`, `OIDC_PERMISSIONS_CLAIM` | empty, `permissions` | Only people with all of these permissions may use the install, and the token claim they are read from |
| `OIDC_ORG_CODE`, `OIDC_ORG_CLAIM` | empty, `org_code` | Only people of this organization may use the install, and the token claim that names the organization |
| `OIDC_PARTNER_ISSUERS` | empty | More providers next to the main one, as a JSON list on one line. The secret of each has a name the stack cannot know, so it needs [one more file](#a-variable-the-stack-does-not-read). [Sign-in partners](OIDC_PARTNERS.md) |

### Limits and the human check

"Per connection" means per visitor address. Behind a reverse proxy every visitor arrives from the proxy's address until Synaplan is told to trust it: [Behind a reverse proxy](#behind-a-reverse-proxy).

| Variable | Default | What it does |
| -------- | ------- | ------------ |
| `SIGNUP_IP_LIMIT`, `SIGNUP_GLOBAL_LIMIT` | `5`, `20` | New accounts per connection per hour, and for the whole install per 10 minutes |
| `LOGIN_IP_LIMIT`, `LOGIN_ADDRESS_LIMIT` | `20`, `10` | Wrong passwords per 15 minutes: per connection, and per account address from anywhere |
| `PASSWORD_RESET_IP_LIMIT`, `PASSWORD_RESET_ADDRESS_LIMIT` | `10`, `3` | "Forgot password" requests per hour: per connection, and per address |
| `VERIFICATION_RESEND_IP_LIMIT` | `20` | "Send the verification email again" per connection per hour. `0` switches it off |
| `GUEST_MAX_SESSIONS_PER_IP` | `5` | Guest chats open at once per connection |
| `GUEST_IP_MESSAGE_LIMIT`, `GUEST_MESSAGE_GLOBAL_LIMIT` | `5`, `1000` | Guest messages per connection in 24 hours, and for the whole install per hour. `0` switches one off |
| `WIDGET_MESSAGE_IP_LIMIT` | `120` | Visitor messages to chat widgets per connection per minute. `0` switches it off |
| `CHECKOUT_IP_LIMIT` | `10` | Stripe checkouts started per connection per hour |
| `PAID_SIGNUP_ALERT_LIMIT` | `10` | Paid plans granted per hour to accounts younger than a day before the operator gets a mail |
| `TURNSTILE_SITE_KEY`, `TURNSTILE_SECRET_KEY` | empty | Cloudflare Turnstile in front of sign-up, sign-in and "forgot password". Set both |
| `TURNSTILE_HOSTNAMES` | empty | More host names a check may be solved on, comma separated. Needed only when people reach the install under a name that is in neither `APP_URL` nor `FRONTEND_URL` |
| `APP_ADMIN_EMAIL` | empty | The operator's inbox for alerts and content reports. Empty: they go to `APP_SENDER_EMAIL`. Set one of the two on every install |
| `SYMFONY_TRUSTED_PROXIES`, `SYMFONY_TRUSTED_HEADERS` | empty | The proxy whose word about a visitor's address Synaplan accepts, and the header it reads that address from. [Behind a reverse proxy](#behind-a-reverse-proxy) |

### AI providers

Provider keys are easier to manage in the app, under Admin → AI infrastructure → Providers & keys: they are checked at once and stored encrypted. The variables are for an install set up by a script.

| Variable | Default | What it does |
| -------- | ------- | ------------ |
| `GROQ_API_KEY`, `OPENAI_API_KEY`, `ANTHROPIC_API_KEY`, `GOOGLE_GEMINI_API_KEY`, `MISTRAL_API_KEY`, `XAI_API_KEY`, `META_API_KEY` | empty | The install's key for that provider |
| `FEATURE_FREEAPI_ENABLED` | App: off | `true`: while no provider is set up, the welcome page offers the Synaplan Demo, a shared key for 14 days and 40 messages a day |
| `FREEAPI_BASE_URL` | `https://web.synaplan.com` | Where that demo key comes from |

Which model answers is chosen in the app, under Admin → AI infrastructure. Older copies of the template held `AI_DEFAULT_PROVIDER`. Synaplan does not read it, and the stack no longer passes it on: remove the line.

### Optional services

| Variable | Default | What it does |
| -------- | ------- | ------------ |
| `COMPOSE_PROFILES` | empty | Which optional services start, comma separated: `local-ai` (Ollama and Whisper), `office` (Collabora), `compute` (file work). `local-tls` is added by `deploy/scripts/local-tls.sh` |
| `ENABLE_LOCAL_GPT_OSS` | `false` | With `local-ai`: also download the local chat model `gpt-oss:20b`, about 14 GB |
| `WHISPER_DEFAULT_MODEL` | `tiny` | With `local-ai`: the Whisper model for transcription |
| `OFFICE_CONVERT_URL` | empty | Address of a Collabora server you already run. The `office` profile sets the bundled one by itself |
| `OFFICE_CONVERT_TIMEOUT_MS` | `60000` | Longest wait for one office conversion, in milliseconds |
| `OFFICE_PUBLIC_URL`, `OFFICE_WOPI_URL` | empty | Switch on **Edit document** for Word, Excel and PowerPoint files. The first is the `https` address browsers load Collabora's editor from, the second an address of Synaplan that Collabora can reach. Both set, or the editor stays hidden. The `office` profile does not serve the editor. [Edit Office Files in the Browser](OFFICE_EDITOR.md#self-hosted-server) |
| `OFFICE_DISCOVERY_URL` | empty | Where the backend reads the editor's description, when it cannot reach `OFFICE_PUBLIC_URL`. Empty means `OFFICE_PUBLIC_URL` |
| `FEATURE_DOCUMENT_TOOLS_EDITOR_ASSISTANT_ENABLED` | App: off | `true`: the AI sidebar of the editor answers with each person's own Synaplan models, without an address or a key to enter. Needs the two editor addresses, and Collabora has to allow AI as well. `false` locks it off. [The AI sidebar](OFFICE_EDITOR.md#the-ai-sidebar-optional) |
| `SYNAPLAN_TTS_URL` | `http://tts:10200` | Address of the speech service for spoken answers. The default is the bundled one |
| `COMPUTE_URL`, `COMPUTE_TOKEN` | empty | Address and token of a file-work sidecar you run yourself. The `compute` profile sets the address, and `prepare.sh` writes the token to `deploy/data/compute.token`. [File work](../deploy/README.md#file-work-secure-compute) |
| `COMPUTE_EGRESS_ENABLED` | `false` | `true`: the bundled sidecar can let a run reach a short list of public websites. The switch in the admin pages still decides whether it does |
| `COMPUTE_MAX_CONCURRENT` | `2` | File-work runs at the same time |

### Mail, logs and uploads

| Variable | Default | What it does |
| -------- | ------- | ------------ |
| `MAILER_DSN` | `null://null` | The SMTP server as a URL. The default sends nothing. Percent-encode special characters of the password (`$` as `%24`). [Email](EMAIL.md) |
| `APP_SENDER_EMAIL`, `APP_SENDER_NAME` | empty, `Synaplan` | Address and name that emails are sent from |
| `LOG_FORMAT` | `json` | `json` or `text` |
| `PHP_MAX_FILE_UPLOADS` | `100` | Files in one upload request |

### Web server

Sizing is in [Runtime & Outbound Options](RUNTIME_OPTIONS.md) and [Capacity and Sizing](CAPACITY.md).

| Variable | Default | What it does |
| -------- | ------- | ------------ |
| `FRANKENPHP_WORKER_NUM` | `16` | PHP workers for short requests |
| `FRANKENPHP_STREAM_WORKER_NUM` | empty | PHP workers for AI answers that stream. Empty: as many as above |
| `FRANKENPHP_NUM_THREADS`, `FRANKENPHP_MAX_THREADS` | empty | PHP threads at start, and at most. Empty: the server decides |
| `FRANKENPHP_MAX_WAIT_TIME` | `15s` | How long a request waits for a free worker before it gets 503 |

### Feature switches

Each of these is on by default, except user search, and has a toggle under Admin → System configuration → Features. `false` switches the feature off for this install and locks the toggle. `true` locks it on. What each feature is: [Feature Flags](FEATURE_FLAGS.md).

| Variable | Feature |
| -------- | ------- |
| `FEATURE_IAM_GROUPS_ENABLED` | Users and groups |
| `FEATURE_IAM_SHARING_ENABLED` | Sharing folders, chats, assistants, tasks and widgets |
| `FEATURE_IAM_USER_SEARCH_ENABLED` | Finding any account in the share picker. Off by default |
| `FEATURE_IAM_GROUP_POLICIES_ENABLED` | Group policies: models, features and limits per group |
| `FEATURE_IAM_DIRECTORY_SYNC_ENABLED` | Groups from the company login. Does nothing without single sign-on |
| `FEATURE_AGENTS_ENABLED` | AI assistants |
| `FEATURE_AGENTS_ROUTABLE_ENABLED` | Letting chat pick an assistant by itself |
| `FEATURE_BUNDLE_ENABLED` | Export and import of assistants, instructions and saved tasks |
| `FEATURE_WORKFLOWS_BUILDER_ENABLED` | The steps editor and the webhook trigger of saved tasks |
| `FEATURE_MULTITASK_URL_FETCH_ENABLED` | Watched pages, and reading a web address in chat |
| `FEATURE_TOOLS_REGISTRY_ENABLED` | The tool registry. A kill switch, not a feature to leave off |
| `FEATURE_TOOLS_APPROVALS_ENABLED` | Asking before a tool changes or deletes something |
| `FEATURE_TOOLS_CUSTOM_HTTP_ENABLED` | People's own HTTP and OpenAPI tools |
| `FEATURE_DOCUMENT_TOOLS_ENABLED` | Building Word, Excel and PowerPoint files step by step |
| `FEATURE_DESKTOP_AGENT_ENABLED` | Synaplan Desktop: pairing a computer |
| `FEATURE_PLATFORM_LINKS_ENABLED` | Linking accounts from Nextcloud, ownCloud and similar platforms |

### Coding clients

Off by default. [How to switch them on](#switch-coding-clients-on). What each setting means is in [Configuration](CONFIGURATION.md#messages-gateway-messages_gateway), and the client side in the [coding clients guide](ANTHROPIC_COMPATIBLE_API.md).

| Variable | Default | What it does |
| -------- | ------- | ------------ |
| `FEATURE_MESSAGES_GATEWAY_ENABLED` | App: off | The master switch for `POST /v1/messages` |
| `FEATURE_MESSAGES_GATEWAY_ALLOW_OPERATOR_KEY` | App: off | A person without a provider key of their own runs on the install's key, charged to their budget |
| `FEATURE_MESSAGES_GATEWAY_MCP_TOOLS_ENABLED` | App: off | Offer the person's connected MCP tools and run them on the server |
| `FEATURE_MESSAGES_GATEWAY_MCP_TOOLS_WITH_CLIENT_TOOLS` | App: off | Offer them also when the client sent tools of its own |
| `FEATURE_MESSAGES_GATEWAY_CONTEXT_INJECTION_ENABLED` | App: off | Add the person's knowledge and memories to the request |
| `FEATURE_MESSAGES_GATEWAY_BUDGET_NOTICE_ENABLED` | App: on | Tell the person once when 90% of their budget is used |
| `FEATURE_MESSAGES_GATEWAY_SESSION_SUMMARY_ENABLED` | App: on | Keep one chat per coding session, with a summary |
| `CONFIG_MESSAGES_GATEWAY_UPSTREAM_URL` | App: `https://api.anthropic.com` | Where Anthropic-format requests go. An `http` or `https` address without a user name or password |
| `CONFIG_MESSAGES_GATEWAY_MODEL_ALIASES` | App: `{}` | JSON object: the model name a client sends, and the model that answers. One line, not wrapped in double quotes |
| `CONFIG_MESSAGES_GATEWAY_MCP_MAX_ITERATIONS` | App: `8` | Rounds of tool calls on the server in one request, 1 to 32 |
| `CONFIG_MESSAGES_GATEWAY_WEB_SEARCH_MODE` | App: `auto` | Who answers a client's web search: `auto`, `synaplan`, `passthrough` or `off` |
| `CONFIG_MESSAGES_GATEWAY_WEB_SEARCH_MAX_ROUNDS` | App: `4` | Web searches in one message, 1 to 6 |
| `CONFIG_MESSAGES_GATEWAY_WEB_FETCH_MODE` | App: `auto` | Who reads a web page: `auto`, `passthrough` or `off` |
| `CONFIG_MESSAGES_GATEWAY_WEB_FETCH_MAX_PER_TURN` | App: `3` | Pages Synaplan may open in one message, 0 to 10 |
| `CONFIG_MESSAGES_GATEWAY_KNOWLEDGE_TOOLS` | App: `desktop` | Who can search a pinned knowledge folder from a coding client: `desktop`, `all` or `off` |
| `CONFIG_MESSAGES_GATEWAY_VISION_MODE` | App: `auto` | Which model reads an image: `auto`, `synaplan`, `passthrough` or `off` |
| `CONFIG_MESSAGES_GATEWAY_VISION_IMAGE_DETAIL` | App: `auto` | Resolution hint for providers that take one: `auto`, `low` or `high` |
| `CONFIG_MESSAGES_GATEWAY_VISION_MAX_IMAGES` | App: `0` | Images passed on per request, newest kept, 0 to 100. `0` passes all |
| `CONFIG_MESSAGES_GATEWAY_CODING_MODEL` | App: `z-ai/glm-5.3` | The model Kilo Code and OpenCode start with. Works while the gateway is off. [Kilo Code with Synaplan](KILO_CODE.md) |

### Billing

Empty Stripe keys mean open-source mode: no plans, no quotas, every feature open. [Self-Hosted Billing](BILLING_SELFHOST.md)

| Variable | Default | What it does |
| -------- | ------- | ------------ |
| `STRIPE_SECRET_KEY`, `STRIPE_WEBHOOK_SECRET` | empty | Your Stripe account's secret key and the signing secret of its webhook. Setting them switches billing on |
| `STRIPE_PRICE_EDU`, `STRIPE_PRICE_CORE`, `STRIPE_PRICE_PRO`, `STRIPE_PRICE_LPRO`, `STRIPE_PRICE_TEAM`, `STRIPE_PRICE_BUSINESS` | empty | The Stripe price of each plan you sell |
| `STRIPE_PAYMENT_METHODS` | empty | Payment methods offered at checkout, comma separated, such as `card,link,klarna`. Empty: checkout offers every method your Stripe account has switched on. A plan is unlocked only once its invoice is paid, also for a method that settles days later |
| `STRIPE_AUTOMATIC_TAX` | `false` | `true`: Stripe Tax calculates VAT at checkout. Activate Stripe Tax in your Stripe dashboard first |
| `COST_BUDGET_GATE_ENABLED` | `false` | `true`: once a person has used the monthly AI budget of their plan, their next message is refused. Only together with Stripe |
| `DUB_API_KEY` | empty | Partner referrals through Dub. Empty: off |

## Behind a reverse proxy

Synaplan limits sign-ups, wrong passwords and guest messages per visitor address. With a proxy in front, every request arrives from the proxy, so all visitors share one address and one limit. Name the proxy in `deploy/.env`, and Synaplan takes the visitor's address from the header the proxy writes:

```dotenv
SYMFONY_TRUSTED_PROXIES=PRIVATE_SUBNETS
SYMFONY_TRUSTED_HEADERS=x-forwarded-for
```

| In front of Synaplan | `SYMFONY_TRUSTED_PROXIES` |
| -------------------- | ------------------------- |
| nginx, Caddy or Traefik on the same host, with `SYNAPLAN_HTTP_BIND=127.0.0.1` | `PRIVATE_SUBNETS` |
| The `local-tls` profile ([Local network](../deploy/README.md#local-network)) | `PRIVATE_SUBNETS` |
| A proxy or load balancer on another machine | Its address, such as `10.0.0.8` |
| Cloudflare in front of one of these | That value, then a comma and Cloudflare's published address ranges. [Identity](IDENTITY.md) |
| Nothing: people open the published port directly | Leave both lines out |

`PRIVATE_SUBNETS` stands for the private address ranges, which Docker networks use. It fits while `SYNAPLAN_HTTP_BIND` is `127.0.0.1`: only this host and the stack's own containers can then connect to Synaplan. With the port open to a network, write the proxy's address instead. Otherwise a visitor on that network can send the header themselves and pick the address that is limited.

The proxy has to write `X-Forwarded-For` itself and not pass on what a visitor sent. Caddy and Traefik do that. In nginx it is `proxy_set_header X-Forwarded-For $remote_addr;`.

## A variable the stack does not read

Synaplan has more variables than this stack passes on. Among them:

- **Any other admin setting:** `CONFIG_<GROUP>_<SETTING>`. [Configuration](CONFIGURATION.md)
- **Any other switch:** `FEATURE_<GROUP>_<SETTING>`, and `FEATURE_MODULES_GATE_<ID>` for a module. [Feature Flags](FEATURE_FLAGS.md)
- **The secret of a sign-in partner:** `OIDC_PARTNER_<SLUG>_CLIENT_SECRET`, whose name holds the partner's own. [Sign-in partners](OIDC_PARTNERS.md)

Most variables of the application are in [`backend/.env.example`](../backend/.env.example), each with a comment. The Helm chart's [list of environment variables](https://github.com/metadist/synaplan-charts/blob/main/docs/environment-variables.md) names all of them, sorted by topic. A variable name is the same on every install; the chart values named there are for Kubernetes only.

Pass such a variable on with a second Compose file. `compose.yaml` stays as it is, so an update never overwrites your change. The example caps a project at 200 files and 500 board items.

1. Create `deploy/compose.settings.yaml`. List only the variables you set: an empty value is still passed on.

   ```yaml
   x-settings: &settings
     CONFIG_PROJECTS_MAX_SOURCES: "${CONFIG_PROJECTS_MAX_SOURCES}"
     CONFIG_PROJECTS_MAX_ITEMS: "${CONFIG_PROJECTS_MAX_ITEMS}"

   services:
     backend:
       environment: *settings
     worker:
       environment: *settings
     scheduler:
       environment: *settings
   ```

2. Put the values into `deploy/.env`, next to the others. A secret stays out of the new file that way.

   ```dotenv
   CONFIG_PROJECTS_MAX_SOURCES=200
   CONFIG_PROJECTS_MAX_ITEMS=500
   ```

3. Name both files on every `docker compose` command, the second one last:

   ```bash
   docker compose --env-file deploy/.env \
     -f deploy/compose.yaml -f deploy/compose.settings.yaml up -d
   ```

   The scripts in `deploy/scripts/` take the second file from a variable, with its full path:

   ```bash
   export SYNAPLAN_COMPOSE_OVERRIDE="$PWD/deploy/compose.settings.yaml"
   deploy/scripts/validate-release.sh
   ```

A command that leaves the second file out starts the containers without these variables. The two limits would be back at their defaults until the next start with both files.

## Switch coding clients on

Claude Code and other clients that speak the Anthropic protocol can use your install as their backend. Synaplan records each person's usage. It is off until you switch it on.

Kilo Code and OpenCode use another interface and need no switch: `kilo auth login https://your-synaplan-host` connects them. [Kilo Code with Synaplan](KILO_CODE.md)

1. Add to `deploy/.env`:

   ```dotenv
   FEATURE_MESSAGES_GATEWAY_ENABLED=true
   ```

   To let people without a provider key of their own use the install's key, add `FEATURE_MESSAGES_GATEWAY_ALLOW_OPERATOR_KEY=true`. Without it, each person saves their own key under Manage → Your AI accounts.

2. Start the stack again:

   ```bash
   docker compose --env-file deploy/.env -f deploy/compose.yaml up -d
   ```

3. Sign in as an administrator and open Manage → Developer & devices → Coding clients. "Enable the gateway" is on and locked, and the page names the variable.

4. Each person creates an API key and points their client at your address. The steps for the client are in the [coding clients guide](ANTHROPIC_COMPATIBLE_API.md#quick-start-claude-code).

You can also leave the variables empty and switch the same settings on that page. The variables are for an install that is set up from a file and should stay that way.

## The other ways to install

| Install | Where its settings go | This page applies |
| ------- | --------------------- | ----------------- |
| `deploy/compose.yaml`, also through `install.sh --mode server`, Elestio and the AWS image | `deploy/.env`. On Elestio: the pipeline's environment editor | Yes |
| [Quickstart](PLATFORM_REFERENCE.md#published-image-no-git-checkout) (`deploy/quickstart/compose.yaml`) | A `.env` next to the file, from [`deploy/quickstart/.env.example`](../deploy/quickstart/.env.example) | No. It reads a shorter list of its own. For anything else, add the variable to the `environment` of its compose file |
| [Coolify](../deploy/coolify/README.md) | The resource's environment variables | No. As for the quickstart |
| Umbrel, CasaOS | The app store's own compose file | No. Manage the settings in the admin pages |
| Kubernetes | The chart's values file | No. See the chart's [list of environment variables](https://github.com/metadist/synaplan-charts/blob/main/docs/environment-variables.md) |

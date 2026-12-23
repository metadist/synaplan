# OIDC login partners: more than one identity provider

Let one install sign people in through several OpenID Connect providers:
its own provider, as today, and any number of partners. A partner is an
organisation with its own login (a Keycloak realm, Entra ID, Authentik, …)
whose people use this Synaplan through that login. An administrator adds a
partner, checks it, turns it on and off, and removes it in the admin,
without a restart. An operator who installs with the Helm chart pins the
same list from the environment.

Today an install knows exactly one provider, so a second partner means a
second install.

Paths are relative to `backend/src/` unless they start with `frontend/`,
`docs/`, `_docker/` or `_devextras/`. Line numbers are from `main` at
`4db0ce002` (2026-12-17) and will drift.

## Words

| Word | Meaning |
| ---- | ------- |
| Main provider | The install's own provider from `OIDC_DISCOVERY_URL`. Its key stays `keycloak`: the `oidc_provider` cookie, the routes and the id in `/api/v1/auth/providers` keep that value |
| Partner | One more OIDC issuer, with its own client and its own rules. Its key is `partner/<slug>` |
| Slug | The stable name of a partner, `^[a-z0-9][a-z0-9-]{1,31}$`. It is part of the routes, the cookie and the secret's variable name, so it never changes |
| Registry | The list of providers: the main provider from its variables, partners from `OIDC_PARTNER_ISSUERS` and from the table `BOIDC_PARTNERS` |

## 0. Decisions for the owner

None is decided. Each step names the decisions it needs.

| # | Question | Proposal |
| - | -------- | -------- |
| D1 | Where partners are kept | A table `BOIDC_PARTNERS`, edited in Admin → Configuration → Authentication, and the variable `OIDC_PARTNER_ISSUERS` (JSON). An entry from the variable wins over a row with the same slug and shows locked with the variable's name (root `AGENTS.md`, "Configured from the environment"). The table is a schema change: ask first. Row 60 ([partner hierarchy](../20261218-partner-hierarchy/00_master_plan.md), H10) proposes a partner registry `BPARTNERS` instead, with this step's columns in `BPARTNERSIGNINS`, one row per partner |
| D2 | Where a partner's client secret is kept | An entry from the variable reads its secret from `OIDC_PARTNER_<SLUG>_CLIENT_SECRET` (the slug in capitals, `-` as `_`), and from no other variable. A row made in the admin keeps its secret encrypted in the credential vault (`Service/Credential/AesCredentialVault.php`). No answer of the API contains it; the page shows "Set" and offers "Replace" |
| D3 | A partner's identity rules | Fixed, not settable. The same issuer and subject are the same account. An email that already belongs to an account is refused with the generic "Authentication failed" and no hint. There is no lookup by email or user name. A partner's roles never make an ADMIN. The email counts as verified only when `email_verified` is `true`. A paused sign-up (`SIGNUP_PAUSED`) stops new partner accounts too. The main provider keeps today's rules for its own accounts, which OP0 pins, but its fallbacks (the legacy `oidc_sub`, the join by email, the session's lookup by email and user name) skip every account a partner manages: a main sign-in with such an account's email is refused like one with the email of a Google account |
| D4 | Who pays for a partner's people | Per partner. `account` (default): the person pays like anyone else. `partner`: the partner bills its people. The account then gets a level grant of source `partner` at the entry's level, the plan page links to the partner's `accountUrl` instead of selling, and Checkout, reload and in-app purchase are refused. Row 60 (H10) keeps the payer and the level on the partner, so a partner without a sign-in can pay too |
| D5 | Sessions after a partner sign-in | As for the main provider: the partner's tokens go into the OIDC cookies and are refreshed at the partner, so a partner who signs a person out or deletes them ends the web session at the next refresh. Partners ask for `offline_access` by default for that. Turning a partner off here ends every session of its accounts at their next request, whatever carries it: the OIDC cookies, the app cookies, the app's tokens or an API key (the firewall's account check). In the app, as for the main provider today, a sign-out at the partner does not reach the session; turning the partner off does. The alternative, Synaplan's own session only, keeps web sessions alive after the partner removed a person |
| D6 | Partner tokens as `Bearer` (token exchange for Nextcloud, OpenCloud, Desktop) | Not in this plan. `OidcBearerAuthenticator` keeps accepting the main provider only, and a test proves that a partner token is refused |
| D7 | Buttons on the login page | Per partner (`listed`), off by default. A partner links its people to `/api/v1/auth/partner/<slug>/login` from its own portal. An install with a few partners lists them. Finding the partner from an email domain is not in this plan |
| D8 | Removing a partner | "Turn off" keeps the row, and its people cannot sign in through it. "Remove" is offered only while no account is linked to its issuer. An entry from the variable is removed from the variable |
| D9 | Directory groups from a partner | Per partner `groupsClaim`, empty by default (no groups). A group's source is the partner's issuer, so two partners' groups never merge. `IAM.DIRECTORY_GROUPS_CLAIM` stays the main provider's claim |
| D10 | The E2E stack | Three more realms (`alpha`, `beta`, `gamma`) in `_docker/keycloak/setup.sh` and `OIDC_PARTNER_ISSUERS` in `docker-compose.test.yml`, inside today's `oidc` CI entry. No new CI job. Docker and CI configuration: ask first |

## 1. What exists

Read on `main` at `4db0ce002`.

| # | Finding | Where |
| - | ------- | ----- |
| F1 | One provider per install, from `OIDC_DISCOVERY_URL`, `OIDC_CLIENT_ID`, `OIDC_CLIENT_SECRET` and the other `OIDC_*` variables. They are bound as constructor strings of `OidcTokenService`, `OidcUserService`, `OidcAccessPolicy`, `AuthProvidersController` and `KeycloakAuthController`. The Authentication tab edits them as environment settings, not as database rows | `backend/config/services.yaml`, `Service/Admin/SystemConfig/Tab/AuthTab.php` |
| F2 | Sign-in is the authorization code flow with PKCE. `GET /api/v1/auth/keycloak/login` keeps the attempt under a random state in the shared cache. `GET /api/v1/auth/keycloak/callback` exchanges the code, validates the access token (signature from the JWKS, `iss`, `exp`, `aud`) and fills `email` and `preferred_username` from userinfo when the token lacks both | `Controller/KeycloakAuthController.php`, `Service/Auth/OidcLoginState.php`, `OidcTokenService::resolveLoginClaims()` |
| F3 | `OidcLoginState` knows one provider (`private const PROVIDER = 'keycloak'`). The stored attempt does not say which provider it was issued for | `Service/Auth/OidcLoginState.php:37` |
| F4 | The account at sign-in: issuer and subject in `BEXTERNALIDENTITIES` (source `oidc:<iss>`), then the legacy `oidc_sub`, then any account with the same email unless `email_verified` is `false`. A found account must have provider `keycloak`. A new account without an email gets `<preferred_username>@keycloak.local`. `updateUserDetails()` writes `oidc_sub`, `oidc_email` and `oidc_username` into `BUSERDETAILS` for every OIDC account | `Service/OidcUserService.php` |
| F5 | **The session lookup ignores the issuer.** `getUserFromOidcToken()` finds the account by `oidc_sub` in `BUSERDETAILS`, then by email, then by `preferred_username`. With a second issuer, a token of partner A whose subject or email matches an account of partner B would open B's account | `Service/Auth/OidcTokenService.php:449` |
| F6 | The `oidc_provider` cookie already names a session's provider. The session check, the refresh, the logout and `OidcRequestToken` pass it on. `OidcTokenService` ignores it: one discovery document in one property, one client, one audience | `OidcTokenService::getDiscoveryConfig()`, `Security/CookieTokenAuthenticator.php`, `AuthController::refreshOidcTokens()`, `Service/Auth/OidcRequestToken.php` |
| F7 | ADMIN comes from `OIDC_ADMIN_ROLES` found in `realm_access.roles`, `resource_access.<client>.roles` or `groups`. Directory groups come from `IAM.DIRECTORY_GROUPS_CLAIM`, with the source `oidc:<iss>` | `OidcUserService::syncRoles()`, `Service/Iam/DirectoryGroupSync.php` |
| F8 | `GET /api/v1/auth/providers` lists Google, GitHub, Apple and `keycloak`. Every client builds the sign-in address as `/api/v1/auth/{id}/login`: the web (`frontend/src/composables/useSocialAuth.ts`) and the apps (`frontend/src/services/api/nativeOAuth.ts`). An id `partner/<slug>` therefore reaches `/api/v1/auth/partner/<slug>/login` on every client already released. The button's label is the provider's `name` (`frontend/src/utils/socialProviderLabel.ts`); `frontend/src/views/LoginView.vue` draws an icon only for the four known ids | as named |
| F9 | `Bearer` tokens are checked against the main provider only | `Security/OidcBearerAuthenticator.php` |
| F10 | The JWKS is cached for one hour per JWKS address, so per issuer already | `Service/Auth/JwtValidator.php` |
| F11 | Size ratchet, frozen: `KeycloakAuthController` constructor 16 parameters, `callback()` 178 lines; `AuthController` 1246 lines, constructor 16, `refresh()` 102 lines, `refreshOidcTokens()` 105 lines; `OidcTokenService` and `OidcUserService` constructors 12 each. None of them may grow | `backend/tests/Architecture/sizeRatchetBaseline.json` |
| F12 | Level grants have the sources `stripe`, `iap`, `code`, `admin`, `directory` and `bootstrap`. `ReloadPayer::of()` already counts a subscription whose source is not Stripe ("an app store, a partner") as `Other` and refuses its reload. `User::getSubscriptionSource()` knows `stripe`, `apple` and `google` | `Service/Iam/LevelGrantSource.php`, `Service/Billing/Reload/ReloadPayer.php`, `Entity/User.php:518` |
| F13 | Secrets at rest: `AesCredentialVault` (store, reveal, rotate, forget) | `Service/Credential/AesCredentialVault.php` |
| F14 | Admin → Configuration → Authentication shows who can create an account (`AccountDoorsCard.vue`, `utils/accountDoors.ts`) from the main provider's fields | `frontend/src/components/admin/AccountDoorsCard.vue` |
| F15 | The `@oidc` E2E suite runs against the Keycloak realm `synaplan` from `_docker/keycloak/setup.sh`, with the variables in `docker-compose.test.yml`, as the CI entries `oidc` and `oidc-redirect` | `frontend/tests/e2e/tests/oidc-*.spec.ts`, `.github/workflows/ci.yml` |
| F16 | Mobile policy: `useSocialAuth.ts`, `services/api/native*.ts` and the auth store are `store-required`. `LoginView.vue` is not listed | `.github/mobile-impact-policy.json` |
| F17 | Each provider's sign-in routes are listed as `PUBLIC_ACCESS`; every other `/api` route needs a signed-in user | `backend/config/packages/security.yaml` (the "Public Social Login endpoints" block and the `^/api` catch-all) |
| F18 | The internal refresh checks only the account's status (`AccountAccess::signIn()`). The app's sign-in hands over Synaplan tokens, no OIDC cookies. The firewall's account check, `AccountStatusChecker`, runs on every authenticated request | `AuthController::refresh()`, `Service/Auth/OAuthLoginResponder.php`, `Security/AccountStatusChecker.php` |

## 2. The concept

### 2.1 Providers and their keys

| | Main provider | Partner |
| - | ------------- | ------- |
| Key | `keycloak` | `partner/<slug>` |
| Sign-in routes | `/api/v1/auth/keycloak/login` and `/callback`, unchanged | `/api/v1/auth/partner/{slug}/login` and `/callback`, new (`PartnerOidcController`) |
| Redirect URI the provider registers | `{APP_URL}/api/v1/auth/keycloak/callback` | `{APP_URL}/api/v1/auth/partner/<slug>/callback` |
| Configured by | the `OIDC_*` variables, unchanged | `OIDC_PARTNER_ISSUERS` or a `BOIDC_PARTNERS` row |
| Identity rules | today's (F4, F7) | D3 |
| `Bearer` tokens | yes (F9) | no (D6) |
| Button | `keycloak` in `/api/v1/auth/providers` | `partner/<slug>`, when `listed` |

The issuer is the identity. Two providers never share an issuer: the
registry refuses the second one, because the account key is
`oidc:<issuer>` plus the subject. An install may have partners without a
main provider.

### 2.2 The registry

New in `Service/Auth/Provider/`:

- `OidcProvider`: a final readonly value object. Key, slug (null for the
  main provider), name, issuer, discovery address, client id, a reference
  to the secret (a variable name or a vault id, read only when a token call
  needs it), audience, scopes, enabled, listed, provisioning, payer, level,
  account URL, groups claim, source (`main`, `env` or `admin`) and locked.
- `OidcProviders`: the registry. `main(): ?OidcProvider`,
  `get(string $key): ?OidcProvider` (null when unknown or turned off),
  `partners(): list<OidcProvider>` (all of them, for the admin) and
  `enabledPartners()`. The main provider comes from today's variables, the
  partners from `OidcPartnerEnvironment` and `OidcPartnerRepository`; per
  slug the variable wins. The list is kept for the request and for 60
  seconds in `cache.app`; every admin write clears it.
- `OidcPartnerEnvironment`: parses `OIDC_PARTNER_ISSUERS`. It must be a
  JSON list of objects with the fields below. An entry is refused for an
  unknown field, a slug outside the pattern or a reserved one (`keycloak`,
  `google`, `github`, `apple`, `native`, `partner`), an `issuer` or
  `accountUrl` that is not `https` (`http` only while `APP_ENV` is `dev` or
  `test`), a `secretEnv` other than the slug's own variable, a slug or
  issuer that is already taken (the main provider's issuer included), or
  payer `partner` without `level` and `accountUrl`. A refused entry is skipped and logged
  once per process with its reason, never with a secret, and the admin page
  shows it as an error. The main provider and the other entries keep
  working.

The variable and the table share these fields:

| Field | Type | Default | Note |
| ----- | ---- | ------- | ---- |
| `slug` | string | — | required |
| `name` | string, at most 80 characters | — | required; the button and the plan page show it |
| `issuer` | https URL | — | required; must equal `issuer` in the discovery document |
| `clientId` | string | — | required |
| `secretEnv` | variable name | `OIDC_PARTNER_<SLUG>_CLIENT_SECRET` | entries of the variable only; optional, and any other name refuses the entry |
| `scopes` | string | `openid email profile offline_access` | `openid` is added when missing; without `offline_access` a sign-out at the partner no longer reaches the web session (D5) |
| `audience` | string | the client id | the `aud` the access token must carry |
| `enabled` | bool | `true` in the variable, `false` for a new row | |
| `listed` | bool | `false` | D7 |
| `provisioning` | bool | `true` | new accounts through this partner |
| `payer` | `account` or `partner` | `account` | D4 |
| `level` | an account level | empty | required with payer `partner`; a level the install has |
| `accountUrl` | https URL | empty | required with payer `partner` |
| `groupsClaim` | dotted claim path | empty | D9 |

The example in `docs/CONFIGURATION.md`, with obvious placeholders:

```bash
OIDC_PARTNER_ISSUERS='[{"slug":"acme","name":"ACME Cloud","issuer":"https://login.acme.example/realms/main","clientId":"synaplan","secretEnv":"OIDC_PARTNER_ACME_CLIENT_SECRET","payer":"partner","level":"EDU","accountUrl":"https://acme.example/account"}]'
OIDC_PARTNER_ACME_CLIENT_SECRET=change-me
```

### 2.3 Tokens per provider

`OidcTokenService` takes its client, discovery document, audience and
access policy from `OidcProviders` by key, in every method that already
receives `$provider`. Its four string parameters leave the constructor
(12 become 9), so its ratchet row goes.

- The discovery document is cached per key.
- `getUserFromOidcToken($token, $key)` finds a partner's account only in
  `BEXTERNALIDENTITIES` (`oidc:<issuer>` and the subject): no `oidc_sub`,
  no email, no user name. The main provider keeps its lookup (F5) for its
  own accounts; OP0 pins it.
- The main provider's fallbacks skip every account a partner manages
  (`oidc_partner` in `BUSERDETAILS`, 2.4): the legacy `oidc_sub` lookup and
  the join by email at sign-in (`OidcUserService`), and the `oidc_sub`,
  email and user-name steps of `getUserFromOidcToken()`. So a partner's
  account is reached only through its own issuer, in whatever order the
  accounts were made.
- An unknown, removed or turned-off key resolves to nothing. The session
  check then falls back to the app cookie, as it does today for an expired
  token, which the account check of 2.5 refuses for a partner's account,
  and the next refresh ends the OIDC session with `OIDC_SESSION_EXPIRED`.
- `OidcRequestToken` hands out the main provider's token only. A partner's
  token never reaches the paired cloud's MCP server.
- The access policy (`OidcAccessPolicy`: organisation, role, permission)
  stays the main provider's. Partners have none in this plan.

### 2.4 Identity rules per provider

`Service/Auth/IssuerPolicy.php` is a value object that says what a sign-in
may do: `joinByEmail`, `trustMissingEmailVerified`, `grantAdmin`,
`provisioning`, `groupsClaim` and `payer`. The main provider's policy is
today's behaviour. A partner's policy follows D3, D4 and D9.
`OidcUserService::findOrCreateFromClaims()` receives the policy as an
argument (the main provider's when none is given), so its constructor does
not grow.

A new partner account has the provider `keycloak` (an account the sign-in
manages) and the external identity `oidc:<issuer>` plus the subject. It
stores `oidc_partner: <slug>` in `BUSERDETAILS`, and never `oidc_sub`,
`oidc_email` or `oidc_username`: its subject lives in `BEXTERNALIDENTITIES`
only, so the main provider's legacy lookups (F4, F5) cannot reach it. Its
address is the token's email, counted as verified only when
`email_verified` is `true`. Without an email, or with `email_verified`
`false`, the address is `p-<slug>-<first 16 hex digits of sha256(sub)>@oidc.invalid`,
which never collides between partners. Directory groups come only from the
partner's `groupsClaim`.

### 2.5 Sign-in, refresh and logout

`Controller/PartnerOidcController.php` is new and thin: `login(slug)` and
`callback(slug)`. Both resolve the partner through
`OidcProviders::get('partner/'.$slug)`. An unknown partner and a turned-off
one get the same answer: the callback page with `error_code=partner_unavailable`.
The flow is the main provider's (F2) with the partner's client. The shared
work moves out of `KeycloakAuthController` into a new
`Service/Auth/OidcSignIn.php`, which both controllers call, so
`KeycloakAuthController::callback()` gets shorter.

- `OidcLoginState::issue()` stores the provider key with the attempt, and
  `consume()` returns it. A callback refuses an attempt issued for another
  key.
- After a partner callback the browser carries the partner's tokens in the
  OIDC cookies with `oidc_provider=partner/<slug>`, and the app cookies as
  today. The app gets its handoff as today (`OAuthLoginResponder`).
- Refresh and logout need no change in `AuthController`: they hand the
  cookie's key to `OidcTokenService` (F6), which now resolves it.
- `backend/config/packages/security.yaml` gets one rule next to the other
  providers' (F17):
  `{ path: ^/api/v1/auth/partner/[a-z0-9-]+/(login|callback)$, roles: PUBLIC_ACCESS }`.
  Without it the `^/api` catch-all refuses a signed-out person before the
  controller runs. `CookieTokenAuthenticator` already leaves both routes
  alone, as it does every credential exchange under `/api/v1/auth/`.
- Turning a partner off ends its sessions through the firewall's account
  check (F18). `Security/AccountStatusChecker.php` asks a new
  `Service/Auth/Provider/PartnerAccountGate.php`, which refuses an account
  whose `oidc_partner` names an unknown partner or one that is off, with a
  new `AccountAccess` code and its sentence. The check runs on every
  authenticated request, so the web cookies, the app's tokens and API keys
  are refused alike, and neither the internal refresh nor the app's
  handoff needs another change.
- A partner sign-in needs no human check, like the main provider: the
  partner's login vouches for the person.

### 2.6 Who pays (D4)

- `LevelGrantSource::PARTNER = 'partner'`.
- Payer `partner`: at every sign-in the account gets, or keeps, a grant of
  source `partner` at the entry's level, beside any other grant.
- The partner's payment is a marker of its own in `BPAYMENTDETAILS`,
  `partnerPayer: {slug, since}`, next to the subscription record and never
  in its place. `User::partnerPayer()` reads it, and `ReloadPayer::of()`
  answers `Other` while it is there (F12). `User::getSubscriptionSource()`
  stays as it is.
- A running Stripe or app-store subscription is left alone: its record,
  its references and its webhooks or store notifications keep working,
  and they never touch the marker. The person can still end it
  (`/api/v1/subscription/portal`, `/api/v1/subscription/cancel`, or the
  store), and the plan page says so next to "managed by".
- Nothing new can be bought: `/api/v1/checkout/start`,
  `/api/v1/subscription/checkout`, `/api/v1/subscription/topup`,
  `/api/v1/subscription/reload` and the in-app purchase
  (`Service/Iap/MobilePurchaseService.php`) answer
  `409 managed_by_partner` while the marker is there.
- Payer `account`: the marker and the `partner` grant are removed at the
  next sign-in. A subscription record is never touched by either change.
- `GET /api/v1/subscription/status` gains `managedBy` (`name`,
  `accountUrl`). The plan page (`frontend/src/views/SubscriptionView.vue`)
  then says "Your plan is managed by {name}" with the link, and shows no
  plan card and no reload.

### 2.7 The admin

Admin → Configuration → Authentication gets the card "Sign-in partners"
(`OidcPartnersCard.vue`) below the main provider's fields.

- One row per partner: name, slug, the issuer's host, on or off, the
  source ("Admin", or a lock with `OIDC_PARTNER_ISSUERS`), linked accounts,
  last sign-in and the last check.
- "Add" and "Edit" open a dialog (`OidcPartnerEditor.vue`) with the fields
  of 2.2. The secret field is write-only. The dialog shows the redirect URI
  with a copy button, and "Check connection".
- "Check connection" (`POST …/{slug}/check`) reads the discovery document,
  compares `issuer`, requires `authorization_endpoint`, `token_endpoint`,
  `jwks_uri`, the response type `code` and PKCE `S256`, and loads the JWKS.
  It sends no credential. Each failed check is one sentence.
- "Turn on", "Turn off", "Replace secret", and "Remove" while no account is
  linked (D8).
- An entry from the variable is read-only, with the lock and the variable's
  name. The API answers `409 pinned_by_environment` to a write.
- Every change writes an audit row (`oidc_partner.created`, `.updated`,
  `.enabled`, `.disabled`, `.secret_replaced`, `.removed`), never with the
  secret.
- The account doors card (F14) gets one line per partner that is on and
  creates accounts.

The admin API, admin-only under `/api/v1/admin`: `GET /oidc-partners`,
`POST /oidc-partners`, `PATCH /oidc-partners/{slug}`,
`PUT /oidc-partners/{slug}/secret`, `POST /oidc-partners/{slug}/check` and
`DELETE /oidc-partners/{slug}`. Full OpenAPI annotations, then
`make -C frontend generate-schemas`.

### 2.8 The feature module

`Module/Auth/OidcPartnersModule.php`, id `oidc_partners`. It is configured
while one partner is on. `routeNames()` lists the two partner sign-in
routes, so an install without partners answers them with
`404 feature_not_configured`. The admin routes are not listed: they
configure the module. Mobile class: backend-only.

### 2.9 What the person sees

- The partner's portal links to `/api/v1/auth/partner/<slug>/login`,
  optionally with `?language=de`. A person signed in at the partner lands
  in Synaplan without a password prompt.
- A listed partner is a button on the login page with its name and a key
  icon. `OIDC_AUTO_REDIRECT` keeps sending the login page to the main
  provider only.
- A refusal is one sentence on the callback page. An unknown partner and a
  turned-off one give the same sentence. An email already in use gives the
  generic "Authentication failed", like any other refused sign-in, so it
  never says that the email exists.

## 3. Journeys

| # | Journey | Who |
| - | ------- | --- |
| J-OP-1 | An admin adds a partner with name, issuer, client id and secret. They copy the redirect URI into the partner's client, press "Check connection" (every check passes), and turn the partner on. The card shows it on, with no account yet | Admin |
| J-OP-2 | A person of the partner opens the partner's link and is signed in to Synaplan without a password, as a new account, and can chat. The second visit opens the same account. The card shows one account and the time of the sign-in | Partner's person |
| J-OP-3 | A person whose email already has a Synaplan account signs in through a partner. They read one sentence and are not signed in; nothing says that the email exists. The existing account is unchanged | Partner's person |
| J-OP-4 | The admin turns the partner off. Its button disappears, its link answers with the refusal sentence, and a person signed in through it is signed out at their next request, in the browser and in the app. Turned on again, the person signs in to the same account | Admin, partner's person |
| J-OP-5 | An operator sets `OIDC_PARTNER_ISSUERS` and the secret variable, and restarts. The partner shows locked with the variable's name, without "Edit" and "Remove", and sign-in works | Operator |
| J-OP-6 | A person of a paying partner signs in. The plan page says "Your plan is managed by {name}" with the link, and offers no plan and no reload | Partner's person |

Exit bullets of the UI steps (`docs/UX_CONTRACT.md` §6):

1. The journeys walked in the browser (U10).
2. A partner found on the Authentication page within ten seconds (U2).
3. The refusal, the lock and "managed by" in all five locales (U3).
4. Empty (no partner), error (a failed check, a refused entry) and
   module-absent states (U5, U8, U11).
5. Dark, V2 and 320 px (U9).

## 4. Steps

One step is one branch and one pull request (root `AGENTS.md`). The order
is by risk: OP0 pins the main provider, and OP2 fixes F5 before any partner
exists. Release classes follow `.github/mobile-impact-policy.json`;
confirm each class when the step starts.

| Step | Title | Needs | Class |
| ---- | ----- | ----- | ----- |
| OP0 | Pin today's OIDC sign-in | — | no-app-impact |
| OP1 | One registry of OIDC providers | OP0 | backend-only |
| OP2 | Identity rules per issuer and an issuer-scoped session | OP1, D3, D9 | backend-only |
| OP3 | Partners from the environment, with their own sign-in | OP2, D2, D5, D6, D7 | backend-only |
| OP4 | Three partner realms in the E2E stack | OP3, D10 | no-app-impact |
| OP5 | Who pays for a partner's people | OP3, D4; with row 60's H10 also row 60's PH1 | backend-only, ota-candidate |
| OP6 | Partners in the database and the admin API | OP3, D1, D2, D8; with row 60's H10 also row 60's PH1 | backend-only, schema |
| OP7 | The "Sign-in partners" card and the partner buttons | OP6 | ota-candidate |
| OP8 | The operator guide and the chart | OP3, OP6 | no-app-impact, and `synaplan-charts` |

### OP0 Pin today's OIDC sign-in

`test(auth): pin the main OIDC provider before partners`

Goal: every later step proves the main provider is unchanged. Tests only;
`main` passes them as it is.

- `tests/Unit/Auth/MainOidcProviderTest.php` (new), or rows added to the
  existing `OidcUserServiceTest`, `OidcUserServiceExternalIdentityTest`,
  `OidcTokenServiceTest` and `CookieTokenAuthenticatorTest`:
  - a known issuer and subject open the same account;
  - a new subject with the email of a `keycloak` account joins it, also
    when `email_verified` is missing; `email_verified` `false` is refused
    with `EmailNotVerified`; the email of a Google or password account is
    refused with "Authentication failed";
  - `administrator` in `realm_access.roles` grants ADMIN (source
    `directory`); a sign-in without it removes the grant;
  - `getUserFromOidcToken()` finds the account by `oidc_sub`, then by email,
    then by user name (F5);
  - a refresh with `oidc_provider=keycloak` calls the main provider's token
    endpoint with its client;
  - the logout address carries the main provider's `client_id` and
    `id_token_hint`;
  - `/api/v1/auth/providers` answers the same four entries.
- These tests use accounts without `oidc_partner`. OP2 adds the partner
  exclusion to the main provider's fallbacks and keeps them green, so
  existing main accounts sign in as before.
- Gate: the new filters, `make -C backend phpstan`.

### OP1 One registry of OIDC providers

`refactor(auth): read the OIDC provider through one registry`

Goal: one place answers "which provider, with which client". No behaviour
changes.

- New `Service/Auth/Provider/OidcProvider.php` and `OidcProviders.php`
  (2.2), with the main provider only.
- `OidcTokenService`: `OidcProviders` replaces `$oidcClientId`,
  `$oidcClientSecret`, `$oidcDiscoveryUrl` and `$oidcBearerAudience`. Every
  method resolves its provider by key; the discovery cache becomes
  `array<string, array>`; the audience is the provider's.
- `KeycloakAuthController`, `AuthProvidersController`, `OidcUserService`
  (issuer fallback) and `DirectoryGroupSync` read the registry where they
  read those strings. Their constructors get smaller.
- `backend/config/services.yaml`: the main provider's variables are bound
  to `OidcProviders`.
- Ratchet: regenerate with `UPDATE_SIZE_RATCHET=1`; the diff may only
  remove rows or lower numbers.
- Tests: `OidcProvidersTest` (the main provider from the variables; none
  while `OIDC_DISCOVERY_URL` is empty; `keycloak` resolves; an unknown key
  is null). `OidcTokenServiceTest` gains two fake providers whose discovery
  documents and audiences stay apart. OP0 stays green.
- Gate: `make -C backend phpstan`, deptrac, the `Oidc` and `SizeRatchet`
  filters.

### OP2 Identity rules per issuer and an issuer-scoped session

`fix(auth): one identity policy per issuer and an issuer-scoped session lookup`

Goal: the rules of D3 and D9 exist and are tested through a partner that
only the tests register. F5 is closed for partners.

- New `Service/Auth/IssuerPolicy.php` (2.4), resolved through
  `OidcProviders`.
- `OidcUserService::findOrCreateFromClaims()` takes the policy. For a
  partner it skips `findByVerifiedEmail()`; an email that any account uses
  is refused with a new `OidcAccessDenialReason::EmailInUse`, whose message
  is the generic one; roles never grant ADMIN; provisioning follows the
  policy and `SIGNUP_PAUSED`; a new account gets the address and the
  `oidc_partner` marker of 2.4, and `updateUserDetails()` writes no
  `oidc_sub`, `oidc_email` or `oidc_username` for it.
- The main provider's fallbacks skip accounts with `oidc_partner`:
  `findByLegacyOidcSub()`, `findByVerifiedEmail()` (an email of such an
  account refuses the main sign-in with "Authentication failed"), and the
  `oidc_sub`, email and user-name steps of `getUserFromOidcToken()`.
- `OidcTokenService::getUserFromOidcToken()` resolves a partner's key only
  through `ExternalIdentityRepository::findOneByTriple('oidc:'.$issuer, '', $sub)`.
- `DirectoryGroupSync::sync()` takes its claim path from the policy.
- Tests (`IssuerPolicyTest`, `OidcPartnerIdentityTest`,
  `OidcPartnerSessionTest`), each with a partner registered by the test:
  - the same issuer and subject open the same account;
  - the same subject from another issuer never opens that account;
  - the email of an existing account (any provider) is refused, with the
    generic message; no account is created, and the existing one is
    unchanged;
  - `administrator` from a partner is not ADMIN;
  - `email_verified` `true` stores a verified address, a missing one an
    unverified address, `false` the placeholder;
  - provisioning off for the partner, and `SIGNUP_PAUSED`, refuse a new
    account; an existing partner account still signs in;
  - a partner's `groupsClaim` makes groups with the source
    `oidc:<partner issuer>`; the same group name from the main provider is
    another group;
  - a valid partner token whose subject equals a main account's `oidc_sub`
    and whose email equals a third account's opens only the partner's own
    account, or none (F5);
  - the other order: a partner account exists first, then the main
    provider signs in with the same subject and the same email. The main
    sign-in is refused (the email is taken) and never opens the partner's
    account, and a main token with that subject or email never resolves to
    it in the session lookup;
  - a new partner account has `oidc_partner` and no `oidc_sub`,
    `oidc_email` or `oidc_username` in `BUSERDETAILS`.
- OP0 stays green.

### OP3 Partners from the environment, with their own sign-in

`feat(auth): sign in through OIDC partners from OIDC_PARTNER_ISSUERS`

Goal: an operator lists partners in the variable, and their people sign in
through them on the web and in the apps.

- New `Service/Auth/Provider/OidcPartnerEnvironment.php` (2.2). A secret is
  read from its variable when a token call needs it, and an empty one
  refuses the call.
- New `Service/Auth/OidcSignIn.php`: the authorize address (PKCE, the
  state with the provider key, the provider's scopes, `audience` when set)
  and the callback (consume the state and compare its key, exchange the
  code with the provider's client, `resolveLoginClaims()` with the
  provider, `findOrCreateFromClaims()` with its policy, the cookies with
  its key, `OAuthLoginResponder`). `KeycloakAuthController` delegates to it
  too, which lowers its `callback()` row.
- New `Controller/PartnerOidcController.php`: `login` and `callback`,
  routes `auth_partner_login` and `auth_partner_callback`, each under 50
  lines.
- `OidcLoginState`: the provider key is stored and checked.
- `backend/config/packages/security.yaml`: the `PUBLIC_ACCESS` rule of 2.5.
- New `Service/Auth/Provider/PartnerAccountGate.php`, called by
  `Security/AccountStatusChecker.php`, and the new `AccountAccess` code
  with its sentence (2.5).
- `AuthProvidersController`: every partner that is on and listed, as
  `{id: "partner/<slug>", name, custom_label: true, icon: "key", enabled: true}`.
- `OidcRequestToken`: null for any key but `keycloak`.
- `Module/Auth/OidcPartnersModule.php` (2.8).
- `RouteIsolationLedgerTest::EXEMPT`: both routes, "The slug names a
  sign-in partner of the install, the same for everyone; the route signs a
  person in and reads no one's record."
- `docs/CONFIGURATION.md`: `OIDC_PARTNER_ISSUERS`,
  `OIDC_PARTNER_<SLUG>_CLIENT_SECRET`, the redirect URI and the identity
  rules. The pull request body says that the chart has to learn both (OP8).
- Tests:
  - `OidcPartnerEnvironmentTest`: a valid list; each rule of 2.2 refuses
    its entry and keeps the others; no secret in a log line;
  - `PartnerOidcControllerTest` (`WebTestCase` with a fake provider from
    `MockHttpClient` and a test JWKS): login redirects to the partner's
    authorization endpoint with its client id, PKCE `S256`, the state and
    the scopes; a callback creates the account and sets
    `oidc_provider=partner/<slug>`; the state of partner A on partner B's
    callback is refused; a token signed for partner A is refused on B's
    callback; a wrong `aud` is refused; an unknown and a turned-off
    partner get the same answer; `?native=1` ends in the app handoff;
  - signed out, with no cookie at all: login answers the redirect to the
    partner, and the callback completes the sign-in (the access rule of
    2.5);
  - refresh with `oidc_provider=partner/<slug>` uses the partner's token
    endpoint and client; a turned-off partner answers
    `OIDC_SESSION_EXPIRED` and clears the cookies;
  - after the partner is turned off, the next request is refused for a
    web session that has only the app cookies (no OIDC refresh cookie),
    for an app session that signed in through the handoff (`Bearer` app
    token), and for an API key of a partner account; turned on again,
    each works;
  - logout revokes at the partner and returns its end-session address;
  - `OidcRequestTokenTest`: a partner's key gives null;
  - `OidcBearerAuthenticatorTest`: a token signed by a partner is refused;
  - `AuthProvidersControllerTest`: a listed partner is there; an unlisted
    or turned-off one is not.
- Walk (J-OP-2, J-OP-3, J-OP-4 through the variable): in the dev Keycloak's
  admin console (`http://localhost:8080`, `admin` / `admin`) create a realm
  `alpha` by hand, with a confidential client `synaplan`, the redirect URI
  `http://localhost:8000/api/v1/auth/partner/alpha/callback` and an
  audience mapper. Put `OIDC_PARTNER_ISSUERS` and the secret into
  `backend/.env`, recreate the backend, walk, and write the walk into
  `STATUS.md`. OP4 scripts the realms.
- Gate: `make format`, `make -C backend phpstan`, deptrac, the filters
  `Oidc`, `Partner`, `AuthProviders`, `RouteIsolationLedger` and
  `SizeRatchet`.

### OP4 Three partner realms in the E2E stack

`test(e2e): sign in through OIDC partners`

Needs D10.

- `_docker/keycloak/setup.sh`, idempotent like the rest of the script:
  realms `alpha`, `beta` and `gamma`, each with a confidential client
  `synaplan` (secrets `test-partner-alpha-secret`,
  `test-partner-beta-secret`, `test-partner-gamma-secret`), redirect URIs
  for the dev and the test ports, and the same audience mapper as the
  `synaplan` client of realm `synaplan`. Users: `alice` in `alpha`, `bob`
  in `beta` with the realm role `administrator`, `carol` in `beta` with the
  email of the seeded account `demo@synaplan.com` (`docs/DEVELOPMENT.md`),
  `gina` in `gamma`; password `testpass123`.
- `docker-compose.test.yml`: `OIDC_PARTNER_ISSUERS` with `alpha` (listed)
  and `beta` (not listed), and `OIDC_PARTNER_ALPHA_CLIENT_SECRET`,
  `OIDC_PARTNER_BETA_CLIENT_SECRET`. `gamma` stays out of the variable for
  OP7.
- `frontend/tests/e2e/tests/oidc-partners.spec.ts` (`@oidc`):
  - J-OP-2 for `alice` through the `alpha` button; the second sign-in opens
    the same account;
  - `bob` through the direct link `/api/v1/auth/partner/beta/login`; his
    `administrator` role gives no admin navigation;
  - J-OP-3 for `carol`;
  - `testuser` still signs in through the main provider's button.
- Gate: write the spec against the CI-like stack (`make test-e2e-full`),
  then `cd frontend && npm run test:e2e:oidc -- oidc-partners.spec.ts`. CI
  runs it in the `oidc` entry.

### OP5 Who pays for a partner's people

`feat(billing): a sign-in partner can pay for its people`

Needs D4, and with row 60's H10 also row 60's PH1, which creates
`BPARTNERS`. Goal: J-OP-6.

- `LevelGrantSource::PARTNER`, in `ALL` and in the display order.
- `OidcSignIn`, after `findOrCreateFromClaims()`: with payer `partner`,
  `LevelGrantService::replace()` with the entry's level and the
  `partnerPayer` marker of 2.6; with payer `account`, both are removed.
  Neither touches the subscription record.
- `User::partnerPayer()` reads the marker; `ReloadPayer::of()` answers
  `Other` while it is there. Every place that sells or charges checks it
  on purpose: `SubscriptionController`, `CheckoutStartController`,
  `ReloadController`, `MobilePurchaseService`, `CreditLedger` and
  `PlanCatalogue`. The Stripe webhook and the store notifications keep
  updating the subscription record and never remove the marker.
  `StripeSubscriptionHold` keeps answering from the subscription record;
  selling stays refused through the marker.
- The routes of 2.6 answer `409 managed_by_partner`; the portal and the
  cancel route stay open. `GET /api/v1/subscription/status` gains
  `managedBy`; OpenAPI, then `make -C frontend generate-schemas`.
- `SubscriptionView.vue`: the "managed by" state, and for an account with
  a running Stripe or store subscription a line on how to end it; copy in
  `settings.json` or the namespace that owns the plan page today, in all
  five locales.
- Tests:
  - the grant and the marker are written, replaced at a level change, and
    removed when the payer becomes `account`;
  - each refused route answers 409; `ReloadPayer::of()` is `Other`;
    `managedBy` is in the status;
  - an account with a running Stripe subscription whose partner starts to
    pay: its subscription record and references are unchanged, the portal
    and the cancel route still answer, a new checkout is refused; a later
    Stripe renewal webhook updates the record and leaves the marker; an
    app-store renewal notification does the same;
  - the payer back to `account` removes the marker and leaves the
    subscription record as it is;
  - a Vitest for the plan page's states; J-OP-6 in
    `oidc-partners.spec.ts`, with `alpha` turned into a paying partner in
    `docker-compose.test.yml` (D10).
- Exit bullets of section 3.

### OP6 Partners in the database and the admin API

`feat(admin): manage OIDC sign-in partners without a restart`

Needs D1, D2, D8, and with row 60's H10 also row 60's PH1, which creates
`BPARTNERS`.

- Migration, raw idempotent SQL (`docs/MIGRATIONS.md`): `BOIDC_PARTNERS`
  with `BID`, `BSLUG` (unique), `BNAME`, `BISSUER` (unique), `BCLIENTID`,
  `BSECRETID` (the vault's id, nullable), `BSCOPES`, `BAUDIENCE`,
  `BENABLED`, `BLISTED`, `BPROVISIONING`, `BPAYER`, `BLEVEL`,
  `BACCOUNTURL`, `BGROUPSCLAIM`, `BCHECKEDAT`, `BCHECKOK`, `BCHECKMESSAGE`,
  `BCREATED` and `BUPDATED`. Entity `Entity/OidcPartner.php`, repository
  `Repository/OidcPartnerRepository.php`.
  If the owner takes row 60's H10, the table is `BPARTNERSIGNINS`, keyed
  by `BPARTNERID` of `BPARTNERS`, with no `BSLUG`, `BNAME`, `BPAYER`,
  `BLEVEL` or `BACCOUNTURL`: the slug and the name are the partner's, and
  OP5 adds the payer fields to `BPARTNERS`.
- `OidcProviders` reads the rows too; per slug the variable wins; every
  write clears the cache.
- New `Controller/AdminOidcPartnerController.php` (thin), with
  `Service/Auth/Provider/OidcPartnerAdmin.php` (the validation of 2.2,
  shared with the parser; the secret through the vault; the audit rows)
  and `Service/Auth/Provider/OidcPartnerCheck.php` (2.7).
- Linked accounts and the last sign-in come from `BEXTERNALIDENTITIES`
  (count and the largest `BLASTSEEN` per `oidc:<issuer>`), in one grouped
  query of the repository.
- A new issuer for a partner with linked accounts is refused with a
  sentence: their identities would no longer match.
- Tests:
  - `AdminRoutesRequireAdminTest`: a row for every route;
  - validation answers 400 with the field;
  - a write to an entry of the variable answers 409;
  - no answer contains the secret;
  - "Remove" with linked accounts answers 409;
  - the audit rows carry no secret;
  - the variable wins over a row with the same slug (the test the root
    `AGENTS.md` asks for);
  - a write clears the cache;
  - the check against a `MockHttpClient` discovery document: all good, a
    wrong issuer, no `S256`, unreachable.
- `enabled`, `listed` and `provisioning` are columns of a row, not `BCONFIG`
  switches; the pull request says why `AdminSwitchReachesMembersTest` gets
  no row.

### OP7 The "Sign-in partners" card and the partner buttons

`feat(admin): a card to manage sign-in partners`

Goal: J-OP-1, J-OP-4 and J-OP-5 in the browser.

- First the journey walk-through and the copy, in `STATUS.md`, before any
  Vue file (`docs/UX_CONTRACT.md` §6).
- `frontend/src/components/admin/OidcPartnersCard.vue` and
  `OidcPartnerEditor.vue`, each under 300 lines;
  `frontend/src/services/api/oidcPartnersApi.ts` with the generated Zod
  types through `httpClient`; `frontend/src/composables/useOidcPartners.ts`.
  The card is mounted in the Authentication section of
  `frontend/src/views/AdminConfigView.vue`.
- The lock with the variable's name for an entry of the variable; the
  write-only secret; the redirect URI with copy; the check's sentences;
  "Remove" confirmed with `useDialog()`; results with `useNotification()`.
  House classes for buttons and fields.
- `utils/accountDoors.ts` and `AccountDoorsCard.vue`: a door per partner
  that is on and creates accounts.
- `LoginView.vue`: the key icon for every id that starts with `partner/`.
  `useSocialAuth.ts` and `nativeOAuth.ts` stay unchanged (F8, F16).
- Copy in `admin.json` (`oidcPartners.*`) and `auth.json`
  (`partnerSignInFailed`), in all five locales.
- Tests: Vitest for the card (a list, empty, an error, a locked row, a
  secret never filled in), the editor (the messages of 2.2; payer
  `partner` needs level and account URL), `accountDoors.ts`, and the icon
  for a partner id. In `oidc-partners.spec.ts`: an admin adds `gamma` with
  its test secret, checks it, turns it on, and `gina` signs in (J-OP-1);
  turning `gamma` off refuses `gina` (J-OP-4); `alpha` shows locked
  (J-OP-5).
- Exit bullets of section 3.

### OP8 The operator guide and the chart

`docs(auth): sign-in partners for operators`

- `docs/OIDC_PARTNERS.md`: what a partner is; what to ask the partner for
  (the issuer, a client id and secret, the redirect URI to register, the
  audience mapper, the scopes, a test account, the claim with groups);
  recipes for Keycloak and Entra ID; the identity rules; the check's
  sentences and the log lines; turning off and removing.
- `docs/CONFIGURATION.md` complete.
- `synaplan-charts`, its own pull request: `oidc.partners` (a list) becomes
  `OIDC_PARTNER_ISSUERS`, each secret comes from `existingSecret` as
  `OIDC_PARTNER_<SLUG>_CLIENT_SECRET`, with a helm-unittest and
  `make docs`.

## 5. Rules for every step

- Read "Words", sections 1 and 2, and your step. Do that step only,
  following the root `AGENTS.md`.
- The frozen classes of F11 never grow. New behaviour goes into new
  classes. A constructor or method that gets smaller lowers its ratchet
  row, and a row that is no longer over the limit is deleted
  (`UPDATE_SIZE_RATCHET=1`, then read the diff).
- OP0 pins the main provider. Only OP2 may change one of its tests, and
  only for the session lookup of a partner.
- No secret in code, tests, fixtures, logs, docs or pull request text. Test
  secrets are obvious fakes (`test-partner-alpha-secret`). A log line names
  the slug and the reason, never a token, a code or a secret.
- Every new route: OpenAPI annotations, and a row in the route ledger
  (exempt with a reason, or probed). Admin routes get a row in
  `AdminRoutesRequireAdminTest`.
- Every new text in all five locales. Grep the Vitest files and the E2E
  specs for every text, test id and route the step changes.
- `OIDC_PARTNER_ISSUERS` wins over the table, a test proves it, and
  `docs/CONFIGURATION.md` names it. The pull request body says what the
  chart has to learn.
- The step's row in `STATUS.md` is updated in the same pull request: its
  state, the pull request and the walk.

## 6. Tests that guard the risks

| # | What it proves | Step |
| - | -------------- | ---- |
| T1 | The same issuer and subject open the same account; the same subject from another issuer never opens it | OP2 |
| T2 | The email of an existing account, through a partner, is refused with the generic message, and no account is created | OP2 |
| T3 | A partner's role never makes an ADMIN | OP2 |
| T4 | A partner's session resolves only through its own issuer's identities (F5) | OP2 |
| T5 | A state issued for one provider is refused on another's callback; a token of one partner is refused on another's | OP3 |
| T6 | A turned-off or removed partner has no button and refuses sign-in, and every session of its accounts (web cookies, the app's tokens, API keys) is refused at its next request | OP3 |
| T7 | A partner's token never reaches the paired cloud (`OidcRequestToken`) and is refused as `Bearer` | OP3 |
| T8 | A broken entry of `OIDC_PARTNER_ISSUERS` never breaks the main sign-in or the other partners; the variable wins over the table | OP3, OP6 |
| T9 | No secret in an API answer, a log line or an audit row | OP3, OP6 |
| T10 | A partner-paid account cannot buy, reload or purchase in the app; a running Stripe or store subscription keeps its record, can still be ended, and its later notifications never remove the partner marker | OP5 |
| T11 | The main provider is unchanged for its own accounts (OP0) | every step |
| T12 | The main provider never reaches an account a partner manages (legacy `oidc_sub`, join by email, the session's lookups), whichever account was made first | OP2 |
| T13 | A signed-out browser reaches the partner's login and callback | OP3 |
| E1 | `oidc-partners.spec.ts`: J-OP-1 to J-OP-6 against `alpha`, `beta` and `gamma` | OP4, OP5, OP7 |

## 7. Gates

- Every step: `make format`; `make -C backend phpstan`; deptrac; the
  touched PHPUnit filters. Frontend steps: `make -C frontend lint`,
  `vue-tsc`, the touched Vitest files. Changed OpenAPI:
  `make -C frontend generate-schemas`. `All Checks Passed` green, and the
  Copilot review answered.
- From OP4 on, the `oidc` CI entry runs `oidc-partners.spec.ts`.
- OP6 changes the schema: raw idempotent SQL, asked first (D1).
- OP4 changes Docker and CI configuration: asked first (D10).

## 8. Risks

| Risk | Answer |
| ---- | ------ |
| A partner's subject or email opens another account | The issuer-scoped lookup and no join by email (OP2; T1, T2, T4) |
| The main provider's fallbacks open a partner's account | Partner accounts carry `oidc_partner` and no `oidc_sub`; the main fallbacks skip them (OP2; T12) |
| A partner is turned off, but its people stay signed in | The firewall's account check refuses every session of its accounts, in the browser, the app and through API keys (OP3; T6) |
| A partner starts paying for a person who has a running subscription | The marker sits beside the subscription record and never replaces it; the person can still end the subscription, and nothing new is sold (OP5; T10) |
| A partner makes its people admins | A partner's roles never grant ADMIN (T3) |
| A partner's login is down | Only its sign-in fails. Discovery and keys are per provider; the main provider and the other partners keep working |
| A secret leaks | The vault or the slug's own variable; a write-only API; an entry cannot name another variable (T9) |
| A crafted `oidc_provider` cookie | The key must name a known provider that is on, and the token must validate against that provider |
| Released apps | They build the sign-in address from the id (F8). A controller test covers the handoff (`?native=1`); a walk on a device is written into `STATUS.md` when a device is at hand |
| Many partners crowd the login page | `listed` is off by default (D7) |
| A partner rotates its keys | The JWKS is cached for one hour (F10). Fetching it again on an unknown `kid` is a later improvement |

## 9. Not in scope

- SAML partners. Row 35 (enterprise identity) plans SAML; a registry key
  such as `saml/<slug>` would fit beside `partner/<slug>`.
- `Bearer` tokens and token exchange from partners (D6).
- Finding the partner from an email domain on the login page.
- Groups for each customer company of a partner, and budgets for such
  groups. When they exist, an entry gains the claims they need.
- Settlement and statements between an operator and its partners.
- A partner's branding beyond its name.

## 10. How a coding session starts

Paste this into a new session in the repository, with N set:

> Read `_devextras/planning/20261217-oidc-login-partners/00_master_plan.md`:
> "Words", sections 1, 2 and 5, and step OPN. Do step OPN only, following
> the root `AGENTS.md`. Stop when the pull request is ready: Copilot has
> reviewed the current head and **All Checks Passed** is green. Update the
> step's row in `STATUS.md` in the same pull request.

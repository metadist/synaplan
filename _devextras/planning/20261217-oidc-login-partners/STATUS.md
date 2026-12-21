# OIDC login partners — status

Plan: [`00_master_plan.md`](./00_master_plan.md).

Decided on 2026-12-18: D2, D3, D5, D6, D7, D9 and D10, as the plan proposes.
The owner asked for a first partner sign-in by Sunday, 2026-12-20, tested
with the local Keycloak (realm `synaplan` as the main provider) and a second
realm in the same Keycloak as the partner. D4 decided on 2026-12-21 (see
OP5 below). Open: D1, D8 (steps OP6 and OP7).

| Step | Class | State |
| ---- | ----- | ----- |
| OP0 | backend-only (tests only) | merged 2026-12-18 ([#3927](https://github.com/metadist/synaplan/pull/3927)) |
| OP1 | backend-only | merged 2026-12-18 ([#3928](https://github.com/metadist/synaplan/pull/3928)) |
| OP2 | backend-only | merged 2026-12-18 ([#3932](https://github.com/metadist/synaplan/pull/3932)) |
| OP3 | store-required (`OAuthCallback.vue`, `useSocialAuth.ts`), ota-candidate | merged 2026-12-19 ([#3934](https://github.com/metadist/synaplan/pull/3934)) |
| OP4 | no-app-impact | merged 2026-12-19 ([#3935](https://github.com/metadist/synaplan/pull/3935)); carries one OP3 review fix that came after the merge (a refresh answer without an access token) |
| OP5 | store-required (account menu, settings), ota-candidate | in review, branch `feat/partner-paid-plan` (2026-12-21) |
| OP6 | backend-only, schema | not started — needs OP3, D1, D2, D8 (schema: ask first); with row 60's H10 also row 60's PH1 (`BPARTNERS`) |
| OP7 | ota-candidate | not started — needs OP6 |
| OP8 | no-app-impact, `synaplan-charts` | not started — after OP3 and OP6 |

Journeys J-OP-1 to J-OP-6 are not walked. A walk is a dated entry here.

2026-12-17: plan written from a read of `main` at `4db0ce002`. The read
covered the sign-in (`KeycloakAuthController`, `OidcLoginState`,
`OidcTokenService`, `OidcUserService`, `OidcAccessPolicy`,
`OidcClaimResolver`, `DirectoryGroupSync`), the session
(`CookieTokenAuthenticator`, `AuthController` refresh and logout,
`OidcRequestToken`, `OidcRenewedTokenCookies`, `OidcBearerAuthenticator`),
the providers list and the clients that build the sign-in address from it
(`AuthProvidersController`, `useSocialAuth.ts`, `nativeOAuth.ts`,
`socialProviderLabel.ts`, `LoginView.vue`), billing's payer
(`ReloadPayer`, `LevelGrantSource`, `User::getSubscriptionSource()`), the
size ratchet, the route ledger, the mobile-impact policy and the `@oidc`
E2E setup. Finding F5, the session lookup without the issuer, is why OP2
comes before the first partner.

2026-12-18: OP0. `tests/Unit/Auth/MainOidcProviderTest.php` pins the main
provider: the session lookup by `oidc_sub`, then email, then user name
(F5); refresh, revocation and logout with the main client; the four
entries of `/api/v1/auth/providers`; a full `keycloak` callback (code
exchange with the main client, the four `oidc_*` cookies with
`oidc_provider=keycloak`); and the shape of a new main account. The tests
build the services through `tests/Support/MainOidcFixture.php`, so OP1
changes that trait and no assertion. They pass on `main` at `19bf938f1`.

2026-12-18: OP1. `Service/Auth/Provider/` holds the registry:
`OidcProvider` (key, name, what a sign-in may do), `OidcClient` (discovery
address, issuer, client, secret, audience, scopes; the secret is masked in
debug output), `OidcProviders` (the main provider from the `OIDC_*`
variables, partners from tagged `OidcPartnerSource` services, issuers
unique) and `OidcDiscovery` (one document per provider key; a fixed issuer
must match). `OidcTokenService`, `KeycloakAuthController`,
`AuthProvidersController`, `OidcUserService` and `DirectoryGroupSync` read
the registry instead of the `OIDC_*` strings. The main provider exists
whenever `OIDC_DISCOVERY_URL` is set, also without a client id, so an
install that only accepts its paired cloud's `Bearer` tokens keeps working.
No partner source is wired yet. The OP0 pins pass unchanged.

2026-12-18: OP2. One identity policy per issuer. A partner's account is
marked (`oidc_partner` in its details, origin `partner` with the slug) and
keeps no `oidc_sub`, `oidc_email` or `oidc_username`.
`Service/Auth/OidcSessionAccounts` finds the account of a session token:
for a partner only through `BEXTERNALIDENTITIES` (`oidc:<issuer>` plus the
subject) and only if the account is that partner's; for the main provider
the old order (`oidc_sub`, email, user name), skipping partner accounts.
`OidcUserService` refuses a main sign-in onto a partner account and its
subject lookup skips them. `Service/Auth/OidcPartnerAccounts` is the
partner's sign-in door (D3): issuer and subject only, an email that any
account has refuses with the generic answer, roles are not read, an
address is verified only with `email_verified` true and is a placeholder
under `oidc.invalid` without a usable email, a new account needs the
partner's provisioning and no `SIGNUP_PAUSED`, groups come only from the
partner's `groupsClaim` (`DirectoryGroupSync::syncPartner`). The main
provider's access policy stays the main provider's. OP1 also learned that
a partner's issuer must match its document exactly and may not be the
issuer the main provider's document names. Nothing calls the partner door
yet; OP3 wires it. From the review: the identity and group keys of the
database ignore case, so issuers are compared without case (two providers
may not differ only in case), and a stored subject that differs from the
token's in any byte is another person's (the sign-in is refused, the
session finds nothing). A new partner account and its identity link are
written in one transaction; of two first sign-ins of the same person the
second joins the first's account. An email longer than `BMAIL` takes the
placeholder. A byte-exact collation for `BEXTERNALIDENTITIES` and
`BGROUPS` would be a schema change; it is not part of this step. A
partner that hands out opaque access tokens is refused at sign-in (its
session is found again by its JWT at every refresh), and so is an issuer or
subject longer than an identity can hold.

2026-12-18: OP3. Partners come from `OIDC_PARTNER_ISSUERS`, a JSON list
(`Service/Auth/Provider/OidcPartnerEnvironment`), and each partner's secret
from its own variable `OIDC_PARTNER_<SLUG>_CLIENT_SECRET`. An entry with an
unknown field, a reserved or malformed slug, an issuer that is not `https`
(`http` only in `dev` and `test`), a secret variable that is not its own or
is empty, or a value of the wrong type is refused alone and logged with
its index, slug and reason; an unreadable list adds no partner. The sign-in
runs at `/api/v1/auth/partner/{slug}/login` and `/callback`
(`PartnerOidcController`) through the same three services as the main
provider: `OidcAuthorizeRedirect` (PKCE S256, state bound to the provider
key), `OidcSignIn` (state, code exchange, claims, account) and
`OidcBrowserSession` (cookies with `oidc_provider=partner/<slug>`).
`KeycloakAuthController` uses them for `keycloak` and keeps its addresses,
answers and cookies; the OP0 pins pass unchanged. A state issued for one
provider is spent and refused at another provider's callback. A partner's
access token is not a `Bearer` token and is not read from the cookie as
one (`OidcRequestToken`, `OidcTokenService::validateBearerToken`); its
session lives on the app cookies. `PartnerAccountGate` refuses a sign-in,
a request, a token mint (the native exchange included), a refresh (and
spends its token, on the app path and on the partner's OIDC path) and an
impersonation of a partner account whose partner is gone or turned off
(`ACCOUNT_PARTNER_UNAVAILABLE`). A partner's callback refuses an answer
whose `iss` names another issuer, or that lacks the `iss` the partner's
document promises (RFC 9207, a mix-up), before the code is exchanged. `/api/v1/auth/providers` lists enabled
partners with `listed` set, after the main entries. The login page shows
them below the password form (`PartnerSignInButtons.vue`), so each listed
partner adds to the end of the page; above the form, one more button had
pushed the submit off a 665 px phone screen in the layout guard. The
register page shows none. `OIDC_AUTO_REDIRECT` keeps redirecting to the
main provider while partners are listed (the `oidc-redirect` CI entry
pins it); the page after an expired session shows the partners' buttons
beside the main one. From the review: a first sign-in holds a named lock per
issuer and subject, so a second one with the same claims joins the first
one's account instead of meeting its email; a new sign-in clears an ID
token the provider before left, so no other issuer's token reaches a
partner's logout; an impersonation refresh asks the token gate and ends
cleanly when the target's or the administrator's partner went off; a
partner's groups match in id and issuer byte for byte, and an emptied
`groupsClaim` takes them back. The guide
now says that `offline_access` (the default) keeps a Keycloak session
alive after a sign-out at the partner. Not in this step: the
`OidcPartnersModule` feature module and the admin view wait for OP6 and
OP7, and the payer fields (`payer`, `level`, `accountUrl`) wait for D4, so
an entry that sets them is refused as an unknown field. The callback page
names the partner's refusal, so OP3 is `store-required`
(`OAuthCallback.vue` and `useSocialAuth.ts` are authentication transport); a released app shows its
generic error for `oidc_partner_unavailable` until then.

2026-12-18: OP4. `_docker/keycloak/setup.sh` adds the partner realms
`alpha`, `beta` and `gamma` (client `synaplan`, PKCE S256, an audience
mapper; users `alice`, `bob` with the realm role `administrator`, `carol`
with the email of the seeded demo account, `gina`). Each create checks
first, and a run against a Keycloak that already has the realm `synaplan`
adds the partners and stops there with exit 0 instead of failing. The
partner realms' issuers are on Keycloak's HTTP port
(`KC_PARTNER_FRONTEND_URL`): the backend does not trust the self-signed
certificate of the HTTPS hostname, and a partner's issuer must be the
address the backend reads. `docker-compose.test.yml` configures alpha
(listed) and beta (unlisted) for every test stack; gamma stays out.
`frontend/tests/e2e/tests/oidc-partners.spec.ts` (`@ci @oidc`, the OIDC
job) walks J-OP-2 (alice through the Alpha button, the same account on the
second visit), J-OP-3 (bob, an administrator at the partner, gets no admin
navigation), J-OP-4 (carol, whose email has an account, reads one sentence
and nothing changes), an unknown partner, and the main Keycloak button.
All five passed twice against the dev stack on 2026-12-18.

2026-12-18: review before the staging install. The first partner goes on
`web.synaplan.com`, which sets no `OIDC_DISCOVERY_URL`: partners without a
main provider. `PartnerOidcFlowTest` now signs a partner in on such an
install and checks that only the partner is asked. The E2E stack always has
the main Keycloak, so the browser walk of that case is the staging install.
From the review, in OP3: a partner that gives no answer (an unreadable
discovery document, a failed request, a 5xx, 408 or 429) no longer ends its
sessions. `OidcTokenService::refreshAtProvider()` tells a refusal from an
outage, and the refresh route answers 503 `OIDC_PROVIDER_UNAVAILABLE`
without clearing a cookie or spending the app refresh token; the clients
already read a 503 there as "try again". The main provider keeps its
answer. Kept as it is: with a main provider set, a partner is checked
against the main issuer, so its sign-ins fail and its refreshes wait while
the main document cannot be read. Open for the owner: the app's session,
and a web session without the partner's refresh token, run on Synaplan's
own refresh token, which each refresh renews for 30 days, as for the main
provider; a person the partner removed keeps that session for as long as
it is used, unless the account is suspended here. The guide now names the post-logout redirect
URI a partner must register (`{FRONTEND_URL}/logged-out`), the Helm `env`
values that carry both variables, and the outbound guard's allow list.
For the staging entry: only the eleven fields of the guide. `payer`,
`level`, `accountUrl` (OP5) and the tenant fields refuse the entry.

2026-12-18: second review of OP3 and OP4 (12 threads). Fixed in
OP3: a token from the `Authorization` header no longer takes the OIDC cookie
branch beside an empty `oidc_access_token` cookie, so a partner's token
cannot sign in as `Bearer` (a kernel test sends that request). Every partner
request gets `OidcDiscovery::requestOptions()`: no redirects, the key
download included, and an address on another host pinned to the public
address checked before the request. A partner's document must name the
authorization, token and key addresses. A key outage after a partner
refresh answers 503 and keeps the returned tokens. A failed partner sign-in
sends `error_code=oidc_auth_failed`. Issuers are compared without accents as
well as case, the main provider's group sync and sign-in never reach a
partner's group or identity across accents, and a later `email_verified`
true confirms a partner account's stored address. The main provider's
answers are pinned unchanged.

2026-12-21: OP5 (who pays for a partner's people). The owner asked for it
for the first partner that provisions by contract, so D4 is decided as the
plan proposes, with these differences:

- No marker beside the payment details. The partner's entry is the only
  source: `payer` `partner` on an enabled partner makes its accounts
  partner-paid, and taking it away ends that at once for the app and at the
  next sign-in for the level grant.
- `accountUrl` is optional. Two more fields, `levelClaim` and
  `accountUrlClaim`, let the partner send the level and the account page per
  person in the access token; the first sign-in is the provisioning call.
- The top-up stays open for a partner-paid account (owner: "The payment
  link for more tokens should be visible"). T10 of the plan changes with
  it: the account cannot buy a plan (checkout and store verification answer
  409 `MANAGED_BY_PARTNER`), but it can buy more usage.
- The payer fields stay in `OIDC_PARTNER_ISSUERS`. Nothing was added to
  `BPARTNERS`, so there is no schema change.

An account that already holds a paid plan and later signs in through a
paying partner keeps that plan beside the partner's grant (the highest level
counts). The runtime config says so (`managedBy.ownPlan`), and the app keeps
the subscription page and the billing address for it, so the person can end
it. The pages a payment returns to stay open for a partner-paid account,
because the top-up returns there.

Not in this step: the phone app loads the runtime config without the
account's token, so it does not learn `managedBy` (as it does not learn
`partnerRole`); there the app still offers a plan and the server refuses the
purchase with 409. The pay-first sign-up can still attach a paid plan to
a partner's address; the profile page still names the sign-in method as
"Keycloak/OIDC" beside the new partner note.

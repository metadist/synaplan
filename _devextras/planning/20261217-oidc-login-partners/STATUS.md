# OIDC login partners — status

Plan: [`00_master_plan.md`](./00_master_plan.md).

Decided on 2026-12-18: D2, D3, D5, D6, D7, D9 and D10, as the plan proposes.
The owner asked for a first partner sign-in by Sunday, 2026-12-20, tested
with the local Keycloak (realm `synaplan` as the main provider) and a second
realm in the same Keycloak as the partner. Open: D1, D4, D8 (steps OP5 to
OP7).

| Step | Class | State |
| ---- | ----- | ----- |
| OP0 | backend-only (tests only) | merged 2026-12-18 ([#3927](https://github.com/metadist/synaplan/pull/3927)) |
| OP1 | backend-only | merged 2026-12-18 ([#3928](https://github.com/metadist/synaplan/pull/3928)) |
| OP2 | backend-only | in review ([#3932](https://github.com/metadist/synaplan/pull/3932)) |
| OP3 | backend-only | not started — needs OP2, D2, D5, D6, D7 |
| OP4 | no-app-impact | not started — needs OP3, D10 (Docker and CI configuration: ask first) |
| OP5 | backend-only, ota-candidate | not started — needs OP3, D4 |
| OP6 | backend-only, schema | not started — needs OP3, D1, D2, D8 (schema: ask first) |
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
`BGROUPS` would be a schema change; it is not part of this step.

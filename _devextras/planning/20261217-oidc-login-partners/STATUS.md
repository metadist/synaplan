# OIDC login partners — status

Plan: [`00_master_plan.md`](./00_master_plan.md).

D1–D10 are open. Nothing is built.

| Step | Class | State |
| ---- | ----- | ----- |
| OP0 | no-app-impact | not started |
| OP1 | backend-only | not started — after OP0 |
| OP2 | backend-only | not started — needs OP1, D3, D9 |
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

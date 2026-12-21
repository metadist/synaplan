> **[Main README](../README.md)** · **[Documentation Index](README.md)** · **Track 2: Administration, Security & Billing**
> **See also:** [Configuration — SSO-only instances](CONFIGURATION.md#sso-only-instances-no-local-accounts) · [Who can create an account, and who can sign in](IDENTITY.md) · [Users, sharing and directory](CONFIGURATION.md#users-sharing-and-directory-iam)

# Sign-in partners (more OIDC providers)

> **In this guide:** How an install signs people in through more OpenID Connect providers next to its own: the two variables, the fields of an entry, the addresses to give a partner, the identity rules that no setting changes, what turning a partner off does, how to set up the client at the partner, and what the log says when something is wrong.

An install has one main OIDC provider, set with the `OIDC_*` variables
([SSO-only instances](CONFIGURATION.md#sso-only-instances-no-local-accounts)).
A **sign-in partner** is one more issuer, with its own client and its own
rules. It is usually another organization that keeps its people's accounts
in its own identity provider: a school authority, a hosting company, a
customer with its own Keycloak. Its people use this install without a second
password, and their accounts stay apart from yours.

Use a partner when the people already have an account at another
organization's provider and that provider is not yours. Your own staff and
your own directory belong to the main provider.

An install without `OIDC_PARTNER_ISSUERS` behaves exactly as before. An
install without a main provider (password and social sign-in only, no
`OIDC_DISCOVERY_URL`) takes partners as well: a partner needs nothing from
the main provider.

---

## Quick start

1. Ask the partner for a client ([Client at the partner](#client-at-the-partner)).
   Give them the redirect URI `{APP_URL}/api/v1/auth/partner/<slug>/callback`
   and the post-logout redirect URI `{FRONTEND_URL}/logged-out`.
2. Put the entry and the secret into the environment of the backend:

   ```dotenv
   OIDC_PARTNER_ISSUERS='[{"slug":"acme","name":"ACME Cloud","issuer":"https://login.acme.example/realms/main","clientId":"synaplan","listed":true}]'
   OIDC_PARTNER_ACME_CLIENT_SECRET=change-me
   ```

3. Restart the backend and the worker. Each process reads the list once, the
   first time it needs it.
4. Open `{APP_URL}/api/v1/auth/partner/acme/login` in a private window, sign
   in at the partner with a test account, and check that you land in
   Synaplan.
5. If the link answers `oidc_partner_unavailable`, the backend log says why:
   `OIDC partner entry refused` or `OIDC partner skipped`, with the reason.

## The two variables

| Variable                            | Meaning                                                                                                                                                                                                                                     |
| ----------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `OIDC_PARTNER_ISSUERS`              | A JSON list of objects, one per partner. Empty or unset: no partners.                                                                                                                                                                       |
| `OIDC_PARTNER_<SLUG>_CLIENT_SECRET` | The client secret of one partner. The slug in capitals, `-` becomes `_`: the slug `north-school` reads `OIDC_PARTNER_NORTH_SCHOOL_CLIENT_SECRET`. No other variable can hold a partner's secret. An entry whose secret is empty is refused. |

The secret never goes into the JSON. Keep it in your secret store.

## Fields of an entry

| Field          | Required | Default                               | Meaning                                                                                                                                                                                                                                                                      |
| -------------- | -------- | ------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `slug`         | yes      | —                                     | The partner's stable name: 1 to 32 lowercase letters, digits or hyphens, starting and ending with a letter or digit. Reserved: `keycloak`, `google`, `github`, `apple`, `native`, `partner`. It is part of the addresses, the session cookie and the secret's variable name. |
| `name`         | yes      | —                                     | At most 80 characters. The text of the button on the login page.                                                                                                                                                                                                             |
| `issuer`       | yes      | —                                     | The partner's issuer: `https`, without query, fragment or user part (`http` only while `APP_ENV` is `dev` or `test`). It must equal the `issuer` in the partner's discovery document character for character, trailing slash included.                                       |
| `clientId`     | yes      | —                                     | The client the partner registered for this install.                                                                                                                                                                                                                          |
| `secretEnv`    | no       | the slug's own variable               | If given, it must be exactly `OIDC_PARTNER_<SLUG>_CLIENT_SECRET` for this slug. Any other name refuses the entry.                                                                                                                                                            |
| `scopes`       | no       | `openid email profile offline_access` | Scope names separated by single spaces. `openid` is added when missing. Whether a sign-out at the partner ends the web session depends on `offline_access`; see "Sessions".                                                                                                  |
| `audience`     | no       | the client id                         | The `aud` the access token must carry. When it differs from the client id, it is also sent as the `audience` parameter of the authorization request.                                                                                                                         |
| `enabled`      | no       | `true`                                | `false` turns the partner off ([Turning a partner off](#turning-a-partner-off)).                                                                                                                                                                                             |
| `listed`       | no       | `false`                               | `true` shows a button with the partner's name on the login page, below the password form.                                                                                                                                                                                    |
| `provisioning` | no       | `true`                                | `false`: only people who already have an account through this partner sign in. No account is created.                                                                                                                                                                        |
| `groupsClaim`  | no       | empty (no groups)                     | Where the token carries the person's groups, as a dotted claim path such as `groups` or `realm_access.roles`. Several paths are separated by commas. `{client_id}` stands for the partner's client id.                                                                       |

| `managerRole`  | no       | empty (no managers by role)           | A role at the partner whose holders manage the partner here: they see the partner's own customers ([Sales partners](PARTNERS.md#managers)). At most 64 letters, digits and `. _ : / @ -`, compared exactly. It never makes an administrator.                             |
| `managerClaim` | no       | Keycloak's places                     | Where the access token carries the person's roles, as `groupsClaim` is written. Default: `realm_access.roles`, `resource_access.{client_id}.roles` and `roles`. Needs a `managerRole`.                                                                                       |
| `payer` | no | `account` | Who pays for the partner's people. `account`: each person pays like anyone else. `partner`: the partner pays, sets the level and the app stops selling a plan to these accounts ([Who pays](#who-pays-for-a-partners-people)). |
| `level` | with `payer` `partner` | — | The level every person of the partner gets: `EDU`, `CORE` or `PRO`. |
| `accountUrl` | no | empty (no link) | The partner's own account page, shown as "Back to <name>" in the account menu. `https`, with a host, without a user part, at most 512 characters (`http` only while `APP_ENV` is `dev` or `test`). Needs `payer` `partner`. |
| `levelClaim` | no | empty (the entry's `level` for everyone) | A top-level claim of the access token that names one person's level (`EDU`, `CORE` or `PRO`, any casing). A missing or unknown value falls back to `level`. Needs `payer` `partner`. |
| `accountUrlClaim` | no | empty (the entry's `accountUrl` for everyone) | A top-level claim of the access token that carries one person's own account page, under the rules of `accountUrl`. A missing or unusable value falls back to `accountUrl`. Needs `payer` `partner`. |

Any other field refuses the entry. So does a payer field that does not fit:
a `payer` other than `account` or `partner`, `payer` `partner` without a
`level`, or `level`, `accountUrl`, `levelClaim` or `accountUrlClaim` without
`payer` `partner`.

Synaplan reads the partner's endpoints from
`<issuer without trailing slash>/.well-known/openid-configuration`. Write the
issuer itself, not that address: a token carries the issuer, so an `issuer`
that ends in `/.well-known/openid-configuration` is refused (`issuer must be
the issuer itself`). The main provider's `OIDC_DISCOVERY_URL` takes either
form.

Two partners, one of them unlisted, creating no accounts, and reading groups:

```dotenv
OIDC_PARTNER_ISSUERS='[{"slug":"acme","name":"ACME Cloud","issuer":"https://login.acme.example/realms/main","clientId":"synaplan","listed":true},{"slug":"north-school","name":"North School","issuer":"https://id.north-school.example/","clientId":"synaplan-ai","provisioning":false,"groupsClaim":"groups"}]'
OIDC_PARTNER_ACME_CLIENT_SECRET=change-me
OIDC_PARTNER_NORTH_SCHOOL_CLIENT_SECRET=change-me
```

### When an entry is refused

- A refused entry is skipped. The main provider and the other partners keep
  working.
- Each refusal is logged once per process as `OIDC partner entry refused`,
  with the entry's index (counted from 0), its slug and the reason. The line
  never holds a secret.
- A value that is not JSON, or not a list, reads no partner and logs one
  error.
- When two entries name the same slug, the first usable one counts and the
  later one is refused.
- A partner whose issuer is the main provider's or another partner's is
  skipped (`OIDC partner skipped: its issuer belongs to another provider`).
  Issuers are compared without case and without accents (`é` as `e`, `ß`
  as `ss`), because the database keys that hold them ignore both.
  The account is the issuer plus the subject, so two providers never share
  an issuer. When the main provider's discovery document names the
  partner's issuer, the partner is refused at its first sign-in
  (`OIDC partner refused: the main provider already has its issuer`).

## Addresses

| What                                                | Address                                         |
| --------------------------------------------------- | ----------------------------------------------- |
| Login link                                          | `{APP_URL}/api/v1/auth/partner/<slug>/login`    |
| Redirect URI to register at the partner             | `{APP_URL}/api/v1/auth/partner/<slug>/callback` |
| Post-logout redirect URI to register at the partner | `{FRONTEND_URL}/logged-out`                     |

- `APP_URL` is the backend's public address, `FRONTEND_URL` the web app's.
- A sign-out in Synaplan sends the browser to the partner's end-session
  address and back to the post-logout redirect URI. A partner that does not
  know that URI shows its own error page after the sign-out; the Synaplan
  session is ended either way.
- The partner links its people to the login link from its own portal. Add
  `?language=de` to set the interface language of a new account. The native
  app adds `?native=1` itself.
- A person already signed in at the partner lands in Synaplan without a
  password prompt.
- A listed partner is also a button on the login page, below the password form, so a
  long list never pushes the form off a small screen. The register page shows none.
  `GET /api/v1/auth/providers` names it with the id `partner/<slug>`, and
  every client builds the login link from that id.
- `OIDC_AUTO_REDIRECT` stays with the main provider. It never sends the
  login page to a partner, and it keeps redirecting to the main provider
  while partners are listed. A partner's people then use the partner's
  link; the listed buttons show only on the page a person sees after an
  expired session, beside the main provider's button.
- An unknown slug and a partner that is turned off get the same answer: the
  callback page with `error_code=oidc_partner_unavailable`.

## Identity rules

These rules are fixed. No variable changes them.

- **The issuer and the subject are the account.** The partner's issuer plus
  the token's `sub` names the account. It is stored as an external identity
  with the source `oidc:<issuer>`. Nothing else finds an account: no match
  by email, none by user name. A subject that differs from a linked one only
  in case is another person and is refused, and so is a subject longer than
  191 characters. A main-provider sign-in whose issuer and subject the
  database key matches to a partner's account is refused too, and the
  partner's link stays where it is.
- **A taken email refuses the sign-in.** When the token's email already
  belongs to any account (local, social, the main provider's, another
  partner's), the sign-in is refused. Nothing is created and the existing
  account is not touched. The person sees the same generic sentence as for
  any other refusal (`error_code=oidc_not_authorized`), so the answer never
  says that the address exists.
- **No administrators.** A partner cannot make an administrator of this
  install. The one role that is read is the `managerRole` of the partner's
  own entry, when the entry names one: its holders see that partner's
  customers ([Sales partners](PARTNERS.md#managers)) and nothing else.
  `OIDC_ADMIN_ROLES` is the main provider's only.
- **Verified only when the partner says so.** The address counts as
  verified only when `email_verified` is `true`. Without a usable email, or
  with `email_verified` `false`, the account gets the placeholder
  `p-<slug>-<16 hex digits>@oidc.invalid`. An address stored unverified
  (the partner sent no `email_verified`) becomes verified at a later sign-in
  that sends the same address with `email_verified` `true`. Nothing takes a
  verification back.
- **New accounts.** A new account needs `provisioning` and a sign-up that is
  not paused (`SIGNUP_PAUSED`). An existing account signs in either way.
  `REGISTRATION_ENABLED` does not apply, as for the main provider.
- **Groups.** Only from `groupsClaim`, and only while directory sync is on
  (`IAM.DIRECTORY_SYNC_ENABLED`). The groups are kept under the partner's
  issuer, so they never merge with the main provider's or another
  partner's. A claim value matches a group only when its id and its
  issuer are the same byte for byte (`admins` is not `Admins`). Each
  sign-in takes away the groups the claim no longer names, also when
  `groupsClaim` is emptied; groups an admin assigned stay.
- **The main provider's policy does not apply.** `OIDC_ORG_*`,
  `OIDC_REQUIRED_*`, `OIDC_ADMIN_ROLES`, `OIDC_ROLE_*`,
  `OIDC_ALLOW_USER_PROVISIONING` and `IAM.DIRECTORY_GROUPS_CLAIM` are the
  main provider's only.
- **The main provider never reaches a partner's account**, not by subject,
  email or user name.

## Who pays for a partner's people

By default a person who signs in through a partner is an account like any
other: it starts on the free level and buys its own plan where billing is
on. With `"payer":"partner"` the partner has the contract with the operator
and its people get their level from the entry.

```dotenv
OIDC_PARTNER_ISSUERS='[{"slug":"acme","name":"ACME Cloud","issuer":"https://login.acme.example/realms/main","clientId":"synaplan","listed":true,"payer":"partner","level":"CORE","accountUrl":"https://portal.acme.example/account","levelClaim":"synaplan_level"}]'
```

What happens for such an account:

- **The level comes with the sign-in.** At the first sign-in the account is
  created with the level of the entry, and every later sign-in sets it
  again. With `levelClaim` the partner sends the level per person, so one
  realm can hold EDU, CORE and PRO customers; a change at the partner
  reaches Synaplan at the person's next sign-in. The level is stored as a
  grant of the source `partner` with the slug as its reference, beside
  grants of other sources (a code, an administrator). The highest one
  counts, as for every account.
- **Which partner and distributor.** The account is tied to the partner by
  its sign-in. With the partner registry on
  ([Sales partners](PARTNERS.md)), the partner's distributor counts it in
  its numbers and the partner's managers see it in their list.
- **No plan is sold to it.** The app hides Upgrade, Subscription and the
  billing address, and the profile says who sets the plan. The server
  refuses a plan purchase for the account with HTTP 409 and the code
  `MANAGED_BY_PARTNER`, whatever the app shows.
- **A plan the person bought earlier keeps running.** An account that
  already pays for a plan of its own (Stripe or a store) keeps it beside
  the partner's level; the higher one counts. For such an account the
  subscription page and the billing address stay, and the profile says so,
  so the person can end what they pay for themselves. Nothing is cancelled
  for them. This holds while the subscription exists, also on hold, in its
  grace period or with an open invoice. A store keeps reporting that one
  subscription (restore, renewal); any other store purchase is refused
  with the same 409 once its receipt is verified.
- **More usage can still be bought.** Where billing is on, the top-up on
  "My usage" and in the limit dialog stays. The person pays for it, not the
  partner. The reload (an invoice on a running Stripe subscription) is not
  offered to such an account, unless the person still runs a Stripe
  subscription of their own.
- **The way back.** With `accountUrl` (or the person's own
  `accountUrlClaim`) the account menu shows "Back to <name>" and the
  profile a button to the partner's account page, both in a new tab.
  Without it the menu only names the partner.

Taking `payer` `partner` away, or the partner out of the list, ends the
grant at the person's next sign-in through the partner; the account and its
data stay. An install without a paying partner sends no `managedBy` in its
runtime config, and its app shows nothing of this.

## Sessions

- After a partner sign-in the browser carries the partner's tokens in the
  OIDC cookies with `oidc_provider=partner/<slug>`. They are refreshed at
  the partner, so a person the partner deletes or disables loses the web
  session at the next refresh.
- A sign-out at the partner ends the web session only when the partner's
  refresh token ends with the partner's login session. At Keycloak that
  is the case without `offline_access`: with it (the default), Keycloak
  issues an offline token, which outlives the sign-out. Leave
  `offline_access` out of the entry's `scopes` where a sign-out at the
  partner must end the Synaplan session. Microsoft Entra ID and Auth0
  issue a refresh token only with `offline_access`, so there a sign-out
  ends the session only when the partner revokes that token.
- A partner that gives no answer ends no session. When its discovery
  document cannot be read, the request does not get through, or it answers
  with a 5xx, 408 or 429, the refresh answers `503` with the code
  `OIDC_PROVIDER_UNAVAILABLE` and changes nothing; the web client tries
  again. The same holds when the refresh worked but the partner's signing
  keys cannot be read for the new token: the answer is `503`, and it keeps
  the tokens the partner returned, since the partner may have spent the old
  refresh token. The session ends only when the partner refuses the refresh
  token, or when the new token fails its checks (signature, issuer, expiry,
  audience, or a key address the backend may not use). Synaplan's app
  refresh token is then spent too, so a kept copy does not bring the
  session back.
- Without a refresh token from the partner, the web session runs on
  Synaplan's own tokens: a sign-out or a deletion at the partner does not
  end it. Turning the partner off does.
- In the app, as for the main provider, the session runs on Synaplan's own
  refresh token. Each refresh renews its 30 days, so the session lasts for
  as long as the app is used. A sign-out or a deletion at the partner does
  not end it. Suspending the account in Synaplan, or turning the partner
  off, does.
- A partner's token is never accepted as a `Bearer` token, and never
  forwarded to the paired cloud (`PLATFORM_LINKS_OIDC_CLOUD_*`) or its MCP
  server. Token exchange stays with the main provider.

## Turning a partner off

Set `"enabled": false`, or remove the entry, and restart the backend and the
worker.

- Every session of that partner's accounts ends at its next request:
  browser cookies, app tokens and API keys alike. The answer is "The
  sign-in partner of this account is not available. Please contact your
  provider."
- The login link answers with `error_code=oidc_partner_unavailable`.
- A refresh spends the session's refresh token, so the session does not
  come back when the partner is turned on again. Administrators cannot
  impersonate those accounts.
- The accounts stay. Turned on again with the same slug and issuer, the
  partner's people sign in to the same accounts.

Do not change the slug or the issuer of a partner that has accounts. A new
slug is a new partner: the accounts belong to the old slug and stay
refused. A new issuer finds no account for the same people, and their email
refuses a new one.

## Security notes

- Each secret lives in its own variable only. No log line holds it.
- `issuer` is `https` outside `dev` and `test`.
- At sign-in and at every refresh, a JWT access token is checked against
  the partner's keys, its issuer, the expiry and the audience. A partner's
  token without a numeric `exp` is refused, so a copied token stops
  working. The main provider keeps accepting one without, as before.
- A partner's groups and its manager role are read from the access token
  alone. When that token names neither an address nor a user name, the
  sign-in asks the partner's userinfo for the person's profile (address,
  whether it is verified, user name, name, language) and takes nothing
  else from it. The answer must name the `sub` of the access token, byte
  for byte: an answer about another subject, or about none, adds nothing
  (OpenID Connect Core 1.0, section 5.3.2). A profile claim that
  `groupsClaim` or `managerClaim` reads is not taken from userinfo either,
  so a group or a role never depends on what only userinfo says.
- In `groupsClaim` and `managerClaim`, `{client_id}` stands for the client
  ID as one key: the roles of the client `synaplan.app` are read from
  `resource_access` → `synaplan.app` → `roles`.
- A sign-in attempt belongs to the partner and the browser that started it,
  is spent once, and expires after 10 minutes. One partner's attempt is
  refused at another partner's callback.
- A partner's callback takes a code only from the partner's own issuer
  (RFC 9207). An answer whose `iss` names another issuer is refused, and so
  is an answer without `iss` when the partner's discovery document sets
  `authorization_response_iss_parameter_supported`. The code never reaches
  the partner's token endpoint.
- The partner's discovery document names the addresses Synaplan calls and
  sends browsers to. It must name the authorization, token and key
  (`jwks_uri`) addresses. Each must be an `https` address (`http` only when
  the issuer is `http`), on the issuer's own host or on a public one. An
  address with another scheme, credentials, or a private, loopback or
  reserved target refuses the partner (`OIDC partner refused: its discovery
document names an address it may not use`, with the field). A well-formed
  address on another host whose name has no DNS answer while the document is
  read is an outage, not a refusal (`OIDC partner discovery postponed: an
address has no DNS answer`): no session ends, and the next request reads
  the document again. Requests to a
  partner follow no redirects, the key download included. A request to
  another host than the issuer's goes to the public address checked just
  before it, so a DNS answer cannot move it into the network. Behind an
  outbound proxy (`EGRESS_PROXY`, `HTTPS_PROXY` or the egress gateway) the
  proxy gets that address too (`CONNECT <ip>:443`, or a one-request gateway
  grant), in every egress mode, because the proxy would look the name up
  again. A host that now resolves to a private address is refused
  (`OIDC partner request refused: its address no longer reaches a public host`).
  A host with no DNS answer at that moment is an outage, as above: the
  request waits and no session ends. The check runs only when a request is
  sent, so cached signing keys need no lookup.
- A failed partner sign-in sends the callback page `error_code=oidc_auth_failed`,
  which it shows in the person's language. The main provider's answer is
  unchanged.
- Register exact redirect URIs, no wildcards, at every partner and at the
  main provider. A wildcard such as `{APP_URL}/*` lets one provider answer
  on another provider's callback.
- Turning a partner off ends its sessions at their next request. Use it
  when you stop trusting a partner.
- A person the partner removed loses the web session at its next refresh
  at the partner, in a browser that still sends the partner's cookies. The
  app's session, a web session without the partner's refresh token, and a
  browser that dropped the partner's cookies run on Synaplan's own refresh
  token and last for as long as they are used. Where access must end,
  suspend the account in Synaplan as well.

## Client at the partner

The steps for Keycloak. Another OpenID Connect provider needs the same
settings under its own names.

1. A client in the partner's realm with client authentication on
   (confidential).
2. Standard flow (authorization code) on.
3. PKCE method `S256`.
4. Valid redirect URI `{APP_URL}/api/v1/auth/partner/<slug>/callback`,
   exactly this one, without a wildcard. Valid post-logout redirect URI
   `{FRONTEND_URL}/logged-out`.
5. JWT access tokens with an expiry (`exp`), as Keycloak issues them. An
   opaque access token, or one without `exp`, is refused at sign-in: the
   session is checked against the partner's keys at every refresh.
6. An audience mapper, so the access token's `aud` contains the client id
   (Keycloak: a mapper of type "Audience" with the client as included
   client audience, added to the access token). Or set `audience` to the
   value the provider puts there.
7. Client scopes `email` and `profile`, and `offline_access` allowed.
8. For groups: a mapper that puts the groups into the access token, and
   that claim in `groupsClaim`. For a manager role: the role in the access
   token (Keycloak's default "realm roles" mapper does it), and its name in
   `managerRole`. A claim that only userinfo returns is not read.
9. For a level per person: a mapper that puts the level (`EDU`, `CORE` or
   `PRO`) into the access token as a top-level claim, and that claim's name
   in `levelClaim`. Keycloak: a "User Attribute" mapper on the client, token
   claim name `synaplan_level`, added to the access token. The same for a
   person's own account page and `accountUrlClaim`.

Ask the partner for the issuer as its discovery document names it, the
client id, the client secret over a secure channel, a test account, and the
claim that carries groups if you want groups.

Changing `OIDC_PARTNER_ISSUERS` or a secret needs a restart of the backend
and the worker.

## Kubernetes and Helm

Set `OIDC_PARTNER_ISSUERS` and each `OIDC_PARTNER_<SLUG>_CLIENT_SECRET` as
environment variables of the backend, the worker and the scheduler. The
chart `metadist/synaplan-charts` has no dedicated values for partners yet.
Its `env` list carries both, and reaches all three:

```yaml
env:
  # Setting env replaces the chart's default list, so repeat its entries.
  - name: APP_ENV
    value: "prod"
  - name: APP_DEBUG
    value: "false"
  - name: OIDC_PARTNER_ISSUERS
    value: '[{"slug":"north-school","name":"North School","issuer":"https://id.north-school.example/","clientId":"synaplan","listed":true}]'
  - name: OIDC_PARTNER_NORTH_SCHOOL_CLIENT_SECRET
    valueFrom:
      secretKeyRef:
        name: synaplan-oidc-partners
        key: north-school-client-secret
```

- Create the Secret before the rollout
  (`kubectl create secret generic synaplan-oidc-partners --from-literal=north-school-client-secret=…`).
  A reference to a missing Secret or key keeps every pod from starting.
  With `optional: true` on the reference the pods start, and the backend
  refuses that one partner until the secret is there.
- `env` is a list, and Helm replaces a list instead of merging it. A values
  file that sets `env` must hold every entry the release needs, including
  the ones another values file or a wrapper already put there.
- Put the JSON in a values file. `--set` splits it at the commas.
- A changed `OIDC_PARTNER_ISSUERS` rolls the pods. A changed Secret does
  not: run `kubectl rollout restart` for the backend, the worker and the
  scheduler.
- The main provider's values (`oidc.*`) are independent of partners. An
  install with `oidc.enabled: false` takes partners too.
- Where the outbound traffic guard runs in `enforce` mode
  (`CONFIG_EGRESS_MODE`), list each partner's host in `CONFIG_EGRESS_ALLOW`,
  as for the main provider's host, and the hosts of its token and key
  addresses where they differ. The pinned address does not replace the
  allowlist.

## Troubleshooting

| What you see                                                                               | What to do                                                                                                                                                                                                                                                                                                                          |
| ------------------------------------------------------------------------------------------ | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `OIDC partner entry refused` in the log                                                    | The `reason` names the rule. Fix the entry and restart. `OIDC_PARTNER_<SLUG>_CLIENT_SECRET is empty` means the backend does not see the secret.                                                                                                                                                                                     |
| `OIDC_PARTNER_ISSUERS is not valid JSON` or `must be a JSON list of objects`               | Put the JSON in single quotes in the env file, and use a list `[…]` even for one partner.                                                                                                                                                                                                                                           |
| `OIDC discovery document names another issuer`                                             | The line shows `expected` and `named`. Copy `named` into `issuer` exactly, trailing slash included.                                                                                                                                                                                                                                 |
| `Failed to load OIDC discovery config`                                                     | The backend cannot reach the discovery address. When a main provider is set, a partner sign-in also reads the main provider's discovery document, so that one must be reachable too.                                                                                                                                                |
| `Outbound traffic to <host> is not allowed.`                                               | The outbound traffic guard is in `enforce` mode and does not know the partner's host. Add the host of the partner's issuer (and of its token and key addresses, where they differ) to `EGRESS.ALLOW` (`CONFIG_EGRESS_ALLOW`); see [EGRESS.md](EGRESS.md).                                                                           |
| `OIDC partner refused: its discovery document names an address it may not use`             | The `field` names the address. The partner's document must name `https` addresses on its issuer's host or on a public host, and must name `authorization_endpoint`, `token_endpoint` and `jwks_uri`. Ask the partner to fix its configuration; no setting here allows it.                                                           |
| `OIDC partner request refused: its address no longer reaches a public host`                | A token, key, userinfo or revocation address on another host than the issuer's now resolves to a private, loopback or reserved address. A refresh that meets it ends the session. Check the partner's DNS; no setting here allows it.                                                                                               |
| `OIDC partner request postponed: its address has no DNS answer`                            | A token, key, userinfo or revocation address on another host than the issuer's has no DNS answer. Nobody is signed out; the refresh answers `503` until the name resolves again. Check the backend's DNS and the partner's records.                                                                                                 |
| `OIDC partner userinfo not used: it does not answer for the subject of the token`          | The partner's userinfo endpoint named another `sub` than the access token, or none. The sign-in goes on with the token's claims alone, so an account without an address in the token gets a placeholder address. The partner's provider has to return the same `sub` in both.                                                        |
| `OIDC partner discovery postponed: an address has no DNS answer`                           | An address of the partner's discovery document on another host than the issuer's had no DNS answer when the document was read. Nobody is signed out; the next request reads the document again. The `field` names the address. Check the backend's DNS and the partner's records.                                                   |
| A partner's token or key address on another host than its issuer fails behind a proxy      | Synaplan sends the proxy `CONNECT <ip>:443` to the address it checked, not the host name. Allow `CONNECT` to IP addresses on the proxy for those hosts, as the typed URL features need too ([EGRESS.md](EGRESS.md)). Partners that serve them from the issuer's host are not affected.                                              |
| The refresh answers `503` with `OIDC_PROVIDER_UNAVAILABLE`                                 | The partner gave no answer (`OIDC refresh postponed: the provider gave no answer` in the log; `JWT validation postponed: the signing keys could not be read` when only its keys failed). Nobody is signed out. Check that the backend reaches the partner's discovery, token and key addresses; the sessions continue when it does. |
| A person who signed out at the partner is still signed in to Synaplan                      | The entry asks for `offline_access`, and the partner's offline token outlives the sign-out. Remove `offline_access` from `scopes` where the partner allows it (Keycloak does), and restart. See "Sessions".                                                                                                                         |
| `OIDC callback refused: the authorization response names another issuer`                   | The answer came from another issuer than the partner's, or without the `iss` the partner's document promises. Check that the login link and the partner's discovery document belong to the same issuer, and that no other provider redirects to this callback.                                                                      |
| `OIDC partner sign-in refused: the access token is not a JWT`                              | The partner's client hands out opaque access tokens. Switch it to JWT access tokens.                                                                                                                                                                                                                                                |
| `JWT audience mismatch` or `JWT missing aud claim`                                         | The token's `aud` lacks the client id. Add the audience mapper at the partner, or set `audience`.                                                                                                                                                                                                                                   |
| `JWT refused: it carries no numeric expiration (exp)`                                      | The partner's access token has no `exp`, or not as a number. Give the partner's access tokens a lifetime.                                                                                                                                                                                                                           |
| `OIDC token refresh refused: the answer carries no access token`                           | The partner answered the refresh with HTTP 200 but without an access token. The session ends, as after a refused refresh. Check the partner's token endpoint.                                                                                                                                                                       |
| The callback page says the sign-in could not be finished here (`error_code=login_restart`) | The attempt was started in another browser, expired, or was already used. Start again from the login link in the same browser.                                                                                                                                                                                                      |
| The callback page refuses with `error_code=oidc_not_authorized`                            | The log names the rule: `Partner sign-in refused: the email belongs to another account`, `the partner creates no accounts`, `sign-up is paused`, or `the subject is linked to an account the partner does not manage`.                                                                                                              |
| `error_code=oidc_partner_unavailable`                                                      | The slug is unknown, the partner is turned off, or its entry was refused or skipped. Look for `OIDC partner entry refused` or `OIDC partner skipped` in the log.                                                                                                                                                                    |
| `No refresh token received despite requesting a refresh scope`                             | The partner's client does not allow `offline_access`. Allow it, or accept that a sign-out at the partner does not end the web session.                                                                                                                                                                                              |

## Compatibility

- Without `OIDC_PARTNER_ISSUERS`, nothing changes: one provider, the
  `OIDC_*` variables as before, the provider id `keycloak`.
- Partners come from the environment only. There is no admin page for them
  yet.
- Released web and app clients need no update: they build the login link
  from the provider id.
- An issuer that was the main provider cannot become a partner for the same
  people. Their accounts are not the partner's, and the sign-in is refused.

---

> **[Main README](../README.md)** · **[Documentation Index](README.md)** · **Track 2: Administration, Security & Billing**

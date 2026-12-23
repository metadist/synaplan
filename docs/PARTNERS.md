<!-- SPDX-License-Identifier: Apache-2.0 -->

# Sales partners (distributors, partners and their customers)

An install can be sold through other companies. The partner registry records
who brought which account, so the operator, a distributor and a partner each
see their part:

```text
Operator (administrators of the install)
  └─ Distributor (an account, optional)
       └─ Partner (optional)
            └─ Customer (an account)
```

Every layer is optional. An install that sets none of the variables below
behaves as before: the two tables stay empty and nothing new shows.

A partner is a label on an account. It is **not** a group: two customers of
one partner share nothing with each other, and a partner owns no data.

## Words

| Word        | Meaning                                                                                                                                              |
| ----------- | ---------------------------------------------------------------------------------------------------------------------------------------------------- |
| Operator    | The install's administrators. The top of every chain.                                                                                                |
| Distributor | An account that partners are added under. It is a distributor because a partner names it, not because of a role or a level.                          |
| Partner     | A company that brings customers. It has a slug and a name, and it may have a sign-in of its own ([Sign-in partners](OIDC_PARTNERS.md)).              |
| Customer    | An account linked to a partner. An account has at most one partner.                                                                                  |
| Manager     | A customer of a partner who may see that partner's customers. A manager is never an administrator and sees nothing of other partners.                |
| Door        | How a customer came to a partner: `oidc` (the partner's sign-in), `admin`, and later `affiliate`, `import` and `main_group`.                         |

## Quick start

A partner with its own Keycloak, under a distributor, with one manager named
by email and every holder of a role at the partner as a manager:

```dotenv
OIDC_PARTNER_ISSUERS='[{"slug":"northwind","name":"Northwind Schools","issuer":"https://login.northwind.example/realms/main","clientId":"synaplan","listed":true,"managerRole":"synaplan-partner-admin"}]'
OIDC_PARTNER_NORTHWIND_CLIENT_SECRET=change-me
PARTNERS='[{"slug":"northwind","name":"Northwind Schools","distributor":"sales@reseller.example","managers":["it@northwind.example"]}]'
FEATURE_IAM_PARTNERS_ENABLED=true
```

Restart the backend and the worker: both variables are read once per process.

## The variables

| Variable                          | Default | Meaning                                                                                                                                                                                       |
| --------------------------------- | ------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `PARTNERS`                        | empty   | A JSON list of partners, see below. It wins over what is stored: a partner it names is written from it on every sync.                                                                         |
| `OIDC_PARTNER_ISSUERS`            | empty   | Unchanged ([Sign-in partners](OIDC_PARTNERS.md)). Every slug in it is a partner too. One that `PARTNERS` does not name takes the sign-in's name and sits under the operator.                  |
| `FEATURE_IAM_PARTNERS_ENABLED`    | off     | The switch for the pages that show the registry (`BCONFIG` `IAM.PARTNERS_ENABLED`, Admin → System configuration → Features). The registry itself is written either way, so no history is lost. |
| `CONFIG_IAM_PARTNERS_ACTIVE_DAYS` | `30`    | For how many days after its last activity a customer counts as active in a partner's numbers. 1 to 365 (`BCONFIG` `IAM.PARTNERS_ACTIVE_DAYS`).                                                |

### Fields of a `PARTNERS` entry

| Field          | Required | Default  | Meaning                                                                                                                                                                                    |
| -------------- | -------- | -------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| `slug`         | yes      | —        | The partner's stable name, with the rule of a sign-in partner's slug. A partner and its sign-in share the slug.                                                                            |
| `name`         | yes      | —        | At most 128 characters.                                                                                                                                                                    |
| `distributor`  | no       | operator | The email of the distributor's account. See "Which account an email names".                                                                                                                |
| `status`       | no       | `active` | `paused`: the partner takes no new customer. Its customers keep everything, and a new person at its sign-in is refused like `provisioning: false`.                                         |
| `affiliateRef` | no       | none     | The partner's id at the affiliate provider, 1 to 64 letters, digits and `. _ : -`. Stored for the affiliate door; unique per partner.                                                      |
| `managers`     | no       | none     | Up to 50 emails. Each named account becomes a customer of the partner (door `admin`) if it has no partner, and one of its managers. An email taken off the list loses the role, not the link. |

Any other field refuses the entry. A refused entry is skipped with the log
line `Partner entry refused` (index, slug and reason, never an email); the
other entries and every sign-in keep working.

### An entry that leaves the variable

A partner that `PARTNERS` no longer names keeps its row, its customers and
its distributor, and an administrator edits it from then on. The managers
the entry named lose the role, because nobody names them any more; they stay
customers. A manager an administrator named keeps the role. This happens
with the former manager's next request, and also at the next
`app:partners:sync`, the next sign-in through the partner's own sign-in, and
when an administrator opens the list of partners. To end a distributor's
access, take the distributor out of the entry first, or change it in the
admin afterwards.

The same holds inside an entry that stays: a manager taken off `managers`,
or a distributor another address replaced, loses the role with their next
request.

### Which account an email names

From the environment, an email names an account only when:

- an account has exactly that address (compared without case),
- the account's address is verified, and
- the account was not made by **another** partner's sign-in. That partner's
  provider chose the address, so it proves nothing for this partner.

Otherwise the log says `Partner entry: an address names no usable account`
with the slug, the field and the reason, and the partner stays without that
distributor or manager until the account exists. The entry is applied again
when the named person opens the app, at every sign-in through the partner's
own sign-in, when an administrator opens the list of partners, and by
`app:partners:sync`. Nobody has to restart or run a command for it.

## How an account becomes a customer

| Door    | When                                                                                             |
| ------- | ------------------------------------------------------------------------------------------------ |
| `oidc`  | The first sign-in through the partner's own sign-in. An account from before this release is linked at its next sign-in. |
| `admin` | The environment names the account as a manager of the partner, or an administrator links it (`PUT /api/v1/admin/partners/{id}/users`). |

The rules, the same for every door:

- An account has at most one partner, and **the first door wins**. A later
  door changes nothing.
- An account a partner's sign-in made belongs to that partner for as long as
  it exists. No door links it to another partner, and nobody moves or unlinks
  it.
- A paused partner takes no new customer and keeps its own. Its customers
  keep signing in, and its managers keep the role. The status that counts
  is the stored one at the moment the link is written: a partner that
  another request paused a moment earlier takes none. A first sign-in asks
  again in the transaction that stores its account, so a pause that lands
  while a person signs in for the first time makes no account.
- Erasing an account removes its link. Erasing a distributor's account moves
  its partners under the operator; the partners and their customers stay.
  An account erased while it is being linked gets no link, and a link whose
  account is gone counts for nothing and goes with its partner.
- Every link, move, unlink and role change writes an audit row
  (`partner.link`, `partner.move`, `partner.unlink`, `partner.update`) in
  the same transaction as the change: a link never changes without its row.
  An administrator who adds, changes or removes a partner writes one too
  (`partner.create`, `partner.update`, `partner.delete`).
- An administrator who links or moves an account as a manager writes the
  link and the role together: when one of them cannot be written, the
  account stays where it was.
- A change to a partner sets the fields the request names. The others keep
  what is stored at that moment, also when another request changed them
  since the page was loaded.

## Managers

A partner that pays for its people and sets their level does that in its
sign-in entry ([Who pays](OIDC_PARTNERS.md#who-pays-for-a-partners-people));
the guide to hand to such a partner is
[Bringing your customers to Synaplan](PARTNER_ONBOARDING.md).

A manager is one of the partner's own customers. There are two ways to name
one from the environment:

1. **By email**, in `managers` of the `PARTNERS` entry. Use it for people who
   sign in with a password or through the install's own provider, and for
   people of the partner's sign-in whose address the partner states as
   verified.
2. **By a role at the partner**, with `managerRole` in the partner's
   `OIDC_PARTNER_ISSUERS` entry. A person whose access token carries that
   role is a manager; a person whose token no longer carries it is not. The
   token is read at every sign-in and at every token refresh, so taking the
   role away at the partner, or taking `managerRole` out of the entry, ends
   it here with the next token (minutes, with
   Keycloak's defaults). The role is looked for in `realm_access.roles`,
   `resource_access.<clientId>.roles` and `roles`; `managerClaim` names
   another place.

The role at the partner decides only who manages **that** partner. It never
makes an administrator, and the main provider's `OIDC_ADMIN_ROLES` is not read
for a partner's people. A manager named by email keeps the role whatever the
token says.

No session starts or goes on with a role the partner took away. When the
token no longer carries the role and the registry cannot write its end (the
database takes no write at that moment), that sign-in is refused and that
session ends at its refresh. The person signs in again once the database
writes, and is a plain customer then. Everybody else signs in as usual.

A role stays with the strongest source that gave it: an administrator, then
the variable, then the role at the partner. Each takes back only what is its
own. A manager an administrator named stays a manager when `PARTNERS` names
the same person and later drops the name.

In Keycloak: create a realm role (for example `synaplan-partner-admin`),
assign it to the partner's administrators, and leave the client's default
"realm roles" mapper on so the role reaches the access token.

## Who sees what

Three audiences read the registry, each through routes of its own. All of
them answer 404 while `FEATURE_IAM_PARTNERS_ENABLED` is off.

| Who                | Route                                   | What it answers                                                                                  |
| ------------------ | --------------------------------------- | ------------------------------------------------------------------------------------------------ |
| Administrator      | `GET /api/v1/admin/partners`            | Every partner: distributor, sign-in, customers, active customers, managers, customers per door.  |
| Administrator      | `POST`, `PATCH`, `DELETE` on a partner  | Adds, changes (name, status, affiliate reference, distributor by email) or removes a partner.    |
| Administrator      | `GET`, `PUT`, `DELETE` `…/{id}/users`   | The partner's customers; links an account by email as customer or manager; takes one out.        |
| Distributor        | `GET /api/v1/distributor/overview`      | Its own partners with customer and active-customer numbers and a total. No account, no address. |
| A partner's manager | `GET /api/v1/partner/users`            | The customers of its own partner: address, name, status, door, role, joined, last active.        |

What keeps them apart:

- A distributor reads numbers only. No route gives it an account, an address
  or an id, and it never reads a partner another account distributes.
- A manager's partner comes from the manager's own link, never from the
  request: no parameter reaches another partner. A manager reads and changes
  nothing; it gets no account id.
- Neither role is an administrator. The admin routes answer 403 to both.
- The role is asked on every request, so taking it away ends the access
  with the next request.
- A partner the `PARTNERS` variable names is changed there: the admin routes
  answer 409 `PARTNER_FROM_ENVIRONMENT`, also to a request that adds its
  slug before its row exists. A slug or an affiliate reference that a
  partner already has answers 409 `PARTNER_TAKEN`. A partner with customers
  is not removed (409 `PARTNER_IN_USE`); pause it instead.
- A link and the removal of its partner never pass each other: an account
  linked while its partner is removed is refused with 404
  `PARTNER_NOT_FOUND`, or the removal is refused because the customer is
  there.
- An account a partner's sign-in made is not moved or taken out
  (409 `PARTNER_SET_BY_SIGN_IN`).

The app learns which pages to show from `features.iamPartners` and
`partnerRole` of `GET /api/v1/config/runtime`. That only decides the
navigation; each route checks the role again.

A customer counts as active for `CONFIG_IAM_PARTNERS_ACTIVE_DAYS` days after
its last activity (30 by default).

## The command

```bash
docker compose exec backend php bin/console app:partners:sync
```

It writes every partner the environment names and links every account a
partner's sign-in made before the registry existed, then prints one row per
partner with its customer count. It also takes back the manager roles of a
claim when the partner's sign-in names no `managerRole` any more, or the
partner has no sign-in any more. Running it twice changes nothing.

The command is optional. A partner with a sign-in of its own is written at
the first sign-in through it, every partner of the environment is written
when an administrator opens the list, and a distributor or a manager named
by email gets the role when that person opens the app. Run the command
after a deploy when the numbers should be complete before anyone opens a
page (the chart can run it as a post-upgrade job).

## Kubernetes and Helm

`PARTNERS` holds no secret and belongs in the values next to
`OIDC_PARTNER_ISSUERS`. Both are JSON in one string; quote them the way the
chart's README shows for `OIDC_PARTNER_ISSUERS`. A change needs a rollout of
the backend and the worker.

## The pages

Each audience has a page of its own. The navigation shows an entry only to
the role that may use it, and it changes with the signed-in account:

| Who                 | Page                    | Where it is                              | What it does                                                                                             |
| ------------------- | ----------------------- | ---------------------------------------- | -------------------------------------------------------------------------------------------------------- |
| Administrator       | `/admin/sales-partners` | Admin → Sales partners                   | Lists every partner with its numbers; adds, changes, pauses and removes one; opens a partner's people.    |
| Distributor         | `/distributor`          | Account menu → My partners               | Its partners with customers and active customers, and a total. Nothing to open: no account is shown.     |
| A partner's manager | `/partner/customers`    | Account menu → My customers              | The customers of its own partner. Read only.                                                             |

An account without the role gets the "not found" page for a role's address,
as it does while the switch is off. The pages only decide what is shown; the
routes in [Who sees what](#who-sees-what) check the role again on every
request.

## Troubleshooting

| What you see                                                    | Why                                                                                                         |
| --------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------- |
| `PARTNERS is not valid JSON; no partner is read from it`        | The variable is not a JSON list. Sign-ins keep working; partners of `OIDC_PARTNER_ISSUERS` are still written. |
| `Partner entry refused`                                         | One entry breaks a rule; the reason is in the line.                                                         |
| `Partner entry: an address names no usable account`             | See "Which account an email names".                                                                         |
| `Partner entry: a manager is a customer of another partner`     | The first door wins. An administrator moves the account first, if it may be moved.                          |
| `Partner sign-in refused: the partner is paused and takes no new customer` | `status` is `paused`: no new account through the sign-in.                                        |
| `Partner sign-in refused: a manager role the token no longer carries could not be ended` | The partner took the manager role away and the registry could not write that. The sign-in is refused until it can; the line before it names the failed write. |
| `Partner session ended: a manager role the token no longer carries could not be ended` | The same at a token refresh: the session ends instead of going on with the role. |
| `Partner entry: a manager cannot become a customer of the partner` | The account was made by another partner's sign-in, or the partner is paused.                             |
| `Partner entry: the affiliate reference belongs to another partner` | Two entries name the same `affiliateRef`; the second keeps none.                                        |
| A person has the role at the partner but is no manager          | The role is not in the access token (check the client's mappers), or `managerRole` differs in case.         |

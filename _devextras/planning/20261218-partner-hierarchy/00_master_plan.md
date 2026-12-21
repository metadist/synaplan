# Partner hierarchy: distributors, partners, customers and main groups

Let the operator of an install (the ADMIN) sell through distributors and
partners. A distributor is an account under which partners are added. A
partner brings in customers. A customer is an account and belongs to at
most one main group (the sprint plan's `tenant`). Every layer is optional:

```text
Operator (ADMIN)
  └─ Distributor (an account, optional)
       └─ Partner (optional)
            └─ Customer (an account)
                 └─ Main group (optional, at most one per account)
```

A partner can bring customers through its own OIDC sign-in (row 59), a
Dub affiliate link, a list the operator imports, or the operator's hand.
A distributor sees only numbers: how many partners it has, and per
partner how many customers and how many of them are active.

Today an install knows "where an account came from" (`BORIGIN`, sprint
step 1) and, from row 59 on, which partner sign-in made it. It does not
know which partner an account belongs to, and nobody but an admin can see
anything about it.

The owner set the goal on 2026-12-18: "ADMIN > DISTRIBUTOR > PARTNER >
KUNDE … each layer of that group concept is optional and just a logical
connection." OIDC is not a must for a partner, but "if a partner brings
one customer of group A via OIDC, all customers of group A should be
OIDC". A distributor "only sees the numbers: 3 Partner, with XYZ active
users … grouped by Partner". And: "Do a flexible, but solid
implementation!"

Paths are relative to `backend/src/` unless they start with `frontend/`,
`docs/` or `_devextras/`. The facts are from `main` at `cefb0a70c` and
from the row 59 branches (`test/oidc-partner-realms`, 2026-12-18).

## Words

| Word | Meaning |
| ---- | ------- |
| Operator | The install's owner and its admins (`ROLE_ADMIN`). The top of every chain |
| Distributor | An account that partners are added under. It is a distributor because a partner names it, not because of a role |
| Partner | A row in `BPARTNERS` with a slug and a name. It may have a sign-in of its own (row 59), an affiliate reference (Dub), both or neither |
| Customer | An account linked to a partner (`BPARTNERCUSTOMERS`). An account has at most one partner |
| Main group | A `BGROUPS` row of kind `tenant` (sprint plan, steps 3 and 4). At most one per account. It may belong to a partner |
| Door | How a customer came to a partner: `oidc`, `affiliate`, `import`, `admin` or `main_group`. Stored as `BVIA` |
| Active | An account whose `BLASTACTIVE` falls inside the last `IAM.PARTNERS_ACTIVE_DAYS` days (default 30) |
| Slug | The partner's stable name. The same rule as row 59 (`OidcPartnerEnvironment::SLUG_PATTERN`), so a partner and its sign-in share it |

## 0. Decisions for the owner

The owner decided the goal on 2026-12-18 (quoted above). The rows below
turn it into rules. Each step names the rows it needs.

**Decided on 2026-12-19.** The owner took H1–H12 as proposed, with two
changes, and approved the two tables of section 2.3:

- **H6 changed.** A partner's own administrators see the partner's
  customers, read-only. The owner: "As a partner I must be able to log in
  and see the 'admin' style page of users, but only with the users I have
  provisioned."
- **Who is a distributor's or a partner's administrator.** The operator
  names the accounts by email (`PARTNERS`, or the admin page). A partner
  can also mark its administrators with a role in its own identity
  provider, switched on per partner (`managerRole`). That role only ever
  shows the partner's own customers and never makes an administrator of
  the install.
- **Provisioning.** At the first sign-in, as row 59 built it. No SCIM and
  no accounts made ahead of a sign-in in this plan.

`BPARTNERSIGNINS` (H10) and `BGROUPS.BPARTNERID` (PH4) are not approved
yet: each step asks.

| # | Question | Proposal |
| - | -------- | -------- |
| H1 | What a distributor is | An account, as the owner said. `BPARTNERS.BDISTRIBUTORID` names it. A partner without one sits directly under the operator, and the operator is its own distributor that way. One account can be the distributor of many partners. A distributor that brings customers itself gets a partner of its own. A second person at a distributor needs a second account and a table; not in this plan |
| H2 | What a customer is | An account. It has at most one partner. Its main group, if any, belongs to the same partner or to none |
| H3 | Which door wins | The first. A later door never moves a customer. The operator may move a customer by hand, except one that signs in through a partner: that one belongs to the partner of its sign-in for as long as the account exists |
| H4 | A main group bound to a sign-in | A main group whose source is `tenant:oidc:<issuer>` admits only accounts with an identity from that issuer, by hand or by claim. An account that signs in through a partner enters only main groups of its partner's issuer. A `tenant:local` main group admits any other account. This is the owner's "all customers of group A should be OIDC" |
| H5 | What a distributor sees | Per partner: its name, how many customers, how many of them are active, and how many main groups. A totals row. The main groups come with PH4. No name, email, id or main-group name of any customer, and nothing about partners of other distributors. Closed accounts are not counted |
| H6 | What a partner sees | Decided 2026-12-19: a manager of a partner sees the partner's customers (name, email, door, joined, last active), read-only, and nothing of another partner. A manager is a customer of that partner with the role `manager` (R11). Writing (invite, remove, main groups) stays a later plan |
| H7 | The switch | `IAM.PARTNERS_ENABLED` → `FEATURE_IAM_PARTNERS_ENABLED`, default off. Off: no admin page, no distributor page, every new route answers 404, every existing answer is unchanged. The OIDC and affiliate doors still write the link when a partner row exists, so turning the switch on later loses no history |
| H8 | A list import | Admin only, CSV or XLSX (`phpoffice/phpspreadsheet` is already a dependency). A dry run first. It creates new accounts only and sends each an invitation. An email that already has an account is listed as "already has an account" and left alone, so a partner cannot claim existing people by listing them. It is refused into a main group bound to a sign-in: those people come by signing in |
| H9 | Removing a partner | "Pause" keeps the row and its customers; a paused partner takes no new customer through any door (a new account through its sign-in is refused like `provisioning: false`). "Remove" is offered only while it has no customer and no main group. A partner from the environment is removed from the environment |
| H10 | Row 59's table | OP6 planned `BOIDC_PARTNERS`. With a partner registry, a sign-in is part of a partner: OP6 stores its columns in `BPARTNERSIGNINS`, one row per partner, keyed by `BPARTNERID`. OP5's payer fields move to the partner, so a partner without a sign-in can pay for its customers later: OP5 adds `BPAYER` (`account` or `partner`), `BLEVEL` and `BACCOUNTURL` to `BPARTNERS` in its own migration, and `PARTNERS` gains `payer`, `level` and `accountUrl` with the same precedence (the variable wins). Until OP5, neither plan stores them. Row 59's D1, D4 and OP6 point here |
| H11 | Partners from the environment | `PARTNERS` (JSON), like `OIDC_PARTNER_ISSUERS`. It wins over a stored row with the same slug, and the admin shows that row locked with the variable's name. Every slug of `OIDC_PARTNER_ISSUERS` is a partner too; when `PARTNERS` does not name it, the partner takes the entry's name and has no distributor |
| H12 | Words in the interface | en: Distributor, Partner, Customer. de: Distributor, Partner, Kunde. Main group stays as the sprint plan's O1 decides |

## 1. What exists

- **Groups.** `BGROUPS` (`BKIND` `manual` or `directory`, `BPARENTID`,
  unique `BEXTERNALSOURCE` + `BEXTERNALID`) and `BGROUPMEMBERS`
  (`BSOURCE` `manual` or `directory`). A group is a sharing circle: its
  members share with it and inherit its policies. `RagScopeResolver`,
  `LayeredConfigResolver`, `SharedResourceIds`, `ShareService`,
  `AccessGate`, `ChatAudienceNotifier`, `AgentPublishReview` and
  `GroupService` read membership without asking for the kind.
- **Main groups** are planned, not built: the platform sprint plan
  `planning/20261216-partner-groups/00_sprint.md`, steps 3 (by hand,
  `TenantMembership`), 4 (from the install's sign-in), 6 (budgets) and 7
  (`IAM_TENANTS`). A main group is a `BGROUPS` row of kind `tenant` with
  source `tenant:local` or `tenant:oidc:<issuer>`.
- **Origin.** `BUSER.BORIGIN` and `BORIGINREF` (`Model/AccountOrigin.php`)
  name the door that created the account and never change. A partner
  sign-in writes `partner` and the slug.
- **Activity.** `BUSER.BLASTACTIVE` (indexed) and `BLASTACTIVEVIA`.
- **Partner sign-ins** (row 59, OP3 and OP4, not yet on `main`):
  `OIDC_PARTNER_ISSUERS`, `Service/Auth/OidcPartnerAccounts.php` (marks
  `oidc_partner` = slug in the details), `PartnerAccountGate` (an account
  of a partner that is off is refused everywhere).
- **Affiliate.** `Service/Referral/ReferralTracker.php`,
  `DubClient::trackLead()` and `MessageHandler/TrackReferralLeadHandler.php`
  (module `referral_attribution`, off unless `DUB_API_KEY`). Dub's lead
  response carries `link.partnerId`; `trackLead()` drops the response
  today.
- **Admin accounts.** `Controller/AdminUserProvisioningController.php`
  and `Service/Admin/AdminUserProvisioningService.php` create accounts.
  There is no list import.

## 2. The concept

### 2.1 Every layer is optional

| Case | Stored |
| ---- | ------ |
| A customer of nobody (self sign-up, no referral) | No `BPARTNERCUSTOMERS` row |
| A customer of a partner directly under the operator | Link row; the partner's `BDISTRIBUTORID` is null |
| A customer of a partner under a distributor | Link row; the partner names the distributor's account |
| A distributor that brings customers itself | A partner of its own, under itself |
| A customer in a main group of nobody | `BGROUPS.BPARTNERID` null; no link row needed |
| A customer in a main group of a partner | Both the group and the link name the same partner |

### 2.2 Partners and distributors are not groups

A group is a sharing circle (section 1). If a partner were a group, every
customer of an affiliate partner could share a file with every other
customer of that partner, and see the group in the share picker. Eight
places would have to learn to skip the new kinds, and the ninth would
leak. So partners and distributors live in tables of their own, and only
the main group is a group. Test P10 pins it.

### 2.3 Storage (schema approved 2026-12-19)

Raw idempotent SQL (`docs/MIGRATIONS.md`), times in Unix seconds like
`BGROUPS`. No foreign keys, like `BGROUPMEMBERS`: the services and the
erasers keep the links.

```sql
CREATE TABLE IF NOT EXISTS BPARTNERS (
  BID BIGINT NOT NULL AUTO_INCREMENT,
  BSLUG VARCHAR(32) NOT NULL,
  BNAME VARCHAR(128) NOT NULL,
  BDISTRIBUTORID BIGINT DEFAULT NULL,      -- BUSER.BID; NULL = the operator
  BSTATUS VARCHAR(16) NOT NULL DEFAULT 'active', -- active | paused
  BAFFILIATEREF VARCHAR(64) DEFAULT NULL,  -- Dub partner id (PH5)
  BCREATED BIGINT NOT NULL,
  BUPDATED BIGINT NOT NULL,
  PRIMARY KEY (BID),
  UNIQUE KEY uniq_partner_slug (BSLUG),
  UNIQUE KEY uniq_partner_affiliate (BAFFILIATEREF),
  KEY idx_partner_distributor (BDISTRIBUTORID)
) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS BPARTNERCUSTOMERS (
  BUSERID BIGINT NOT NULL,                 -- one partner per account
  BPARTNERID BIGINT NOT NULL,
  BVIA VARCHAR(16) NOT NULL,               -- oidc | affiliate | import | admin | main_group
  BROLE VARCHAR(16) NOT NULL DEFAULT 'customer', -- customer | manager (H6, R11)
  BROLEVIA VARCHAR(16) DEFAULT NULL,       -- admin | environment | claim: who gave the manager role
  BCREATED BIGINT NOT NULL,
  PRIMARY KEY (BUSERID),
  KEY idx_partnercustomer_partner (BPARTNERID)
) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ENGINE=InnoDB;

-- PH4, after the sprint plan's step 3:
ALTER TABLE BGROUPS ADD COLUMN IF NOT EXISTS BPARTNERID BIGINT DEFAULT NULL;
CREATE INDEX IF NOT EXISTS idx_group_partner ON BGROUPS (BPARTNERID);
```

`BROLE` and `BROLEVIA` came with the decision of 2026-12-19 (H6): the
manager role sits on the link, so a manager is always a customer of the
partner it manages, and no third table is needed.

`BUSER` gets no column: the link table keeps the door and the time, and
the largest table is not altered. Row 59's OP6 adds `BPARTNERSIGNINS`
(H10) in its own migration.

### 2.4 Rules

One service writes customer links: `Service/Iam/Partner/PartnerCustomers`
(`link`, `move`, `unlink`, `of`). Main-group membership stays with
`TenantMembership` (sprint step 3), which asks `PartnerCustomers` before
it writes.

| # | Rule |
| - | ---- |
| R1 | An account has at most one partner. The primary key enforces it; a second door that races the first gets the first one's link (as OP2's first sign-in does) |
| R2 | The first door wins. `affiliate`, `import` and `main_group` never overwrite a link |
| R3 | An account that signs in through a partner is that partner's customer from its first sign-in on, via `oidc`. The operator cannot move or unlink it (`409 PARTNER_SET_BY_SIGN_IN`) |
| R4 | A main group with a partner admits only accounts of that partner or of none. An account of none that joins becomes the partner's customer, via `main_group`. An account of another partner is refused (`409 MAIN_GROUP_OTHER_PARTNER`) |
| R5 | A main group from a partner's sign-in (`tenant:oidc:<partner issuer>`) has that partner, set when it is created (a group made before PH4 gets it from PH4's backfill), and the operator cannot change it |
| R6 | H4: a sign-in-bound main group admits only accounts of its issuer; an account of a partner sign-in enters only main groups of its issuer (`409 MAIN_GROUP_SIGN_IN`) |
| R7 | Moving a customer by hand to another partner, or unlinking it, is refused while it is in a main group of its current partner (`409 PARTNER_MAIN_GROUP`). Move the main group, or take the person out of it first |
| R8 | A main group may change its partner only while it has no member of another partner; its members of the old partner move with it, via `main_group`, in one transaction, with an audit row each |
| R9 | A paused partner takes no new customer through any door (H9). Its customers keep everything |
| R10 | Erasing an account removes its link. Erasing a distributor's account sets its partners' `BDISTRIBUTORID` to null: they move under the operator |
| R11 | A manager is a customer of its partner whose link has the role `manager`. Three sources give it: the admin, `managers` in `PARTNERS`, and the role a partner's sign-in names (`managerRole`, read from the access token at every sign-in and at every token refresh). The environment and a claim take back only what they gave; a claim never takes over a role the admin or the environment gave; the admin takes back any. A manager is never an administrator: the role is not in `getRoles()` |

Every write of R1–R10 writes an audit row (`partner.link`,
`partner.move`, `partner.unlink`, `partner.update`).

### 2.5 The doors

| Door | When | Who decides | Step |
| ---- | ---- | ----------- | ---- |
| `oidc` | The first sign-in through a partner's sign-in, inside OP2's transaction | The sign-in | PH1 |
| `admin` | People → Users, "Partner…" | An admin | PH2 |
| `main_group` | An account of no partner joins a main group of a partner (R4, R8) | The main group | PH4 |
| `affiliate` | Dub's lead response names a Dub partner whose id is a partner's `BAFFILIATEREF` | The Dub link the person used | PH5 |
| `import` | An admin imports a list for a partner | An admin | PH6 |

An unknown Dub partner, a paused partner or an account that already has
a partner leaves the link as it is, with a log line that names the slug
and the reason (never an email).

### 2.6 What a distributor sees

`GET /api/v1/distributor/overview` for the signed-in account (the answer
once PH4 is in):

```json
{
  "activeDays": 30,
  "partners": [
    {"slug": "northwind", "name": "Northwind Schools", "customers": 120, "activeCustomers": 87, "mainGroups": 4}
  ],
  "totals": {"partners": 3, "customers": 310, "activeCustomers": 201}
}
```

- Only partners whose `BDISTRIBUTORID` is the caller. For an account
  that is not a distributor, or with the switch off, the route answers
  `404`, so it tells nobody who is a distributor.
- One grouped query in `PartnerRepository`:
  `COUNT(*)` and `SUM(u.BLASTACTIVE >= :since)` over
  `BPARTNERCUSTOMERS` joined to open accounts of `BUSER`, grouped by
  `BPARTNERID`. PH4 adds one count of `BGROUPS` of kind `tenant` per
  partner and the field `mainGroups`; before PH4 the answer has no such
  field.
- The session payload (`/api/v1/auth/me`) gains `distributor: bool`, so
  the sidebar shows "Partners" only to a distributor.
- The page is read only: a table of partners and a totals row. Empty
  state: "No partner yet". No link from a number to a person.

### 2.7 What the operator sees

- Admin → Partners: partners grouped by distributor ("Operator" first),
  with the same numbers as 2.6 and the door mix
  (`oidc`/`affiliate`/`import`/`admin`/`main_group`). Create, edit (name,
  distributor account, status, affiliate reference), pause and remove.
  A partner from the environment shows locked with the variable's name.
- People → Users: a "Partner" pill on each row and a row action
  "Partner…" (`PartnerPicker.vue`). For a partner sign-in account the
  action is disabled with the sentence of R3.
- People → Groups (PH4): a main group shows its partner, and its detail
  can set one within R4–R8.

### 2.8 Configuration

| Variable | Meaning | Step |
| -------- | ------- | ---- |
| `FEATURE_IAM_PARTNERS_ENABLED` | The switch (H7), `BCONFIG` `IAM.PARTNERS_ENABLED`, seeded `0` | PH1 |
| `PARTNERS` | JSON list of `{slug, name, distributor, status, affiliateRef, managers}`. `distributor` is an account's email and `managers` a list of up to 50; an email that names no usable account leaves the partner without that distributor or manager, with a warning in the log. A broken entry is skipped with a log line and never breaks the others or a sign-in | PH1 |
| `OIDC_PARTNER_ISSUERS` | Every slug in it is a partner (H11). An entry may name `managerRole` (a role at the partner whose holders manage it here) and `managerClaim` (where the token carries the roles; Keycloak's places by default) | PH1 |
| `CONFIG_IAM_PARTNERS_ACTIVE_DAYS` | The window of "active", 1–365, default 30 | PH3 |

Rows from the environment are written into `BPARTNERS` when they are
first needed (a sign-in of that slug, the admin list, a distributor's
overview, `app:partners:sync`), so links can point at a row id. The
environment wins on every sync. A slug removed from the environment keeps
its row and its customers and becomes editable in the admin. No container
start script changes.

From the environment an email names an account only when the address is
exactly the account's (without case), the account's address is verified,
and the account was not made by another partner's sign-in: that
partner's provider chose the address, so it proves nothing here. The
admin page may pick any account as a distributor and shows through which
partner it signs in.

### 2.9 Installs that use none of it

The switch is off and `PARTNERS` is unset: the two new tables stay empty
unless `OIDC_PARTNER_ISSUERS` is set, every existing answer is unchanged
(tests P5 and P11), and nothing new shows in the interface. That holds
for `synaplan-charts` installs with one OIDC provider, openDesk,
`vsap-integration` and the Vultr cluster. The main provider's accounts
never get a partner from a sign-in (R3 is for partner sign-ins only).

### 2.10 How this fits the other plans

- **Row 59.** OP3 marks partner accounts; PH1 adds their link. OP5 (who
  pays) and OP6 (partners in the admin) build on `BPARTNERS` (H10). OP7's
  "Sign-in partners" card becomes the sign-in part of a partner in
  Admin → Partners.
- **Sprint plan steps 3 and 4.** PH4 needs step 3 (`TenantMembership`),
  and step 4 for main groups from a claim. A partner's `tenantClaim`
  (sprint plan, "State on 17 December") lands its people in main groups
  of `tenant:oidc:<partner issuer>`, which R5 gives the partner.
- **Sprint plan step 6.** A group budget is per main group and does not
  care about the partner.
- **Sprint plan step 8.** A monthly statement per main group can later
  roll up per partner and per distributor.

## 3. Journeys

| # | Journey | Who |
| - | ------- | --- |
| J-PH-1 | An operator sets `PARTNERS` with `northwind` under the account `sales@reseller.example` and restarts. Admin → Partners shows Northwind under that distributor, locked with the variable's name | Operator |
| J-PH-2 | A person signs in through Northwind's sign-in for the first time. People → Users shows them with the pill "Northwind" and "Partner…" disabled with one sentence. Admin → Partners shows 1 customer, 1 active | Partner's person, admin |
| J-PH-3 | The distributor signs in and opens "Partners": "Northwind · 1 customer · 1 active" (and its main groups once PH4 is in) and a totals row, and nothing that names a person. Another account opens the same address and gets "not found" | Distributor |
| J-PH-4 | An admin creates Contoso with no distributor (under the operator) and assigns an existing password account to it with "Partner…". They try to move Northwind's person to Contoso and read why it is refused | Admin |
| J-PH-5 | A person signs up through a Dub link of the Dub partner mapped to Contoso. People → Users shows them as Contoso's customer, via affiliate | Admin |
| J-PH-6 | An admin imports a CSV of three people for Contoso. The dry run lists two new and one "already has an account". Applied, two accounts exist, each has an invitation, both are Contoso's | Admin |
| J-PH-7 | A main group bound to Northwind's sign-in: an admin tries to add a password account and reads why it is refused. Northwind's person lands in it by the tenant claim | Admin, partner's person |

Exit bullets of the steps with interface (`docs/UX_CONTRACT.md` §6): the
journeys walked in the browser (U10); empty, error and switch-off states
(U5, U8, U11); every new text in all five locales (U3); dark, V2 and
320 px (U9).

## 4. Steps

One step is one branch and one pull request (root `AGENTS.md`). Classes
follow `.github/mobile-impact-policy.json`; confirm each when the step
starts.

| Step | Title | Needs | Class |
| ---- | ----- | ----- | ----- |
| PH1 | The partner registry and the sign-in door | H1–H3, H7, H11, schema; row 59 OP3 on `main` | backend-only, schema |
| PH2 | Partners and distributors in the admin | PH1, H9, H12 | ota-candidate |
| PH3 | A distributor sees its partners' numbers | PH1, H5 | ota-candidate |
| PH4 | Main groups belong to a partner | PH1, H4, sprint step 3 (and 4 for claims), schema | ota-candidate, schema |
| PH5 | An affiliate partner brings its customers | PH1, the `referral_attribution` module | backend-only |
| PH6 | Import a partner's customer list | PH2, H8 | ota-candidate |

### PH1 The partner registry and the sign-in door

`feat(iam): a partner registry and the customer link`

- Migration: `BPARTNERS` and `BPARTNERCUSTOMERS` (2.3). Entities
  `Entity/Partner.php`, `Entity/PartnerCustomer.php`; repositories with
  every query, including the grouped counts of 2.6.
- `Service/Iam/Partner/PartnerEnvironment` parses `PARTNERS` (the
  validation of `OidcPartnerEnvironment`, shared where it fits);
  `PartnerRegistry` syncs the environment into rows (2.8) and answers
  `bySlug()`, `byAffiliateRef()`; `PartnerCustomers` owns R1–R3, R9, R10.
- `OidcPartnerAccounts`: a new account links via `oidc` right after
  OP2's transaction, not inside it (as built: the door never fails a
  sign-in, so a registry error is logged and the next sign-in links the
  account); a returning account without a link (made before PH1) is
  linked at its next sign-in; `app:partners:sync` links every account
  with origin `partner` and that slug at once. A paused partner refuses
  a new account like `provisioning: false`.
- `PartnerSignInDoor` reads `managerRole` from the access token at the
  sign-in and at every token refresh (R11).
- `Service/Iam/Erasure/PartnerEraser`: the link goes, and the
  distributor's partners move under the operator (R10).
- The switch row, seeded `0`, one answer for the whole install (no
  per-user row is read); `AdminSwitchReachesMembersTest` with a reason
  until PH3 gives it a probe. It is not a group policy switch, so
  `FeatureFlagChainTest` does not list it.
- Tests: P1, P3, P5, P6, P7, P11; the race of R1 as in OP2's
  `testTheSecondOfTwoFirstSignInsJoinsTheFirstAccount`.
- Docs: `docs/CONFIGURATION.md` (`PARTNERS`, the switch), a section
  "Partners" in `docs/OIDC_PARTNERS.md` or a new `docs/PARTNERS.md`; the
  pull request body tells `synaplan-charts` about `PARTNERS`.

### PH2 Partners and distributors in the admin

`feat(admin): sales partners and their distributors`

The admin already has a page "Partners" (`/admin/partners`,
`PartnersView.vue`, `/api/v1/federation`): company federation. The page
of this plan is **Sales partners** (de "Vertriebspartner") at
`/admin/sales-partners`. The API path `/api/v1/admin/partners` is free.

- `Controller/AdminPartnerController.php` (thin): `GET/POST
  /api/v1/admin/partners`, `PATCH/DELETE /api/v1/admin/partners/{id}`;
  a partner's people: `GET /api/v1/admin/partners/{id}/users`, `PUT
  /api/v1/admin/partners/{id}/users` with `{"email", "role"}` (link,
  move, or change the role), `DELETE
  /api/v1/admin/partners/{id}/users/{userId}`. A write to an environment
  row answers `409 PARTNER_FROM_ENVIRONMENT`. Every route answers 404
  while the switch is off.
- `features.iamPartners` in the runtime config. OpenAPI, then
  `make -C frontend generate-schemas`.
- Admin → Sales partners page; copy in all five locales, with the audit
  labels of the `partner.*` actions.
- Tests: `AdminRoutesRequireAdminTest` rows; route probes; P3, P7 (the
  variable wins over a row); Vitest for the page's states; J-PH-1, J-PH-2
  (with OP4's `alpha`) and J-PH-4 in a new `partners.spec.ts`.

### PH3 A distributor sees its partners' numbers

`feat(iam): a distributor sees its partners' numbers`

- `Controller/DistributorController.php` (thin): `GET
  /api/v1/distributor/overview`, the numbers of 2.6;
  `IAM.PARTNERS_ACTIVE_DAYS`.
- `Controller/PartnerUsersController.php` (thin): `GET
  /api/v1/partner/users`, the customers of the partner the caller
  manages (H6), read-only and paged.
- `partnerRole: {distributor: bool, manager: {slug, name} | null}` in the
  runtime config, through a `RuntimeConfigContributorInterface`. The
  entries of `PARTNERS` that name the caller's email are applied when it
  is read, so a role needs no command.
- The pages "My partners" (distributor) and "My customers" (manager) and
  their sidebar entries, shown by role. Each route answers 404 to an
  account without the role and while the switch is off.
- Tests: P2 (a `RouteAccessProbe` as another distributor and as a plain
  account), the 404 when off, the count of closed accounts, J-PH-3.

### PH4 Main groups belong to a partner

`feat(iam): main groups belong to a partner`

- Migration: `BGROUPS.BPARTNERID` (2.3).
- `TenantMembership` asks `PartnerCustomers` for R4–R8; R5 when the
  sign-in creates a main group of a partner issuer.
- The admin group API and People → Groups show and set the partner.
- **Backfill.** PH4 can come after sprint step 4, so main groups of
  `tenant:oidc:<partner issuer>` may already exist. The migration only adds
  the column, null for every group: which issuer is which partner's lives
  in `OIDC_PARTNER_ISSUERS` and `PartnerRegistry`, not in SQL.
  `PartnerMainGroups::backfill()` gives those groups their partner:
  - For each partner with a sign-in, one update of the `BGROUPS` rows of
    kind `tenant` whose `BEXTERNALSOURCE` is `tenant:oidc:` and the
    partner's issuer, compared byte for byte (`BINARY`, as OP2 compares a
    partner's group key: the collation ignores case and accents), and
    whose `BPARTNERID` is null. A group that has a partner is never
    touched, so a second run changes nothing.
  - It runs in every `PartnerRegistry` sync (2.8): the first sign-in,
    admin list or distributor overview after the upgrade does it, and a
    Helm install needs no command. `app:partners:sync` runs it too and
    prints the report below. A sign-in that enters a main group of its
    issuer without a partner sets it there and then (R5).
  - A group of the main provider's issuer, a `tenant:local` group and a
    group whose issuer matches a partner's only without case or accents
    keep `BPARTNERID` null. A group whose stored partner is not its
    issuer's partner (the issuer moved to another slug) is left as it is,
    with a warning. R8 does not repair it: R5 keeps the operator from
    changing the partner of an issuer-bound group, and R3 keeps its
    members with the partner of their sign-in. Moving an issuer to
    another slug needs its own repair, which moves the group and its
    `oidc` links together; it is not part of this plan.
  - Members are reconciled without moving a link (R2):
    - An account with an identity from the issuer is the partner's
      customer through `oidc` (R3). PH1's sync has linked it; one it has
      not is linked now.
    - An account of no partner without an identity from the issuer was
      put in the group by hand before R6 existed. It keeps its membership
      and stays without a partner: a membership from before the rules is
      not a door.
    - An account of another partner (an `affiliate`, `import` or `admin`
      link) keeps its link.
    - The last two are reported: one warning log line per group with the
      two counts (no email, no name), and the account ids per group in
      `app:partners:sync`'s output. The admin takes such a person out of
      the group. Adding an account of no partner again is refused by R6
      (`MAIN_GROUP_SIGN_IN`) until it has an identity from the issuer;
      once the person signs in through the partner, they are its
      customer through `oidc` and may join. New joins follow R4–R6; the
      backfill refuses nothing that was there before.
- Tests: P4, P10, P12, J-PH-7.

### PH5 An affiliate partner brings its customers

`feat(referral): an affiliate partner brings its customers`

- `DubClient::trackLead()` returns the lead's `link.partnerId`;
  `TrackReferralLeadHandler` hands it to `PartnerCustomers::link(...,
  'affiliate')` through `PartnerRegistry::byAffiliateRef()`.
- A lead Dub recorded whose answer was lost, or whose link write failed,
  answers `null` on the retry (a duplicate). The step first confirms
  which Dub answer names the partner of an existing customer (the
  customer lookup by `externalId`, with expanded fields) and then
  recovers from it: in the handler's retry when the lead answer is
  `null`, and in `app:partners:affiliate-sync` for older leads. If no
  Dub read names the partner, Dub's `lead.created` webhook is the
  fallback; that is a new public route, so ask first.
- Tests: P8; a mapped Dub partner links, an unmapped one and an account
  with a partner do not; a replayed lead (answer lost, then `null`)
  links through the recovery; the module off changes nothing.

### PH6 Import a partner's customer list

`feat(admin): import a partner's customer list`

- `POST /api/v1/admin/partners/{id}/import` (multipart, `dryRun`), CSV and
  XLSX through `phpoffice/phpspreadsheet`; columns email, first name and
  last name; at most 1 000 rows per file. An optional main-group column
  comes only after PH4, through `TenantMembership` and R4–R8.
- New accounts through `AdminUserProvisioningService` with an
  invitation; existing emails listed and left alone (H8).
- Tests: P9, J-PH-6.

## 5. Rules for every step

- Read "Words", sections 0 to 2, and your step. Do that step only,
  following the root `AGENTS.md`.
- No log line, audit row or API answer to a distributor names a
  customer. Log lines name the slug and the reason.
- Every new route: OpenAPI annotations, a route-ledger row (probed or
  exempt with a reason), and `AdminRoutesRequireAdminTest` for admin
  routes.
- Every new text in all five locales. Grep the Vitest files and the E2E
  specs for every text, test id and route the step changes.
- `PARTNERS` wins over a stored row; a test proves it;
  `docs/CONFIGURATION.md` names it; the pull request body says what the
  chart has to learn.
- The step's row in `STATUS.md` is updated in the same pull request.

## 6. Tests that guard the risks

| # | What it proves | Step |
| - | -------------- | ---- |
| P1 | An account never has two partners, also when two doors race | PH1 |
| P2 | A distributor's answer holds only numbers and only its own partners | PH3 |
| P3 | An account of a partner sign-in cannot be moved or unlinked by hand | PH1, PH2 |
| P4 | A sign-in-bound main group admits only its issuer's accounts; a partner sign-in account enters only its issuer's main groups | PH4 |
| P5 | With the switch off, every existing answer is unchanged and every new route answers 404 | every step |
| P6 | Erasing an account removes its link; erasing a distributor moves its partners under the operator | PH1 |
| P7 | `PARTNERS` wins over a stored row; a broken entry never breaks the others or a sign-in | PH1, PH2 |
| P8 | The affiliate door never overwrites a link, ignores an unknown Dub partner, and recovers a lead whose answer was lost | PH5 |
| P9 | The import never changes an existing account, refuses a sign-in-bound main group, and a dry run writes nothing | PH6 |
| P10 | Two customers of one partner do not share a circle: the share picker, RAG scope and group policies are unchanged | PH1, PH4 |
| P11 | The main provider's sign-in (row 59's OP0 pins) and every row 59 test pass unchanged | every step |
| P12 | An upgrade to PH4 with main groups made before it: each group of a partner's issuer gets that partner, and only it; a group of the main provider's issuer, a `tenant:local` group and an issuer that differs only in case keep none; no member's link changes; the hand-added account of no partner and the account of another partner are reported; a second run changes nothing | PH4 |

## 7. Risks

| Risk | Answer |
| ---- | ------ |
| A distributor learns who a partner's customers are | Numbers only, one grouped query, no ids (P2) |
| A partner claims existing people by listing their emails | The import creates new accounts only (H8, P9) |
| A main group mixes sign-in accounts and password accounts | R4–R6 (P4) |
| Two doors attribute one account | The primary key and the first door wins (R1, R2, P1) |
| An install reaches PH4 with main groups from partner sign-ins | PH4's backfill gives them their partner, idempotently, and reports members it cannot reconcile without moving a link (R2, P12) |
| A partner becomes a sharing circle | Partners are not groups (2.2, P10) |
| An install that uses none of it changes | The switch, empty tables, P5 and P11 |
| A distributor's account is deleted | Its partners move under the operator (R10, P6) |

## 8. Not in scope

- A partner's own portal (H6), and more than one account per distributor
  (H1).
- Money: commissions stay in Dub; statements per partner wait for the
  sprint plan's step 8.
- Moving a customer's data when it changes partner: a partner is a label,
  it owns no data.
- SAML partners (row 35).

## 9. How a coding session starts

Paste this into a new session in the repository, with N set:

> Read `_devextras/planning/20261218-partner-hierarchy/00_master_plan.md`:
> "Words", sections 0 to 2 and 5, and step PHN. Do step PHN only,
> following the root `AGENTS.md`.

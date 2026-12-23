# Partner hierarchy (row 60) — status

Plan: [`00_master_plan.md`](./00_master_plan.md).

Decided on 2026-12-19: H1–H12 as proposed, with H6 changed (a partner's
managers see the partner's customers, read-only) and the rule for who is
a distributor's or a partner's administrator (by email, or by a role at
the partner). The tables `BPARTNERS` and `BPARTNERCUSTOMERS` are approved.
Open: `BPARTNERSIGNINS` (H10) and `BGROUPS.BPARTNERID` (PH4).

| Step | Class | State |
| ---- | ----- | ----- |
| PH1 | backend-only, schema | in review (`feat/partner-registry`) |
| PH2 | ota-candidate | API in review (`feat/partner-apis`); the Sales partners page is in work |
| PH3 | ota-candidate | API in review (`feat/partner-apis`); the distributor and manager pages are in work |
| PH4 | ota-candidate, schema | not started — needs the sprint plan's step 3 and a schema go |
| PH5 | backend-only | not started |
| PH6 | ota-candidate | not started |

## PH2 and PH3, the pages

2026-12-19: in review (`feat/partner-pages`), on top of the API. The notes
below cover PH1 and the API.

- `/admin/sales-partners` (Admin → Sales partners), `/distributor` (account
  menu → My partners) and `/partner/customers` (account menu → My
  customers). The entries follow `partnerRole` of the runtime config.
- Walked in a browser on the local stack with the operator, a distributor,
  a manager by a role at the partner, a manager by email and a plain
  customer. `docs/DEVELOPMENT.md` lists the accounts.
- Not built: an end-to-end spec. The CI stack does not pass `PARTNERS` and
  the switch to the backend yet (`docker-compose.test.yml`: ask first).
- The native app reloads the runtime config at its next start after an
  in-app social sign-in, so a new role shows there after a restart.

## Notes

2026-12-19: PH1. Built as planned, with these differences:

- The link table carries the manager role (`BROLE`, `BROLEVIA`), from the
  H6 decision.
- `PARTNERS` entries take `managers`; `OIDC_PARTNER_ISSUERS` entries take
  `managerRole` and `managerClaim`. The role is read from the access token
  at the sign-in and at every token refresh.
- The sign-in door writes the link after the account's transaction, not
  inside it, and never fails a sign-in: a registry error is logged and
  the next sign-in links the account.
- From the environment an email names an account only when the address is
  verified and the account was not made by another partner's sign-in.
- The switch `IAM.PARTNERS_ENABLED` is one answer for the whole install.
  No page reads it yet; PH2 and PH3 add them.
- The admin page is named "Sales partners": "Partners" is the federation
  page.

2026-12-19: PH2 and PH3, the API. One pull request holds the routes of all
three audiences, the pages follow in a second one:

- `/api/v1/admin/partners` (list, add, change, remove, customers, link by
  email, take out), `GET /api/v1/distributor/overview` and
  `GET /api/v1/partner/users`.
- The admin routes ask for the administrator role before the switch, so an
  account without the role gets 403 whether the registry is on or off.
- `PartnerRoles` answers what an account is. It applies the `PARTNERS`
  entries that name the account's address first, so a distributor or a
  manager named by email needs no command.
- The runtime config carries `features.iamPartners` and `partnerRole`
  (`distributor`, `manager`) for the navigation.
- A missing partner answers 404 `PARTNER_NOT_FOUND`.

- From the review: `PartnerRoles` also checks what an account holds from the
  variable against the variable as it is now, so a manager or a distributor
  taken out of `PARTNERS` loses the role with the next request. Adding a
  partner is a strict insert, and a slug the variable names is refused
  before its row exists. A link and the removal of its partner hold the
  partner's row in one transaction.

- From the second review round: adding and changing a partner write the row
  and its audit row in one transaction; a request refused for one field
  changes none; a role its source no longer gives is not answered even when
  its end could not be written; a move and an unlink change only the link
  that was read.

- From the third review round: a change to a partner holds its row and reads
  it again, so a field the request does not name keeps what another request
  wrote; a link or a move with the manager role is one transaction; whether
  a partner is paused is read from the held row, so a partner paused since
  the request loaded it takes no new customer.

- From the fourth review round: a first sign-in asks again whether the
  partner takes customers, in the transaction that stores its account and
  with the partner's row held; a link is written from the account's own
  row, so an erased account gets none, and a link whose account is gone no
  longer counts and goes with its partner; a sign-in or a refresh whose
  token no longer carries the manager role is refused while the role's end
  cannot be written.

Open after the review, not built:

- The partner's row is held with a row lock. On a database cluster that
  writes on several nodes, two nodes can still pass each other in the same
  moment: a link and the removal of its partner, or a link and a pause. A
  foreign key from `BPARTNERCUSTOMERS` to `BPARTNERS` closes the first
  (schema: ask first).
- The main provider's role mapping still splits a client ID with dots into
  path segments (`resource_access.{client_id}.roles`). Sign-in partners
  read the client ID as one key. Changing the main provider could make
  administrators on an existing install, so it needs a decision.

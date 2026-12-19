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


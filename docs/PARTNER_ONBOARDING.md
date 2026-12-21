# Bringing your customers to Synaplan (guide for partners)

This guide is for a partner who has a contract with a Synaplan operator and
sends its own customers to that Synaplan. Your customers sign in with the
login they already have at your platform. You pay for them, you decide their
level, and Synaplan links back to your platform.

The operator's side is in [Sign-in partners](OIDC_PARTNERS.md) and
[Sales partners](PARTNERS.md). A self-hosted Synaplan without partners needs
none of this.

## How it works

```text
your customer ──▶ "Sign in with <your name>" on Synaplan
              ──▶ your login page (OpenID Connect)
              ──▶ back at Synaplan, signed in, with the level you set
```

- There is no separate provisioning call. **The first sign-in creates the
  account.** What you want Synaplan to know about a person travels in the
  access token of that sign-in.
- The account belongs to you: Synaplan stores that it came through your
  login, and under which distributor you are listed.
- Each later sign-in reads the token again. Change a person's level at your
  platform and it is in effect at their next sign-in.
- A person you remove or disable at your platform can no longer sign in.
  Their running session ends when its token can no longer be refreshed.

## What you set up

You need an OpenID Connect provider (Keycloak, Entra ID, Authentik, or your
own). In Keycloak terms:

1. **A client for Synaplan** in your realm: confidential (client
   authentication on), standard flow, PKCE `S256`.
2. **Redirect URI**, exactly, without a wildcard:
   `https://<synaplan host>/api/v1/auth/partner/<your slug>/callback`.
   Post-logout redirect URI: `https://<synaplan host>/logged-out`.
   The operator tells you the host and your slug.
3. **Access tokens as JWT** with an expiry, and the client id in `aud`
   (Keycloak: an "Audience" mapper on the client).
4. **Scopes** `email` and `profile`; allow `offline_access`.
5. **A verified email per person.** Synaplan identifies a person by your
   issuer and their subject (`sub`), and needs an email address for the
   account. An address that already belongs to another Synaplan account
   refuses the sign-in.

Optional claims, all top-level in the **access token**:

| Claim (name is yours to choose) | Value | Effect |
| --- | --- | --- |
| level, for example `synaplan_level` | `EDU`, `CORE` or `PRO` | This person's level. Without the claim, or with another value, the person gets the level of your contract. |
| account page, for example `synaplan_account_url` | an `https` address, at most 512 characters | Where "Back to <your name>" takes this person. Without it, the address of your contract is used. |
| manager role, for example `synaplan-partner-admin` | a role in the token's roles | Its holders see the list of your customers in Synaplan. It never makes an administrator. |

In Keycloak a level per person is a user attribute plus a "User Attribute"
mapper on the client (claim name `synaplan_level`, added to the access
token).

## What you send the operator

- Your issuer address, as your discovery document names it
  (`…/.well-known/openid-configuration`).
- The client id.
- The client secret, **over a secure channel**, never by email or chat.
- The level of your contract (EDU, CORE or PRO), and the names of the
  claims above if you use them.
- The address of your account page, if your customers should get a link
  back.
- A test account.

The operator enters this once. Nothing has to be clicked per customer.

## What your customer sees

- A button with your name on the Synaplan login page, or a direct link the
  operator gives you for your own platform.
- After signing in: Synaplan with the level you set.
- In the account menu: "Profile" with the line "Account from <your name>",
  and "Back to <your name>" when you gave an account page.
- On the profile page: a note that you set and pay for the plan.
- No "Upgrade", no subscription page and no billing address: a plan cannot
  be bought or changed in Synaplan.
- Where the operator sells extra usage, the top-up on "My usage" stays. The
  customer pays for that themselves.

## Changes later

| You want to | Do this |
| --- | --- |
| Change one person's level | Change the claim value at your platform. It counts from their next sign-in. |
| Change the level of everyone | Tell the operator the new contract level. |
| Remove a person | Disable or delete them at your platform. Tell the operator if the Synaplan account and its data should be deleted too. |
| Move the account page | Send the new address, or change the claim. |
| Rotate the client secret | Agree a time with the operator and send the new secret over the secure channel. |

## Checklist for the first test

1. Sign in with the test account through your button.
2. Open the account menu: your name stands under "Profile".
3. "Back to <your name>" opens your account page in a new tab.
4. The level on "My usage" is the one you set.
5. Change the level claim, sign out and in again: the new level shows.
6. Disable the test account at your platform: the sign-in is refused.

# OpenID Connect sign-in (`oidc-login`)

Adds "sign in with an external account" next to the password form, for any OpenID Connect provider (Authentik, Keycloak and the like). Off by default. The password form always stays.

## Set-up

1. At the provider, register Pinakes as a confidential (or public) client, authorization code flow, with the redirect URI shown on the settings page (`https://your-library/auth/oidc/callback`).
2. In Pinakes activate the plugin and open its settings: issuer, client ID, client secret. "Save and test" reads the discovery document and the keys.
3. Optional: provider sign-out needs the post logout redirect URI (`https://your-library/login`) registered too.

## Who gets in

- An identity is the pair issuer + subject, kept in `oidc_identities`. Whoever has an account links it from the profile page, after typing the current password.
- Linking at the first sign-in by e-mail address, and creating accounts, are two separate options, both off. Both need `email_verified` to be the boolean `true`. Administrators, staff and accounts with a custom role are never linked by address.
- Suspended, expired and unapproved accounts are refused exactly like with the password. "Remember me" is never issued.

## Groups

Listed groups map to a user type, highest first; `admin` also needs its own switch. A type set by hand is never lowered. What happens when the group goes away is a setting, and the last active administrator is never demoted. Groups are read at each sign-in through the provider, not in between.

## Checks

Authorization code with PKCE (S256); `state` and `nonce` bound to the session, single use, ten minutes; ID token signature against the published keys (RS256/384/512, ES256/384; never `none` or HMAC), `iss`, `aud`/`azp`, `exp`, `iat`, `nbf`, `nonce`; https only, no redirects, bounded size and time. Refusals are written to the security log as `login.oidc_refused` with the reason.

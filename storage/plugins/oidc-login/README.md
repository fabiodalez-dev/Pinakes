# OpenID Connect sign-in (`oidc-login`)

Adds "sign in with an external account" next to the password form, for any OpenID Connect provider (Authentik, Keycloak and the like). Off by default. The password form always stays.

## Set-up

1. At the provider, register Pinakes as a confidential (or public) client, authorization code flow, with the redirect URI shown on the settings page (`https://your-library/auth/oidc/callback`).
2. In Pinakes activate the plugin and open its settings: issuer, client ID, client secret. "Save and test" reads the discovery document and the keys.
3. Optional: provider sign-out needs the post logout redirect URI (`https://your-library/login`) registered too.

## Who gets in

- An identity is the pair issuer + subject, kept in `oidc_identities`. Whoever has an account links it from the profile page, after typing the current password.
- Linking at the first sign-in by e-mail address, and creating accounts, are two separate options, both off. Both need `email_verified` to be the boolean `true`. Administrators, staff and accounts with a custom role are never linked by address, and neither is an account whose owner has unlinked it: only the owner can link it again, from the profile.
- Authentik says `email_verified: false` by default since 2025.10: both options need a scope mapping there that vouches for the address.
- The account holder gets an e-mail whenever an identity is linked to the account. The mail is sent once: when it fails, the log says so. A new password does not remove the link by itself, or whoever sets their first one would lose the way in they already had; the password reset page offers to unlink in the same step, and so does the profile. When the link cannot be removed (the plugin was turned off while the page was open, for example), the password is not changed either and the page says so. While the plugin is off, the page cannot offer it: when the plugin is turned on again, the links of accounts whose password changed in the meantime open nothing until their owner confirms them from the profile.
- Suspended, expired and unapproved accounts are refused exactly like with the password. "Remember me" is never issued.

## Groups

Listed groups map to a user type, highest first; `admin` also needs its own switch. A type set by hand is never lowered: the type an account had before (with its custom role and digital access) is kept in `oidc_accounts` and comes back when the group goes away, unless the setting says to keep the type. A librarian who changes the type in the user form makes it theirs. A type that staff or administrators by group choose for their own account still goes away with the group; if they go back to a reader's type, their custom role and digital access come back.

Administrators by group are administrators in full: the user types they give to other accounts are given by a person, and stay when the group, or the plugin, goes. Turning the switch on trusts whoever runs the provider with that too.

With "loses the type", the types already given are also taken back when their list is emptied, the provider is changed, the plugin is turned off, or the owner unlinks the account. The last active administrator is never demoted: the grant stays on record and goes at the next sign-in that finds another administrator. While the plugin is off, saving with "loses the type" takes back every type the groups gave, and a librarian who changes a type makes it theirs as usual. When the files of the plugin go missing, Pinakes turns it off without running it: the types stay, so that a half-copied update does not lock the administrators out, and are taken back when it is turned on again; until then they can be changed in the user form. Saving and taking back are one transaction, and so is turning the plugin off: if one part fails, nothing happens. Of two administrators who save at the same moment, the second is asked to look at the settings again. Every save, whatever it changes, and turning the plugin off refuse the sign-ins that are still at the provider. Groups are read at each sign-in through the provider, not in between.

Before turning the plugin off, make sure that an administrator knows a Pinakes password. Accounts created through the provider have a random one: their holder sets a real one with "forgot password", which needs working e-mail. The plugin does not refuse to be turned off, because a provider that no longer works is a reason to do it.

Keycloak leaves `realm_access.roles` out of both the ID token and userinfo by default: turn on the realm roles mapper for one of the two. `tests/oidc-keycloak.spec.js` sets up such a client on a real Keycloak and runs in CI: linking, roles, unverified addresses, key rotation and sign-out.

## Checks

Authorization code with PKCE (S256); `state` and `nonce` bound to the session, single use, ten minutes; ID token signature against the published keys (RS256/384/512, ES256/384; never `none` or HMAC), `iss`, `aud`/`azp`, `exp`, `iat`, `nbf`, `nonce`; https only, no redirects, bounded size and time. Refusals are written to the security log as `login.oidc_refused` with the reason.

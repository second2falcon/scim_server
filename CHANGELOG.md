# Changelog

## [Unreleased]

**Security**

- A group that the group filter kept out of Nextcloud could be renamed by the identity provider (or a token holder) to the name of an existing group, and then took it over: with a filter that lets the name through, its members ended up in that Nextcloud group, even in `admin` with the administrator protection on. This is now refused with `409`.

**Faster**

- Group requests no longer look up every member separately. Adding one member to a group of 1,000 takes about 40 ms instead of 700 ms, with 5,000 members 55 ms instead of 4 s (measured on PostgreSQL).
- README: why new accounts can wait for hours for their groups with authentik, and how to shorten that.

**Fixed**

- A refused request (for example an invalid email address) no longer leaves a half-created account or half-applied changes behind.
- Display names longer than 64 characters gave a server error and left an account behind; they are cut now. Group names longer than 255 characters get `400`.
- PATCH: a new first or last name alone no longer replaces the whole display name; a single email or member sent as an object instead of a list no longer clears the email or the group; `externalId` of groups is stored; attributes with digits or underscores in their name are ignored instead of refused; attributes of schema extensions are never mistaken for core ones; removing a member that no longer exists succeeds.
- An excluded group keeps its SCIM id when the filter allows it later, keeps the members sent in the same PATCH, and follows renames while excluded.
- After a rename, looking a group up by its old name no longer returns it (an identity provider could merge two groups that way), and a group cannot be renamed to a name that is taken (`409`).
- authentik could not sync more than 1,000 members at once (`413`); the server now tells it to split such requests.
- When Nextcloud fails to delete an account, the bookkeeping is kept and the deletion is reported or tried again; one such account no longer blocks other scheduled deletions.
- Two parallel requests with the same `externalId` get `409` instead of a server error; `count=0` with a filter returns no resources.

## 0.2.0

First release. This app was written entirely with AI (Claude Code) and is tested by hand and by automated tests, see the README.

- SCIM 2.0 server for users and groups (`/v2/Users`, `/v2/Groups`, `/v2/ServiceProviderConfig`) with filters (`userName`, `externalId`, email, group `displayName`), paging and PATCH, as sent by authentik and Microsoft Entra ID.
- **Account lifecycle**: accounts are provisioned and updated from the identity provider. An account marked inactive is disabled and enabled again when it becomes active. When the IdP deletes an account you choose (admin settings): only disable, disable and delete the account and its data after N days (you set N), or delete at once.
- **Groups**: create, rename, delete and membership through PUT and PATCH. Admin settings: a **group filter** (regular expression) for which groups are created in Nextcloud, a **group name prefix** (for example `SAML_`, to write to the groups `user_saml` creates) and an **adopt list** (existing groups whose members SCIM may manage, without renaming or deleting them).
- **Safe by default**: SCIM only sees and changes accounts and groups it created; administrators and the `admin` group are protected (more groups with `protected_groups`); SCIM is refused over plain HTTP; the endpoints fail closed; bearer tokens are stored hashed, throttled on failure and need password confirmation to create or revoke; requests that change data are logged.
- **Parallel requests**: when an IdP's workers create the same account or group at the same time, the second request gets `409` (not a server error); a busy database (for example SQLite's single writer, or a deadlock) is answered with `503` and `Retry-After`, which IdPs retry.
- `occ scim:token:create`.
- App Store screenshots, made by the browser test in CI (`screenshots/`).
- Tested with authentik (OpenID Connect login) and Microsoft Entra ID (SAML login). The README has the setup for both.

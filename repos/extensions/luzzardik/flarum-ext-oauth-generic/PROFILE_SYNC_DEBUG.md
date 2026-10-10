# Profile sync diagnostic build

This is the same profile sync listener as before, with added INFO / WARNING logs.
It records only provider/type, internal numeric user ID, data-presence booleans,
changed field names and error text. It does not log OAuth tokens, emails,
nicknames, or avatar URLs.

After deploying this package to the **running Flarum installation**, clearing the
Flarum cache, and reloading the PHP process if OPcache is enabled, log out and
log in again using `/auth/generic`.

Search `storage/logs/` for `[oauth-generic] profile-sync:`.

Possible outcomes:
- No `event received`: your new PHP source is not loaded, the extension is not
  enabled, or the live FoF OAuth does not emit the expected event.
- `no matching login_providers link`: the provider and identifier did not match
  an existing account.
- `nickname_column: false`: install/enable the Flarum Nicknames extension.
- `name_present: false`: verify Generic OAuth display-name claim mapping.
- `avatar_present: false`: verify avatar claim mapping and provider response.
- `saved`: check the listed field names and refresh the user's profile.
- `no changes necessary`: stored values already match the provider response,
  or the avatar URL was rejected (HTTP instead of HTTPS or other constraints).
- `Profile sync skipped: ...`: the exception message is printed by the listener.

Do not accidentally deploy the ZIP alongside the currently installed extension:
replace the existing Composer package source. Remove this diagnostic version after
finding the cause to avoid recurring INFO logs on every login.

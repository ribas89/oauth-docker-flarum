# Steam / Authentik profile synchronization on login

This package adds automatic user profile synchronization to the supplied
`luzzardik/flarum-ext-oauth-generic` Flarum 2.x extension. The supplied
FoF OAuth `2.0.0-rc.1` package already dispatches `OAuthLoginSuccessful`;
it does not need to be changed.

## Behavior

After a successful login or provider-link callback using **Generic** OAuth:

- Resolve the Flarum account through `(provider, identifier)` in
  `login_providers`, NEVER by username or email.
- Update `users.nickname` using GenericResourceOwner::getName(), only if
  the Flarum Nicknames extension has created that column.
- Update the user's avatar to the HTTPS URL returned by
  GenericResourceOwner::getAvatarUrl() if avatars are enabled.
- Do not change username, password, groups or email address.
- Do not re-save if no attribute changed; errors are logged and do not block login.
- Do not update a user whose registration is still pending or whose Generic
  OAuth identity is not linked.

Unlike the registration-time avatar import, this sync stores an external avatar URL
rather than downloading it onto Flarum. Flarum 2.x supports external URLs.
This means that viewers' browsers request the image from the URL's domain.

## Prerequisites

- Flarum 2.x (per this package's composer.json)
- fof/oauth 2.0.0-rc.1, or a compatible release providing `OAuthLoginSuccessful`
- The Flarum **Nicknames** extension enabled, AND under Admin > Basics,
  **User Display Name** set to **Nickname**, to display synced Steam names.
- Configure Generic OAuth's **Display Name** and **Avatar** response mappings
  to the appropriate Authentik userinfo claims.

## Installation

Keep a backup of your extension and database. Replace the source of your
existing `luzzardik/flarum-ext-oauth-generic` package through the SAME
Composer installation method you currently use (local path repo, custom
repository, etc.). Do not install this as a second Generic OAuth provider.

For a short-lived Docker test where the package is already installed, you may
copy `extend.php` and `src/Listeners/SyncProfileOnOAuthLogin.php` into the
existing extension's directory under `vendor/` after backing it up. Such edits
are overwritten by Composer updates, so prefer changing the actual package source.

In the Flarum root:

    composer dump-autoload
    php flarum cache:clear

Restart or reload PHP-FPM if opcode caching is active.

**Only full logout + OAuth login triggers this synchronization**. A browser F5
reload of an existing Flarum session does not call `OAuthLoginSuccessful`.

## Notes

- If you enabled `fof-oauth.disable_avatars`, existing avatars are left alone.
- The sync intentionally does not trust or modify email. The generic provider
  does not implement `getProviderVerifiedEmail()` in the provided source.
- Steam nicknames with `[ ] ( ) < >` have those characters removed to meet
  Flarum Nicknames' basic restrictions. Configure any additional nickname
  restrictions/uniqueness with care; this implementation bypasses the
  extension's form validator.
- For an avatar hosted on a non-HTTPS endpoint, no avatar change is made.
- Existing locally-hosted avatars are replaced on the next successful OAuth
  login and removed from disk after saving the new URL.
- The Generic login provider name used in the supplied source is `generic`.

Sources:
- Flarum 2.x Nicknames: https://docs.flarum.org/2.x/extensions/nicknames/
- Flarum 2.x User class: https://github.com/flarum/framework/blob/2.x/framework/core/src/User/User.php
- Your uploaded FoF OAuth src/Events/OAuthLoginSuccessful.php and
  src/Controllers/AbstractOAuthController.php

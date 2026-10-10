<?php

/*
 * Sync a linked Flarum profile after a successful Generic OAuth callback.
 * Compatible with fof/oauth 2.0.0-rc.1 and Flarum 2.x.
 */

namespace blt950\OauthGeneric\Listeners;

use blt950\OauthGeneric\Providers\GenericResourceOwner;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\AvatarUploader;
use Flarum\User\LoginProvider;
use Flarum\User\User;
use FoF\OAuth\Events\OAuthLoginSuccessful;
use Illuminate\Contracts\Container\Container;
use Throwable;

class SyncProfileOnOAuthLogin
{
    public function __construct(
        protected SettingsRepositoryInterface $settings,
        protected AvatarUploader $avatarUploader,
        protected Container $container
    ) {
    }

    public function handle(OAuthLoginSuccessful $event): void
    {
        // DEBUG: No credentials, OAuth token, email, display name or avatar URL is logged.
        $logger = $this->container->make('log');
        $logger->info('[oauth-generic] profile-sync: event received', [
            'provider' => $event->providerName,
            'owner_type' => get_debug_type($event->userResource),
        ]);

        // Never change profiles authenticated using other OAuth providers.
        if ($event->providerName !== 'generic' || !($event->userResource instanceof GenericResourceOwner)) {
            $logger->info('[oauth-generic] profile-sync: skipped wrong provider or owner type');
            return;
        }

        try {
            // The OAuth event can also fire when a registration has been initiated.
            // Sync ONLY a proven, linked Flarum user. Never match by email or name.
            $linked = LoginProvider::query()
                ->where('provider', $event->providerName)
                ->where('identifier', $event->identifier)
                ->first();

            if (!$linked) {
                $logger->warning('[oauth-generic] profile-sync: no matching login_providers link');
                return;
            }

            $user = User::find($linked->user_id);
            if (!$user) {
                $logger->warning('[oauth-generic] profile-sync: linked Flarum user missing');
                return;
            }

            // Flarum's optional Nicknames extension adds the `nickname` column.
            // Do not try to write this column on a forum without that extension.
            $name = $event->userResource->getName();
            $hasNicknameColumn = $user->getConnection()->getSchemaBuilder()->hasColumn('users', 'nickname');
            if (is_string($name) && trim($name) !== '' && $hasNicknameColumn) {
                // Match Flarum Nicknames' disallowed display-name characters.
                $name = preg_replace('/[\[\]()<>]/u', '', trim($name));
                if (is_string($name)) {
                    $name = trim(mb_substr($name, 0, 150));
                    if ($name !== '' && $name !== $user->nickname) {
                        $user->nickname = $name;
                    }
                }
            }

            // Store the HTTPS URL as an external avatar, which Flarum 2.x supports.
            // This does NOT perform a server-side fetch of a third-party URL.
            $oldAvatarPath = $user->getRawOriginal('avatar_url');
            $avatarChanged = false;
            $avatarUrl = $event->userResource->getAvatarUrl();
            $avatarDisabled = (bool) $this->settings->get('fof-oauth.disable_avatars');
            $logger->info('[oauth-generic] profile-sync: provider data checked', [
                'user_id' => $user->id,
                'name_present' => is_string($name) && trim($name) !== '',
                'nickname_column' => $hasNicknameColumn,
                'avatar_present' => is_string($avatarUrl) && $avatarUrl !== '',
                'avatars_disabled' => $avatarDisabled,
            ]);

            if (
                !$avatarDisabled &&
                is_string($avatarUrl) &&
                strlen($avatarUrl) <= 2048
            ) {
                $parts = parse_url($avatarUrl);
                if (
                    is_array($parts) &&
                    strtolower($parts['scheme'] ?? '') === 'https' &&
                    !empty($parts['host']) &&
                    !isset($parts['user']) &&
                    !isset($parts['pass']) &&
                    (!isset($parts['port']) || $parts['port'] === 443) &&
                    $oldAvatarPath !== $avatarUrl
                ) {
                    $user->changeAvatarPath($avatarUrl);
                    $avatarChanged = true;
                }
            }

            $changed = array_keys($user->getDirty());
            if ($user->isDirty()) {
                $user->save();
                $logger->info('[oauth-generic] profile-sync: saved', [
                    'user_id' => $user->id,
                    'fields' => $changed,
                ]);

                // When replacing a locally uploaded Flarum avatar, delete the old
                // local files after the new URL has been persisted successfully.
                if ($avatarChanged && is_string($oldAvatarPath) && $oldAvatarPath !== '' && !str_contains($oldAvatarPath, '://')) {
                    $this->avatarUploader->deleteAllVariants($oldAvatarPath);
                }
            } else {
                $logger->info('[oauth-generic] profile-sync: no changes necessary', [
                    'user_id' => $user->id,
                ]);
            }
        } catch (Throwable $e) {
            // A profile sync problem should never prevent an otherwise valid SSO login.
            $logger->warning(
                '[oauth-generic] Profile sync skipped: '.$e->getMessage()
            );
        }
    }
}

<?php

/*
 * This file is part of blt950/oauth-generic.
 *
 * Copyright (c) Blt950.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace blt950\OauthGeneric;

use Flarum\Extend;
use FoF\OAuth\Extend as OAuthExtend;
use FoF\OAuth\Events\OAuthLoginSuccessful;

return [
    (new Extend\Frontend('forum'))
        ->css(__DIR__.'/less/forum.less'),

    (new Extend\Frontend('admin'))
        ->js(__DIR__.'/js/dist/admin.js'),

    new Extend\Locales(__DIR__.'/locale'),

    // Re-sync Authentik/Steam display name and avatar after each Generic OAuth login.
    (new Extend\Event())
        ->listen(OAuthLoginSuccessful::class, Listeners\SyncProfileOnOAuthLogin::class),

    (new OAuthExtend\RegisterProvider(Providers\Generic::class)),
];

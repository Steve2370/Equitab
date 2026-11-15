<?php

namespace App\Features\Auth\Services;

/**
 * Navigateurs intégrés aux applications (Facebook, Instagram, Messenger,
 * TikTok, Snapchat, LinkedIn, WebView Android...).
 *
 * Google y refuse la connexion OAuth (« 403 : disallowed_useragent »).
 * On ne propose donc pas le bouton Google à ces visiteurs : ils passent par
 * le courriel ou rouvrent la page dans Safari ou Chrome.
 */
final class EmbeddedBrowser
{
    private const PATTERN = '/FBAN|FBAV|FB_IAB|Instagram|Messenger|musical_ly|BytedanceWebview|TikTok|Snapchat|LinkedInApp|MicroMessenger|\bLine\/|; wv\)/i';

    public static function detect(?string $userAgent): bool
    {
        return $userAgent !== null
            && $userAgent !== ''
            && preg_match(self::PATTERN, $userAgent) === 1;
    }
}

<?php

namespace App\Features\Admin\Support;

use Illuminate\Http\Request;

/**
 * Lecture simple de l'en-tête User-Agent et du pays donné par Cloudflare.
 * Assez précise pour des statistiques (type d'appareil, navigateur, système),
 * sans bibliothèque externe.
 */
final class Device
{
    /** @return array{device: string, browser: string, os: string} */
    public static function from(?string $ua): array
    {
        $ua = (string) $ua;

        $device = 'ordinateur';
        if (preg_match('/iPad|Tablet|Kindle|Silk|PlayBook/i', $ua)
            || (stripos($ua, 'Android') !== false && stripos($ua, 'Mobile') === false)) {
            $device = 'tablette';
        } elseif (preg_match('/Mobi|iPhone|iPod|Android|Windows Phone/i', $ua)) {
            $device = 'mobile';
        }

        $browser = match (true) {
            str_contains($ua, 'Edg/') || str_contains($ua, 'EdgiOS') || str_contains($ua, 'EdgA') => 'Edge',
            str_contains($ua, 'OPR/') || str_contains($ua, 'Opera') => 'Opera',
            str_contains($ua, 'SamsungBrowser') => 'Samsung',
            str_contains($ua, 'Firefox') || str_contains($ua, 'FxiOS') => 'Firefox',
            str_contains($ua, 'CriOS') || str_contains($ua, 'Chrome/') => 'Chrome',
            str_contains($ua, 'Safari') => 'Safari',
            default => 'Autre',
        };

        $os = match (true) {
            (bool) preg_match('/iPhone|iPad|iPod|iOS/i', $ua) => 'iOS',
            stripos($ua, 'Android') !== false => 'Android',
            stripos($ua, 'Windows') !== false => 'Windows',
            stripos($ua, 'CrOS') !== false => 'ChromeOS',
            stripos($ua, 'Mac OS X') !== false || stripos($ua, 'Macintosh') !== false => 'macOS',
            stripos($ua, 'Linux') !== false => 'Linux',
            default => 'Autre',
        };

        return ['device' => $device, 'browser' => $browser, 'os' => $os];
    }

    /** Robots, aperçus de liens et outils automatiques : jamais comptés comme visiteurs. */
    public static function isBot(?string $ua): bool
    {
        $ua = (string) $ua;
        if ($ua === '') {
            return true;
        }

        return (bool) preg_match(
            '/bot|crawl|spider|slurp|facebookexternalhit|embedly|preview|headless|lighthouse|pingdom|uptime|monitor|curl|wget|python|go-http|axios|node-fetch|okhttp|java\//i',
            $ua
        );
    }

    /** Code pays ISO à deux lettres fourni par Cloudflare (CF-IPCountry), sinon null. */
    public static function country(Request $request): ?string
    {
        $country = strtoupper((string) $request->header('CF-IPCountry', ''));

        return preg_match('/^[A-Z]{2}$/', $country) && ! in_array($country, ['XX', 'T1'], true) ? $country : null;
    }

    /** Adresse IP du client, ou null si elle n'est pas valide. */
    public static function ip(Request $request): ?string
    {
        return filter_var($request->ip(), FILTER_VALIDATE_IP) ?: null;
    }
}

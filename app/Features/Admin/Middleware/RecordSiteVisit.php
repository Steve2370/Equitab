<?php

namespace App\Features\Admin\Middleware;

use App\Features\Admin\Support\Device;
use App\Features\Admin\Support\GeoIp;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Mesure d'audience du site, côté serveur, sans cookie et sans conserver d'IP
 * (Loi 25). Une page affichée (premier chargement ou navigation Inertia) = une
 * ligne de site_visits.
 *
 * Le « visiteur » est une empreinte de (IP + navigateur + sel du jour). Le sel
 * change chaque jour et ne vit que dans le cache : impossible de remonter à
 * l'IP ou de suivre quelqu'un d'un jour à l'autre. Une visite = les pages vues
 * sans pause de plus de 30 minutes.
 *
 * Hors statistiques : robots, administrateurs, « Do Not Track » / GPC,
 * rechargements partiels et préchargements Inertia, pages d'erreur.
 * Note aussi le dernier passage des membres connectés (member_presence), une
 * fois par minute au plus, pour la liste « en ligne » du tableau de bord.
 */
class RecordSiteVisit
{
    private const SESSION_GAP_MINUTES = 30;

    /** Paramètres d'adresse gardés tels quels ; les autres (jetons, identifiants) restent masqués. */
    private const KEPT_PARAMETERS = ['slug', 'provider'];

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        try {
            $this->touchMember($request);
            if ($this->countable($request, $response)) {
                $this->record($request);
            }
        } catch (\Throwable $e) {
            Log::warning('Mesure d\'audience : '.$e->getMessage());
        }

        return $response;
    }

    private function touchMember(Request $request): void
    {
        $user = $request->user();
        if ($user && Cache::add('insights:seen:'.$user->id, true, 60)) {
            DB::table('member_presence')->upsert(
                [['user_id' => $user->id, 'last_seen_at' => now()]], ['user_id'], ['last_seen_at']
            );
        }
    }

    private function countable(Request $request, Response $response): bool
    {
        if (! $request->isMethod('GET') || $response->getStatusCode() !== 200) {
            return false;
        }
        $route = $request->route();
        if (! $route || ! in_array('web', $route->gatherMiddleware(), true)) {
            return false;
        }
        $uri = $route->uri();
        if ($uri === 'up' || str_starts_with($uri, 'admin') || str_starts_with($uri, 'webhooks') || str_starts_with($uri, 'api/')) {
            return false;
        }
        // Les appels JSON des pages (brouillons, prorata…) ne sont pas des pages vues.
        if (! $request->header('X-Inertia') && ! str_contains((string) $response->headers->get('Content-Type'), 'text/html')) {
            return false;
        }
        if ($request->header('X-Inertia-Partial-Data') || $request->header('Purpose') === 'prefetch'
            || $request->header('Sec-Purpose') === 'prefetch') {
            return false;
        }
        if ($request->header('DNT') === '1' || $request->header('Sec-GPC') === '1') {
            return false;
        }
        if (Device::isBot($request->userAgent()) || $request->user()?->isAdmin()) {
            return false;
        }

        return true;
    }

    private function record(Request $request): void
    {
        $ua = (string) $request->userAgent();
        $salt = Cache::remember('insights:salt:'.now()->toDateString(), now()->addDays(2), fn () => bin2hex(random_bytes(16)));
        $visitor = substr(hash('sha256', $salt.'|'.$request->ip().'|'.$ua), 0, 16);

        $previous = DB::table('site_visits')
            ->where('visitor', $visitor)
            ->where('created_at', '>=', now()->subMinutes(self::SESSION_GAP_MINUTES))
            ->orderByDesc('id')
            ->first(['session', 'source', 'referrer']);

        // Pages suivantes d'une même visite : la provenance reste celle de l'arrivée.
        [$referrer, $source] = $previous ? [$previous->referrer, $previous->source] : $this->origin($request);
        $device = Device::from($ua);

        DB::table('site_visits')->insert([
            'visitor' => $visitor,
            'session' => $previous->session ?? bin2hex(random_bytes(8)),
            'path' => $this->path($request),
            'referrer' => $referrer,
            'source' => $source,
            'country' => app(GeoIp::class)->country($request),
            'device' => $device['device'],
            'browser' => $device['browser'],
            'os' => $device['os'],
            'is_member' => $request->user() !== null,
            'created_at' => now(),
        ]);
    }

    /**
     * Le modèle de la route, pas l'adresse réelle : « /invite/{token} » ne garde
     * jamais le jeton. Seuls les paramètres sans secret (service, fournisseur)
     * sont remplacés par leur valeur.
     */
    private function path(Request $request): string
    {
        $route = $request->route();
        $path = '/'.ltrim($route->uri(), '/');
        foreach (self::KEPT_PARAMETERS as $name) {
            $value = $route->parameter($name);
            if (is_string($value) && preg_match('/^[a-z0-9-]{1,60}$/', $value)) {
                $path = str_replace('{'.$name.'}', $value, $path);
            }
        }

        return mb_substr($path, 0, 255);
    }

    /** @return array{0: ?string, 1: string} [site d'où l'on vient, type de provenance] */
    private function origin(Request $request): array
    {
        $utm = $request->query('utm_source');
        if (is_string($utm) && preg_match('/^[\w.-]{1,40}$/', $utm)) {
            return [null, 'campagne:'.mb_strtolower(mb_substr($utm, 0, 31))];
        }

        $host = mb_strtolower((string) parse_url((string) $request->headers->get('referer'), PHP_URL_HOST));
        $host = preg_replace('/^www\./', '', $host);
        if ($host === '' || $host === preg_replace('/^www\./', '', mb_strtolower($request->getHost()))) {
            return [null, 'direct'];
        }

        $source = match (true) {
            (bool) preg_match('/(^|\.)(google|bing|duckduckgo|yahoo|ecosia|qwant|brave)\./', $host) => 'recherche',
            (bool) preg_match('/(^|\.)(facebook|fb|instagram|t\.co|x\.com|twitter|linkedin|reddit|tiktok|youtube|pinterest|threads)\b/', $host) => 'reseaux',
            (bool) preg_match('/mail\.|outlook\.|gmail/', $host) => 'courriel',
            default => 'site',
        };

        return [mb_substr($host, 0, 120), $source];
    }
}

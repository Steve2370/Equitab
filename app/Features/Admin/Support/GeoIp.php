<?php

namespace App\Features\Admin\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use MaxMind\Db\Reader;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Pays d'un visiteur, pour les statistiques du tableau de bord.
 *
 * 1. L'en-tête CF-IPCountry, quand le site passe par le proxy Cloudflare
 *    (nuage orange) avec « IP Geolocation » activé.
 * 2. Sinon, la base libre « IP to Country Lite » de DB-IP (CC BY 4.0),
 *    téléchargée chaque mois par equitab:update-geoip. Lecture locale :
 *    l'IP n'est envoyée à aucun service.
 *
 * Le pays ne sert qu'aux statistiques : jamais à une décision de sécurité.
 */
class GeoIp
{
    /** Plages IPv4 et IPv6 de Cloudflare (https://www.cloudflare.com/ips/). */
    private const CLOUDFLARE = [
        '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18',
        '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17',
        '162.158.0.0/15', '104.16.0.0/13', '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
        '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32',
        '2a06:98c0::/29', '2c0f:f248::/32',
    ];

    private ?Reader $reader = null;
    private bool $opened = false;

    public static function path(): string
    {
        return (string) (config('app.geoip_path') ?: storage_path('app/geoip/country.mmdb'));
    }

    public function country(Request $request): ?string
    {
        return Device::country($request) ?? $this->lookup($this->visitorIp($request));
    }

    /**
     * IP du visiteur pour la recherche du pays. Derrière Cloudflare sans
     * proxy de confiance configuré, Laravel voit l'IP de Cloudflare : on lit
     * alors CF-Connecting-IP, mais seulement si la requête vient vraiment
     * d'une adresse Cloudflare (sinon n'importe qui pourrait choisir son pays).
     */
    public function visitorIp(Request $request): ?string
    {
        $ip = Device::ip($request);
        $remote = (string) $request->server('REMOTE_ADDR');
        $connecting = (string) $request->header('CF-Connecting-IP');
        if ($connecting !== '' && filter_var($connecting, FILTER_VALIDATE_IP)
            && (IpUtils::checkIp($remote, self::CLOUDFLARE) || ($ip && IpUtils::checkIp($ip, self::CLOUDFLARE)))) {
            return $connecting;
        }

        return $ip;
    }

    public function lookup(?string $ip): ?string
    {
        if (! $ip || ! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return null;
        }
        $reader = $this->reader();
        if (! $reader) {
            return null;
        }
        try {
            $code = strtoupper((string) ($reader->get($ip)['country']['iso_code'] ?? ''));

            return preg_match('/^[A-Z]{2}$/', $code) ? $code : null;
        } catch (\Throwable $e) {
            Log::warning('GeoIP : '.$e->getMessage());

            return null;
        }
    }

    public function databaseDate(): ?string
    {
        return is_file(self::path()) ? date(DATE_ATOM, (int) filemtime(self::path())) : null;
    }

    private function reader(): ?Reader
    {
        if (! $this->opened) {
            $this->opened = true;
            try {
                $this->reader = is_file(self::path()) ? new Reader(self::path()) : null;
            } catch (\Throwable $e) {
                Log::warning('GeoIP : base illisible : '.$e->getMessage());
            }
        }

        return $this->reader;
    }
}

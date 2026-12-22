<?php

namespace App\Console\Commands;

use App\Features\Admin\Support\GeoIp;
use App\Models\AuditLog;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use MaxMind\Db\Reader;

/**
 * Télécharge la base libre « IP to Country Lite » de DB-IP (CC BY 4.0,
 * mise à jour chaque mois) qui donne le pays des visiteurs quand
 * Cloudflare n'envoie pas l'en-tête CF-IPCountry.
 */
class UpdateGeoIp extends Command
{
    protected $signature = 'equitab:update-geoip {--no-backfill : Ne pas compléter le pays des connexions récentes}';
    protected $description = 'Met à jour la base de pays des visiteurs (DB-IP Lite)';

    public function handle(): int
    {
        $path = GeoIp::path();
        File::ensureDirectoryExists(dirname($path));
        $temp = $path.'.tmp';

        $downloaded = false;
        foreach ([now(), now()->subMonthNoOverflow()] as $month) {
            $url = 'https://download.db-ip.com/free/dbip-country-lite-'.$month->format('Y-m').'.mmdb.gz';
            try {
                $response = Http::timeout(120)->get($url);
            } catch (\Throwable $e) {
                $this->warn("Téléchargement impossible : {$e->getMessage()}");
                continue;
            }
            if (! $response->successful()) {
                continue;
            }
            $data = @gzdecode($response->body());
            if ($data === false || ! $this->valid($data, $temp)) {
                $this->warn("Fichier invalide : {$url}");
                continue;
            }
            $downloaded = true;
            break;
        }

        if (! $downloaded) {
            File::delete($temp);
            $this->error('Base de pays non mise à jour (la précédente est gardée).');

            return self::FAILURE;
        }

        rename($temp, $path);
        $this->info('Base de pays à jour (IP Geolocation by DB-IP, https://db-ip.com).');

        if (! $this->option('no-backfill')) {
            $this->line('Connexions complétées : '.$this->backfill(new GeoIp));
        }

        return self::SUCCESS;
    }

    /** Écrit le fichier et vérifie qu'il se lit et connaît une adresse publique. */
    private function valid(string $data, string $temp): bool
    {
        File::put($temp, $data);
        try {
            $reader = new Reader($temp);
            $record = $reader->get('8.8.8.8');
            $reader->close();

            return preg_match('/^[A-Z]{2}$/', (string) ($record['country']['iso_code'] ?? '')) === 1;
        } catch (\Throwable) {
            return false;
        }
    }

    /** Complète le pays des lignes du journal qui ont encore leur IP (90 jours). */
    private function backfill(GeoIp $geo): int
    {
        $count = 0;
        AuditLog::query()
            ->whereNotNull('ip_address')
            ->where('created_at', '>=', Carbon::now()->subDays(90))
            ->orderBy('id')
            ->chunkById(500, function ($logs) use ($geo, &$count) {
                foreach ($logs as $log) {
                    $metadata = $log->metadata ?? [];
                    if (! empty($metadata['pays'])) {
                        continue;
                    }
                    $country = $geo->lookup($log->ip_address);
                    if ($country) {
                        $metadata['pays'] = $country;
                        $log->forceFill(['metadata' => $metadata])->saveQuietly();
                        $count++;
                    }
                }
            });

        return $count;
    }
}

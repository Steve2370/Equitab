<?php

namespace App\Features\Admin\Services;

use App\Features\Admin\Support\Device;
use App\Features\Admin\Support\GeoIp;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Journal des connexions et des actions (table audit_logs), affiché dans le
 * tableau de bord admin. Garde l'IP et l'appareil pour la sécurité ; la purge
 * quotidienne les efface après 90 jours (DataRetention). N'interrompt jamais
 * la requête : une erreur d'écriture est seulement consignée.
 */
final class ActivityLog
{
    /** Durée de conservation des IP et appareils (jours). */
    public const IP_DAYS = 90;

    public static function record(string $action, ?int $userId, array $details = [], ?Request $request = null): void
    {
        $request ??= app()->runningInConsole() && ! app()->runningUnitTests() ? null : request();

        try {
            $ua = (string) $request?->userAgent();
            $device = $ua !== '' ? Device::from($ua) : [];
            $details = array_filter($details + [
                'pays' => $request ? app(GeoIp::class)->country($request) : null,
                'appareil' => $device['device'] ?? null,
                'navigateur' => $device['browser'] ?? null,
                'systeme' => $device['os'] ?? null,
            ], fn ($v) => $v !== null && $v !== '' && $v !== []);

            DB::table('audit_logs')->insert([
                'user_id' => $userId,
                'action' => mb_substr($action, 0, 100),
                'ip_address' => $request ? Device::ip($request) : null,
                'user_agent' => $ua !== '' ? mb_substr($ua, 0, 255) : null,
                'metadata' => json_encode($details, JSON_UNESCAPED_UNICODE),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            if ($userId && $action === 'connexion.reussie') {
                DB::table('member_presence')->upsert(
                    [['user_id' => $userId, 'last_login_at' => now(), 'last_seen_at' => now()]],
                    ['user_id'], ['last_login_at', 'last_seen_at']
                );
            }
        } catch (\Throwable $e) {
            Log::warning('Journal admin : écriture impossible ('.$action.') : '.$e->getMessage());
        }
    }

    /** « jean.tremblay@gmail.com » → « je***@gmail.com » : assez pour repérer une attaque, pas plus. */
    public static function maskEmail(mixed $email): ?string
    {
        $email = is_scalar($email) ? trim((string) $email) : '';
        if ($email === '' || ! str_contains($email, '@')) {
            return null;
        }
        [$name, $domain] = explode('@', $email, 2);

        return mb_substr($name, 0, 2).'***@'.mb_substr($domain, 0, 60);
    }
}

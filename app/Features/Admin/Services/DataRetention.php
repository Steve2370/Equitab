<?php

namespace App\Features\Admin\Services;

use Illuminate\Support\Facades\DB;

/**
 * Durées de conservation (Loi 25 : ne garder les renseignements personnels que
 * le temps nécessaire). Planifiée chaque nuit (routes/console.php) ou à la
 * main : php artisan equitab:purge-insights
 *
 * - IP et appareils du journal : effacés après 90 jours ; l'événement reste
 *   (pour les graphiques), sans rien qui identifie l'appareil.
 * - Journal : supprimé après 13 mois.
 * - Visites (déjà anonymes) : supprimées après 25 mois.
 */
final class DataRetention
{
    /** @return array<string, int> */
    public static function run(): array
    {
        return [
            'journal_anonymise' => DB::table('audit_logs')
                ->where('created_at', '<', now()->subDays(ActivityLog::IP_DAYS))
                ->where(fn ($q) => $q->whereNotNull('ip_address')->orWhereNotNull('user_agent'))
                ->update(['ip_address' => null, 'user_agent' => null]),
            'journal_supprime' => DB::table('audit_logs')->where('created_at', '<', now()->subMonths(13))->delete(),
            'visites_supprimees' => DB::table('site_visits')->where('created_at', '<', now()->subMonths(25))->delete(),
        ];
    }
}

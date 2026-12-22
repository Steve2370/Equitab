<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use App\Features\Admin\Services\DataRetention;
use App\Jobs\RecalculateGroupPrices;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');
Schedule::command('equitab:renewal-reminders')->dailyAt('09:00');
Schedule::job(new RecalculateGroupPrices())->monthlyOn(1, '00:30');
Schedule::command('equitab:update-trust-scores')->daily();
Schedule::command('equitab:generate-sitemap')->daily();
// Filet de sécurité si le webhook Stripe ne joint jamais l'app (local/dev,
// ou une livraison manquée en prod) et que la confirmation front-end a
// échoué silencieusement : réactive les membres réellement payés côté
// Stripe mais restés bloqués "en attente" localement.
Schedule::command('equitab:reconcile-payments')->everyFifteenMinutes();
// Les jetons API expirent après 30 jours (config/sanctum.php) : on purge
// ceux qui sont expirés depuis plus de deux jours.
Schedule::command('sanctum:prune-expired --hours=48')->daily();

// Tableau de bord admin : efface les IP du journal après 90 jours, le journal
// après 13 mois et les visites anonymes après 25 mois (Loi 25).
Artisan::command('equitab:purge-insights', function () {
    foreach (DataRetention::run() as $operation => $rows) {
        $this->line("{$operation} : {$rows}");
    }
})->purpose('Applique les durées de conservation du tableau de bord admin');
Schedule::command('equitab:purge-insights')->dailyAt('03:40');

// Pays des visiteurs quand Cloudflare n'envoie pas CF-IPCountry : base libre
// DB-IP Lite, publiée au début de chaque mois.
Schedule::command('equitab:update-geoip')->monthlyOn(3, '04:10');

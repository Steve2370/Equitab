<?php

namespace App\Features\Admin\Controllers;

use App\Features\Admin\Services\ActivityLog;
use App\Features\Admin\Support\GeoIp;
use App\Features\Admin\Support\Device;
use App\Features\Admin\Support\Period;
use App\Features\Admin\Support\Sql;
use App\Features\Reports\Services\CurrencyReportService;
use App\Http\Controllers\Controller;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Tableau de bord admin : audience, membres, groupes, finances, connexions et
 * journal. Chaque indicateur de période est donné pour la période choisie ET
 * la période précédente de même durée, pour afficher la variation.
 *
 * Les montants restent en cents, par devise : jamais d'addition entre devises.
 */
class InsightsController extends Controller
{
    private const PER_PAGE = 50;

    // ── Vue d'ensemble ─────────────────────────────────────────────────────

    public function overview(Request $request, CurrencyReportService $reports): Response
    {
        $period = Period::fromRequest($request);

        return Inertia::render('Admin/Index', [
            // Repères de toujours (ancienne vue d'ensemble), par devise.
            'stats' => [
                'totalUsers' => User::count(),
                'totalPayments' => DB::table('payments')->where('status', 'completed')->count(),
                'paymentTotalsByCurrency' => $reports->completedPayments(\App\Models\Payment::query()),
            ],
            'period' => $period->describe(),
            'current' => $this->indicators(...$period->current()),
            'previous' => $this->indicators(...$period->previous()),
            'money' => [
                'current' => $this->money(...$period->current()),
                'previous' => $this->money(...$period->previous()),
            ],
            'series' => [
                'visiteurs' => $this->dailyVisitorsSeries($period),
                'pages_vues' => $period->series('site_visits', 'created_at'),
                'inscriptions' => $period->series('users', 'created_at'),
                'membres_actifs' => $this->activeMembersSeries($period),
                'connexions' => $period->series('audit_logs', 'created_at', 'COUNT(*)', 'action = ?', ['connexion.reussie']),
                'adhesions' => $period->series('group_members', 'created_at', 'COUNT(*)', "role = 'member'"),
                'paiements' => $period->series('payments', 'paid_at', 'COUNT(*)', "status = 'completed'"),
            ],
            'pages' => $this->topPages($period),
            'sources' => $this->breakdown($period, 'source', 'COUNT(DISTINCT session)', 8),
            'pays' => $this->breakdown($period, 'country', 'COUNT(DISTINCT visitor)', 8),
            'geoip' => is_file(GeoIp::path()),
            'appareils' => $this->breakdown($period, 'device', 'COUNT(DISTINCT session)', 4),
            'navigateurs' => $this->breakdown($period, 'browser', 'COUNT(DISTINCT session)', 6),
            'live' => $this->liveSummary(),
            'watch' => $this->watchList(),
        ]);
    }

    public function indicators(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $b = [$from, $to];

        $traffic = DB::selectOne('SELECT COUNT(*) AS views, COUNT(DISTINCT session) AS visits FROM site_visits WHERE created_at >= ? AND created_at < ?', $b);
        $sessions = DB::selectOne(
            'SELECT COUNT(*) AS n, SUM(CASE WHEN views = 1 THEN 1 ELSE 0 END) AS bounces, AVG(seconds) AS duration FROM (
                SELECT session, COUNT(*) AS views, '.Sql::seconds('MIN(created_at)', 'MAX(created_at)').' AS seconds
                FROM site_visits WHERE created_at >= ? AND created_at < ? GROUP BY session
            ) s', $b);
        // L'empreinte du visiteur change chaque jour : on additionne les uniques de chaque jour.
        $visitors = (int) DB::selectOne(
            'SELECT COALESCE(SUM(n), 0) AS total FROM (
                SELECT COUNT(DISTINCT visitor) AS n FROM site_visits
                WHERE created_at >= ? AND created_at < ? GROUP BY '.Sql::bucket('created_at', 'day').'
            ) d', $b)->total;
        $logins = DB::selectOne(
            "SELECT SUM(CASE WHEN action = 'connexion.reussie' THEN 1 ELSE 0 END) AS ok,
                    SUM(CASE WHEN action = 'connexion.echec' THEN 1 ELSE 0 END) AS failed
             FROM audit_logs WHERE created_at >= ? AND created_at < ?", $b);

        $count = fn (string $table, string $column, ?callable $where = null) => (int) DB::table($table)
            ->where($column, '>=', $from)->where($column, '<', $to)
            ->when($where, $where)->count();
        $visits = (int) $sessions->n;

        return [
            'visiteurs' => $visitors,
            'visites' => (int) $traffic->visits,
            'pages_vues' => (int) $traffic->views,
            'duree_moyenne' => $visits ? (int) round((float) $sessions->duration) : null,
            'taux_rebond' => $visits ? round($sessions->bounces / $visits, 4) : null,
            'inscriptions' => $count('users', 'created_at'),
            'membres_actifs' => $this->countActiveMembers($from, $to),
            'connexions' => (int) $logins->ok,
            'echecs_connexion' => (int) $logins->failed,
            'groupes_crees' => $count('groups', 'created_at'),
            'adhesions' => $count('group_members', 'created_at', fn ($q) => $q->where('role', 'member')),
            'departs' => $count('group_members', 'updated_at', fn ($q) => $q->where('role', 'member')->whereIn('status', ['left', 'kicked'])),
            'paiements_reussis' => $count('payments', 'paid_at', fn ($q) => $q->where('status', 'completed')),
            'paiements_echoues' => $count('payments', 'updated_at', fn ($q) => $q->where('status', 'failed')),
            'remboursements' => $count('payments', 'refunded_at'),
            'litiges' => $count('disputes', 'created_at'),
        ];
    }

    /** Volume, commissions et remboursements par devise (cents). */
    public function money(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $paid = DB::select(
            "SELECT currency, COUNT(*) AS n, COALESCE(SUM(amount), 0) AS volume, COALESCE(SUM(platform_fee_amount), 0) AS fees
             FROM payments WHERE status = 'completed' AND paid_at >= ? AND paid_at < ? GROUP BY currency ORDER BY currency",
            [$from, $to]
        );
        $refunded = DB::select(
            'SELECT currency, COUNT(*) AS n, COALESCE(SUM(amount), 0) AS amount
             FROM payments WHERE refunded_at >= ? AND refunded_at < ? GROUP BY currency',
            [$from, $to]
        );

        $rows = [];
        foreach ($paid as $p) {
            $rows[$p->currency] = ['currency' => $p->currency, 'payments' => (int) $p->n, 'volume' => (int) $p->volume, 'fees' => (int) $p->fees, 'refunds' => 0, 'refunded' => 0];
        }
        foreach ($refunded as $r) {
            $rows[$r->currency] ??= ['currency' => $r->currency, 'payments' => 0, 'volume' => 0, 'fees' => 0, 'refunds' => 0, 'refunded' => 0];
            $rows[$r->currency]['refunds'] = (int) $r->n;
            $rows[$r->currency]['refunded'] = (int) $r->amount;
        }
        ksort($rows);

        return array_values($rows);
    }

    /** Ce qui demande une action, toutes périodes confondues. */
    private function watchList(): array
    {
        return [
            'litiges_ouverts' => DB::table('disputes')->whereIn('status', ['open', 'under_review'])->count(),
            'paiements_echoues_7j' => DB::table('payments')->where('status', 'failed')->where('updated_at', '>=', now()->subDays(7))->count(),
            'membres_en_attente' => DB::table('group_members')->where('status', 'pending_payment')->where('created_at', '<', now()->subDay())->count(),
            'proprietaires_sans_stripe' => DB::table('users')->whereNull('deleted_at')
                ->whereIn('id', DB::table('groups')->whereNull('deleted_at')->whereIn('status', ['open', 'full'])->select('owner_id'))
                ->where(fn ($q) => $q->whereNull('stripe_connect_status')->orWhere('stripe_connect_status', '!=', 'active'))
                ->count(),
            'comptes_suspendus' => DB::table('users')->whereNull('deleted_at')->where('status', 'suspended')
                ->where(fn ($q) => $q->whereNull('suspended_until')->orWhere('suspended_until', '>', now()))->count(),
            'ip_suspectes_24h' => count(DB::select(
                "SELECT ip_address FROM audit_logs WHERE action = 'connexion.echec' AND ip_address IS NOT NULL AND created_at >= ?
                 GROUP BY ip_address HAVING COUNT(*) >= 5", [now()->subDay()])),
        ];
    }

    /** Membres ayant fait quelque chose : connexion, action, message, paiement ou adhésion. */
    private const ACTIVITY_SQL = <<<'SQL'
        SELECT user_id, created_at AS moment FROM audit_logs WHERE user_id IS NOT NULL AND created_at >= ? AND created_at < ?
        UNION ALL SELECT sender_id, created_at FROM messages WHERE created_at >= ? AND created_at < ?
        UNION ALL SELECT user_id, paid_at FROM payments WHERE status = 'completed' AND paid_at >= ? AND paid_at < ?
        UNION ALL SELECT user_id, created_at FROM group_members WHERE created_at >= ? AND created_at < ?
    SQL;

    /** Requête des moments d'activité des membres (réutilisée par l'export Excel). */
    public static function activitySql(): string
    {
        return self::ACTIVITY_SQL;
    }

    public static function activityBindings(\DateTimeInterface $from, \DateTimeInterface $to): array
    {
        return array_merge(...array_fill(0, 4, [$from, $to]));
    }

    private function countActiveMembers(\DateTimeInterface $from, \DateTimeInterface $to): int
    {
        return (int) DB::selectOne('SELECT COUNT(DISTINCT user_id) AS n FROM ('.self::ACTIVITY_SQL.') a', self::activityBindings($from, $to))->n;
    }

    private function activeMembersSeries(Period $period): array
    {
        return $period->fill(DB::select(
            'SELECT '.Sql::bucket('moment', $period->unit).' AS bucket, COUNT(DISTINCT user_id) AS value FROM ('.self::ACTIVITY_SQL.') a GROUP BY 1',
            self::activityBindings(...$period->current())
        ));
    }

    private function dailyVisitorsSeries(Period $period): array
    {
        if ($period->unit === 'month') {
            // Somme des uniques de chaque jour, regroupée par mois.
            return $period->fill(DB::select(
                'SELECT bucket, SUM(n) AS value FROM (
                    SELECT '.Sql::bucket('MIN(created_at)', 'month').' AS bucket, COUNT(DISTINCT visitor) AS n
                    FROM site_visits WHERE created_at >= ? AND created_at < ? GROUP BY '.Sql::bucket('created_at', 'day').'
                 ) d GROUP BY bucket', $period->current()));
        }

        return $period->series('site_visits', 'created_at', 'COUNT(DISTINCT visitor)');
    }

    private function topPages(Period $period): array
    {
        $rows = DB::select(
            'SELECT path, COUNT(*) AS views, COUNT(DISTINCT visitor) AS visitors FROM site_visits
             WHERE created_at >= ? AND created_at < ? GROUP BY path ORDER BY views DESC LIMIT 12',
            $period->current()
        );

        return array_map(fn ($r) => ['path' => $r->path, 'name' => self::pageName($r->path), 'views' => (int) $r->views, 'visitors' => (int) $r->visitors], $rows);
    }

    /** Nom lisible d'une page, d'après le modèle de route enregistré. */
    public static function pageName(string $path): string
    {
        $fixed = [
            '/' => 'Accueil', '/services' => 'Catalogue des services', '/login' => 'Connexion', '/register' => 'Inscription',
            '/forgot-password' => 'Mot de passe oublié', '/reset-password/{token}' => 'Nouveau mot de passe',
            '/verify-email' => 'Vérification du courriel', '/dashboard' => 'Mon espace', '/dashboard/subscriptions' => 'Mes abonnements',
            '/dashboard/payments' => 'Mes paiements', '/dashboard/profile' => 'Mon profil', '/dashboard/preferences' => 'Préférences',
            '/dashboard/chat' => 'Messagerie', '/dashboard/groups/create' => 'Créer un groupe', '/dashboard/groups/drafts/{draft}' => 'Brouillon de groupe',
            '/dashboard/groups/{group}/access' => 'Accès au service', '/invite/{token}' => 'Invitation', '/invite/{token}/continue' => 'Invitation (suite)',
            '/payment/success' => 'Paiement confirmé', '/conditions' => 'Conditions', '/confidentialite' => 'Confidentialité', '/charte' => 'Charte de confiance',
        ];
        if (isset($fixed[$path])) {
            return $fixed[$path];
        }
        if (preg_match('#^/groups/service/([a-z0-9-]+)$#', $path, $m)) {
            return 'Groupes '.ucwords(str_replace('-', ' ', $m[1]));
        }

        return $path;
    }

    private function breakdown(Period $period, string $column, string $measure, int $limit): array
    {
        // $column et $measure sont des constantes de ce contrôleur.
        $rows = DB::select(
            "SELECT COALESCE({$column}, '?') AS label, {$measure} AS value FROM site_visits
             WHERE created_at >= ? AND created_at < ? GROUP BY 1 ORDER BY 2 DESC",
            $period->current()
        );

        return self::topWithOthers(array_map(fn ($r) => ['label' => (string) $r->label, 'value' => (int) $r->value], $rows), $limit);
    }

    private static function topWithOthers(array $rows, int $limit): array
    {
        $head = array_slice($rows, 0, $limit);
        $rest = array_sum(array_column(array_slice($rows, $limit), 'value'));
        if ($rest > 0) {
            $head[] = ['label' => 'Autres', 'value' => $rest];
        }

        return $head;
    }

    // ── En direct ──────────────────────────────────────────────────────────

    private function liveSummary(): array
    {
        return [
            'visiteurs' => (int) DB::table('site_visits')->where('created_at', '>=', now()->subMinutes(5))->distinct()->count('visitor'),
            'membres' => (int) DB::table('member_presence as p')->join('users as u', 'u.id', '=', 'p.user_id')
                ->whereNull('u.deleted_at')->where('p.last_seen_at', '>=', now()->subMinutes(5))->count(),
        ];
    }

    public function live(): Response
    {
        $since = now()->subMinutes(5);
        $start = now()->subMinutes(29)->startOfMinute();

        $pages = DB::select(
            'SELECT path, COUNT(DISTINCT visitor) AS visitors FROM site_visits WHERE created_at >= ? GROUP BY path ORDER BY visitors DESC LIMIT 8',
            [$since]
        );
        $perMinute = [];
        foreach (DB::table('site_visits')->where('created_at', '>=', $start)->pluck('created_at') as $moment) {
            $key = CarbonImmutable::parse($moment, 'UTC')->tz(Sql::timezone())->format('H:i');
            $perMinute[$key] = ($perMinute[$key] ?? 0) + 1;
        }
        $series = [];
        for ($m = CarbonImmutable::instance($start)->tz(Sql::timezone()); $m <= now(); $m = $m->addMinute()) {
            $series[] = ['key' => $m->format('H:i'), 'value' => $perMinute[$m->format('H:i')] ?? 0];
        }

        return Inertia::render('Admin/Live', [
            'summary' => $this->liveSummary() + [
                'pages_30min' => array_sum(array_column($series, 'value')),
            ],
            'pages' => array_map(fn ($p) => ['path' => $p->path, 'name' => self::pageName($p->path), 'visitors' => (int) $p->visitors], $pages),
            'members' => DB::table('member_presence as p')->join('users as u', 'u.id', '=', 'p.user_id')
                ->whereNull('u.deleted_at')->where('p.last_seen_at', '>=', now()->subMinutes(15))
                ->orderByDesc('p.last_seen_at')->limit(30)->get(['u.id', 'u.name', 'u.email', 'u.avatar', 'p.last_seen_at'])
                ->map(fn ($u) => ['id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'avatar' => $u->avatar, 'seenAt' => self::iso($u->last_seen_at)]),
            'perMinute' => $series,
            'actions' => $this->formatLog(DB::table('audit_logs as a')->leftJoin('users as u', 'u.id', '=', 'a.user_id')
                ->select('a.*', 'u.name as user_name')->orderByDesc('a.id')->limit(15)->get()),
        ]);
    }

    // ── Audience ───────────────────────────────────────────────────────────

    public function audience(): Response
    {
        $today = CarbonImmutable::now(Sql::timezone())->startOfDay();
        $tomorrow = $today->addDay();
        $u = fn (CarbonImmutable $t) => $t->utc();

        $daily = (new Period('30j'))->fill(DB::select(
            'SELECT '.Sql::bucket('moment', 'day').' AS bucket, COUNT(DISTINCT user_id) AS value FROM ('.self::ACTIVITY_SQL.') a GROUP BY 1',
            self::activityBindings($u($today->subDays(29)), $u($tomorrow))
        ));
        $day = $this->countActiveMembers($u($today), $u($tomorrow));
        $month = $this->countActiveMembers($u($today->subDays(29)), $u($tomorrow));

        $users = fn () => DB::table('users')->whereNull('deleted_at');

        return Inertia::render('Admin/Audience', [
            'active' => [
                'jour' => $day,
                'semaine' => $this->countActiveMembers($u($today->subDays(6)), $u($tomorrow)),
                'mois' => $month,
                'fidelite' => $month ? round($day / $month, 4) : null,
                'quotidiens' => $daily,
            ],
            'cohorts' => $this->cohorts(),
            'heatmap' => $this->heatmap(),
            'members' => [
                'total' => $users()->count(),
                'courriel_verifie' => $users()->whereNotNull('email_verified_at')->count(),
                'identite_verifiee' => $users()->where('identity_status', 'verified')->count(),
                'proprietaires' => $users()->whereIn('id', DB::table('groups')->whereNull('deleted_at')->select('owner_id'))->count(),
                'stripe_actif' => $users()->where('stripe_connect_status', 'active')->count(),
                'avec_google' => $users()->whereIn('id', DB::table('oauth_providers')->select('user_id'))->count(),
                'membres_actifs_groupe' => (int) DB::table('group_members')->where('status', 'active')->distinct()->count('user_id'),
                'suspendus' => $users()->where('status', 'suspended')->count(),
                // Inscrits depuis plus d'une semaine, jamais revenus après le jour de l'inscription.
                'jamais_revenus' => $users()->where('created_at', '<', now()->subDays(7))
                    ->whereNotExists(fn ($q) => $q->from('member_presence as p')->whereColumn('p.user_id', 'users.id')
                        ->whereRaw(Sql::seconds('users.created_at', 'p.last_seen_at').' >= 86400'))
                    ->count(),
            ],
            'mostActive' => array_map(fn ($r) => ['id' => (int) $r->id, 'name' => $r->name, 'actions' => (int) $r->actions], DB::select(
                'SELECT u.id, u.name, COUNT(*) AS actions FROM ('.self::ACTIVITY_SQL.') a
                 JOIN users u ON u.id = a.user_id WHERE u.is_admin = false AND u.deleted_at IS NULL
                 GROUP BY u.id, u.name ORDER BY actions DESC LIMIT 10',
                self::activityBindings($u($today->subDays(29)), $u($tomorrow))
            )),
            'signups' => (new Period('90j'))->series('users', 'created_at'),
        ]);
    }

    /**
     * Rétention des inscrits : pour chaque semaine d'inscription (8 dernières),
     * la part des membres encore actifs 1, 2, … 7 semaines plus tard.
     */
    private function cohorts(): array
    {
        $tz = Sql::timezone();
        $monday = CarbonImmutable::now($tz)->startOfWeek();
        $first = $monday->subWeeks(7);

        $signups = DB::table('users')->whereNull('deleted_at')->where('created_at', '>=', $first->utc())->get(['id', 'created_at']);
        if ($signups->isEmpty()) {
            return [];
        }
        $week = fn ($moment) => CarbonImmutable::parse($moment, 'UTC')->tz($tz)->startOfWeek()->format('Y-m-d');

        $active = [];
        $rows = DB::select('SELECT DISTINCT user_id, moment FROM ('.self::ACTIVITY_SQL.') a', self::activityBindings($first->utc(), now()));
        foreach ($rows as $r) {
            $active[$r->user_id][$week($r->moment)] = true;
        }

        $groups = [];
        foreach ($signups as $s) {
            $groups[$week($s->created_at)][] = (int) $s->id;
        }
        ksort($groups);

        $result = [];
        foreach ($groups as $start => $ids) {
            $begin = CarbonImmutable::parse($start, $tz);
            $elapsed = (int) $begin->diffInWeeks($monday);
            $rates = [];
            for ($k = 1; $k <= min($elapsed, 7); $k++) {
                $key = $begin->addWeeks($k)->format('Y-m-d');
                $rates[] = round(count(array_filter($ids, fn ($id) => isset($active[$id][$key]))) / count($ids), 4);
            }
            $result[] = ['week' => $start, 'signups' => count($ids), 'retention' => $rates];
        }

        return $result;
    }

    /** Pages vues par jour de la semaine × heure, sur 30 jours (0 = lundi). */
    private function heatmap(): array
    {
        $rows = DB::select(
            'SELECT '.Sql::weekday('created_at').' AS wd, '.Sql::hour('created_at').' AS h, COUNT(*) AS n
             FROM site_visits WHERE created_at >= ? GROUP BY 1, 2', [now()->subDays(30)]
        );
        $grid = array_fill(0, 7, array_fill(0, 24, 0));
        foreach ($rows as $r) {
            $grid[(int) $r->wd][(int) $r->h] = (int) $r->n;
        }

        return $grid;
    }

    // ── Groupes et services ────────────────────────────────────────────────

    public function activity(Request $request): Response
    {
        $period = Period::fromRequest($request);
        [$from, $to] = $period->current();

        $services = DB::select(
            "SELECT s.id, s.name, s.slug,
                    COUNT(DISTINCT g.id) AS groups_total,
                    COUNT(DISTINCT CASE WHEN g.status = 'open' THEN g.id END) AS groups_open,
                    COUNT(DISTINCT CASE WHEN g.status = 'full' THEN g.id END) AS groups_full,
                    COALESCE(SUM(CASE WHEN g.status IN ('open', 'full') THEN g.current_members END), 0) AS seats_taken,
                    COALESCE(SUM(CASE WHEN g.status IN ('open', 'full') THEN g.max_members END), 0) AS seats_total
             FROM subscriptions s JOIN groups g ON g.subscription_id = s.id AND g.deleted_at IS NULL
             GROUP BY s.id, s.name, s.slug ORDER BY groups_total DESC"
        );
        $joins = DB::table('group_members as m')->join('groups as g', 'g.id', '=', 'm.group_id')
            ->where('m.role', 'member')->where('m.created_at', '>=', $from)->where('m.created_at', '<', $to)
            ->groupBy('g.subscription_id')->selectRaw('g.subscription_id AS id, COUNT(*) AS n')->pluck('n', 'id');
        $leaves = DB::table('group_members as m')->join('groups as g', 'g.id', '=', 'm.group_id')
            ->whereIn('m.status', ['left', 'kicked'])->where('m.updated_at', '>=', $from)->where('m.updated_at', '<', $to)
            ->groupBy('g.subscription_id')->selectRaw('g.subscription_id AS id, COUNT(*) AS n')->pluck('n', 'id');

        $statuses = DB::table('groups')->whereNull('deleted_at')->groupBy('status')->selectRaw('status AS label, COUNT(*) AS value')
            ->orderByDesc('value')->get()->map(fn ($r) => ['label' => $r->label, 'value' => (int) $r->value]);
        $members = DB::table('group_members')->where('role', 'member')->groupBy('status')->selectRaw('status AS label, COUNT(*) AS value')
            ->orderByDesc('value')->get()->map(fn ($r) => ['label' => $r->label, 'value' => (int) $r->value]);

        $activeMembers = (int) DB::table('group_members')->where('role', 'member')->where('status', 'active')->count();
        $leftInPeriod = (int) DB::table('group_members')->where('role', 'member')->whereIn('status', ['left', 'kicked'])
            ->where('updated_at', '>=', $from)->where('updated_at', '<', $to)->count();

        return Inertia::render('Admin/Activity', [
            'period' => $period->describe(),
            'totals' => [
                'groupes_actifs' => DB::table('groups')->whereNull('deleted_at')->whereIn('status', ['open', 'full'])->count(),
                'places_libres' => (int) DB::table('groups')->whereNull('deleted_at')->where('status', 'open')->sum(DB::raw('max_members - current_members')),
                'membres_actifs' => $activeMembers,
                'taux_depart' => ($activeMembers + $leftInPeriod) ? round($leftInPeriod / ($activeMembers + $leftInPeriod), 4) : null,
                'brouillons' => DB::table('group_drafts')->whereNull('deleted_at')->where('status', 'draft')->count(),
                'brouillons_publies' => DB::table('group_drafts')->where('status', 'published')->where('updated_at', '>=', $from)->where('updated_at', '<', $to)->count(),
            ],
            'current' => $this->groupIndicators($from, $to),
            'previous' => $this->groupIndicators(...$period->previous()),
            'series' => [
                'groupes' => $period->series('groups', 'created_at'),
                'adhesions' => $period->series('group_members', 'created_at', 'COUNT(*)', "role = 'member'"),
                'departs' => $period->series('group_members', 'updated_at', 'COUNT(*)', "status IN ('left', 'kicked')"),
            ],
            'services' => array_map(fn ($s) => [
                'id' => (int) $s->id,
                'name' => $s->name,
                'slug' => $s->slug,
                'groups' => (int) $s->groups_total,
                'open' => (int) $s->groups_open,
                'full' => (int) $s->groups_full,
                'fill' => $s->seats_total ? round($s->seats_taken / $s->seats_total, 4) : null,
                'joins' => (int) ($joins[$s->id] ?? 0),
                'leaves' => (int) ($leaves[$s->id] ?? 0),
            ], $services),
            'groupStatuses' => $statuses,
            'memberStatuses' => $members,
            'recentGroups' => DB::table('groups as g')->leftJoin('users as u', 'u.id', '=', 'g.owner_id')
                ->leftJoin('subscriptions as s', 's.id', '=', 'g.subscription_id')->whereNull('g.deleted_at')
                ->orderByDesc('g.id')->limit(8)
                ->get(['g.id', 'g.name', 'g.status', 'g.current_members', 'g.max_members', 'g.created_at', 's.name as service', 'u.id as owner_id', 'u.name as owner_name'])
                ->map(fn ($g) => [
                    'id' => $g->id, 'name' => $g->name, 'status' => $g->status, 'service' => $g->service,
                    'members' => (int) $g->current_members, 'max' => (int) $g->max_members, 'createdAt' => self::iso($g->created_at),
                    'owner' => $g->owner_id ? ['id' => $g->owner_id, 'name' => $g->owner_name] : null,
                ]),
        ]);
    }

    private function groupIndicators(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $between = fn ($q, string $col) => $q->where($col, '>=', $from)->where($col, '<', $to);

        return [
            'groupes_crees' => $between(DB::table('groups'), 'created_at')->count(),
            'groupes_fermes' => $between(DB::table('groups'), 'updated_at')->where('status', 'closed')->count(),
            'adhesions' => $between(DB::table('group_members'), 'created_at')->where('role', 'member')->count(),
            'departs' => $between(DB::table('group_members'), 'updated_at')->where('role', 'member')->whereIn('status', ['left', 'kicked'])->count(),
            'acces_partages' => $between(DB::table('audit_logs'), 'created_at')->where('action', 'acces.partage')->count(),
            'messages' => $between(DB::table('messages'), 'created_at')->count(),
        ];
    }

    // ── Finances ───────────────────────────────────────────────────────────

    public function finances(Request $request): Response
    {
        $period = Period::fromRequest($request);
        [$from, $to] = $period->current();

        $currencies = DB::table('payments')->distinct()->orderBy('currency')->pluck('currency')->all();
        $series = [];
        foreach ($currencies as $currency) {
            $series[$currency] = [
                'volume' => $period->series('payments', 'paid_at', 'COALESCE(SUM(amount), 0)', "status = 'completed' AND currency = ?", [$currency]),
                'fees' => $period->series('payments', 'paid_at', 'COALESCE(SUM(platform_fee_amount), 0)', "status = 'completed' AND currency = ?", [$currency]),
            ];
        }

        $failed = fn (CarbonImmutable $a, CarbonImmutable $b) => DB::table('payments')->where('status', 'failed')->where('updated_at', '>=', $a)->where('updated_at', '<', $b)->count();
        $completed = fn (CarbonImmutable $a, CarbonImmutable $b) => DB::table('payments')->where('status', 'completed')->where('paid_at', '>=', $a)->where('paid_at', '<', $b)->count();

        return Inertia::render('Admin/Finances', [
            'period' => $period->describe(),
            'current' => $this->money($from, $to),
            'previous' => $this->money(...$period->previous()),
            'attempts' => [
                'current' => ['completed' => $completed($from, $to), 'failed' => $failed($from, $to)],
                'previous' => ['completed' => $completed(...$period->previous()), 'failed' => $failed(...$period->previous())],
            ],
            'series' => $series,
            // Parts mensuelles des membres actifs : ce que la plateforme encaisse chaque mois si rien ne change.
            'recurring' => DB::table('group_members as m')->join('groups as g', 'g.id', '=', 'm.group_id')
                ->where('m.status', 'active')->where('m.role', 'member')->whereNull('g.deleted_at')->whereIn('g.status', ['open', 'full'])
                ->groupBy('g.currency')->orderBy('g.currency')
                ->selectRaw('g.currency AS currency, COUNT(*) AS members, COALESCE(SUM(m.share_amount), 0) AS amount')
                ->get()->map(fn ($r) => ['currency' => $r->currency, 'members' => (int) $r->members, 'amount' => (int) $r->amount]),
            'disputes' => [
                'reasons' => DB::table('disputes')->where('created_at', '>=', $from)->where('created_at', '<', $to)
                    ->groupBy('reason')->selectRaw('reason AS label, COUNT(*) AS value')->orderByDesc('value')->get()
                    ->map(fn ($r) => ['label' => $r->label, 'value' => (int) $r->value]),
                'statuses' => DB::table('disputes')->groupBy('status')->selectRaw('status AS label, COUNT(*) AS value')->orderByDesc('value')->get()
                    ->map(fn ($r) => ['label' => $r->label, 'value' => (int) $r->value]),
                'resolution_hours' => ($h = DB::table('disputes')->whereNotNull('resolved_at')->whereColumn('resolved_at', '>=', 'created_at')->where('resolved_at', '>=', $from)->where('resolved_at', '<', $to)
                    ->avg(DB::raw(Sql::seconds('created_at', 'resolved_at').' / 3600'))) !== null ? round((float) $h, 1) : null,
            ],
            'failures' => DB::table('payments as p')->leftJoin('users as u', 'u.id', '=', 'p.user_id')->leftJoin('groups as g', 'g.id', '=', 'p.group_id')
                ->where('p.status', 'failed')->orderByDesc('p.updated_at')->limit(10)
                ->get(['p.id', 'p.amount', 'p.currency', 'p.retry_count', 'p.updated_at', 'u.id as user_id', 'u.name as user_name', 'g.name as group_name'])
                ->map(fn ($p) => [
                    'id' => $p->id, 'amount' => (int) $p->amount, 'currency' => $p->currency, 'retries' => (int) $p->retry_count,
                    'date' => self::iso($p->updated_at), 'group' => $p->group_name,
                    'user' => $p->user_id ? ['id' => $p->user_id, 'name' => $p->user_name] : null,
                ]),
        ]);
    }

    // ── Connexions ─────────────────────────────────────────────────────────

    public function logins(Request $request): Response
    {
        $period = Period::fromRequest($request);
        $b = $period->current();

        $summary = DB::selectOne(
            "SELECT SUM(CASE WHEN action = 'connexion.reussie' THEN 1 ELSE 0 END) AS ok,
                    SUM(CASE WHEN action = 'connexion.echec' THEN 1 ELSE 0 END) AS failed,
                    COUNT(DISTINCT CASE WHEN action = 'connexion.reussie' THEN user_id END) AS accounts,
                    COUNT(DISTINCT ip_address) AS ips
             FROM audit_logs WHERE action IN ('connexion.reussie', 'connexion.echec') AND created_at >= ? AND created_at < ?", $b);

        $methods = DB::select(
            'SELECT COALESCE('.Sql::json('metadata', 'methode')." , '?') AS label, COUNT(*) AS value FROM audit_logs
             WHERE action = 'connexion.reussie' AND created_at >= ? AND created_at < ? GROUP BY 1 ORDER BY 2 DESC", $b);
        $reasons = DB::select(
            'SELECT COALESCE('.Sql::json('metadata', 'raison')." , '?') AS label, COUNT(*) AS value FROM audit_logs
             WHERE action = 'connexion.echec' AND created_at >= ? AND created_at < ? GROUP BY 1 ORDER BY 2 DESC", $b);

        // IP qui échouent souvent : tentatives de mot de passe probables.
        $suspects = DB::select(
            'SELECT a.ip_address AS ip, COUNT(*) AS failures,
                    COUNT(DISTINCT COALESCE(CAST(a.user_id AS VARCHAR(20)), '.Sql::json('a.metadata', 'courriel').')) AS targets,
                    MAX(a.created_at) AS last_at, MAX('.Sql::json('a.metadata', 'pays').") AS country,
                    (SELECT COUNT(*) FROM audit_logs r WHERE r.ip_address = a.ip_address AND r.action = 'connexion.reussie'
                        AND r.created_at >= ? AND r.created_at < ?) AS successes
             FROM audit_logs a
             WHERE a.action = 'connexion.echec' AND a.ip_address IS NOT NULL AND a.created_at >= ? AND a.created_at < ?
             GROUP BY a.ip_address HAVING COUNT(*) >= 3 ORDER BY failures DESC LIMIT 15", [...$b, ...$b]);

        $query = DB::table('audit_logs as a')->leftJoin('users as u', 'u.id', '=', 'a.user_id')
            ->whereIn('a.action', ['connexion.reussie', 'connexion.echec'])
            ->where('a.created_at', '>=', $b[0])->where('a.created_at', '<', $b[1]);
        $status = self::param($request, 'statut');
        if (in_array($status, ['reussie', 'echec'], true)) {
            $query->where('a.action', 'connexion.'.$status);
        }
        $this->search($query, self::param($request, 'q'));
        [$rows, $pagination] = $this->paginate($query, $request);

        $ok = (int) $summary->ok;
        $failed = (int) $summary->failed;

        return Inertia::render('Admin/Logins', [
            'period' => $period->describe(),
            'filters' => ['statut' => $status, 'q' => self::param($request, 'q')],
            'summary' => [
                'reussies' => $ok,
                'echecs' => $failed,
                'comptes' => (int) $summary->accounts,
                'ips' => (int) $summary->ips,
                'taux_echec' => ($ok + $failed) ? round($failed / ($ok + $failed), 4) : null,
            ],
            'methods' => array_map(fn ($m) => ['label' => (string) $m->label, 'value' => (int) $m->value], $methods),
            'reasons' => array_map(fn ($m) => ['label' => (string) $m->label, 'value' => (int) $m->value], $reasons),
            'series' => [
                'reussies' => $period->series('audit_logs', 'created_at', 'COUNT(*)', 'action = ?', ['connexion.reussie']),
                'echecs' => $period->series('audit_logs', 'created_at', 'COUNT(*)', 'action = ?', ['connexion.echec']),
            ],
            'suspects' => array_map(fn ($s) => [
                'ip' => $s->ip, 'failures' => (int) $s->failures, 'targets' => (int) $s->targets, 'successes' => (int) $s->successes,
                'country' => $s->country, 'lastAt' => self::iso($s->last_at),
            ], $suspects),
            'entries' => $this->formatLog($rows),
            'pagination' => $pagination,
        ]);
    }

    // ── Journal ────────────────────────────────────────────────────────────

    public const CATEGORIES = ['connexion', 'compte', 'groupe', 'acces', 'paiement', 'litige', 'admin'];

    public function journal(Request $request): Response
    {
        $query = DB::table('audit_logs as a')->leftJoin('users as u', 'u.id', '=', 'a.user_id');

        $category = self::param($request, 'categorie');
        if (in_array($category, self::CATEGORIES, true)) {
            $query->where(fn ($q) => $q->where('a.action', 'like', $category.'.%')
                ->when($category === 'connexion', fn ($q) => $q->orWhere('a.action', 'deconnexion')));
        }
        $member = self::param($request, 'membre');
        if (preg_match('/^[1-9]\d{0,9}$/', $member)) {
            $query->where('a.user_id', (int) $member);
        }
        $this->search($query, self::param($request, 'q'));
        [$rows, $pagination] = $this->paginate($query, $request);

        return Inertia::render('Admin/Journal', [
            'filters' => ['categorie' => $category, 'membre' => $member, 'q' => self::param($request, 'q')],
            'categories' => self::CATEGORIES,
            'entries' => $this->formatLog($rows),
            'pagination' => $pagination,
        ]);
    }

    // ── Fiche d'un membre ──────────────────────────────────────────────────

    public function member(Request $request, int $user): Response
    {
        $u = User::withTrashed()->with('oauthProviders')->find($user);
        abort_if(! $u, 404);

        $presence = DB::table('member_presence')->where('user_id', $u->id)->first();

        $ips = DB::select(
            "SELECT ip_address AS ip, COUNT(*) AS events, MIN(created_at) AS first_at, MAX(created_at) AS last_at,
                    MAX(".Sql::json('metadata', 'pays').") AS country,
                    SUM(CASE WHEN action = 'connexion.echec' THEN 1 ELSE 0 END) AS failures
             FROM audit_logs WHERE user_id = ? AND ip_address IS NOT NULL
             GROUP BY ip_address ORDER BY last_at DESC LIMIT 20", [$u->id]);

        // Autres comptes vus avec les mêmes IP (comptes multiples, appareil partagé).
        $others = [];
        if ($ips) {
            DB::table('audit_logs as a')->join('users as o', 'o.id', '=', 'a.user_id')
                ->whereIn('a.ip_address', array_column($ips, 'ip'))->where('a.user_id', '!=', $u->id)
                ->where('a.action', 'not like', 'admin.%')
                ->distinct()->limit(50)->get(['a.ip_address', 'o.id', 'o.name'])
                ->each(function ($r) use (&$others) {
                    $others[$r->ip_address][] = ['id' => $r->id, 'name' => $r->name];
                });
        }

        $devices = DB::select(
            'SELECT '.Sql::json('metadata', 'appareil').' AS device, '.Sql::json('metadata', 'navigateur').' AS browser, '
            .Sql::json('metadata', 'systeme').' AS os, COUNT(*) AS events, MAX(created_at) AS last_at
             FROM audit_logs WHERE user_id = ? AND user_agent IS NOT NULL GROUP BY 1, 2, 3 ORDER BY last_at DESC LIMIT 10', [$u->id]);

        $payments = DB::table('payments')->where('user_id', $u->id);
        $memberships = DB::table('group_members as m')->join('groups as g', 'g.id', '=', 'm.group_id')
            ->leftJoin('subscriptions as s', 's.id', '=', 'g.subscription_id')->where('m.user_id', $u->id)
            ->orderByDesc('m.created_at')->limit(20)
            ->get(['g.id', 'g.name', 'g.status as group_status', 'g.currency', 'g.deleted_at', 'm.role', 'm.status', 'm.share_amount', 'm.created_at', 's.name as service'])
            ->map(fn ($m) => [
                'id' => $m->id, 'name' => $m->name, 'service' => $m->service, 'role' => $m->role, 'status' => $m->status,
                'groupStatus' => $m->deleted_at ? 'deleted' : $m->group_status, 'share' => $m->share_amount !== null ? (int) $m->share_amount : null,
                'currency' => $m->currency, 'joinedAt' => self::iso($m->created_at),
            ]);

        $events = DB::table('audit_logs as a')->leftJoin('users as u', 'u.id', '=', 'a.user_id')
            ->where('a.user_id', $u->id)->select('a.*', 'u.name as user_name')->orderByDesc('a.id')->limit(60)->get();

        // Noté après la lecture : la consultation de l'admin ne doit pas
        // apparaître comme un « autre compte vu avec la même IP ».
        ActivityLog::record('admin.fiche_consultee', $request->user()?->id, ['user' => $u->id], $request);

        return Inertia::render('Admin/Member', [
            'member' => [
                'id' => $u->id,
                'name' => $u->name,
                'email' => $u->email,
                'avatar' => $u->avatar,
                'isAdmin' => (bool) $u->is_admin,
                'status' => $u->status,
                'isSuspended' => $u->isSuspended(),
                'suspendedUntil' => self::iso($u->suspended_until),
                'suspensionReason' => $u->suspension_reason,
                'createdAt' => self::iso($u->created_at),
                'deletedAt' => self::iso($u->deleted_at),
                'lastLoginAt' => self::iso($presence?->last_login_at),
                'lastSeenAt' => self::iso($presence?->last_seen_at),
                'emailVerified' => $u->email_verified_at !== null,
                'identityStatus' => $u->identity_status,
                'connectStatus' => $u->stripe_connect_status,
                'trustScore' => $u->trust_score !== null ? (float) $u->trust_score : null,
                'country' => $u->market_country ?? $u->country,
                'providers' => $u->oauthProviders->pluck('provider')->values(),
            ],
            'figures' => [
                'groupes_possedes' => DB::table('groups')->where('owner_id', $u->id)->whereNull('deleted_at')->count(),
                'adhesions_actives' => DB::table('group_members')->where('user_id', $u->id)->where('role', 'member')->where('status', 'active')->count(),
                'paiements_reussis' => (clone $payments)->where('status', 'completed')->count(),
                'paiements_echoues' => (clone $payments)->where('status', 'failed')->count(),
                'remboursements' => (clone $payments)->whereNotNull('refunded_at')->count(),
                'litiges' => DB::table('disputes')->where('user_id', $u->id)->count(),
                'messages' => DB::table('messages')->where('sender_id', $u->id)->count(),
            ],
            'paidByCurrency' => (clone $payments)->where('status', 'completed')->groupBy('currency')->orderBy('currency')
                ->selectRaw('currency, COALESCE(SUM(amount), 0) AS amount')->get()
                ->map(fn ($r) => ['currency' => $r->currency, 'amount' => (int) $r->amount]),
            'memberships' => $memberships,
            'payments' => (clone $payments)->leftJoin('groups as g', 'g.id', '=', 'payments.group_id')
                ->orderByDesc('payments.id')->limit(10)
                ->get(['payments.id', 'payments.amount', 'payments.currency', 'payments.status', 'payments.paid_at', 'payments.created_at', 'g.name as group_name'])
                ->map(fn ($p) => [
                    'id' => $p->id, 'amount' => (int) $p->amount, 'currency' => $p->currency, 'status' => $p->status,
                    'date' => self::iso($p->paid_at ?? $p->created_at), 'group' => $p->group_name,
                ]),
            'ips' => array_map(fn ($i) => [
                'ip' => $i->ip, 'events' => (int) $i->events, 'failures' => (int) $i->failures, 'country' => $i->country,
                'firstAt' => self::iso($i->first_at), 'lastAt' => self::iso($i->last_at), 'others' => $others[$i->ip] ?? [],
            ], $ips),
            'devices' => array_map(fn ($d) => [
                'device' => $d->device, 'browser' => $d->browser, 'os' => $d->os, 'events' => (int) $d->events, 'lastAt' => self::iso($d->last_at),
            ], $devices),
            'events' => $this->formatLog($events),
        ]);
    }

    // ── Outils ─────────────────────────────────────────────────────────────

    /** Paramètre d'adresse en texte ; « ?x[]=… » (tableau) compte comme absent. */
    private static function param(Request $request, string $name): string
    {
        $value = $request->query($name);

        return is_scalar($value) ? mb_substr(trim((string) $value), 0, 100) : '';
    }

    private function paginate($query, Request $request): array
    {
        $page = self::param($request, 'page');
        $page = preg_match('/^\d{1,6}$/', $page) ? max(1, (int) $page) : 1;
        $total = (clone $query)->count();
        $rows = $query->select('a.*', 'u.name as user_name')->orderByDesc('a.id')
            ->offset(($page - 1) * self::PER_PAGE)->limit(self::PER_PAGE)->get();

        return [$rows, ['page' => $page, 'perPage' => self::PER_PAGE, 'total' => $total, 'lastPage' => max(1, (int) ceil($total / self::PER_PAGE))]];
    }

    private function search($query, string $q): void
    {
        if ($q === '') {
            return;
        }
        $like = '%'.addcslashes($q, '%_\\').'%';
        $op = Sql::ilike();
        $query->where(fn ($w) => $w->where('u.name', $op, $like)->orWhere('u.email', $op, $like)
            ->orWhere('a.ip_address', 'like', addcslashes($q, '%_\\').'%')->orWhere('a.action', 'like', $like));
    }

    /** Ce que vise chaque type d'action : un membre, un groupe, ou rien de nommable. */
    private const TARGET_KEYS = ['user' => 'member', 'group' => 'group'];

    /** Lignes du journal prêtes à afficher, avec le nom de ce qui est visé. */
    private function formatLog($rows): array
    {
        $rows = collect($rows);
        $decoded = $rows->mapWithKeys(fn ($r) => [$r->id => json_decode($r->metadata ?? '{}', true) ?: []]);
        $ids = ['user' => [], 'group' => []];
        foreach ($decoded as $meta) {
            foreach (array_keys(self::TARGET_KEYS) as $key) {
                if (isset($meta[$key]) && is_int($meta[$key])) {
                    $ids[$key][] = $meta[$key];
                }
            }
        }
        $names = [
            'user' => $ids['user'] ? DB::table('users')->whereIn('id', array_unique($ids['user']))->pluck('name', 'id') : collect(),
            'group' => $ids['group'] ? DB::table('groups')->whereIn('id', array_unique($ids['group']))->pluck('name', 'id') : collect(),
        ];

        return $rows->map(function ($r) use ($decoded, $names) {
            $meta = $decoded[$r->id];
            $target = null;
            foreach (self::TARGET_KEYS as $key => $type) {
                if (isset($meta[$key]) && is_int($meta[$key])) {
                    $target = ['type' => $type, 'id' => $meta[$key], 'name' => $names[$key][$meta[$key]] ?? null];
                    break;
                }
            }
            unset($meta['user'], $meta['group']);

            return [
                'id' => $r->id,
                'action' => $r->action,
                'date' => self::iso($r->created_at),
                'member' => $r->user_id ? ['id' => $r->user_id, 'name' => $r->user_name] : null,
                'ip' => $r->ip_address,
                'details' => $meta,
                'target' => $target,
            ];
        })->values()->all();
    }

    /** Horodatage UTC de la base → ISO 8601 (le navigateur l'affiche à l'heure locale). */
    private static function iso(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return CarbonImmutable::parse($value, 'UTC')->utc()->toIso8601String();
    }
}

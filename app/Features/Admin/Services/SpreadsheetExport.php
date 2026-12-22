<?php

namespace App\Features\Admin\Services;

use App\Features\Admin\Controllers\InsightsController;
use App\Features\Admin\Support\Sql;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\CellVerticalAlignment;
use OpenSpout\Common\Entity\Style\Color;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\AutoFilter;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Properties;
use OpenSpout\Writer\XLSX\Writer;

/**
 * Export Excel (.xlsx) du tableau de bord admin, pensé pour l'analyse :
 * une feuille par jeu de données, une ligne par enregistrement, en-têtes figés
 * et filtrables, vraies dates (heure de l'administration), vrais nombres.
 *
 * - Les montants sont en unités (12,50) avec leur devise sur chaque ligne :
 *   jamais d'addition entre devises, un tableau croisé par devise suffit.
 * - Par défaut, aucun nom ni courriel ni IP : les membres sont désignés par
 *   leur numéro (le fichier circule plus facilement qu'une page protégée).
 *   Les identités ne sont ajoutées que sur demande explicite.
 * - Le texte saisi par les membres n'est jamais interprété comme formule.
 * - Écriture en continu (lignes lues par paquets) : la mémoire reste stable.
 */
final class SpreadsheetExport
{
    /** Périodes proposées ; « tout » = tout l'historique. */
    public const PERIODS = [
        '7j' => '7 derniers jours',
        '30j' => '30 derniers jours',
        '90j' => '90 derniers jours',
        '12m' => '12 derniers mois',
        'tout' => 'Tout l’historique',
    ];

    /** Lignes de données par feuille au maximum (limite d'Excel moins l'en-tête). */
    public const MAX_ROWS = 1_048_575;

    private const BRAND = '187A57';

    private const LABELS = [
        'open' => 'Ouvert', 'full' => 'Complet', 'closed' => 'Fermé', 'suspended' => 'Suspendu', 'banned' => 'Banni',
        'active' => 'Actif', 'pending_payment' => 'Paiement en attente', 'left' => 'A quitté', 'kicked' => 'Retiré',
        'owner' => 'Propriétaire', 'member' => 'Membre',
        'pending' => 'En attente', 'completed' => 'Réussi', 'failed' => 'Échoué', 'refunded' => 'Remboursé',
        'under_review' => 'En examen', 'resolved_refund' => 'Résolu - remboursé', 'resolved_rejected' => 'Résolu - rejeté',
        'no_access' => 'Pas d’accès au service', 'invalid_credentials' => 'Identifiants invalides',
        'service_down' => 'Service suspendu ou annulé', 'other' => 'Autre',
        'verified' => 'Vérifiée', 'unverified' => 'Non vérifiée',
        'not_started' => 'Non configuré', 'restricted' => 'Restreint', 'disabled' => 'Désactivé',
        'public' => 'Public', 'private' => 'Privé', 'invite_only' => 'Sur invitation',
        'mot_de_passe' => 'Mot de passe', 'google' => 'Google', 'identifiants' => 'Identifiants invalides',
        'code_2fa' => 'Code de vérification refusé',
    ];

    private Writer $writer;
    private bool $firstSheet = true;
    private string $tz;
    private CarbonImmutable $from;
    private CarbonImmutable $to;
    private ?CarbonImmutable $previousFrom = null;
    /** @var array<string, array{rows: int, truncated: bool, description: string}> */
    private array $summary = [];
    /** @var array<string, Style> */
    private array $styles;

    public function __construct(
        private readonly string $period,
        private readonly bool $identities,
    ) {
        $this->tz = Sql::timezone();
        $now = CarbonImmutable::now($this->tz);
        $this->to = $now->startOfDay()->addDay();
        $this->from = match ($period) {
            '7j' => $this->to->subDays(7),
            '90j' => $this->to->subDays(90),
            '12m' => $now->startOfMonth()->subMonths(11),
            'tout' => $this->firstActivity(),
            default => $this->to->subDays(30),
        };
        if ($period !== 'tout') {
            $this->previousFrom = $this->from->sub($this->from->diff($this->to));
        }

        $base = new Style(fontSize: 11, fontName: 'Calibri', cellVerticalAlignment: CellVerticalAlignment::CENTER);
        $this->styles = [
            'header' => new Style(fontBold: true, fontSize: 11, fontName: 'Calibri', fontColor: Color::WHITE, backgroundColor: self::BRAND, shouldWrapText: true, cellVerticalAlignment: CellVerticalAlignment::CENTER),
            'title' => new Style(fontBold: true, fontSize: 16, fontName: 'Calibri', fontColor: self::BRAND),
            'bold' => $base->withFontBold(true),
            'text' => $base,
            'wrap' => $base->withShouldWrapText(true),
            'int' => $base->withFormat('#,##0'),
            'number' => $base->withFormat('#,##0.0'),
            'money' => $base->withFormat('#,##0.00'),
            'percent' => $base->withFormat('0.0%'),
            'date' => $base->withFormat('yyyy-mm-dd'),
            'datetime' => $base->withFormat('yyyy-mm-dd hh:mm'),
            'hour' => $base->withFormat('yyyy-mm-dd hh:00'),
        ];
    }

    public static function normalizePeriod(mixed $value): string
    {
        return is_string($value) && array_key_exists($value, self::PERIODS) ? $value : '30j';
    }

    public function filename(): string
    {
        return 'equitab-donnees-'.$this->period.'-'.CarbonImmutable::now($this->tz)->format('Y-m-d-Hi').'.xlsx';
    }

    /**
     * Écrit le classeur dans $path.
     *
     * @return array<string, int> lignes écrites par feuille
     */
    public function write(string $path): array
    {
        $this->writer = new Writer(new Options(
            FALLBACK_STYLE: $this->styles['text'],
            properties: new Properties(
                title: 'Equitab - données d’analyse',
                subject: self::PERIODS[$this->period],
                application: 'Equitab',
                creator: 'Equitab',
                lastModifiedBy: 'Equitab',
                language: 'fr-CA',
            ),
        ));
        $this->writer->openToFile($path);

        // « À lire » vient en premier mais s'écrit à la fin (il résume les autres feuilles).
        $readme = $this->writer->getCurrentSheet();
        $readme->setName('À lire');
        $this->firstSheet = false;

        $this->summarySheet();
        $this->dailySheet();
        $this->revenueSheet();
        $this->membersSheet();
        $this->groupsSheet();
        $this->membershipsSheet();
        $this->servicesSheet();
        $this->paymentsSheet();
        $this->disputesSheet();
        $this->pageViewsSheet();
        $this->loginsSheet();

        $this->writer->setCurrentSheet($readme);
        $this->readmeSheet();
        $readme->setSheetView(new SheetView(tabSelected: true));
        $this->writer->close();

        return array_map(fn ($s) => $s['rows'], $this->summary);
    }

    // ── Feuilles ───────────────────────────────────────────────────────────

    private function readmeSheet(): void
    {
        $sheet = $this->writer->getCurrentSheet();
        $sheet->setColumnWidth(28, 1);
        $sheet->setColumnWidth(18, 2);
        $sheet->setColumnWidth(90, 3);

        $add = fn (array $cells) => $this->writer->addRow(new Row($cells));
        $text = fn ($v, string $style = 'text') => Cell::fromValue($v, $this->styles[$style], detectFormulas: false);

        $add([$text('Equitab - données d’analyse', 'title')]);
        $add([]);
        $add([$text('Période', 'bold'), $text(self::PERIODS[$this->period])]);
        $add([$text('Du', 'bold'), $text($this->naive($this->from), 'date')]);
        $add([$text('Au (inclus)', 'bold'), $text($this->naive($this->to->subDay()), 'date')]);
        $add([$text('Généré le', 'bold'), $text($this->naive(CarbonImmutable::now($this->tz)), 'datetime')]);
        $add([$text('Fuseau horaire', 'bold'), $text($this->tz)]);
        $add([$text('Noms et courriels', 'bold'), $text($this->identities ? 'Inclus : fichier confidentiel, à ne pas partager.' : 'Non inclus (membres désignés par leur numéro).')]);
        $add([]);
        $add([$text('Feuille', 'header'), $text('Lignes', 'header'), $text('Contenu', 'header')]);
        foreach ($this->summary as $name => $s) {
            $add([
                $text($name, 'bold'),
                $text($s['rows'], 'int'),
                $text($s['description'].($s['truncated'] ? ' ATTENTION : tronquée à la limite d’Excel.' : ''), 'wrap'),
            ]);
        }
        $add([]);
        $add([$text('Bon à savoir', 'bold')]);
        foreach ([
            'Toutes les dates sont à l’heure de '.$this->tz.'. Les montants sont en unités (12,50 = 12,50 $) avec leur devise : ne pas additionner deux devises.',
            'Chaque feuille est un tableau prêt pour un tableau croisé dynamique : Insertion > Tableau croisé dynamique, ou filtres sur la première ligne.',
            'Le « Numéro membre » relie les feuilles entre elles (Membres, Adhésions, Paiements, Litiges, Connexions). Idem pour « Numéro groupe ».',
            'Les pages vues sont anonymes : l’empreinte « Visiteur » change chaque jour, une même personne compte donc une fois par jour.',
            'Membres, Groupes, Adhésions et Services sont l’état actuel (toute la base) ; les autres feuilles se limitent à la période.',
        ] as $note) {
            $add([$text(''), $text(''), $text($note, 'wrap')]);
        }
    }

    private function summarySheet(): void
    {
        $insights = app(InsightsController::class);
        $now = $insights->indicators($this->from->utc(), $this->to->utc());
        $before = $this->previousFrom ? $insights->indicators($this->previousFrom->utc(), $this->from->utc()) : null;

        $names = [
            'visiteurs' => ['Visiteurs uniques (somme des uniques par jour)', 'int'],
            'visites' => ['Visites (sessions)', 'int'],
            'pages_vues' => ['Pages vues', 'int'],
            'duree_moyenne' => ['Durée moyenne d’une visite (secondes)', 'int'],
            'taux_rebond' => ['Taux de rebond', 'percent'],
            'inscriptions' => ['Inscriptions', 'int'],
            'membres_actifs' => ['Membres actifs', 'int'],
            'connexions' => ['Connexions réussies', 'int'],
            'echecs_connexion' => ['Connexions échouées', 'int'],
            'groupes_crees' => ['Groupes créés', 'int'],
            'adhesions' => ['Adhésions', 'int'],
            'departs' => ['Départs de groupe', 'int'],
            'paiements_reussis' => ['Paiements réussis', 'int'],
            'paiements_echoues' => ['Paiements échoués', 'int'],
            'remboursements' => ['Remboursements', 'int'],
            'litiges' => ['Litiges ouverts', 'int'],
        ];

        $rows = [];
        foreach ($names as $key => [$label, $format]) {
            $rows[] = [$label, '', $now[$key], $before[$key] ?? null, self::change($now[$key], $before[$key] ?? null), $format];
        }
        $money = fn (array $list) => collect($list)->keyBy('currency');
        $m = $money($insights->money($this->from->utc(), $this->to->utc()));
        $p = $this->previousFrom ? $money($insights->money($this->previousFrom->utc(), $this->from->utc())) : collect();
        foreach ($m->keys()->merge($p->keys())->unique()->sort() as $currency) {
            foreach (['volume' => 'Volume encaissé', 'fees' => 'Commissions Equitab', 'refunded' => 'Montant remboursé'] as $key => $label) {
                $a = ($m[$currency][$key] ?? 0) / 100;
                $b = $this->previousFrom ? ($p[$currency][$key] ?? 0) / 100 : null;
                $rows[] = [$label, $currency, $a, $b, self::change($a, $b), 'money'];
            }
        }

        $this->sheet('Résumé', 'Indicateurs clés de la période, comparés à la période précédente de même durée.', [
            ['Indicateur', 'text', 46],
            ['Devise', 'text', 9],
            ['Période', 'raw', 16],
            ['Période précédente', 'raw', 18],
            ['Variation', 'percent', 12],
        ], (function () use ($rows) {
            foreach ($rows as $r) {
                $format = array_pop($r);
                // Le format des deux colonnes de valeurs dépend de l'indicateur.
                yield [$r[0], $r[1], [$r[2], $format], [$r[3], $format], $r[4]];
            }
        })());
    }

    private function dailySheet(): void
    {
        $unit = 'day';
        $b = [$this->from->utc(), $this->to->utc()];
        $by = fn (string $sql, array $bindings) => collect(DB::select($sql, $bindings))
            ->mapWithKeys(fn ($r) => [(string) $r->bucket => (int) round((float) $r->value)]);
        $count = fn (string $table, string $column, string $filter = '1 = 1', string $measure = 'COUNT(*)') => $by(
            'SELECT '.Sql::bucket($column, $unit)." AS bucket, {$measure} AS value FROM {$table}
             WHERE {$column} >= ? AND {$column} < ? AND {$filter} GROUP BY 1", $b);

        $metrics = [
            'visiteurs' => $count('site_visits', 'created_at', '1 = 1', 'COUNT(DISTINCT visitor)'),
            'visites' => $count('site_visits', 'created_at', '1 = 1', 'COUNT(DISTINCT session)'),
            'pages' => $count('site_visits', 'created_at'),
            'inscriptions' => $count('users', 'created_at'),
            'actifs' => $by('SELECT '.Sql::bucket('moment', $unit).' AS bucket, COUNT(DISTINCT user_id) AS value FROM ('.InsightsController::activitySql().') a GROUP BY 1',
                InsightsController::activityBindings(...$b)),
            'connexions' => $count('audit_logs', 'created_at', "action = 'connexion.reussie'"),
            'echecs' => $count('audit_logs', 'created_at', "action = 'connexion.echec'"),
            'groupes' => $count('groups', 'created_at'),
            'adhesions' => $count('group_members', 'created_at', "role = 'member'"),
            'departs' => $count('group_members', 'updated_at', "role = 'member' AND status IN ('left', 'kicked')"),
            'paiements' => $count('payments', 'paid_at', "status = 'completed'"),
            'echoues' => $count('payments', 'updated_at', "status = 'failed'"),
            'litiges' => $count('disputes', 'created_at'),
        ];

        $this->sheet('Par jour', 'Une ligne par jour : trafic, inscriptions, activité, groupes et paiements (en nombre).', [
            ['Date', 'date', 12],
            ['Jour', 'text', 11],
            ['Visiteurs uniques', 'int', 11],
            ['Visites', 'int', 10],
            ['Pages vues', 'int', 10],
            ['Inscriptions', 'int', 12],
            ['Membres actifs', 'int', 10],
            ['Connexions réussies', 'int', 12],
            ['Connexions échouées', 'int', 12],
            ['Groupes créés', 'int', 10],
            ['Adhésions', 'int', 11],
            ['Départs', 'int', 10],
            ['Paiements réussis', 'int', 11],
            ['Paiements échoués', 'int', 11],
            ['Litiges', 'int', 9],
        ], (function () use ($metrics) {
            $days = ['lundi', 'mardi', 'mercredi', 'jeudi', 'vendredi', 'samedi', 'dimanche'];
            for ($d = $this->from; $d < $this->to; $d = $d->addDay()) {
                $key = $d->format('Y-m-d 00');
                yield [$this->naive($d), $days[$d->dayOfWeekIso - 1], ...array_map(fn ($m) => $m[$key] ?? 0, array_values($metrics))];
            }
        })());
    }

    private function revenueSheet(): void
    {
        $day = Sql::bucket('moment', 'day');
        $rows = DB::select(
            "SELECT bucket, currency, SUM(n) AS n, SUM(volume) AS volume, SUM(fees) AS fees, SUM(refunds) AS refunds, SUM(refunded) AS refunded FROM (
                SELECT {$day} AS bucket, currency, 1 AS n, amount AS volume, COALESCE(platform_fee_amount, 0) AS fees, 0 AS refunds, 0 AS refunded
                FROM (SELECT paid_at AS moment, currency, amount, platform_fee_amount FROM payments WHERE status = 'completed' AND paid_at >= ? AND paid_at < ?) p
                UNION ALL
                SELECT {$day}, currency, 0, 0, 0, 1, amount
                FROM (SELECT refunded_at AS moment, currency, amount FROM payments WHERE refunded_at >= ? AND refunded_at < ?) r
             ) t GROUP BY bucket, currency ORDER BY bucket, currency",
            [$this->from->utc(), $this->to->utc(), $this->from->utc(), $this->to->utc()]
        );

        $this->sheet('Revenus par jour', 'Une ligne par jour et par devise : paiements réussis, volume, commissions et remboursements.', [
            ['Date', 'date', 12],
            ['Devise', 'text', 9],
            ['Paiements réussis', 'int', 11],
            ['Volume encaissé', 'money', 14],
            ['Commissions Equitab', 'money', 14],
            ['Net propriétaires', 'money', 14],
            ['Remboursements', 'int', 14],
            ['Montant remboursé', 'money', 14],
        ], (function () use ($rows) {
            foreach ($rows as $r) {
                yield [
                    CarbonImmutable::createFromFormat('Y-m-d H', $r->bucket, $this->tz)->startOfDay()->toDateTimeImmutable(),
                    $r->currency, (int) $r->n, $r->volume / 100, $r->fees / 100, ($r->volume - $r->fees) / 100, (int) $r->refunds, $r->refunded / 100,
                ];
            }
        })());
    }

    private function membersSheet(): void
    {
        $query = DB::table('users as u')
            ->leftJoin('member_presence as p', 'p.user_id', '=', 'u.id')
            ->select('u.id', 'u.name', 'u.email', 'u.created_at', 'u.deleted_at', 'u.email_verified_at', 'u.status', 'u.is_admin',
                'u.identity_status', 'u.stripe_connect_status', 'u.market_country', 'u.country', 'u.locale', 'u.currency',
                'p.last_login_at', 'p.last_seen_at')
            ->selectSub(DB::table('oauth_providers')->selectRaw('COUNT(*)')->whereColumn('user_id', 'u.id'), 'oauth')
            ->selectSub(DB::table('groups')->selectRaw('COUNT(*)')->whereColumn('owner_id', 'u.id')->whereNull('deleted_at'), 'owned')
            ->selectSub(DB::table('group_members')->selectRaw('COUNT(*)')->whereColumn('user_id', 'u.id')->where('role', 'member')->where('status', 'active'), 'active_memberships')
            ->selectSub(DB::table('group_members')->selectRaw('COUNT(*)')->whereColumn('user_id', 'u.id')->where('role', 'member'), 'memberships')
            ->selectSub(DB::table('payments')->selectRaw('COUNT(*)')->whereColumn('user_id', 'u.id')->where('status', 'completed'), 'paid')
            ->selectSub(DB::table('payments')->selectRaw('COUNT(*)')->whereColumn('user_id', 'u.id')->where('status', 'failed'), 'failed')
            ->selectSub(DB::table('disputes')->selectRaw('COUNT(*)')->whereColumn('user_id', 'u.id'), 'disputes')
            ->selectSub(DB::table('messages')->selectRaw('COUNT(*)')->whereColumn('sender_id', 'u.id'), 'messages')
            ->selectSub(DB::table('payments')->selectRaw('MIN(paid_at)')->whereColumn('user_id', 'u.id')->where('status', 'completed'), 'first_paid_at')
            ->orderBy('u.id');

        $columns = [['Numéro membre', 'int', 10]];
        if ($this->identities) {
            $columns[] = ['Nom', 'text', 22];
            $columns[] = ['Courriel', 'text', 28];
        }
        array_push($columns,
            ['Inscrit le', 'datetime', 16],
            ['Semaine d’inscription', 'date', 13],
            ['Mois d’inscription', 'text', 11],
            ['Pays', 'text', 7],
            ['Langue', 'text', 8],
            ['Devise préférée', 'text', 9],
            ['Inscription Google', 'text', 10],
            ['Courriel vérifié', 'text', 9],
            ['Identité', 'text', 13],
            ['Stripe (propriétaire)', 'text', 14],
            ['Statut', 'text', 10],
            ['Admin', 'text', 7],
            ['Dernière connexion', 'datetime', 16],
            ['Dernier passage', 'datetime', 16],
            ['Jours depuis le dernier passage', 'int', 12],
            ['Groupes possédés', 'int', 10],
            ['Adhésions actives', 'int', 10],
            ['Adhésions (total)', 'int', 10],
            ['Premier paiement', 'datetime', 16],
            ['Paiements réussis', 'int', 10],
            ['Paiements échoués', 'int', 10],
            ['Litiges', 'int', 8],
            ['Messages envoyés', 'int', 10],
            ['Supprimé le', 'datetime', 16],
        );

        $today = CarbonImmutable::now($this->tz)->startOfDay();
        $this->sheet('Membres', 'Une ligne par compte (état actuel, comptes supprimés compris).', $columns, (function () use ($query, $today) {
            foreach ($query->lazyById(1000, 'u.id', 'id') as $u) {
                $created = $this->local($u->created_at);
                $seen = $this->local($u->last_seen_at);
                $row = [(int) $u->id];
                if ($this->identities) {
                    array_push($row, $u->name, $u->email);
                }
                array_push($row,
                    $this->naive($created),
                    $created ? $this->naive($created->startOfWeek()) : null,
                    $created?->format('Y-m'),
                    $u->market_country ?? $u->country,
                    $u->locale,
                    $u->currency,
                    self::yes($u->oauth > 0),
                    self::yes($u->email_verified_at !== null),
                    self::label($u->identity_status),
                    self::label($u->stripe_connect_status),
                    self::label($u->status),
                    self::yes((bool) $u->is_admin),
                    $this->naive($this->local($u->last_login_at)),
                    $this->naive($seen),
                    $seen ? (int) $seen->startOfDay()->diffInDays($today) : null,
                    (int) $u->owned, (int) $u->active_memberships, (int) $u->memberships,
                    $this->naive($this->local($u->first_paid_at)),
                    (int) $u->paid, (int) $u->failed, (int) $u->disputes, (int) $u->messages,
                    $this->naive($this->local($u->deleted_at)),
                );
                yield $row;
            }
        })());
    }

    private function groupsSheet(): void
    {
        $query = DB::table('groups as g')->leftJoin('subscriptions as s', 's.id', '=', 'g.subscription_id')
            ->select('g.id', 'g.name', 'g.status', 'g.visibility', 'g.currency', 'g.max_members', 'g.current_members',
                'g.price_per_member', 'g.total_price', 'g.owner_id', 'g.created_at', 'g.deleted_at', 's.name as service')
            ->selectSub(DB::table('group_members')->selectRaw('COUNT(*)')->whereColumn('group_id', 'g.id')->where('role', 'member')->where('status', 'active'), 'active_members')
            ->selectSub(DB::table('group_members')->selectRaw('COUNT(*)')->whereColumn('group_id', 'g.id')->where('role', 'member')->whereIn('status', ['left', 'kicked']), 'left_members')
            ->selectSub(DB::table('payments')->selectRaw('COUNT(*)')->whereColumn('group_id', 'g.id')->where('status', 'completed'), 'paid')
            ->selectSub(DB::table('payments')->selectRaw('COALESCE(SUM(amount), 0)')->whereColumn('group_id', 'g.id')->where('status', 'completed'), 'volume')
            ->selectSub(DB::table('payments')->selectRaw('COALESCE(SUM(platform_fee_amount), 0)')->whereColumn('group_id', 'g.id')->where('status', 'completed'), 'fees');

        $columns = [['Numéro groupe', 'int', 10]];
        if ($this->identities) {
            $columns[] = ['Nom du groupe', 'text', 24];
        }
        array_push($columns,
            ['Service', 'text', 18],
            ['Statut', 'text', 10],
            ['Visibilité', 'text', 12],
            ['Numéro propriétaire', 'int', 11],
            ['Créé le', 'datetime', 16],
            ['Mois de création', 'text', 10],
            ['Devise', 'text', 8],
            ['Prix total', 'money', 11],
            ['Part par membre', 'money', 11],
            ['Places', 'int', 8],
            ['Places prises', 'int', 9],
            ['Taux de remplissage', 'percent', 11],
            ['Membres actifs', 'int', 9],
            ['Départs', 'int', 8],
            ['Paiements réussis', 'int', 10],
            ['Volume encaissé', 'money', 13],
            ['Commissions Equitab', 'money', 13],
            ['Supprimé le', 'datetime', 16],
        );

        $this->sheet('Groupes', 'Une ligne par groupe (état actuel, groupes supprimés compris), avec ses chiffres de toujours.', $columns, (function () use ($query) {
            foreach ($query->lazyById(1000, 'g.id', 'id') as $g) {
                $created = $this->local($g->created_at);
                $row = [(int) $g->id];
                if ($this->identities) {
                    $row[] = $g->name;
                }
                array_push($row,
                    $g->service,
                    self::label($g->status),
                    self::label($g->visibility),
                    $g->owner_id !== null ? (int) $g->owner_id : null,
                    $this->naive($created),
                    $created?->format('Y-m'),
                    $g->currency,
                    $g->total_price !== null ? $g->total_price / 100 : null,
                    $g->price_per_member !== null ? $g->price_per_member / 100 : null,
                    (int) $g->max_members,
                    (int) $g->current_members,
                    $g->max_members ? $g->current_members / $g->max_members : null,
                    (int) $g->active_members,
                    (int) $g->left_members,
                    (int) $g->paid,
                    $g->volume / 100,
                    $g->fees / 100,
                    $this->naive($this->local($g->deleted_at)),
                );
                yield $row;
            }
        })());
    }

    private function membershipsSheet(): void
    {
        $query = DB::table('group_members as m')->join('groups as g', 'g.id', '=', 'm.group_id')
            ->leftJoin('subscriptions as s', 's.id', '=', 'g.subscription_id')
            ->select('m.id', 'm.group_id', 'm.user_id', 'm.role', 'm.status', 'm.share_amount', 'm.created_at', 'm.updated_at',
                'm.last_payment_at', 'm.next_payment_at', 'g.currency', 's.name as service');

        $this->sheet('Adhésions', 'Une ligne par participation d’un membre à un groupe (état actuel). Sert à mesurer la fidélité et les départs.', [
            ['Numéro adhésion', 'int', 10],
            ['Numéro groupe', 'int', 10],
            ['Numéro membre', 'int', 10],
            ['Service', 'text', 18],
            ['Rôle', 'text', 12],
            ['Statut', 'text', 16],
            ['Part mensuelle', 'money', 11],
            ['Devise', 'text', 8],
            ['Rejoint le', 'datetime', 16],
            ['Mois d’arrivée', 'text', 10],
            ['Parti le', 'datetime', 16],
            ['Durée (jours)', 'int', 9],
            ['Dernier paiement', 'date', 12],
            ['Prochain paiement', 'date', 12],
        ], (function () use ($query) {
            $now = CarbonImmutable::now($this->tz);
            foreach ($query->lazyById(1000, 'm.id', 'id') as $m) {
                $joined = $this->local($m->created_at);
                $gone = in_array($m->status, ['left', 'kicked'], true) ? $this->local($m->updated_at) : null;
                yield [
                    (int) $m->id, (int) $m->group_id, (int) $m->user_id, $m->service,
                    self::label($m->role), self::label($m->status),
                    $m->share_amount !== null ? $m->share_amount / 100 : null, $m->currency,
                    $this->naive($joined), $joined?->format('Y-m'), $this->naive($gone),
                    $joined ? (int) $joined->diffInDays($gone ?? $now) : null,
                    $this->date($m->last_payment_at), $this->date($m->next_payment_at),
                ];
            }
        })());
    }

    private function servicesSheet(): void
    {
        $rows = DB::select(
            "SELECT s.id, s.name,
                    COUNT(DISTINCT g.id) AS groups_total,
                    COUNT(DISTINCT CASE WHEN g.status = 'open' THEN g.id END) AS groups_open,
                    COUNT(DISTINCT CASE WHEN g.status = 'full' THEN g.id END) AS groups_full,
                    COALESCE(SUM(CASE WHEN g.status IN ('open', 'full') THEN g.current_members END), 0) AS seats_taken,
                    COALESCE(SUM(CASE WHEN g.status IN ('open', 'full') THEN g.max_members END), 0) AS seats_total
             FROM subscriptions s JOIN groups g ON g.subscription_id = s.id AND g.deleted_at IS NULL
             GROUP BY s.id, s.name ORDER BY groups_total DESC, s.name"
        );
        $period = fn (string $col, string $filter) => DB::table('group_members as m')->join('groups as g', 'g.id', '=', 'm.group_id')
            ->where('m.role', 'member')->whereRaw($filter)
            ->where("m.{$col}", '>=', $this->from->utc())->where("m.{$col}", '<', $this->to->utc())
            ->groupBy('g.subscription_id')->selectRaw('g.subscription_id AS id, COUNT(*) AS n')->pluck('n', 'id');
        $joins = $period('created_at', '1 = 1');
        $leaves = $period('updated_at', "m.status IN ('left', 'kicked')");
        $active = DB::table('group_members as m')->join('groups as g', 'g.id', '=', 'm.group_id')
            ->where('m.role', 'member')->where('m.status', 'active')
            ->groupBy('g.subscription_id')->selectRaw('g.subscription_id AS id, COUNT(*) AS n')->pluck('n', 'id');

        $this->sheet('Services', 'Une ligne par service (Netflix, Spotify…) : groupes, places et mouvements de la période.', [
            ['Service', 'text', 22],
            ['Groupes', 'int', 9],
            ['Ouverts', 'int', 9],
            ['Complets', 'int', 9],
            ['Places prises', 'int', 10],
            ['Places totales', 'int', 10],
            ['Taux de remplissage', 'percent', 11],
            ['Membres actifs', 'int', 10],
            ['Adhésions (période)', 'int', 11],
            ['Départs (période)', 'int', 11],
        ], (function () use ($rows, $joins, $leaves, $active) {
            foreach ($rows as $s) {
                yield [
                    $s->name, (int) $s->groups_total, (int) $s->groups_open, (int) $s->groups_full,
                    (int) $s->seats_taken, (int) $s->seats_total, $s->seats_total ? $s->seats_taken / $s->seats_total : null,
                    (int) ($active[$s->id] ?? 0), (int) ($joins[$s->id] ?? 0), (int) ($leaves[$s->id] ?? 0),
                ];
            }
        })());
    }

    private function paymentsSheet(): void
    {
        $from = $this->from->utc();
        $to = $this->to->utc();
        $query = DB::table('payments as p')->leftJoin('groups as g', 'g.id', '=', 'p.group_id')
            ->leftJoin('subscriptions as s', 's.id', '=', 'g.subscription_id')
            ->select('p.id', 'p.user_id', 'p.group_id', 'p.status', 'p.amount', 'p.platform_fee_amount', 'p.currency',
                'p.created_at', 'p.paid_at', 'p.period_start', 'p.period_end', 'p.retry_count', 'p.refunded_at', 'p.refund_reason', 's.name as service')
            // Les paiements nés, encaissés ou remboursés pendant la période.
            ->where(fn ($q) => $q->where(fn ($q) => $q->where('p.created_at', '>=', $from)->where('p.created_at', '<', $to))
                ->orWhere(fn ($q) => $q->where('p.paid_at', '>=', $from)->where('p.paid_at', '<', $to))
                ->orWhere(fn ($q) => $q->where('p.refunded_at', '>=', $from)->where('p.refunded_at', '<', $to)));

        $this->sheet('Paiements', 'Une ligne par paiement créé, encaissé ou remboursé pendant la période.', [
            ['Numéro paiement', 'int', 10],
            ['Statut', 'text', 11],
            ['Créé le', 'datetime', 16],
            ['Payé le', 'datetime', 16],
            ['Mois du paiement', 'text', 10],
            ['Devise', 'text', 8],
            ['Montant', 'money', 11],
            ['Commission Equitab', 'money', 12],
            ['Net propriétaire', 'money', 12],
            ['Service', 'text', 18],
            ['Numéro groupe', 'int', 10],
            ['Numéro membre', 'int', 10],
            ['Début de période', 'date', 12],
            ['Fin de période', 'date', 12],
            ['Nouvelles tentatives', 'int', 10],
            ['Remboursé le', 'datetime', 16],
            ['Motif du remboursement', 'text', 24],
        ], (function () use ($query) {
            foreach ($query->lazyById(1000, 'p.id', 'id') as $p) {
                $paid = $this->local($p->paid_at);
                $fee = $p->platform_fee_amount !== null ? (int) $p->platform_fee_amount : null;
                yield [
                    (int) $p->id, self::label($p->status), $this->naive($this->local($p->created_at)), $this->naive($paid), $paid?->format('Y-m'),
                    $p->currency, $p->amount / 100, $fee !== null ? $fee / 100 : null, $fee !== null ? ($p->amount - $fee) / 100 : null,
                    $p->service, $p->group_id !== null ? (int) $p->group_id : null, $p->user_id !== null ? (int) $p->user_id : null,
                    $this->date($p->period_start), $this->date($p->period_end), (int) $p->retry_count,
                    $this->naive($this->local($p->refunded_at)), $p->refund_reason,
                ];
            }
        })());
    }

    private function disputesSheet(): void
    {
        $query = DB::table('disputes as d')->leftJoin('payments as p', 'p.id', '=', 'd.payment_id')
            ->leftJoin('groups as g', 'g.id', '=', 'd.group_id')->leftJoin('subscriptions as s', 's.id', '=', 'g.subscription_id')
            ->select('d.id', 'd.user_id', 'd.group_id', 'd.payment_id', 'd.reason', 'd.status', 'd.created_at', 'd.resolved_at',
                'p.amount', 'p.currency', 's.name as service')
            ->where('d.created_at', '>=', $this->from->utc())->where('d.created_at', '<', $this->to->utc());

        $this->sheet('Litiges', 'Une ligne par litige ouvert pendant la période.', [
            ['Numéro litige', 'int', 10],
            ['Ouvert le', 'datetime', 16],
            ['Motif', 'text', 24],
            ['Statut', 'text', 18],
            ['Résolu le', 'datetime', 16],
            ['Délai de résolution (heures)', 'number', 13],
            ['Service', 'text', 18],
            ['Numéro groupe', 'int', 10],
            ['Numéro membre', 'int', 10],
            ['Numéro paiement', 'int', 10],
            ['Montant en jeu', 'money', 11],
            ['Devise', 'text', 8],
        ], (function () use ($query) {
            foreach ($query->lazyById(1000, 'd.id', 'id') as $d) {
                $opened = $this->local($d->created_at);
                $resolved = $this->local($d->resolved_at);
                yield [
                    (int) $d->id, $this->naive($opened), self::label($d->reason), self::label($d->status), $this->naive($resolved),
                    $opened && $resolved ? round($opened->diffInSeconds($resolved) / 3600, 1) : null,
                    $d->service, $d->group_id !== null ? (int) $d->group_id : null, $d->user_id !== null ? (int) $d->user_id : null,
                    $d->payment_id !== null ? (int) $d->payment_id : null, $d->amount !== null ? $d->amount / 100 : null, $d->currency,
                ];
            }
        })());
    }

    private function pageViewsSheet(): void
    {
        $query = DB::table('site_visits')
            ->select('id', 'created_at', 'visitor', 'session', 'path', 'source', 'referrer', 'country', 'device', 'browser', 'os', 'is_member')
            ->where('created_at', '>=', $this->from->utc())->where('created_at', '<', $this->to->utc());

        $this->sheet('Pages vues', 'Une ligne par page vue (anonyme). Regrouper par « Visite » pour analyser les parcours.', [
            ['Date et heure', 'datetime', 16],
            ['Date', 'date', 12],
            ['Heure', 'int', 7],
            ['Jour', 'text', 10],
            ['Visiteur (empreinte du jour)', 'text', 18],
            ['Visite', 'text', 18],
            ['Page', 'text', 26],
            ['Adresse', 'text', 30],
            ['Source', 'text', 14],
            ['Site d’origine', 'text', 22],
            ['Pays', 'text', 6],
            ['Appareil', 'text', 11],
            ['Navigateur', 'text', 12],
            ['Système', 'text', 11],
            ['Membre connecté', 'text', 9],
        ], (function () use ($query) {
            $days = ['lundi', 'mardi', 'mercredi', 'jeudi', 'vendredi', 'samedi', 'dimanche'];
            foreach ($query->lazyById(2000) as $v) {
                $at = $this->local($v->created_at);
                yield [
                    $this->naive($at), $this->naive($at->startOfDay()), (int) $at->format('G'), $days[$at->dayOfWeekIso - 1],
                    $v->visitor, $v->session, InsightsController::pageName($v->path), $v->path, $v->source, $v->referrer,
                    $v->country, $v->device, $v->browser, $v->os, self::yes((bool) $v->is_member),
                ];
            }
        })());
    }

    private function loginsSheet(): void
    {
        $query = DB::table('audit_logs')
            ->select('id', 'created_at', 'action', 'user_id', 'ip_address', 'metadata')
            ->whereIn('action', ['connexion.reussie', 'connexion.echec'])
            ->where('created_at', '>=', $this->from->utc())->where('created_at', '<', $this->to->utc());

        $columns = [
            ['Date et heure', 'datetime', 16],
            ['Résultat', 'text', 9],
            ['Méthode', 'text', 13],
            ['Raison de l’échec', 'text', 20],
            ['Numéro membre', 'int', 10],
            ['Pays', 'text', 6],
            ['Appareil', 'text', 11],
            ['Navigateur', 'text', 12],
            ['Système', 'text', 11],
        ];
        if ($this->identities) {
            $columns[] = ['Adresse IP', 'text', 16];
        }

        $this->sheet('Connexions', 'Une ligne par tentative de connexion (réussie ou non) pendant la période.', $columns, (function () use ($query) {
            foreach ($query->lazyById(2000) as $l) {
                $meta = json_decode($l->metadata ?? '{}', true) ?: [];
                $s = fn (string $k) => isset($meta[$k]) && is_scalar($meta[$k]) ? (string) $meta[$k] : null;
                $row = [
                    $this->naive($this->local($l->created_at)), $l->action === 'connexion.reussie' ? 'Réussie' : 'Échec',
                    self::label($s('methode')), self::label($s('raison')), $l->user_id !== null ? (int) $l->user_id : null,
                    $s('pays'), $s('appareil'), $s('navigateur'), $s('systeme'),
                ];
                if ($this->identities) {
                    $row[] = $l->ip_address;
                }
                yield $row;
            }
        })());
    }

    // ── Outils ─────────────────────────────────────────────────────────────

    /**
     * Écrit une feuille : en-tête figé et filtrable, largeurs, formats par colonne.
     *
     * @param list<array{0: string, 1: string, 2: float|int}> $columns [titre, format, largeur]
     */
    private function sheet(string $name, string $description, array $columns, iterable $rows): void
    {
        $sheet = $this->firstSheet ? $this->writer->getCurrentSheet() : $this->writer->addNewSheetAndMakeItCurrent();
        $this->firstSheet = false;
        $sheet->setName($name);
        foreach ($columns as $i => $column) {
            $sheet->setColumnWidth($column[2], $i + 1);
        }
        $sheet->setSheetView(new SheetView(freezeRow: 2));

        $this->writer->addRow(new Row(
            array_map(fn ($c) => Cell::fromValue($c[0], $this->styles['header'], detectFormulas: false), $columns),
            30,
        ));

        $count = 0;
        $truncated = false;
        foreach ($rows as $values) {
            if ($count >= self::MAX_ROWS) {
                $truncated = true;
                break;
            }
            $cells = [];
            foreach ($columns as $i => $column) {
                $value = $values[$i] ?? null;
                $format = $column[1];
                if ($format === 'raw') {
                    [$value, $format] = $value;
                }
                $cells[] = Cell::fromValue($value, $this->styles[$format] ?? $this->styles['text'], detectFormulas: false);
            }
            $this->writer->addRow(new Row($cells));
            $count++;
        }

        if ($count > 0) {
            $sheet->setAutoFilter(new AutoFilter(0, 1, count($columns) - 1, $count + 1));
        }
        $this->summary[$name] = ['rows' => $count, 'truncated' => $truncated, 'description' => $description];
    }

    /** Horodatage UTC de la base → heure de l'administration. */
    private function local(mixed $value): ?CarbonImmutable
    {
        return $value === null || $value === '' ? null : CarbonImmutable::parse($value, 'UTC')->tz($this->tz);
    }

    /** Excel n'a pas de fuseau : on écrit l'heure locale « nue ». */
    private function naive(?CarbonImmutable $value): ?\DateTimeImmutable
    {
        return $value ? new \DateTimeImmutable($value->format('Y-m-d H:i:s')) : null;
    }

    /** Colonne date (sans heure) de la base. */
    private function date(mixed $value): ?\DateTimeImmutable
    {
        return $value === null || $value === '' ? null : new \DateTimeImmutable(substr((string) $value, 0, 10));
    }

    private function firstActivity(): CarbonImmutable
    {
        $first = DB::table('users')->min('created_at');

        return ($first ? CarbonImmutable::parse($first, 'UTC')->tz($this->tz) : CarbonImmutable::now($this->tz))->startOfDay();
    }

    private static function label(?string $value): ?string
    {
        return $value === null ? null : (self::LABELS[$value] ?? $value);
    }

    private static function yes(bool $value): string
    {
        return $value ? 'Oui' : 'Non';
    }

    /** Variation relative ; vide si la base est nulle ou absente. */
    private static function change(int|float|null $now, int|float|null $before): ?float
    {
        if ($now === null || $before === null || (float) $before === 0.0) {
            return null;
        }

        return round(($now - $before) / $before, 4);
    }
}

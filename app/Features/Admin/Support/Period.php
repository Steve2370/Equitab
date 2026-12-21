<?php

namespace App\Features\Admin\Support;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Période choisie dans le tableau de bord, et la période précédente de même
 * durée (pour la variation). Les bornes suivent l'heure de l'administration,
 * puis sont converties en UTC pour interroger la base.
 */
final class Period
{
    public const CHOICES = [
        '24h' => ['unit' => 'hour', 'count' => 24],
        '7j' => ['unit' => 'day', 'count' => 7],
        '30j' => ['unit' => 'day', 'count' => 30],
        '90j' => ['unit' => 'day', 'count' => 90],
        '12m' => ['unit' => 'month', 'count' => 12],
    ];

    public readonly string $key;
    public readonly string $unit;
    /** Bornes locales (heure de l'administration). */
    public readonly CarbonImmutable $localStart;
    public readonly CarbonImmutable $localEnd;
    /** Bornes UTC, prêtes pour les requêtes. */
    public readonly CarbonImmutable $start;
    public readonly CarbonImmutable $end;
    public readonly CarbonImmutable $previousStart;

    public function __construct(string $key)
    {
        $this->key = array_key_exists($key, self::CHOICES) ? $key : '30j';
        ['unit' => $this->unit, 'count' => $count] = self::CHOICES[$this->key];

        $now = CarbonImmutable::now(Sql::timezone());
        $this->localStart = match ($this->unit) {
            'hour' => $now->startOfHour()->subHours($count - 1),
            'month' => $now->startOfMonth()->subMonths($count - 1),
            default => $now->startOfDay()->subDays($count - 1),
        };
        $this->localEnd = match ($this->unit) {
            'hour' => $now->startOfHour()->addHour(),
            'month' => $now->startOfMonth()->addMonth(),
            default => $now->startOfDay()->addDay(),
        };
        $this->start = $this->localStart->utc();
        $this->end = $this->localEnd->utc();
        $this->previousStart = $this->start->sub($this->start->diff($this->end));
    }

    public static function fromRequest(Request $request): self
    {
        $value = $request->query('periode');

        return new self(is_string($value) ? $value : '30j');
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} */
    public function current(): array
    {
        return [$this->start, $this->end];
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} */
    public function previous(): array
    {
        return [$this->previousStart, $this->start];
    }

    public function describe(): array
    {
        return [
            'key' => $this->key,
            'unit' => $this->unit,
            'start' => $this->localStart->toIso8601String(),
            'end' => $this->localEnd->toIso8601String(),
        ];
    }

    /**
     * Série complète (zéros compris) d'une mesure, par heure, jour ou mois.
     * $table, $column, $measure et $filter sont des constantes du code, jamais
     * des valeurs reçues.
     *
     * @return list<array{key: string, value: int}>
     */
    public function series(string $table, string $column, string $measure = 'COUNT(*)', ?string $filter = null, array $bindings = []): array
    {
        $rows = DB::select(
            'SELECT '.Sql::bucket($column, $this->unit)." AS bucket, {$measure} AS value FROM {$table}
             WHERE {$column} >= ? AND {$column} < ?".($filter ? " AND {$filter}" : '').' GROUP BY 1',
            [$this->start, $this->end, ...$bindings]
        );

        return $this->fill($rows);
    }

    /** @return list<array{key: string, value: int}> */
    public function fill(array $rows): array
    {
        $values = [];
        foreach ($rows as $row) {
            $values[(string) $row->bucket] = (int) round((float) $row->value);
        }
        $series = [];
        for ($t = $this->localStart; $t < $this->localEnd; $t = $this->step($t)) {
            $series[] = [
                'key' => $t->format($this->unit === 'hour' ? 'Y-m-d\TH:00' : ($this->unit === 'month' ? 'Y-m' : 'Y-m-d')),
                'value' => $values[$t->format('Y-m-d H')] ?? 0,
            ];
        }

        return $series;
    }

    private function step(CarbonImmutable $t): CarbonImmutable
    {
        return match ($this->unit) {
            'hour' => $t->addHour(),
            'month' => $t->addMonth(),
            default => $t->addDay(),
        };
    }
}

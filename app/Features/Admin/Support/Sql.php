<?php

namespace App\Features\Admin\Support;

use Illuminate\Support\Facades\DB;

/**
 * Les quelques expressions SQL qui diffèrent entre PostgreSQL (production) et
 * SQLite (suite de tests standard). Les dates sont enregistrées en UTC ; les
 * regroupements par heure, jour ou mois se font à l'heure de l'administration
 * (config app.admin_timezone, America/Toronto par défaut).
 */
final class Sql
{
    public static function timezone(): string
    {
        $tz = (string) config('app.admin_timezone', 'America/Toronto');

        return in_array($tz, timezone_identifiers_list(), true) ? $tz : 'America/Toronto';
    }

    private static function pgsql(): bool
    {
        return DB::connection()->getDriverName() === 'pgsql';
    }

    /** La colonne (UTC) ramenée à l'heure locale de l'administration. */
    public static function local(string $column): string
    {
        if (self::pgsql()) {
            return "(({$column}) AT TIME ZONE 'UTC') AT TIME ZONE '".self::timezone()."'";
        }
        // SQLite ne connaît pas les fuseaux : décalage actuel (suffisant pour les tests).
        $offset = now(self::timezone())->getOffset();

        return "datetime({$column}, '".($offset >= 0 ? '+' : '').$offset." seconds')";
    }

    /** Début de l'heure, du jour ou du mois, au format « AAAA-MM-JJ HH ». */
    public static function bucket(string $column, string $unit): string
    {
        $local = self::local($column);
        if (self::pgsql()) {
            $unit = in_array($unit, ['hour', 'day', 'month'], true) ? $unit : 'day';

            return "to_char(date_trunc('{$unit}', {$local}), 'YYYY-MM-DD HH24')";
        }
        $format = match ($unit) {
            'hour' => '%Y-%m-%d %H',
            'month' => '%Y-%m-01 00',
            default => '%Y-%m-%d 00',
        };

        return "strftime('{$format}', {$local})";
    }

    /** Jour de la semaine local, 0 = lundi … 6 = dimanche. */
    public static function weekday(string $column): string
    {
        $local = self::local($column);

        return self::pgsql()
            ? "(EXTRACT(ISODOW FROM {$local})::int - 1)"
            : "((CAST(strftime('%w', {$local}) AS INTEGER) + 6) % 7)";
    }

    /** Heure locale, 0 à 23. */
    public static function hour(string $column): string
    {
        $local = self::local($column);

        return self::pgsql() ? "EXTRACT(HOUR FROM {$local})::int" : "CAST(strftime('%H', {$local}) AS INTEGER)";
    }

    /** Valeur texte d'une clé de la colonne JSON metadata. La clé est une constante du code. */
    public static function json(string $column, string $key): string
    {
        $key = preg_replace('/[^a-z_]/', '', $key);

        return self::pgsql() ? "({$column}::jsonb ->> '{$key}')" : "json_extract({$column}, '$.{$key}')";
    }

    /** Secondes écoulées entre deux horodatages. */
    public static function seconds(string $from, string $to): string
    {
        return self::pgsql()
            ? "EXTRACT(EPOCH FROM ({$to}) - ({$from}))"
            : "((julianday({$to}) - julianday({$from})) * 86400)";
    }

    /** LIKE insensible à la casse. */
    public static function ilike(): string
    {
        return self::pgsql() ? 'ilike' : 'like';
    }
}

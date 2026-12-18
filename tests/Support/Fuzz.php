<?php

namespace Tests\Support;

/**
 * Générateur reproductible pour les tests de fuzzing.
 *
 * La graine vient de FUZZ_SEED : fixe par défaut, pour que la suite reste
 * stable ; FUZZ_SEED=hasard en tire une nouvelle. Chaque message d'échec
 * doit citer seed() pour rejouer exactement le même tirage.
 */
final class Fuzz
{
    private const DEFAULT_SEED = 20261218;

    private int $state;

    private function __construct(private readonly int $seed)
    {
        $this->state = $seed === 0 ? 0x9E3779B9 : $seed & 0xFFFFFFFF;
    }

    public static function fromEnv(string $salt = ''): self
    {
        $raw = getenv('FUZZ_SEED');
        $seed = match (true) {
            $raw === 'hasard' => random_int(1, 0x7FFFFFFF),
            is_string($raw) && ctype_digit($raw) => (int) $raw,
            default => self::DEFAULT_SEED,
        };

        // Un sel par test : deux tests ne consomment pas la même suite.
        return new self(($seed ^ crc32($salt)) & 0x7FFFFFFF);
    }

    public function seed(): int
    {
        return $this->seed;
    }

    public function context(string $detail = ''): string
    {
        return sprintf('FUZZ_SEED=%d%s', $this->seed, $detail === '' ? '' : ' — '.$detail);
    }

    /** xorshift32 : assez pour explorer, sans dépendance. */
    public function next(): int
    {
        $x = $this->state;
        $x ^= ($x << 13) & 0xFFFFFFFF;
        $x ^= $x >> 17;
        $x ^= ($x << 5) & 0xFFFFFFFF;

        return $this->state = $x & 0xFFFFFFFF;
    }

    public function int(int $min, int $max): int
    {
        return $min + (int) ($this->next() % ($max - $min + 1));
    }

    public function chance(int $percent): bool
    {
        return $this->int(1, 100) <= $percent;
    }

    /** @template T @param list<T> $items @return T */
    public function pick(array $items): mixed
    {
        return $items[$this->int(0, count($items) - 1)];
    }

    /** Entier sur toute la plage de PHP, extrêmes et limites de centimes compris. */
    public function anyInt(): int
    {
        return match ($this->int(0, 5)) {
            0 => $this->pick([0, 1, -1, 99, 100, 101, -99, -100, -101, 999, 1000, 99999999, PHP_INT_MAX, PHP_INT_MIN, PHP_INT_MAX - 1, PHP_INT_MIN + 1]),
            1 => $this->int(-1000, 1000),
            2 => $this->int(-100000000, 100000000),
            // Les 64 bits au complet : << boucle sur l'entier natif, sans flottant.
            default => ($this->next() << 32) | $this->next(),
        };
    }

    /** Saisies hostiles qu'un humain ou un script peut envoyer. */
    public const HOSTILES = [
        '', ' ', "   \t\n", "\0", 'null', 'undefined', 'NaN', 'true', '0', '-0', '00',
        '<script>alert(1)</script>', '"><img src=x onerror=alert(1)>', '{{ 7*7 }}', '${7*7}',
        "'; DROP TABLE groups; --", "' OR '1'='1", '../../../etc/passwd', '%00', '%s%s%s%n',
        "Ligne 1\nLigne 2\r\nLigne 3", "\u{202E}gnp.exe", '👨‍👩‍👧‍👦', '🤖🤖🤖', "e\u{0301}", 'ＣＡＤ',
        'Anticonstitutionnellement', "Famille\0Tremblay", "Partage\u{0007}familial", 'Électroencéphalographiste', 'ÇàÉèÙ œ æ',
        '-5000', '1e9', '1e400', '-1e400', '10,5', '10.000,50', '١٢٣', '0x1F', '+100', ' 100', '100 ',
        '9223372036854775807', '9223372036854775808', '-9223372036854775809', '99999999', '100000000',
    ];

    public function hostileString(): string
    {
        return match ($this->int(0, 9)) {
            0 => str_repeat($this->pick(['a', 'é', '👍', ' ']), $this->pick([255, 256, 1000, 1001, 10000])),
            1 => $this->pick(self::HOSTILES).$this->pick(self::HOSTILES),
            default => $this->pick(self::HOSTILES),
        };
    }

    /** Valeur JSON de n'importe quel type pour un champ de formulaire. */
    public function hostileValue(): mixed
    {
        return match ($this->int(0, 9)) {
            0 => null,
            1 => $this->chance(50),
            2 => $this->anyInt(),
            3 => $this->pick([0.5, -0.0, 1.0e20, 19.99]),
            4 => [$this->hostileString()],
            5 => ['nested' => ['deep' => $this->hostileString()]],
            default => $this->hostileString(),
        };
    }
}

<?php

namespace App\Features\Auth\Services;

use App\Models\User;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use PragmaRX\Google2FA\Google2FA;

/** Double authentification par application (TOTP, RFC 6238) et codes de secours. */
final class TwoFactorAuthentication
{
    public const MAX_ATTEMPTS = 5;

    public const LOCK_SECONDS = 900;

    private const RECOVERY_CODES = 8;

    // Sans 0/O, 1/I/L : ces codes sont recopiés à la main.
    private const RECOVERY_ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    public function __construct(
        private readonly Google2FA $totp,
        private readonly AccountAccessRevoker $revoker,
    ) {}

    public function newSecret(): string
    {
        return $this->totp->generateSecretKey(32);
    }

    public function uri(User $user, string $secret): string
    {
        return $this->totp->getQRCodeUrl('Equitab', $user->email, $secret);
    }

    /** Image SVG du code QR, produite ici : le secret ne passe par aucun service externe. */
    public function qrCode(string $uri): string
    {
        $writer = new Writer(new ImageRenderer(new RendererStyle(220, 2), new SvgImageBackEnd));

        return 'data:image/svg+xml;base64,'.base64_encode($writer->writeString($uri));
    }

    /**
     * Active la protection une fois que l'application du membre a prouvé
     * qu'elle connaît le secret. Les autres sessions et les jetons API, ouverts
     * sans second facteur, sont fermés.
     *
     * @return array{0: User, 1: list<string>} le compte à jour et les codes de secours en clair
     */
    public function enable(User $user, string $secret, string $code): array
    {
        $step = $this->matchingStep($secret, $code, 0);
        if ($step === null) {
            throw ValidationException::withMessages(['code' => 'Ce code n’est pas valide. Entrez le code affiché en ce moment par votre application.']);
        }

        return DB::transaction(function () use ($user, $secret, $step): array {
            if (User::query()->lockForUpdate()->findOrFail($user->getKey())->hasTwoFactorEnabled()) {
                throw ValidationException::withMessages(['code' => 'La double authentification est déjà activée.']);
            }
            $codes = $this->newRecoveryCodes();

            return [$this->revoker->rotate($user, [
                'two_factor_enabled' => true,
                'two_factor_secret' => $secret,
                'two_factor_recovery_codes' => array_map($this->hash(...), $codes),
                'two_factor_last_step' => $step,
            ]), $codes];
        });
    }

    /**
     * Vérifie un code de l'application ou un code de secours et le consomme.
     * Le compteur d'essais est lié au compte, pas à l'IP : seule une personne
     * qui a déjà passé le premier facteur peut l'atteindre.
     *
     * @throws ValidationException
     */
    public function verify(User $user, string $code): void
    {
        $key = 'two-factor:'.$user->getKey();
        // Compter avant de vérifier : des essais simultanés ne contournent pas la limite.
        if (RateLimiter::hit($key, self::LOCK_SECONDS) > self::MAX_ATTEMPTS) {
            throw ValidationException::withMessages([
                'code' => 'Trop de tentatives. Réessayez dans '.max(1, (int) ceil(RateLimiter::availableIn($key) / 60)).' min.',
            ])->status(429);
        }

        if (! $this->consume($user, $code)) {
            throw ValidationException::withMessages([
                'code' => 'Ce code n’est pas valide ou a déjà servi. Attendez le prochain code de votre application, ou utilisez un code de secours.',
            ]);
        }

        RateLimiter::clear($key);
    }

    /** @return list<string> */
    public function replaceRecoveryCodes(User $user): array
    {
        $codes = $this->newRecoveryCodes();
        $user->forceFill(['two_factor_recovery_codes' => array_map($this->hash(...), $codes)])->save();

        return $codes;
    }

    public function disable(User $user): void
    {
        $user->forceFill([
            'two_factor_enabled' => false,
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_last_step' => null,
        ])->save();
        RateLimiter::clear('two-factor:'.$user->getKey());
    }

    private function consume(User $user, string $code): bool
    {
        return DB::transaction(function () use ($user, $code): bool {
            // Le verrou empêche deux requêtes simultanées d'utiliser le même code.
            $locked = User::query()->lockForUpdate()->findOrFail($user->getKey());
            if (! $locked->hasTwoFactorEnabled()) {
                return false;
            }

            $step = $this->matchingStep($locked->two_factor_secret, $code, (int) $locked->two_factor_last_step);
            if ($step !== null) {
                $locked->forceFill(['two_factor_last_step' => $step])->save();

                return true;
            }

            $stored = $locked->two_factor_recovery_codes ?? [];
            $remaining = array_values(array_filter($stored, fn (string $hash) => ! hash_equals($hash, $this->hash($code))));
            if (count($remaining) === count($stored)) {
                return false;
            }
            $locked->forceFill(['two_factor_recovery_codes' => $remaining])->save();

            return true;
        });
    }

    /** Tranche de 30 s du code, plus récente que $after, avec une tolérance d'une tranche ; null si invalide. */
    private function matchingStep(string $secret, string $code, int $after): ?int
    {
        $code = preg_replace('/\s+/', '', $code);
        if (! preg_match('/^\d{6}$/D', (string) $code)) {
            return null;
        }
        $step = $this->totp->verifyKeyNewer($secret, $code, $after, 1);

        return is_int($step) ? $step : null;
    }

    /** @return list<string> */
    private function newRecoveryCodes(): array
    {
        $last = strlen(self::RECOVERY_ALPHABET) - 1;

        return array_map(function () use ($last): string {
            $code = '';
            for ($i = 0; $i < 10; $i++) {
                $code .= self::RECOVERY_ALPHABET[random_int(0, $last)];
            }

            return substr($code, 0, 5).'-'.substr($code, 5);
        }, range(1, self::RECOVERY_CODES));
    }

    /** Codes aléatoires (~50 bits) : un condensé rapide suffit, la colonne est en plus chiffrée. */
    private function hash(string $code): string
    {
        return hash('sha256', preg_replace('/[^A-Z0-9]/', '', strtoupper($code)));
    }
}

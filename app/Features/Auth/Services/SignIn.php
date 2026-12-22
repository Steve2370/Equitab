<?php

namespace App\Features\Auth\Services;

use App\Features\Market\Services\MarketPreference;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Seul chemin vers une session web après un premier facteur réussi (mot de
 * passe ou Google). Un compte protégé n'est pas connecté : il attend son code.
 */
final class SignIn
{
    private const PENDING = 'auth.two_factor_pending';

    private const PENDING_SECONDS = 600;

    public function __construct(
        private readonly AccountSession $sessions,
        private readonly MarketPreference $market,
    ) {}

    public function afterFirstFactor(Request $request, User $user, bool $remember, string $method): RedirectResponse
    {
        if (! $user->hasTwoFactorEnabled()) {
            return $this->complete($request, $user, $remember);
        }

        $request->session()->regenerate();
        $request->session()->put(self::PENDING, [
            'id' => $user->getKey(),
            // Un mot de passe changé entre les deux étapes annule la première.
            'version' => (int) $user->auth_version,
            'remember' => $remember,
            'method' => $method,
            'expires_at' => now()->addSeconds(self::PENDING_SECONDS)->getTimestamp(),
        ]);

        return redirect()->route('two-factor.challenge');
    }

    public function complete(Request $request, User $user, bool $remember): RedirectResponse
    {
        Auth::guard('web')->login($user, $remember);
        $request->session()->forget(self::PENDING);
        $request->session()->regenerate();
        $this->sessions->remember($request->session(), $user);
        $this->market->inheritGuestSelection($request, $user);

        return redirect()->intended(route('dashboard', absolute: false));
    }

    /** Compte qui a réussi le premier facteur dans cette session, s'il est encore admissible. */
    public function pendingUser(Request $request): ?User
    {
        $pending = $request->session()->get(self::PENDING);
        if (! is_array($pending)) {
            return null;
        }

        $user = $pending['expires_at'] > now()->getTimestamp() ? User::find($pending['id']) : null;
        if (! $user || (int) $user->auth_version !== $pending['version'] || ! $user->canAccessAccount()) {
            $request->session()->forget(self::PENDING);

            return null;
        }

        return $user;
    }

    public function pendingRemember(Request $request): bool
    {
        return (bool) $request->session()->get(self::PENDING.'.remember', false);
    }

    /** Premier facteur utilisé, pour le journal des connexions. */
    public static function pendingMethod(Request $request): string
    {
        return (string) $request->session()->get(self::PENDING.'.method', 'session');
    }
}

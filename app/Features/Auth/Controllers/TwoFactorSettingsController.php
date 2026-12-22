<?php

namespace App\Features\Auth\Controllers;

use App\Features\Auth\Services\AccountSession;
use App\Features\Auth\Services\TwoFactorAuthentication;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Validation\ValidationException;

/**
 * Réglages de la double authentification. Réponses JSON et non props Inertia :
 * le secret et les codes de secours ne doivent pas rester dans l'historique du
 * navigateur.
 */
class TwoFactorSettingsController extends Controller
{
    private const SETUP = 'auth.two_factor_setup';

    private const SETUP_SECONDS = 900;

    public function __construct(private readonly TwoFactorAuthentication $twoFactor) {}

    /** Prépare un secret. Rien n'est enregistré dans le compte avant confirm(). */
    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user->hasTwoFactorEnabled()) {
            throw ValidationException::withMessages(['password' => 'La double authentification est déjà activée.']);
        }
        // Un compte Google n'a pas de mot de passe à confirmer.
        if ($user->password !== null) {
            $request->validate(['password' => ['required', 'string', 'current_password:web']], [
                'password.required' => 'Entrez votre mot de passe.',
                'password.current_password' => 'Ce mot de passe est incorrect.',
            ]);
        }

        $secret = $this->twoFactor->newSecret();
        $request->session()->put(self::SETUP, [
            'secret' => Crypt::encryptString($secret),
            'expires_at' => now()->addSeconds(self::SETUP_SECONDS)->getTimestamp(),
        ]);
        $uri = $this->twoFactor->uri($user, $secret);

        return $this->json(['secret' => $secret, 'uri' => $uri, 'qr' => $this->twoFactor->qrCode($uri)]);
    }

    public function confirm(Request $request): JsonResponse
    {
        $code = $this->code($request);
        $setup = $request->session()->get(self::SETUP);
        if (! is_array($setup) || $setup['expires_at'] <= now()->getTimestamp()) {
            $request->session()->forget(self::SETUP);
            throw ValidationException::withMessages(['code' => 'Cette activation a expiré. Fermez-la et recommencez.']);
        }

        [$user, $codes] = $this->twoFactor->enable($request->user(), Crypt::decryptString($setup['secret']), $code);

        // Les autres sessions viennent d'être fermées ; celle-ci continue.
        $request->session()->forget(self::SETUP);
        Auth::guard('web')->setUser($user);
        $request->session()->regenerate();
        app(AccountSession::class)->remember($request->session(), $user);

        return $this->json(['recovery_codes' => $codes]);
    }

    public function recoveryCodes(Request $request): JsonResponse
    {
        $user = $this->authorizeWithCode($request);

        return $this->json(['recovery_codes' => $this->twoFactor->replaceRecoveryCodes($user)]);
    }

    public function destroy(Request $request): JsonResponse
    {
        $this->twoFactor->disable($this->authorizeWithCode($request));

        return $this->json(['enabled' => false]);
    }

    /** Une session laissée ouverte ne suffit pas pour affaiblir la protection : il faut un code. */
    private function authorizeWithCode(Request $request): User
    {
        $code = $this->code($request);
        if (! $request->user()->hasTwoFactorEnabled()) {
            throw ValidationException::withMessages(['code' => 'La double authentification n’est pas activée.']);
        }
        $this->twoFactor->verify($request->user(), $code);

        return $request->user()->refresh();
    }

    private function code(Request $request): string
    {
        return $request->validate(['code' => ['required', 'string', 'max:32']], ['code.required' => 'Entrez votre code.'])['code'];
    }

    private function json(array $data): JsonResponse
    {
        return response()->json($data)->header('Cache-Control', 'no-store, private');
    }
}

<?php

namespace App\Features\Auth\Controllers\Api;

use App\Features\Admin\Services\ActivityLog;
use App\Features\Auth\Services\TwoFactorAuthentication;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class LoginController extends Controller
{
    public function __invoke(Request $request, TwoFactorAuthentication $twoFactor): JsonResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
            // Requis seulement si le compte a activé la double authentification.
            'code' => ['nullable', 'string', 'max:32'],
        ]);

        [$user, $token] = DB::transaction(function () use ($credentials, $request, $twoFactor): array {
            // Serializes token issuance with password recovery/revocation.
            $user = User::query()->where('email', $credentials['email'])->lockForUpdate()->first();

            if (! $user || ! $user->password || ! Hash::check($credentials['password'], $user->password)) {
                throw ValidationException::withMessages(['email' => 'Email ou mot de passe incorrect.']);
            }

            abort_unless($user->canAccessAccount(), 403, 'Ce compte est suspendu ou désactivé.');

            if ($user->hasTwoFactorEnabled()) {
                $this->requireSecondFactor($request, $twoFactor, $user, $credentials['code'] ?? null);
            }

            return [$user, $user->createToken('equitab')->plainTextToken];
        });

        return response()->json([
            'message' => 'Connexion réussie.',
            'user' => $user,
            'token' => $token,
        ]);
    }

    private function requireSecondFactor(Request $request, TwoFactorAuthentication $twoFactor, User $user, ?string $code): void
    {
        if ($code === null) {
            throw new HttpResponseException(response()->json([
                'message' => 'Entrez le code de votre application d’authentification.',
                'two_factor_required' => true,
            ], 422));
        }

        try {
            $twoFactor->verify($user, $code);
        } catch (ValidationException $e) {
            // La transaction en cours sera annulée : noter l'échec une fois la réponse envoyée.
            app()->terminating(fn () => ActivityLog::record('connexion.echec', $user->id, [
                'methode' => 'api',
                'raison' => $e->status === 429 ? 'trop_de_tentatives' : 'code_2fa',
            ], $request));
            throw $e;
        }
    }
}

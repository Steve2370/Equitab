<?php

namespace App\Features\Auth\Controllers;

use App\Features\Admin\Services\ActivityLog;
use App\Features\Auth\Services\SignIn;
use App\Features\Auth\Services\TwoFactorAuthentication;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Deuxième étape de la connexion : code de l'application ou code de secours. */
class TwoFactorChallengeController extends Controller
{
    public function __construct(private readonly SignIn $signIn) {}

    public function create(Request $request): Response|RedirectResponse
    {
        return $this->signIn->pendingUser($request)
            ? Inertia::render('Auth/TwoFactorChallenge')
            : $this->restart();
    }

    public function store(Request $request, TwoFactorAuthentication $twoFactor): RedirectResponse
    {
        $user = $this->signIn->pendingUser($request);
        if (! $user) {
            return $this->restart();
        }
        $data = $request->validate(['code' => ['required', 'string', 'max:32']], ['code.required' => 'Entrez votre code.']);

        // Protection retirée entre-temps (autre appareil, support) : le premier facteur suffit.
        if ($user->hasTwoFactorEnabled()) {
            try {
                $twoFactor->verify($user, $data['code']);
            } catch (ValidationException $e) {
                ActivityLog::record('connexion.echec', $user->id, [
                    'methode' => SignIn::pendingMethod($request),
                    'raison' => $e->status === 429 ? 'trop_de_tentatives' : 'code_2fa',
                ], $request);
                throw $e;
            }
        }

        return $this->signIn->complete($request, $user, $this->signIn->pendingRemember($request))
            ->with('success', 'Connexion réussie. Bienvenue !');
    }

    private function restart(): RedirectResponse
    {
        return redirect()->route('login')->with('status', 'Votre connexion a expiré. Veuillez recommencer.');
    }
}

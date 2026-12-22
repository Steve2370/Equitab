<?php

namespace App\Features\Auth\Controllers;

use App\Features\Auth\Requests\LoginRequest;
use App\Features\Auth\Services\EmbeddedBrowser;
use App\Features\Auth\Services\SignIn;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Inertia\Response;

class AuthenticatedSessionController extends Controller
{
    /**
     * Display the login view.
     */
    public function create(): Response
    {
        return Inertia::render('Auth/Login', [
            'canResetPassword' => Route::has('password.request'),
            'status' => session('status'),
            'embeddedBrowser' => EmbeddedBrowser::detect(request()->userAgent()),
        ]);
    }

    /**
     * Handle an incoming authentication request.
     */
    public function store(LoginRequest $request, SignIn $signIn): RedirectResponse
    {
        $user = $request->authenticate();
        $response = $signIn->afterFirstFactor($request, $user, $request->boolean('remember'), 'mot_de_passe');

        // Pas de « bienvenue » tant que le code de l'application est attendu.
        return Auth::check() ? $response->with('success', 'Connexion réussie. Bienvenue !') : $response;
    }

    /**
     * Destroy an authenticated session.
     */
    public function destroy(Request $request): RedirectResponse
    {
        Auth::guard('web')->logout();

        $request->session()->invalidate();

        $request->session()->regenerateToken();

        return redirect('/')->with('success', 'Vous avez été déconnecté.');
    }
}

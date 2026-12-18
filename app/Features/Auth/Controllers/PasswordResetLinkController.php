<?php

namespace App\Features\Auth\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use Inertia\Inertia;
use Inertia\Response;

class PasswordResetLinkController extends Controller
{
    /**
     * Display the password reset link request view.
     */
    public function create(): Response
    {
        return Inertia::render('Auth/ForgotPassword', [
            'status' => session('status'),
        ]);
    }

    /**
     * Handle an incoming password reset link request.
     */
    public function store(Request $request): RedirectResponse
    {
        $request->validate([
            'email' => 'required|email',
        ]);

        Password::sendResetLink($request->only('email'));

        // Toujours la même réponse, que le compte existe, n'existe pas ou ait
        // déjà reçu un lien il y a moins d'une minute : sinon on pouvait tester
        // des listes de courriels pour savoir qui a un compte Equitab.
        return back()->with('status', 'Si un compte existe pour cette adresse, un lien de réinitialisation vient d’être envoyé.');
    }
}

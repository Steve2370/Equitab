<?php

namespace App\Features\Auth\Controllers;

use App\Features\Auth\Services\AccountSession;
use App\Features\Auth\Services\EmbeddedBrowser;
use App\Http\Controllers\Controller;
use App\Mail\WelcomeUser;
use App\Models\User;
use App\Support\Countries;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class RegisteredUserController extends Controller
{
    /**
     * Display the registration view.
     */
    public function create(): Response
    {
        return Inertia::render('Auth/Register', [
            'embeddedBrowser' => EmbeddedBrowser::detect(request()->userAgent()),
        ]);
    }

    /**
     * Handle an incoming registration request.
     *
     * @throws ValidationException
     */
    public function store(Request $request): RedirectResponse
    {
        $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|string|lowercase|email|max:255|unique:'.User::class,
            'password' => ['required', 'confirmed', Rules\Password::defaults()],
            'country' => ['required', 'string', Rule::in(Countries::codes())],
        ]);

        $user = User::create([
            'name' => $request->name,
            'email' => $request->email,
            'password' => Hash::make($request->password),
            'country' => $request->string('country')->toString(),
            'market_country' => $request->string('country')->toString(),
        ]);

        try {
            Mail::to($user->email)->send(new WelcomeUser($user));
        } catch (\Exception $e) {
            Log::error('Welcome email failed: '.$e->getMessage());
        }

        event(new Registered($user));
        Auth::login($user);
        $request->session()->regenerate();
        app(AccountSession::class)->remember($request->session(), $user);

        return redirect()->intended(route('dashboard', absolute: false));
    }
}

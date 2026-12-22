<?php

namespace App\Features\Admin\Listeners;

use App\Features\Admin\Services\ActivityLog;
use App\Features\Auth\Services\SignIn;
use App\Models\User;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Auth\Events\Registered;
use Illuminate\Auth\Events\Verified;
use Illuminate\Events\Dispatcher;

/**
 * Connexions réussies et refusées, inscriptions, déconnexions : notées dans le
 * journal admin depuis les événements de Laravel, quel que soit le chemin
 * (formulaire, Google, API, cookie « se souvenir de moi »).
 */
class RecordAuthenticationEvents
{
    public function subscribe(Dispatcher $events): array
    {
        return [
            Login::class => 'login',
            Failed::class => 'failed',
            Lockout::class => 'lockout',
            Logout::class => 'logout',
            Registered::class => 'registered',
            PasswordReset::class => 'passwordReset',
            Verified::class => 'verified',
        ];
    }

    public function login(Login $event): void
    {
        ActivityLog::record('connexion.reussie', self::id($event->user), ['methode' => $this->method()]);
    }

    public function failed(Failed $event): void
    {
        $userId = self::id($event->user);
        $email = $event->credentials['email'] ?? null;
        if (! $userId && is_string($email)) {
            $userId = User::where('email', mb_strtolower(trim($email)))->value('id');
        }

        ActivityLog::record('connexion.echec', $userId, [
            'methode' => $this->method(),
            'raison' => 'identifiants',
            // Compte inconnu : début de l'adresse essayée, jamais l'adresse entière.
            'courriel' => $userId ? null : ActivityLog::maskEmail($email),
        ]);
    }

    public function lockout(Lockout $event): void
    {
        $email = $event->request->input('email');
        $userId = is_string($email) ? User::where('email', mb_strtolower(trim($email)))->value('id') : null;

        ActivityLog::record('connexion.echec', $userId, [
            'methode' => 'mot_de_passe',
            'raison' => 'trop_de_tentatives',
            'courriel' => $userId ? null : ActivityLog::maskEmail($email),
        ], $event->request);
    }

    public function logout(Logout $event): void
    {
        if ($id = self::id($event->user)) {
            ActivityLog::record('deconnexion', $id);
        }
    }

    public function registered(Registered $event): void
    {
        ActivityLog::record('compte.inscription', self::id($event->user), ['methode' => $this->method()]);
    }

    public function passwordReset(PasswordReset $event): void
    {
        ActivityLog::record('compte.mot_de_passe_reinitialise', self::id($event->user));
    }

    public function verified(Verified $event): void
    {
        ActivityLog::record('compte.courriel_verifie', self::id($event->user));
    }

    /** Par où passe la connexion, d'après la route en cours. */
    private function method(): string
    {
        $route = request()->route();
        $uri = (string) $route?->uri();

        return match (true) {
            str_starts_with($uri, 'auth/{provider}') => mb_substr((string) $route->parameter('provider'), 0, 20) ?: 'oauth',
            $uri === 'register', $uri === 'api/register' => 'inscription',
            $uri === 'login' => 'mot_de_passe',
            // Deuxième étape : garder la méthode de la première (mot de passe ou Google).
            $uri === 'two-factor-challenge' => SignIn::pendingMethod(request()),
            $uri === 'api/login' => 'api',
            default => 'session',
        };
    }

    private static function id(mixed $user): ?int
    {
        return $user instanceof User ? (int) $user->getKey() : null;
    }
}

<?php

namespace App\Console\Commands;

use App\Features\Admin\Services\ActivityLog;
use App\Features\Auth\Services\TwoFactorAuthentication;
use App\Models\User;
use Illuminate\Console\Command;

/** Dernier recours : téléphone et codes de secours perdus. Vérifier d'abord l'identité du membre. */
class ResetTwoFactor extends Command
{
    protected $signature = 'equitab:two-factor-reset {email : Adresse courriel du compte}';

    protected $description = 'Désactive la double authentification d’un compte qui n’a plus accès à ses codes';

    public function handle(TwoFactorAuthentication $twoFactor): int
    {
        $user = User::whereRaw('LOWER(email) = ?', [mb_strtolower(trim($this->argument('email')))])->first();
        if (! $user) {
            $this->error('Aucun compte avec cette adresse.');

            return self::FAILURE;
        }
        if (! $user->hasTwoFactorEnabled()) {
            $this->info('La double authentification n’est pas activée sur ce compte.');

            return self::SUCCESS;
        }
        if (! $this->confirm("Désactiver la double authentification de {$user->email} ?")) {
            return self::FAILURE;
        }

        $twoFactor->disable($user);
        ActivityLog::record('admin.2fa_reinitialisee', $user->id);
        $this->info('Double authentification désactivée. Le membre peut se connecter et la réactiver.');

        return self::SUCCESS;
    }
}

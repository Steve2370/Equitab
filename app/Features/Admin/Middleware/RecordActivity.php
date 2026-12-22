<?php

namespace App\Features\Admin\Middleware;

use App\Features\Admin\Services\ActivityLog;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Note dans le journal (audit_logs) les actions importantes des membres et de
 * l'administration, à un seul endroit, sans toucher aux contrôleurs. Les
 * connexions sont notées par les événements d'authentification
 * (RecordAuthenticationEvents).
 *
 * Ne garde jamais le contenu des formulaires (mots de passe, identifiants de
 * service, messages) : seulement le type d'action, ce qui est visé et quelques
 * détails choisis.
 */
class RecordActivity
{
    /** « MÉTHODE modèle de route » (sans le préfixe api/) → type d'action. */
    public const ACTIONS = [
        'POST groups' => 'groupe.cree',
        'POST group-drafts/{draft}/publish' => 'groupe.publie',
        'PUT groups/{group}' => 'groupe.modifie',
        'PATCH groups/{group}/close' => 'groupe.ferme',
        'DELETE groups/{group}' => 'groupe.supprime',
        'POST groups/{group}/join' => 'groupe.rejoint',
        'POST groups/{group}/leave' => 'groupe.quitte',
        'GET groups/{group}/credentials' => 'acces.identifiants_consultes',
        'PUT groups/{group}/service-access' => 'acces.partage',
        'PUT groups/{group}/members/{member}/service-access' => 'acces.partage',
        'POST groups/{group}/members/{member}/service-access/revoke' => 'acces.retire',
        'POST groups/{group}/subscribe' => 'paiement.abonnement_demande',
        'POST groups/{group}/pay' => 'paiement.demande',
        'POST subscriptions/confirm' => 'paiement.abonnement_confirme',
        'POST payments/{payment}/dispute' => 'litige.ouvert',
        'POST stripe/onboarding' => 'compte.stripe_connect',
        'POST stripe/identity' => 'compte.verification_identite',
        'PATCH dashboard/profile' => 'compte.profil_modifie',
        'PATCH dashboard/preferences' => 'compte.preferences_modifiees',
        'POST dashboard/preferences/avatar' => 'compte.photo_modifiee',
        'POST dashboard/preferences/two-factor/confirm' => 'compte.2fa_activee',
        'DELETE dashboard/preferences/two-factor' => 'compte.2fa_desactivee',
        'POST dashboard/preferences/two-factor/recovery-codes' => 'compte.2fa_codes_remplaces',
        'DELETE dashboard/preferences/account' => 'compte.supprime',
        'PUT password' => 'compte.mot_de_passe_modifie',
        'POST forgot-password' => 'compte.reinitialisation_demandee',

        'DELETE admin/users/{user}' => 'admin.utilisateur_supprime',
        'POST admin/users/{user}/suspend' => 'admin.utilisateur_suspendu',
        'POST admin/users/{user}/unsuspend' => 'admin.utilisateur_reactive',
        'PATCH admin/disputes/{dispute}/resolve' => 'admin.litige_traite',
        'POST admin/messages/send' => 'admin.message_envoye',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        // Avant la requête : l'auteur d'une suppression de compte n'est plus connecté après.
        $userId = $request->user()?->id;
        $response = $next($request);

        try {
            $this->record($request, $response, $userId);
        } catch (\Throwable $e) {
            Log::warning('Journal des actions : '.$e->getMessage());
        }

        return $response;
    }

    private function record(Request $request, Response $response, ?int $userId): void
    {
        $route = $request->route();
        if (! $route) {
            return;
        }
        $key = $request->method().' '.preg_replace('#^api/#', '', $route->uri());
        if (! isset(self::ACTIONS[$key]) || ! $this->succeeded($request, $response)) {
            return;
        }

        $action = self::ACTIONS[$key];
        $userId ??= $request->user()?->id;
        ActivityLog::record($action, $userId, $this->details($request, $response, $action), $request);
    }

    /**
     * Réussite : 2xx, ou redirection sans erreur de validation ni message
     * d'erreur (les contrôleurs Inertia répondent « back()->with('error') »).
     */
    private function succeeded(Request $request, Response $response): bool
    {
        $status = $response->getStatusCode();
        if ($status >= 400 || $status < 200) {
            return false;
        }
        if ($status >= 300 && $request->hasSession()) {
            // Seulement ce que CETTE requête vient de flasher : un message
            // d'une requête précédente peut encore traîner dans la session.
            $new = (array) $request->session()->get('_flash.new', []);
            if (in_array('errors', $new, true) || in_array('error', $new, true)) {
                return false;
            }
        }

        return true;
    }

    private function details(Request $request, Response $response, string $action): array
    {
        $details = [];
        foreach ($request->route()->parameters() as $name => $value) {
            $id = $value instanceof Model ? $value->getKey() : $value;
            if (is_int($id) || (is_string($id) && preg_match('/^\d{1,12}$/', $id))) {
                $details[$name] = (int) $id;
            }
        }

        $data = $response instanceof JsonResponse ? (array) $response->getData(true) : [];
        switch ($action) {
            case 'groupe.cree':
                $details['group'] ??= $data['group']['id'] ?? $data['id'] ?? null;
                break;
            case 'compte.reinitialisation_demandee':
                $details['courriel'] = ActivityLog::maskEmail($request->input('email'));
                break;
            case 'compte.profil_modifie':
            case 'compte.preferences_modifiees':
                $details['champs'] = array_slice(array_keys($request->except(['password', 'current_password', '_token', '_method'])), 0, 12);
                break;
            case 'admin.utilisateur_suspendu':
                $days = $request->input('duration_days');
                $details['jours'] = is_numeric($days) ? max(1, min(3650, (int) $days)) : null;
                break;
            case 'admin.litige_traite':
                $details['statut'] = $request->input('status') === 'resolved_refund' ? 'resolved_refund' : 'resolved_rejected';
                break;
            case 'admin.message_envoye':
                $details['destinataires'] = $request->input('recipients') === 'all' ? 'tous' : count((array) $request->input('user_ids', []));
                break;
        }

        return array_filter($details, fn ($v) => $v !== null && $v !== [] && $v !== '');
    }
}

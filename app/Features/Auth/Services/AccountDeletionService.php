<?php

namespace App\Features\Auth\Services;

use App\Features\Payment\Services\SubscriptionCancellationService;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Seul chemin de suppression d'un compte, que la demande vienne de
 * l'utilisateur lui-même ou d'un administrateur. Un simple $user->delete()
 * laissait les abonnements Stripe actifs : les membres d'un propriétaire
 * supprimé continuaient d'être prélevés, et un membre supprimé aussi, sans
 * pouvoir se reconnecter pour annuler.
 */
final class AccountDeletionService
{
    public function __construct(private readonly SubscriptionCancellationService $cancellations) {}

    /**
     * Ferme les groupes possédés, enregistre toutes les intentions
     * d'annulation et supprime le compte dans une même transaction, puis
     * appelle Stripe hors transaction. Retourne le nombre d'annulations qui
     * restent à reprendre (equitab:reconcile-payments les réessaie).
     */
    public function delete(User $user): int
    {
        $members = DB::transaction(function () use ($user) {
            $ownedIds = Group::withTrashed()->where('owner_id', $user->id)->pluck('id');
            Group::withTrashed()->whereIn('id', $ownedIds)->update(['status' => 'closed']);
            $members = GroupMember::where(fn ($query) => $query->where('user_id', $user->id)
                ->orWhereIn('group_id', $ownedIds))->lockForUpdate()->get();
            foreach ($members as $member) {
                $member->update(['cancellation_requested_at' => $member->cancellation_requested_at ?? now()]);
            }
            // Aucun jeton API ni session « se souvenir de moi » ne doit survivre au compte.
            $user->tokens()->delete();
            $user->forceFill(['auth_version' => $user->auth_version + 1])->save();
            $user->delete();

            return $members;
        });

        $pending = 0;
        foreach ($members as $member) {
            try {
                if (! $this->cancellations->request($member)) {
                    $pending++;
                }
            } catch (Throwable) {
                $pending++;
                Log::warning('Annulation après suppression de compte à reprendre.', ['member_id' => $member->id]);
            }
        }

        return $pending;
    }
}

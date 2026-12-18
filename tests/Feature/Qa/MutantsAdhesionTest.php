<?php

namespace Tests\Feature\Qa;

use App\Features\Group\Services\GroupAccess;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * Tue les mutants survivants de GroupAccess::authorizeSubscription : chaque
 * garde-fou d'adhésion doit refuser seul, avec le bon code.
 */
class MutantsAdhesionTest extends TestCase
{
    use RefreshDatabase;

    private function refusal(User $user, Group $group, ?GroupMember $member = null): int
    {
        try {
            app(GroupAccess::class)->authorizeSubscription($user, $group, null, $member);
        } catch (HttpException $e) {
            return $e->getStatusCode();
        }

        return 0;
    }

    /** Mutant : abort_if(owner) retiré. */
    public function test_owner_cannot_subscribe_to_their_own_group(): void
    {
        $group = Group::factory()->create();

        $this->assertSame(403, $this->refusal($group->owner, $group));
    }

    /** Mutant : abort_if(trashed) retiré. */
    public function test_deleted_group_accepts_no_subscription(): void
    {
        $group = Group::factory()->create();
        $group->delete();

        $this->assertSame(404, $this->refusal(User::factory()->create(), $group));
    }

    /** Mutant || → && : un groupe encore « open » mais plein refuse un nouveau membre. */
    public function test_open_group_that_is_already_full_refuses_a_newcomer(): void
    {
        $group = Group::factory()->create(['status' => 'open', 'max_members' => 3, 'current_members' => 3]);

        $this->assertSame(409, $this->refusal(User::factory()->create(), $group));
    }

    /** Mutant && → || sur $admitted : une adhésion suspendue ne compte pas comme une place. */
    public function test_suspended_member_is_not_admitted_into_a_full_group(): void
    {
        $group = Group::factory()->create(['status' => 'open', 'max_members' => 3, 'current_members' => 3]);
        $user = User::factory()->create();
        $member = GroupMember::factory()->for($group)->for($user)->create(['status' => 'suspended']);

        $this->assertSame(409, $this->refusal($user, $group, $member));
    }

    /** Mutants sur $existingCommitment : une simple ligne de membre n'est pas un engagement payé. */
    public function test_retired_service_refuses_a_member_row_without_any_payment_commitment(): void
    {
        $subscription = Subscription::factory()->create(['is_active' => false]);
        $group = Group::factory()->for($subscription)->create();
        $user = User::factory()->create();
        $member = GroupMember::factory()->for($group)->for($user)->pendingPayment()->create();

        $this->assertSame(403, $this->refusal($user, $group, $member));

        // Avec un abonnement Stripe déjà créé, la reprise reste possible.
        $member->update(['stripe_subscription_id' => 'sub_resume']);
        $this->assertSame(0, $this->refusal($user, $group, $member->fresh()));
    }

    /** Mutants 403 → 402/404 : une adhésion quittée est refusée comme interdite. */
    public function test_member_who_left_is_refused_with_forbidden(): void
    {
        $group = Group::factory()->create();
        $user = User::factory()->create();
        $member = GroupMember::factory()->for($group)->for($user)->create(['status' => 'left']);

        $this->assertSame(403, $this->refusal($user, $group, $member));
    }

    /** Mutant ??= → = : un mode d'accès choisi explicitement n'est pas écrasé par celui du service. */
    public function test_explicit_access_mode_is_kept_on_creation(): void
    {
        $subscription = Subscription::factory()->create(['access_mode' => 'credentials']);
        $group = Group::factory()->for($subscription)->create(['access_mode' => 'invitation']);

        $this->assertSame('invitation', $group->fresh()->access_mode);
    }
}

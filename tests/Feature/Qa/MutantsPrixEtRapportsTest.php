<?php

namespace Tests\Feature\Qa;

use App\Features\Payment\Contracts\PaymentGatewayInterface;
use App\Features\Reports\Services\CurrencyReportService;
use App\Jobs\RecalculateGroupPrices;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Subscription;
use App\Models\User;
use App\Support\Countries;
use Illuminate\Validation\ValidationException;
use Mockery;
use Tests\Support\BillingTestCase;

/**
 * Tests écrits pour tuer les mutants survivants de la campagne Infection du
 * 2026-12-18 sur les montants : arrondi des parts, recalcul des prix et
 * économies affichées au membre. Chaque test cite le mutant qu'il tue.
 */
class MutantsPrixEtRapportsTest extends BillingTestCase
{
    private function groupWithActiveMembers(int $totalPrice, int $paying): Group
    {
        $group = Group::factory()->create(['total_price' => $totalPrice, 'max_members' => 10]);
        GroupMember::factory()->owner()->for($group)->create(['user_id' => $group->owner_id]);
        GroupMember::factory()->count($paying)->for($group)->create();

        return $group;
    }

    /** Mutants round → ceil dans Group::calculateCurrentPricePerMember et calculatePricePerMemberIfJoined. */
    public function test_member_share_is_rounded_to_the_nearest_cent_not_up(): void
    {
        // 1000 ¢ pour 3 actifs = 333,33 ¢ : la part est 333, pas 334.
        $group = $this->groupWithActiveMembers(1000, 2);
        $this->assertSame(333, $group->calculateCurrentPricePerMember());
        $this->assertSame(666, $group->calculateOwnerNetEarnings());

        // Avant d'adhérer : 1001 ¢ pour 4 = 250,25 ¢ → 250.
        $group = $this->groupWithActiveMembers(1001, 2);
        $this->assertSame(250, $group->calculatePricePerMemberIfJoined());

        // Une demi-cent s'arrondit vers le haut (règle d'arrondi de PHP).
        $group = $this->groupWithActiveMembers(1001, 1);
        $this->assertSame(501, $group->calculateCurrentPricePerMember());
    }

    /** Mutant continue → break dans RecalculateGroupPrices. */
    public function test_recalculation_still_updates_members_after_one_without_a_stripe_item(): void
    {
        $group = Group::factory()->create(['total_price' => 3000, 'max_members' => 3, 'current_members' => 3]);
        GroupMember::factory()->owner()->for($group)->create(['user_id' => $group->owner_id]);
        // Créé en premier : sans article Stripe, il est sauté.
        GroupMember::factory()->for($group)->create(['share_amount' => 1500]);
        $billed = GroupMember::factory()->for($group)->create([
            'share_amount' => 1500, 'stripe_subscription_item_id' => 'si_after',
            'stripe_subscription_id' => 'sub_after', 'subscription_status' => 'active',
        ]);
        $gateway = Mockery::mock(PaymentGatewayInterface::class);
        $gateway->shouldReceive('createMonthlyPrice')->once()->andReturn('price_new');
        $gateway->shouldReceive('updateSubscriptionItemPrice')->once()->with('si_after', 'price_new');

        (new RecalculateGroupPrices)->handle($gateway);

        $this->assertSame(1000, $billed->fresh()->share_amount);
    }

    /** Mutant += → = dans CurrencyReportService::monthlyMemberships. */
    public function test_member_savings_add_up_across_every_group_of_the_currency(): void
    {
        $user = User::factory()->create();
        foreach ([[2400, 500], [1800, 600]] as [$catalogue, $share]) {
            $subscription = Subscription::factory()->create(['monthly_price' => $catalogue, 'currency' => 'CAD']);
            $group = Group::factory()->for($subscription)->create();
            GroupMember::factory()->for($group)->for($user)->create(['share_amount' => $share]);
        }

        $totals = app(CurrencyReportService::class)->monthlyMemberships($user)['monthlyTotalsByCurrency'];

        $this->assertSame(1100, $totals[0]['monthlySpend']);
        $this->assertSame((2400 - 500) + (1800 - 600), $totals[0]['totalSavings']);
    }

    /** Mutants sur trim et le transtypage dans Countries::normalize. */
    public function test_country_codes_are_trimmed_and_uppercased_and_null_is_refused(): void
    {
        $this->assertSame('CA', Countries::normalize(' ca '));
        $this->expectException(ValidationException::class);
        Countries::normalize(null);
    }
}

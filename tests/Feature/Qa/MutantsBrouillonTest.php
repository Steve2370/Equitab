<?php

namespace Tests\Feature\Qa;

use App\Features\Group\Services\GroupDraftData;
use App\Models\Subscription;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Tue les mutants survivants de GroupDraftData : aperçu de la part et
 * capacité maximale du service, aux limites exactes.
 */
class MutantsBrouillonTest extends TestCase
{
    use RefreshDatabase;

    private function data(Subscription $subscription, array $overrides = []): array
    {
        return [
            'subscription_id' => $subscription->id, 'name' => 'Famille', 'tier' => 'standard',
            'max_members' => 4, 'total_price' => 1999, 'currency' => 'CAD', 'split_type' => 'equal',
            'visibility' => 'public', 'renewal_date' => now()->addMonth()->toDateString(), 'auto_renew' => true,
            ...$overrides,
        ];
    }

    /** Mutants / → *, round → floor/ceil, < → <= sur le prix et le nombre de membres. */
    public function test_preview_share_is_rounded_to_the_nearest_cent_from_the_minimums(): void
    {
        $subscription = Subscription::factory()->create(['max_members' => 6, 'currency' => 'CAD']);
        $preview = fn (int $price, int $members) => app(GroupDraftData::class)
            ->preview(['subscription_id' => $subscription->id, 'total_price' => $price, 'max_members' => $members]);

        $this->assertSame(333, $preview(1000, 3)['full_group_share']);
        $this->assertSame(501, $preview(1001, 2)['full_group_share']);
        // Les minimums de publication donnent déjà un aperçu.
        $this->assertSame(['full_group_share' => 50, 'total_price' => 100, 'max_members' => 2, 'currency' => 'CAD'], $preview(100, 2));
        $this->assertNull($preview(99, 2));
        $this->assertNull($preview(100, 1));
    }

    /** Mutant > → >= sur la capacité du service. */
    public function test_publication_accepts_exactly_the_service_capacity_and_refuses_one_more(): void
    {
        $subscription = Subscription::factory()->create(['max_members' => 5, 'currency' => 'CAD', 'is_active' => true]);
        $data = app(GroupDraftData::class);

        $this->assertSame(5, $data->forPublication($this->data($subscription, ['max_members' => 5]))['max_members']);

        $this->expectException(ValidationException::class);
        $data->forPublication($this->data($subscription, ['max_members' => 6]));
    }

    public static function requiredForPublication(): array
    {
        return array_map(fn ($field) => [$field], [
            'tier' => 'tier', 'max_members' => 'max_members', 'total_price' => 'total_price',
            'split_type' => 'split_type', 'visibility' => 'visibility', 'renewal_date' => 'renewal_date',
            'auto_renew' => 'auto_renew',
        ]);
    }

    /** Mutants : « required » retiré d'une règle de publication, messages français perdus. */
    #[DataProvider('requiredForPublication')]
    public function test_publication_refuses_a_missing_field_with_the_french_message(string $field): void
    {
        $subscription = Subscription::factory()->create(['max_members' => 6, 'currency' => 'CAD']);
        $data = $this->data($subscription);
        unset($data[$field]);

        try {
            app(GroupDraftData::class)->forPublication($data);
            $this->fail("La publication doit exiger {$field}.");
        } catch (ValidationException $e) {
            $this->assertSame(['Ce renseignement est obligatoire.'], $e->errors()[$field] ?? null);
        }
    }

    /** Mutants sur min:100 / min:0 et « nullable » : les limites exactes des montants et champs facultatifs. */
    public function test_amount_limits_and_optional_fields_at_their_exact_boundaries(): void
    {
        $subscription = Subscription::factory()->create(['max_members' => 6, 'currency' => 'CAD']);
        $data = app(GroupDraftData::class);

        $published = $data->forPublication($this->data($subscription, ['total_price' => 100, 'description' => null]));
        $this->assertSame(100, $published['total_price']);
        $this->assertNull($published['description']);

        $draftRules = fn (array $values) => validator($values, $data->rules())->errors()->keys();
        $this->assertSame([], $draftRules(['total_price' => 0, 'renewal_date' => null, 'description' => null]));
        $this->assertSame(['total_price'], $draftRules(['total_price' => -1]));
        $this->assertContains('total_price', validator(['total_price' => 99], $data->rules(true))->errors()->keys());
    }

    /** Mutants || → && : un aperçu sans service ou avec un prix non numérique ne calcule rien. */
    public function test_preview_needs_a_service_and_numeric_values(): void
    {
        $subscription = Subscription::factory()->create(['max_members' => 6, 'currency' => 'CAD']);
        $data = app(GroupDraftData::class);

        $this->assertNull($data->preview(['total_price' => 1000, 'max_members' => 3]));
        $this->assertNull($data->preview(['subscription_id' => $subscription->id, 'total_price' => 'beaucoup', 'max_members' => 3]));
    }
}

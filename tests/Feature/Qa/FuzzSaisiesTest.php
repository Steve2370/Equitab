<?php

namespace Tests\Feature\Qa;

use App\Models\Group;
use App\Models\GroupDraft;
use App\Models\Subscription;
use App\Support\Currency;
use App\Support\MoneyFormatter;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tests\Support\Fuzz;
use Tests\Support\GroupDraftTestCase;

/**
 * Fuzzing reproductible des saisies humaines : montants, devises, brouillons
 * de groupe et identifiants du service. Rejouer un échec : FUZZ_SEED=<graine>.
 * Explorer : FUZZ_SEED=hasard.
 */
class FuzzSaisiesTest extends GroupDraftTestCase
{
    public function test_money_formatter_keeps_every_cent_for_any_integer(): void
    {
        $fuzz = Fuzz::fromEnv(__FUNCTION__);

        for ($i = 0; $i < 3000; $i++) {
            $amount = $fuzz->anyInt();
            $currency = $fuzz->pick(['CAD', 'EUR', 'cad', ' eur ']);
            $context = $fuzz->context("montant {$amount} {$currency}");

            $text = MoneyFormatter::format($amount, $currency);

            $label = str_contains(strtoupper($currency), 'CAD') ? '$ CAD' : '€ EUR';
            $this->assertStringEndsWith("\u{00A0}".$label, $text, $context);
            $number = substr($text, 0, -strlen("\u{00A0}".$label));
            $this->assertMatchesRegularExpression('/^-?\d{1,3}(\x{202F}\d{3})*,\d{2}$/u', $number, $context);

            // Relecture : le texte redonne exactement l'entier, sans flottant.
            $digits = ltrim(str_replace(["\u{202F}", ',', '-'], '', $number), '0');
            $expected = ltrim(ltrim((string) $amount, '-'), '0');
            $this->assertSame($expected, $digits, $context);
            $this->assertSame($amount < 0, str_starts_with($number, '-'), $context);
        }
    }

    public function test_currency_normalization_accepts_only_supported_codes(): void
    {
        $fuzz = Fuzz::fromEnv(__FUNCTION__);

        for ($i = 0; $i < 500; $i++) {
            $raw = $fuzz->chance(30)
                ? $fuzz->pick(['cad', 'Eur', " CAD\n", "\tEUR "]).($fuzz->chance(50) ? '' : $fuzz->hostileString())
                : $fuzz->hostileString();
            $context = $fuzz->context('devise '.json_encode($raw));
            try {
                $normalized = Currency::normalize($raw);
            } catch (InvalidArgumentException) {
                $this->assertNotContains(strtoupper(trim($raw)), Currency::SUPPORTED, $context);

                continue;
            }
            $this->assertContains($normalized, Currency::SUPPORTED, $context);
            $this->assertSame($normalized, strtoupper(trim($raw)), $context);
        }
    }

    public function test_hostile_draft_saves_are_refused_clearly_or_kept_as_typed(): void
    {
        $fuzz = Fuzz::fromEnv(__FUNCTION__);
        $owner = $this->readyOwner();
        $valid = $this->validDraftData();
        // Les limites de débit ont leurs propres tests ; ici on veut tous les essais.
        $this->withoutMiddleware(ThrottleRequests::class);

        foreach (['/group-drafts', '/api/group-drafts'] as $base) {
            $this->authenticateDraftOwner($owner, $base);
            for ($i = 0; $i < 60; $i++) {
                $data = $valid;
                foreach ($fuzz->chance(20) ? array_keys($data) : [$fuzz->pick(array_keys($data))] as $field) {
                    $data[$field] = $fuzz->hostileValue();
                }
                if ($fuzz->chance(10)) {
                    $data[$fuzz->pick(['credential_password', 'owner_id', 'status', '__proto__'])] = $fuzz->hostileValue();
                }
                $context = $fuzz->context("{$base} #{$i} ".json_encode($data, JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));

                $response = $this->postJson($base, ['id' => (string) Str::uuid(), 'data' => $data]);

                $this->assertContains($response->status(), [201, 422], $context."\n".$response->getContent());
                if ($response->status() === 422) {
                    $this->assertNotEmpty($response->json('errors'), $context);
                    $this->assertIsString($response->json('message'), $context);

                    continue;
                }

                $draft = GroupDraft::findOrFail($response->json('draft.id'));
                foreach (['name', 'description', 'total_price', 'max_members', 'subscription_id'] as $field) {
                    $this->assertSame($this->asLaravelReceivesIt($data[$field] ?? null), $draft->data[$field] ?? null, $context." champ {$field}");
                }
                // Ce qui est accepté respecte les limites, quel que soit le type envoyé.
                $stored = $draft->data;
                $this->assertTrue(! isset($stored['total_price']) || (is_int($stored['total_price']) && $stored['total_price'] >= 0 && $stored['total_price'] <= 99999999), $context.' total_price hors limites');
                $this->assertTrue(! isset($stored['max_members']) || (is_int($stored['max_members']) && $stored['max_members'] >= 2 && $stored['max_members'] <= 10), $context.' max_members hors limites');
                $this->assertTrue(! isset($stored['name']) || (is_string($stored['name']) && mb_strlen($stored['name']) <= 255), $context.' nom trop long');
                $this->assertTrue(! isset($stored['currency']) || in_array($stored['currency'], Currency::SUPPORTED, true), $context.' devise inconnue');
                // Ce qui a été accepté doit pouvoir être relu et repris sans erreur.
                $this->getJson("{$base}/{$draft->id}")->assertOk();
                $this->get("/dashboard/groups/drafts/{$draft->id}")->assertOk();
            }
        }
        $this->assertNoPublishedEffects();
    }

    public function test_hostile_service_credentials_are_refused_or_stored_exactly_and_never_echoed(): void
    {
        $fuzz = Fuzz::fromEnv(__FUNCTION__);
        $owner = $this->readyOwner();
        $this->actingAs($owner, 'web');
        // La limite de 10 publications par minute a ses propres tests ; ici on veut les 40 essais.
        $this->withoutMiddleware(ThrottleRequests::class);
        $subscription = Subscription::factory()->create(['max_members' => 6]);
        $this->productGateway->shouldReceive('ensureProduct')->andReturnUsing(fn (string $id) => 'prod_'.substr($id, 0, 8));

        for ($i = 0; $i < 40; $i++) {
            $draft = $this->draftFor($owner, $this->validDraftData($subscription));
            $payload = ['version' => 1, 'certify' => true];
            foreach (['credential_email', 'credential_password', 'credential_notes'] as $field) {
                if ($fuzz->chance(70)) {
                    $payload[$field] = $fuzz->chance(80) ? $fuzz->hostileString() : $fuzz->hostileValue();
                }
            }
            if ($fuzz->chance(30)) {
                $payload['credential_email'] = $fuzz->pick(['membre@example.com', 'a+b@example.co', 'x@y']);
            }
            $context = $fuzz->context("#{$i} ".json_encode($payload, JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
            $groups = Group::count();

            $response = $this->postJson("/group-drafts/{$draft->id}/publish", $payload);

            $this->assertContains($response->status(), [200, 422], $context."\n".$response->getContent());
            $secrets = array_filter([$payload['credential_password'] ?? null], fn ($s) => is_string($s) && strlen(trim($s)) >= 6);
            $this->assertSecretsAbsent($draft, $secrets, $response);
            if ($response->status() === 422) {
                $this->assertSame($groups, Group::count(), $context.' : un refus ne doit rien publier');
                $this->assertSame('draft', $draft->fresh()->status, $context);

                continue;
            }

            $group = Group::findOrFail($response->json('group_id'));
            foreach (['credential_email', 'credential_password', 'credential_notes'] as $field) {
                $this->assertSame($this->asLaravelReceivesIt($payload[$field] ?? null), $group->{$field}, $context." champ {$field}");
            }
        }
    }

    /** Les intergiciels TrimStrings et ConvertEmptyStringsToNull, appliqués à la main. */
    private function asLaravelReceivesIt(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }
        $trimmed = Str::trim($value);

        return $trimmed === '' ? null : $trimmed;
    }
}

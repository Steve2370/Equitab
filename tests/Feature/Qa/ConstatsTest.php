<?php

namespace Tests\Feature\Qa;

use Illuminate\Support\Str;
use Tests\Support\GroupDraftTestCase;

/**
 * Défauts trouvés par le fuzzing, réduits à la plus petite saisie et figés
 * sans hasard. Chaque test échouait sur le code d'avant sa correction.
 */
class ConstatsTest extends GroupDraftTestCase
{
    /**
     * FUZZ : un octet nul au milieu d'un nom passait la validation ; PostgreSQL
     * tronque alors le texte (« Famille\0Tremblay » publié sous « Famille »).
     */
    public function test_group_name_with_a_null_byte_is_refused_clearly(): void
    {
        $owner = $this->readyOwner();
        $this->actingAs($owner, 'web');

        foreach (['name' => "Famille\0Tremblay", 'description' => "Partage\u{0007} familial"] as $field => $value) {
            $this->postJson('/group-drafts', ['id' => (string) Str::uuid(), 'data' => [$field => $value]])
                ->assertUnprocessable()
                ->assertJsonValidationErrors(["data.{$field}" => 'Retirez les caractères invisibles de ce texte.']);
        }

        // Les retours à la ligne et les tabulations d'une description restent permis.
        $this->postJson('/group-drafts', ['id' => (string) Str::uuid(), 'data' => ['description' => "Ligne 1\nLigne 2\r\n\tfin"]])
            ->assertCreated();
        $this->assertDatabaseCount('group_drafts', 1);
    }
}

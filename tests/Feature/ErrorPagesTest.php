<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Inertia\Testing\AssertableInertia as Assert;
use RuntimeException;
use Tests\TestCase;

/**
 * Pages d'erreur thémées (production seulement) et page de secours autonome
 * quand la page d'erreur normale ne peut pas s'afficher.
 */
class ErrorPagesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Route::get('/__test/panne', fn () => throw new RuntimeException('panne simulée'));
        // Les pages thémées ne s'appliquent pas en local ni en test : on simule la production.
        $this->app['env'] = 'production';
    }

    public function test_missing_page_shows_the_themed_404(): void
    {
        $this->get('/cette-page-nexiste-pas')
            ->assertNotFound()
            ->assertInertia(fn (Assert $page) => $page->component('Error')->where('status', 404));
    }

    public function test_server_error_shows_the_themed_500(): void
    {
        $this->get('/__test/panne')
            ->assertStatus(500)
            ->assertInertia(fn (Assert $page) => $page->component('Error')->where('status', 500));
    }

    public function test_fallback_page_when_the_themed_page_cannot_render(): void
    {
        Inertia::shouldReceive('render')->andThrow(new RuntimeException('base de données indisponible'));

        $response = $this->get('/__test/panne')->assertStatus(500);
        $html = $response->getContent();

        $this->assertStringContainsString('Un petit pépin', $html);
        $this->assertStringContainsString('de notre côté.', $html);
        $this->assertStringContainsString('id="e5-scene"', $html, 'Même illustration que la page normale');
        $this->assertStringContainsString('href="/__test/panne"', $html, 'Réessayer recharge la même adresse');
        $this->assertStringNotContainsString('/build/', $html, 'Aucun fichier compilé requis');
        $this->assertStringNotContainsString('<script', $html, 'Aucun JavaScript requis');
    }

    public function test_fallback_404_keeps_the_missing_part_illustration(): void
    {
        Inertia::shouldReceive('render')->andThrow(new RuntimeException('base de données indisponible'));

        $html = $this->get('/cette-page-nexiste-pas')->assertNotFound()->getContent();

        $this->assertStringContainsString('Il manque', $html);
        $this->assertStringContainsString('id="e4-scene"', $html);
        $this->assertStringContainsString('href="/services"', $html);
    }

    public function test_json_requests_keep_json_errors(): void
    {
        $this->getJson('/cette-page-nexiste-pas')
            ->assertNotFound()
            ->assertHeader('Content-Type', 'application/json');
    }
}

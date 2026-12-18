<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SecurityHeadersTest extends TestCase
{
    use RefreshDatabase;

    public function test_pages_refuse_to_be_framed_by_other_sites_without_duplicating_nginx_headers(): void
    {
        $response = $this->get('/conditions');

        $response->assertOk()->assertHeader('Content-Security-Policy', "frame-ancestors 'self'");
        // Posés par Nginx : l'application ne doit pas les répéter.
        $response->assertHeaderMissing('X-Frame-Options');
        $response->assertHeaderMissing('Strict-Transport-Security');
    }
}

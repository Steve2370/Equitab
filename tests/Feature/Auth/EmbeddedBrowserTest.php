<?php

namespace Tests\Feature\Auth;

use App\Features\Auth\Services\EmbeddedBrowser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Socialite\Facades\Socialite;
use Tests\TestCase;

/**
 * Google refuse OAuth dans les navigateurs intégrés (403 disallowed_useragent).
 * Les visiteurs venus d'une pub Facebook ne doivent jamais tomber sur cette erreur.
 */
class EmbeddedBrowserTest extends TestCase
{
    use RefreshDatabase;

    private const FACEBOOK_IOS = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/22B83 [FBAN/FBIOS;FBAV/489.0.0.47.106;FBBV/676543210;FBDV/iPhone15,2;FBMD/iPhone;FBSN/iOS;FBSV/18.1;FBSS/3;FBCR/;FBID/phone;FBLC/fr_CA;FBOP/5;FBRV/0]';

    private const FACEBOOK_ANDROID = 'Mozilla/5.0 (Linux; Android 14; SM-S918W Build/UP1A.231005.007; wv) AppleWebKit/537.36 (KHTML, like Gecko) Version/4.0 Chrome/130.0.6723.102 Mobile Safari/537.36 [FB_IAB/FB4A;FBAV/489.0.0.66.81;]';

    private const INSTAGRAM = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 Instagram 356.0.0.24.82 (iPhone15,2; iOS 18_1; fr_CA; fr; scale=3.00; 1179x2556; 654321)';

    private const SAFARI_IOS = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Mobile/15E148 Safari/604.1';

    private const CHROME_ANDROID = 'Mozilla/5.0 (Linux; Android 14; SM-S918W) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.6723.102 Mobile Safari/537.36';

    private const CHROME_DESKTOP = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Safari/537.36';

    public function test_detects_in_app_browsers_and_leaves_real_browsers_alone(): void
    {
        foreach ([self::FACEBOOK_IOS, self::FACEBOOK_ANDROID, self::INSTAGRAM] as $agent) {
            $this->assertTrue(EmbeddedBrowser::detect($agent), $agent);
        }

        foreach ([self::SAFARI_IOS, self::CHROME_ANDROID, self::CHROME_DESKTOP, '', null] as $agent) {
            $this->assertFalse(EmbeddedBrowser::detect($agent), (string) $agent);
        }
    }

    public function test_register_page_flags_the_facebook_browser(): void
    {
        $this->withHeader('User-Agent', self::FACEBOOK_IOS)->get('/register')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Auth/Register')->where('embeddedBrowser', true));

        $this->withHeader('User-Agent', self::SAFARI_IOS)->get('/register')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Auth/Register')->where('embeddedBrowser', false));
    }

    public function test_login_page_flags_the_facebook_browser(): void
    {
        $this->withHeader('User-Agent', self::FACEBOOK_ANDROID)->get('/login')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Auth/Login')->where('embeddedBrowser', true));

        $this->withHeader('User-Agent', self::CHROME_DESKTOP)->get('/login')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Auth/Login')->where('embeddedBrowser', false));
    }

    public function test_google_redirect_from_the_facebook_browser_returns_to_the_page_instead_of_googles_error(): void
    {
        Socialite::shouldReceive('driver')->never();

        $this->withHeaders(['User-Agent' => self::FACEBOOK_IOS, 'Referer' => 'https://equitab.ca/register'])
            ->get('/auth/google/redirect?country=CA')
            ->assertRedirect('/register')
            ->assertSessionMissing('registration_country');

        $this->withHeaders(['User-Agent' => self::INSTAGRAM, 'Referer' => 'https://equitab.ca/login'])
            ->get('/auth/google/redirect')
            ->assertRedirect('/login');

        // Un Referer externe ne peut pas devenir une destination.
        $this->withHeaders(['User-Agent' => self::FACEBOOK_ANDROID, 'Referer' => 'https://exemple.test/piege'])
            ->get('/auth/google/redirect')
            ->assertRedirect('/login');
    }

    public function test_real_browsers_still_go_to_google(): void
    {
        $response = $this->withHeader('User-Agent', self::SAFARI_IOS)->get('/auth/google/redirect');

        $response->assertStatus(302);
        $this->assertStringStartsWith('https://accounts.google.com/', $response->headers->get('Location'));
    }
}

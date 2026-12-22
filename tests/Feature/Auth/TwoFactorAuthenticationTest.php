<?php

namespace Tests\Feature\Auth;

use App\Models\OauthProvider;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\GoogleProvider;
use Laravel\Socialite\Two\User as GoogleUser;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PragmaRX\Google2FA\Google2FA;

class TwoFactorAuthenticationTest extends AccountSecurityTestCase
{
    private const URL = '/dashboard/preferences/two-factor';

    private const SECRET = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';

    private const RECOVERY = 'ABCDE-FGHJK';

    private function protectedUser(array $attributes = []): User
    {
        $user = User::factory()->create($attributes);
        $user->forceFill([
            'two_factor_enabled' => true,
            'two_factor_secret' => self::SECRET,
            'two_factor_recovery_codes' => [hash('sha256', 'ABCDEFGHJK'), hash('sha256', 'MNPQRSTUVW')],
        ])->save();

        return $user;
    }

    /** Code valable à un écart donné, en tranches de 30 secondes. */
    private function code(int $offset = 0, string $secret = self::SECRET): string
    {
        $totp = new Google2FA;

        return $totp->oathTotp($secret, $totp->getTimestamp() + $offset);
    }

    private function wrongCode(): string
    {
        $valid = array_map($this->code(...), range(-2, 2));
        for ($i = 0; ; $i++) {
            $code = str_pad((string) $i, 6, '0', STR_PAD_LEFT);
            if (! in_array($code, $valid, true)) {
                return $code;
            }
        }
    }

    private function passwordStep(User $user, array $extra = []): TestResponse
    {
        return $this->post('/login', ['email' => $user->email, 'password' => 'password', ...$extra]);
    }

    private function lastLog(string $action): ?array
    {
        $row = DB::table('audit_logs')->where('action', $action)->latest('id')->value('metadata');

        return $row === null ? null : json_decode($row, true);
    }

    // --- Activation ---

    public function test_member_can_enable_it_and_gets_one_time_recovery_codes(): void
    {
        $user = User::factory()->create();
        $user->createToken('ancien');

        $setup = $this->actingAs($user)->postJson(self::URL, ['password' => 'password'])->assertOk();
        $this->assertStringContainsString('no-store', $setup->headers->get('Cache-Control'));
        $this->assertStringStartsWith('data:image/svg+xml;base64,', $setup->json('qr'));
        $this->assertStringStartsWith('otpauth://totp/Equitab:', $setup->json('uri'));
        $this->assertFalse($user->fresh()->hasTwoFactorEnabled(), 'Rien ne change avant la confirmation.');

        $codes = $this->postJson(self::URL.'/confirm', ['code' => $this->code(0, $setup->json('secret'))])
            ->assertOk()->json('recovery_codes');

        $user->refresh();
        $this->assertTrue($user->hasTwoFactorEnabled());
        $this->assertCount(8, array_unique($codes));
        $this->assertSame(1, $user->auth_version, 'Les autres sessions sont fermées.');
        $this->assertSame(0, $user->tokens()->count());
        // Rien de lisible en base.
        $raw = DB::table('users')->find($user->id);
        $this->assertStringNotContainsString($setup->json('secret'), $raw->two_factor_secret);
        $this->assertStringNotContainsString($codes[0], json_encode($user->two_factor_recovery_codes));
        $this->assertNotNull($this->lastLog('compte.2fa_activee'));

        // La session courante continue, et la page ne reçoit jamais le secret.
        $this->get('/dashboard/preferences')->assertOk()
            ->assertInertia(fn ($page) => $page->where('twoFactor', ['enabled' => true, 'recoveryCodesLeft' => 8]))
            ->assertDontSee($setup->json('secret'));
    }

    public function test_enabling_requires_the_password_and_a_valid_code(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $this->postJson(self::URL)->assertJsonValidationErrorFor('password');
        $this->postJson(self::URL, ['password' => 'faux'])->assertJsonValidationErrorFor('password');
        $this->postJson(self::URL.'/confirm', ['code' => '123456'])->assertJsonValidationErrorFor('code');

        $secret = $this->postJson(self::URL, ['password' => 'password'])->json('secret');
        $this->postJson(self::URL.'/confirm', ['code' => 'abcdef'])->assertJsonValidationErrorFor('code');
        $this->travel(16)->minutes();
        $this->postJson(self::URL.'/confirm', ['code' => $this->code(0, $secret)])->assertJsonValidationErrorFor('code');

        $this->assertFalse($user->fresh()->hasTwoFactorEnabled());
    }

    public function test_google_account_without_password_can_enable_it(): void
    {
        $user = User::factory()->create(['password' => null]);

        $secret = $this->actingAs($user)->postJson(self::URL)->assertOk()->json('secret');
        $this->postJson(self::URL.'/confirm', ['code' => $this->code(0, $secret)])->assertOk();

        $this->assertTrue($user->fresh()->hasTwoFactorEnabled());
    }

    public function test_settings_are_closed_to_guests_and_an_active_secret_cannot_be_replaced(): void
    {
        $this->postJson(self::URL)->assertUnauthorized();

        $this->actingAs($this->protectedUser())->postJson(self::URL, ['password' => 'password'])
            ->assertJsonValidationErrorFor('password');
    }

    // --- Connexion ---

    public function test_password_alone_does_not_open_a_session(): void
    {
        $user = $this->protectedUser();

        $this->passwordStep($user)->assertRedirect('/two-factor-challenge')->assertSessionMissing('success');

        $this->assertGuest();
        $this->get('/dashboard')->assertRedirect('/login');
        $this->get('/two-factor-challenge')->assertOk();
        $this->assertNull($this->lastLog('connexion.reussie'));
    }

    public function test_the_code_completes_the_login(): void
    {
        $user = $this->protectedUser();
        $this->get('/dashboard/payments')->assertRedirect('/login');
        $this->passwordStep($user, ['remember' => true]);

        $this->post('/two-factor-challenge', ['code' => $this->code()])
            ->assertRedirect('/dashboard/payments')
            ->assertCookie(auth()->guard('web')->getRecallerName());

        $this->assertAuthenticatedAs($user);
        $this->assertSame('mot_de_passe', $this->lastLog('connexion.reussie')['methode']);
        $this->get('/dashboard/preferences')->assertOk();
    }

    public function test_remember_cookie_is_not_set_when_not_requested(): void
    {
        $this->passwordStep($this->protectedUser());

        $this->post('/two-factor-challenge', ['code' => $this->code()])
            ->assertCookieMissing(auth()->guard('web')->getRecallerName());
    }

    #[DataProvider('clockOffsets')]
    public function test_only_one_step_of_clock_drift_is_accepted(int $offset, bool $accepted): void
    {
        $this->freezeSecond();
        $this->passwordStep($this->protectedUser());
        $this->post('/two-factor-challenge', ['code' => $this->code($offset)]);

        $this->assertSame($accepted, auth()->check());
    }

    public static function clockOffsets(): array
    {
        return ['-2' => [-2, false], '-1' => [-1, true], '0' => [0, true], '+1' => [1, true], '+2' => [2, false]];
    }

    public function test_a_code_cannot_be_used_twice(): void
    {
        $user = $this->protectedUser();
        $code = $this->code();
        $this->passwordStep($user);
        $this->post('/two-factor-challenge', ['code' => $code]);
        $this->assertAuthenticated();
        $this->post('/logout');

        $this->passwordStep($user);
        $this->post('/two-factor-challenge', ['code' => $code])->assertSessionHasErrors('code');
        $this->assertGuest();
    }

    public function test_a_recovery_code_works_once(): void
    {
        $user = $this->protectedUser();
        $this->passwordStep($user);
        $this->post('/two-factor-challenge', ['code' => strtolower(self::RECOVERY)]);
        $this->assertAuthenticated();
        $this->assertCount(1, $user->fresh()->two_factor_recovery_codes);
        $this->post('/logout');

        $this->passwordStep($user);
        $this->post('/two-factor-challenge', ['code' => self::RECOVERY])->assertSessionHasErrors('code');
        $this->assertGuest();
    }

    public function test_attempts_are_limited_per_account_even_from_a_new_session(): void
    {
        $user = $this->protectedUser();
        $this->passwordStep($user);
        for ($i = 0; $i < 5; $i++) {
            $this->post('/two-factor-challenge', ['code' => $this->wrongCode()])->assertSessionHasErrors('code');
        }
        $this->assertSame('code_2fa', $this->lastLog('connexion.echec')['raison']);

        $this->flushSession();
        $this->passwordStep($user);
        $this->post('/two-factor-challenge', ['code' => $this->code()]);
        $this->assertGuest();
        $this->assertSame('trop_de_tentatives', $this->lastLog('connexion.echec')['raison']);

        $this->travel(16)->minutes();
        $this->passwordStep($user);
        // Google2FA lit l'horloge réelle : le code reste celui du moment.
        $this->post('/two-factor-challenge', ['code' => $this->code()]);
        $this->assertAuthenticated();
    }

    public function test_pending_login_expires_and_dies_with_a_password_change_or_a_suspension(): void
    {
        $user = $this->protectedUser();

        $this->get('/two-factor-challenge')->assertRedirect('/login');
        $this->post('/two-factor-challenge', ['code' => $this->code()])->assertRedirect('/login');

        $this->passwordStep($user);
        $this->travel(11)->minutes();
        $this->post('/two-factor-challenge', ['code' => $this->code()])->assertRedirect('/login');
        $this->travelBack();

        $this->passwordStep($user);
        $user->forceFill(['auth_version' => 7])->save();
        $this->post('/two-factor-challenge', ['code' => $this->code()])->assertRedirect('/login');

        $this->passwordStep($user);
        $user->update(['status' => 'suspended']);
        $this->post('/two-factor-challenge', ['code' => $this->code()])->assertRedirect('/login');

        $this->assertGuest();
    }

    public function test_google_login_also_asks_for_the_code(): void
    {
        $user = $this->protectedUser();
        OauthProvider::create(['user_id' => $user->id, 'provider' => 'google', 'provider_id' => 'google-2fa']);
        $identity = (new GoogleUser)->setRaw(['sub' => 'google-2fa', 'email_verified' => true])
            ->map(['id' => 'google-2fa', 'name' => 'Membre', 'email' => $user->email, 'avatar' => null]);
        $provider = Mockery::mock(GoogleProvider::class);
        $provider->shouldReceive('user')->andReturn($identity);
        Socialite::shouldReceive('driver')->with('google')->andReturn($provider);

        $this->get('/auth/google/callback')->assertRedirect('/two-factor-challenge');
        $this->assertGuest();

        $this->post('/two-factor-challenge', ['code' => $this->code()])->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($user);
        $this->assertSame('google', $this->lastLog('connexion.reussie')['methode']);
    }

    public function test_api_login_requires_the_code(): void
    {
        $user = $this->protectedUser();
        $credentials = ['email' => $user->email, 'password' => 'password'];

        $this->postJson('/api/login', $credentials)->assertUnprocessable()->assertJson(['two_factor_required' => true]);
        $this->postJson('/api/login', [...$credentials, 'code' => $this->wrongCode()])->assertJsonValidationErrorFor('code');
        $this->assertSame('code_2fa', $this->lastLog('connexion.echec')['raison']);
        $this->postJson('/api/login', ['email' => $user->email, 'password' => 'faux'])->assertJsonMissing(['two_factor_required' => true]);
        $this->assertSame(0, $user->tokens()->count());

        $response = $this->postJson('/api/login', [...$credentials, 'code' => $this->code()])->assertOk();
        $this->assertNotEmpty($response->json('token'));
        foreach (['two_factor_secret', 'two_factor_recovery_codes', 'two_factor_last_step'] as $hidden) {
            $this->assertArrayNotHasKey($hidden, $response->json('user'));
        }
    }

    // --- Désactivation et codes de secours ---

    public function test_disabling_requires_a_code(): void
    {
        $user = $this->protectedUser();
        $this->actingAs($user);

        $this->deleteJson(self::URL)->assertJsonValidationErrorFor('code');
        $this->deleteJson(self::URL, ['code' => $this->wrongCode()])->assertJsonValidationErrorFor('code');
        $this->assertTrue($user->fresh()->hasTwoFactorEnabled());

        $this->deleteJson(self::URL, ['code' => $this->code()])->assertOk();
        $raw = DB::table('users')->find($user->id);
        $this->assertNull($raw->two_factor_secret);
        $this->assertNull($raw->two_factor_recovery_codes);
        $this->assertNotNull($this->lastLog('compte.2fa_desactivee'));

        $this->post('/logout');
        $this->passwordStep($user);
        $this->assertAuthenticated();
    }

    public function test_replacing_recovery_codes_invalidates_the_old_ones(): void
    {
        $user = $this->protectedUser();

        $codes = $this->actingAs($user)->postJson(self::URL.'/recovery-codes', ['code' => $this->code()])
            ->assertOk()->json('recovery_codes');
        $this->assertCount(8, $codes);
        $this->post('/logout');

        $this->passwordStep($user);
        $this->post('/two-factor-challenge', ['code' => self::RECOVERY])->assertSessionHasErrors('code');
        $this->post('/two-factor-challenge', ['code' => $codes[3]]);
        $this->assertAuthenticated();
    }

    public function test_support_can_reset_an_account_from_the_console(): void
    {
        $user = $this->protectedUser();

        $this->artisan('equitab:two-factor-reset', ['email' => strtoupper($user->email)])
            ->expectsConfirmation("Désactiver la double authentification de {$user->email} ?", 'yes')
            ->assertSuccessful();

        $this->assertFalse($user->fresh()->hasTwoFactorEnabled());
        $this->artisan('equitab:two-factor-reset', ['email' => 'personne@example.test'])->assertFailed();
    }
}

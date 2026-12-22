<?php

namespace Tests\Feature;

use App\Features\Admin\Support\GeoIp;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Pays des visiteurs : en-tête Cloudflare d'abord, sinon base DB-IP locale.
 * La base de test (tests/Fixtures/geoip/country.mmdb) connaît
 * 8.8.8.0/24 → US, 24.48.0.0/16 → CA et 2a01:e0a::/32 → FR.
 */
class AdminGeoIpTest extends TestCase
{
    use RefreshDatabase;

    private const BROWSER = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_5) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Safari/605.1.15';

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->dir = sys_get_temp_dir().'/equitab-geoip-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
        config(['app.geoip_path' => $this->dir.'/country.mmdb']);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir.'/*') ?: []);
        @rmdir($this->dir);
        parent::tearDown();
    }

    private function installFixture(): void
    {
        copy(base_path('tests/Fixtures/geoip/country.mmdb'), GeoIp::path());
    }

    private function visit(array $server, array $headers = []): ?string
    {
        DB::table('site_visits')->delete();
        $this->flushHeaders()->withServerVariables($server)
            ->withHeaders(['User-Agent' => self::BROWSER] + $headers)
            ->get('/services')->assertOk();

        return DB::table('site_visits')->value('country');
    }

    public function test_the_country_comes_from_the_ip_when_cloudflare_sends_nothing(): void
    {
        $this->installFixture();

        $this->assertSame('CA', $this->visit(['REMOTE_ADDR' => '24.48.10.20']));
        $this->assertSame('US', $this->visit(['REMOTE_ADDR' => '8.8.8.8']));
        $this->assertSame('FR', $this->visit(['REMOTE_ADDR' => '2a01:e0a:1::5']));
        $this->assertNull($this->visit(['REMOTE_ADDR' => '1.1.1.1']), 'adresse absente de la base');
        $this->assertNull($this->visit(['REMOTE_ADDR' => '192.168.1.10']), 'adresse privée');
    }

    public function test_the_cloudflare_header_wins_over_the_database(): void
    {
        $this->installFixture();

        $this->assertSame('BE', $this->visit(['REMOTE_ADDR' => '8.8.8.8'], ['CF-IPCountry' => 'BE']));
        $this->assertSame('US', $this->visit(['REMOTE_ADDR' => '8.8.8.8'], ['CF-IPCountry' => 'XX']));
    }

    public function test_cf_connecting_ip_is_only_trusted_from_cloudflare_addresses(): void
    {
        $this->installFixture();

        $this->assertSame('CA', $this->visit(['REMOTE_ADDR' => '162.158.4.4'], ['CF-Connecting-IP' => '24.48.10.20']));
        $this->assertSame('CA', $this->visit(['REMOTE_ADDR' => '2606:4700::1'], ['CF-Connecting-IP' => '24.48.10.20']));
        $this->assertSame('US', $this->visit(['REMOTE_ADDR' => '8.8.8.8'], ['CF-Connecting-IP' => '24.48.10.20']), 'en-tête forgé ignoré');
        $this->assertSame('US', $this->visit(['REMOTE_ADDR' => '8.8.8.8'], ['CF-Connecting-IP' => 'pas-une-ip']));
    }

    public function test_no_database_means_unknown_and_never_an_error(): void
    {
        $this->assertNull($this->visit(['REMOTE_ADDR' => '24.48.10.20']));

        file_put_contents(GeoIp::path(), 'pas une base');
        $this->assertNull((new GeoIp)->lookup('24.48.10.20'));
    }

    public function test_logins_are_journaled_with_the_country_of_the_ip(): void
    {
        $this->installFixture();
        $user = User::factory()->create(['email' => 'marie@example.com']);

        $this->withServerVariables(['REMOTE_ADDR' => '24.48.10.20'])
            ->withHeaders(['User-Agent' => self::BROWSER])
            ->post('/login', ['email' => $user->email, 'password' => 'password']);

        $log = AuditLog::where('action', 'connexion.reussie')->firstOrFail();
        $this->assertSame('CA', $log->metadata['pays']);
    }

    public function test_update_command_installs_a_valid_database_and_completes_recent_logins(): void
    {
        $log = AuditLog::create(['action' => 'connexion.reussie', 'ip_address' => '24.48.10.20', 'metadata' => ['appareil' => 'ordinateur']]);
        $old = AuditLog::create(['action' => 'connexion.reussie', 'ip_address' => '8.8.8.8', 'metadata' => []]);
        DB::table('audit_logs')->where('id', $old->id)->update(['created_at' => now()->subDays(120)]);

        Http::fake(['download.db-ip.com/*' => Http::response(gzencode(file_get_contents(base_path('tests/Fixtures/geoip/country.mmdb'))))]);

        $this->artisan('equitab:update-geoip')->assertSuccessful();

        $this->assertFileExists(GeoIp::path());
        $this->assertSame('CA', $log->fresh()->metadata['pays']);
        $this->assertSame('ordinateur', $log->fresh()->metadata['appareil']);
        $this->assertArrayNotHasKey('pays', $old->fresh()->metadata ?? []);
        Http::assertSent(fn ($request) => str_contains($request->url(), 'dbip-country-lite-'.now()->format('Y-m').'.mmdb.gz'));
    }

    public function test_update_command_falls_back_to_last_month_and_keeps_the_old_file_on_bad_downloads(): void
    {
        $this->installFixture();
        $before = md5_file(GeoIp::path());

        Http::fake(['download.db-ip.com/*' => Http::sequence()
            ->push('introuvable', 404)
            ->push(gzencode('ceci n’est pas une base'))]);

        $this->artisan('equitab:update-geoip')->assertFailed();

        Http::assertSentCount(2);
        $this->assertSame($before, md5_file(GeoIp::path()));
        $this->assertFileDoesNotExist(GeoIp::path().'.tmp');
    }

    public function test_overview_says_whether_the_database_is_installed(): void
    {
        $admin = User::factory()->create();
        $admin->forceFill(['is_admin' => true])->save();

        $this->actingAs($admin)->get('/admin')->assertInertia(fn (Assert $page) => $page->where('geoip', false));
        $this->installFixture();
        $this->actingAs($admin)->get('/admin')->assertInertia(fn (Assert $page) => $page->where('geoip', true));
    }

    public function test_lookup_ignores_reserved_and_invalid_addresses(): void
    {
        $this->installFixture();
        $geo = new GeoIp;

        foreach ([null, '', 'abc', '127.0.0.1', '10.0.0.1', '::1', 'fc00::1', '0.0.0.0'] as $ip) {
            $this->assertNull($geo->lookup($ip), (string) $ip);
        }
        $this->assertSame('US', $geo->lookup('8.8.8.8'));
        $this->assertSame('24.48.10.20', $geo->visitorIp(Request::create('/', 'GET', server: ['REMOTE_ADDR' => '172.64.1.1', 'HTTP_CF_CONNECTING_IP' => '24.48.10.20'])));
    }
}

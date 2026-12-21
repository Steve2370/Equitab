<?php

namespace Tests\Feature;

use App\Features\Admin\Services\ActivityLog;
use App\Features\Admin\Services\DataRetention;
use App\Models\Dispute;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AdminInsightsTest extends TestCase
{
    use RefreshDatabase;

    private const BROWSER = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_5) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Safari/605.1.15';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    private function admin(): User
    {
        $admin = User::factory()->create();
        $admin->forceFill(['is_admin' => true])->save();

        return $admin;
    }

    public static function pages(): array
    {
        return [
            ['/admin', 'Admin/Index'],
            ['/admin/live', 'Admin/Live'],
            ['/admin/audience', 'Admin/Audience'],
            ['/admin/activity', 'Admin/Activity'],
            ['/admin/finances', 'Admin/Finances'],
            ['/admin/logins', 'Admin/Logins'],
            ['/admin/journal', 'Admin/Journal'],
        ];
    }

    #[DataProvider('pages')]
    public function test_pages_are_reserved_to_admins(string $url, string $component): void
    {
        $this->get($url)->assertRedirect('/login');
        $this->actingAs(User::factory()->create())->get($url)->assertForbidden();
    }

    #[DataProvider('pages')]
    public function test_every_page_renders_with_data_for_every_period(string $url, string $component): void
    {
        $this->seedActivity();
        $admin = $this->admin();

        foreach (['24h', '7j', '30j', '90j', '12m', 'nimporte'] as $period) {
            $this->actingAs($admin)->get($url.'?periode='.$period)
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page->component($component));
        }
    }

    public function test_overview_counts_the_period_and_compares_with_the_previous_one(): void
    {
        $this->seedActivity();
        // Un paiement de la période précédente (40 jours) ne compte que dans « previous ».
        Payment::factory()->create(['paid_at' => now()->subDays(40), 'amount' => 5000, 'platform_fee_amount' => 250]);

        $this->actingAs($this->admin())->get('/admin?periode=30j')->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Admin/Index')
                ->where('period.key', '30j')
                ->where('current.paiements_reussis', 2)
                ->where('previous.paiements_reussis', 1)
                ->where('current.paiements_echoues', 1)
                ->where('current.litiges', 1)
                ->where('current.pages_vues', 3)
                ->where('current.visites', 2)
                ->where('current.visiteurs', 2)
                ->where('current.taux_rebond', 0.5)
                ->where('current.connexions', 1)
                ->where('current.echecs_connexion', 1)
                ->where('money.current.0.currency', 'CAD')
                ->where('money.current.0.volume', 1999 * 2)
                ->where('money.current.0.fees', 200)
                ->where('money.previous.0.volume', 5000)
                ->has('series.visiteurs', 30)
                ->where('watch.litiges_ouverts', 1)
                ->where('watch.paiements_echoues_7j', 1)
            );
    }

    public function test_page_views_are_anonymous_and_grouped_into_visits(): void
    {
        $this->withHeaders(['User-Agent' => self::BROWSER, 'Referer' => 'https://www.google.com/search?q=equitab'])->get('/')->assertOk();
        $this->withHeaders(['User-Agent' => self::BROWSER])->get('/services')->assertOk();

        $rows = DB::table('site_visits')->orderBy('id')->get();
        $this->assertCount(2, $rows);
        $this->assertSame($rows[0]->session, $rows[1]->session);
        $this->assertSame('recherche', $rows[1]->source, 'La provenance reste celle de l’arrivée.');
        $this->assertSame('google.com', $rows[0]->referrer);
        $this->assertSame(['/', '/services'], $rows->pluck('path')->all());
        $this->assertSame('ordinateur', $rows[0]->device);
        $this->assertSame('Safari', $rows[0]->browser);
        $this->assertSame(16, strlen($rows[0]->visitor));
        // Aucune IP, ni navigateur complet en base.
        $this->assertStringNotContainsString('127.0.0.1', json_encode($rows));
        $this->assertStringNotContainsString('Macintosh', json_encode($rows));
    }

    public function test_robots_admins_privacy_signals_and_partial_requests_are_not_counted(): void
    {
        // Version d'assets valide : sinon Inertia répond 409 avant même la page.
        $version = (string) (new \App\Http\Middleware\HandleInertiaRequests)->version(request());
        $requests = [
            ['/', ['User-Agent' => 'Googlebot/2.1 (+http://www.google.com/bot.html)']],
            ['/', ['User-Agent' => self::BROWSER, 'DNT' => '1']],
            ['/', ['User-Agent' => self::BROWSER, 'Sec-GPC' => '1']],
            ['/services', ['User-Agent' => self::BROWSER, 'Purpose' => 'prefetch', 'X-Inertia' => 'true', 'X-Inertia-Version' => $version]],
            ['/', ['User-Agent' => self::BROWSER, 'X-Inertia' => 'true', 'X-Inertia-Version' => $version, 'X-Inertia-Partial-Data' => 'openGroups', 'X-Inertia-Partial-Component' => 'Welcome']],
        ];
        foreach ($requests as [$url, $headers]) {
            $this->flushHeaders()->withHeaders($headers)->get($url)->assertOk();
        }
        // Témoin : la même navigation Inertia, complète, est bien comptée.
        $this->flushHeaders()->withHeaders(['User-Agent' => self::BROWSER, 'X-Inertia' => 'true', 'X-Inertia-Version' => $version])->get('/services')->assertOk();
        $this->assertSame(1, DB::table('site_visits')->count());
        DB::table('site_visits')->delete();
        $admin = $this->admin();
        $this->flushHeaders()->actingAs($admin)->withHeaders(['User-Agent' => self::BROWSER])->get('/services')->assertOk();
        $this->actingAs($admin)->get('/admin')->assertOk();

        $this->assertSame(0, DB::table('site_visits')->count());
    }

    public function test_secret_route_parameters_never_reach_the_statistics(): void
    {
        $group = Group::factory()->create(['invite_token' => 'jeton-secret-1234567890']);
        $this->withHeaders(['User-Agent' => self::BROWSER])->get('/invite/jeton-secret-1234567890');
        $this->withHeaders(['User-Agent' => self::BROWSER])->get('/reset-password/autre-jeton-secret');

        $this->assertStringNotContainsString('secret', DB::table('site_visits')->pluck('path')->implode(' '));
        $this->assertNotNull($group);
    }

    public function test_member_navigation_updates_presence_once_a_minute_without_touching_users(): void
    {
        $user = User::factory()->create();
        $before = (array) DB::table('users')->where('id', $user->id)->first();
        $seen = fn () => DB::table('member_presence')->where('user_id', $user->id)->value('last_seen_at');

        $this->actingAs($user)->withHeaders(['User-Agent' => self::BROWSER])->get('/dashboard');
        $first = $seen();
        $this->assertNotNull($first);
        $this->assertSame($before, (array) DB::table('users')->where('id', $user->id)->first());

        $this->travel(30)->seconds();
        $this->actingAs($user)->get('/dashboard');
        $this->assertSame($first, $seen());

        $this->travel(2)->minutes();
        $this->actingAs($user)->get('/dashboard');
        $this->assertGreaterThan($first, $seen());
    }

    public function test_logins_are_journaled_with_masked_unknown_emails(): void
    {
        $user = User::factory()->create(['email' => 'marie@example.com']);

        $this->withHeaders(['User-Agent' => self::BROWSER])->post('/login', ['email' => 'marie@example.com', 'password' => 'mauvais']);
        $this->post('/login', ['email' => 'inconnu.total@example.org', 'password' => 'x']);
        $this->withHeaders(['User-Agent' => self::BROWSER])->post('/login', ['email' => 'marie@example.com', 'password' => 'password']);

        $logs = DB::table('audit_logs')->orderBy('id')->get();
        $this->assertSame(['connexion.echec', 'connexion.echec', 'connexion.reussie'], $logs->pluck('action')->all());
        $this->assertSame($user->id, (int) $logs[0]->user_id);
        $this->assertNull($logs[1]->user_id);
        $meta = json_decode($logs[1]->metadata, true);
        $this->assertSame('in***@example.org', $meta['courriel']);
        $this->assertSame('identifiants', $meta['raison']);
        $this->assertSame('mot_de_passe', json_decode($logs[2]->metadata, true)['methode']);
        $this->assertSame('127.0.0.1', $logs[2]->ip_address);
        $this->assertStringNotContainsString('mauvais', $logs->toJson());
        $this->assertNotNull(DB::table('member_presence')->where('user_id', $user->id)->value('last_login_at'));
    }

    public function test_admin_actions_are_journaled_only_when_they_succeed(): void
    {
        $admin = $this->admin();
        $member = User::factory()->create();

        $this->actingAs($admin)->post("/admin/users/{$member->id}/suspend", ['duration_days' => 'abc'])->assertSessionHasErrors();
        $this->assertSame(0, DB::table('audit_logs')->where('action', 'admin.utilisateur_suspendu')->count());

        $this->actingAs($admin)->post("/admin/users/{$admin->id}/suspend", ['duration_days' => 3]);
        $this->assertSame(0, DB::table('audit_logs')->where('action', 'admin.utilisateur_suspendu')->count(), 'Refus « back()->with(error) » non journalisé.');

        $this->actingAs($admin)->post("/admin/users/{$member->id}/suspend", ['duration_days' => 3, 'reason' => 'motif privé']);
        $log = DB::table('audit_logs')->where('action', 'admin.utilisateur_suspendu')->first();
        $this->assertSame($admin->id, (int) $log->user_id);
        $meta = json_decode($log->metadata, true);
        $this->assertSame($member->id, $meta['user']);
        $this->assertSame(3, $meta['jours']);
        $this->assertStringNotContainsString('motif', $log->metadata);

        $this->actingAs($admin)->get('/admin/journal?categorie=admin')->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('entries', 1)
                ->where('entries.0.action', 'admin.utilisateur_suspendu')
                ->where('entries.0.target.type', 'member')
                ->where('entries.0.target.name', $member->name));
    }

    public function test_member_actions_are_journaled_without_form_contents(): void
    {
        $user = User::factory()->create(['email' => 'paul.martin@example.com']);

        $this->post('/forgot-password', ['email' => 'paul.martin@example.com'])->assertSessionHasNoErrors();

        $log = DB::table('audit_logs')->where('action', 'compte.reinitialisation_demandee')->first();
        $this->assertNotNull($log);
        $this->assertSame('pa***@example.com', json_decode($log->metadata, true)['courriel']);
        $this->assertStringNotContainsString('paul.martin', $log->metadata);
        $this->assertNotNull($user);
    }

    public function test_member_file_shows_everything_and_is_itself_journaled(): void
    {
        $admin = $this->admin();
        $member = User::factory()->create();
        $other = User::factory()->create();
        ActivityLog::record('connexion.reussie', $member->id, ['methode' => 'mot_de_passe']);
        ActivityLog::record('connexion.reussie', $other->id, ['methode' => 'google']);
        Payment::factory()->create(['user_id' => $member->id]);

        $this->actingAs($admin)->get("/admin/members/{$member->id}")->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Admin/Member')
                ->where('member.id', $member->id)
                ->where('figures.paiements_reussis', 1)
                ->where('ips.0.ip', '127.0.0.1')
                ->where('ips.0.others.0.id', $other->id)
                ->has('events', 1));

        $this->assertDatabaseHas('audit_logs', ['action' => 'admin.fiche_consultee', 'user_id' => $admin->id]);
        $this->actingAs($admin)->get('/admin/members/999999')->assertNotFound();
    }

    public function test_hostile_query_strings_never_break_the_pages(): void
    {
        $admin = $this->admin();
        foreach (['/admin/journal?membre[]=1&q[]=x&page=-5&categorie[]=a', '/admin/journal?membre=99999999999999999', '/admin/logins?statut=%27&q=%25_%5C', '/admin/finances?periode[]=7j'] as $url) {
            $this->actingAs($admin)->get($url)->assertOk();
        }
    }

    public function test_retention_erases_old_ips_then_old_rows(): void
    {
        $user = User::factory()->create();
        $insert = fn ($days) => DB::table('audit_logs')->insertGetId([
            'user_id' => $user->id, 'action' => 'connexion.reussie', 'ip_address' => '203.0.113.5', 'user_agent' => self::BROWSER,
            'metadata' => '{}', 'created_at' => now()->subDays($days), 'updated_at' => now(),
        ]);
        $recent = $insert(10);
        $old = $insert(100);
        $ancient = $insert(500);
        DB::table('site_visits')->insert(['visitor' => str_repeat('a', 16), 'session' => str_repeat('b', 16), 'path' => '/', 'created_at' => now()->subMonths(26)]);

        DataRetention::run();

        $this->assertSame('203.0.113.5', DB::table('audit_logs')->where('id', $recent)->value('ip_address'));
        $this->assertNull(DB::table('audit_logs')->where('id', $old)->value('ip_address'));
        $this->assertNull(DB::table('audit_logs')->where('id', $old)->value('user_agent'));
        $this->assertFalse(DB::table('audit_logs')->where('id', $ancient)->exists());
        $this->assertSame(0, DB::table('site_visits')->count());
    }

    /** Deux visites (dont une d'une seule page), des paiements, un litige, des connexions. */
    private function seedActivity(): void
    {
        $member = User::factory()->create(['created_at' => now()->subDays(3)]);
        $group = Group::factory()->create();
        GroupMember::factory()->create(['group_id' => $group->id, 'user_id' => $member->id, 'role' => 'member', 'status' => 'active', 'created_at' => now()->subDays(2)]);
        $paid = Payment::factory()->create(['user_id' => $member->id, 'group_id' => $group->id, 'paid_at' => now()->subDays(2)]);
        Payment::factory()->create(['paid_at' => now()->subDays(1)]);
        Payment::factory()->create(['status' => 'failed', 'paid_at' => null, 'updated_at' => now()->subDays(1)]);
        Dispute::create(['payment_id' => $paid->id, 'user_id' => $member->id, 'group_id' => $group->id, 'reason' => 'no_access', 'status' => 'open']);
        ActivityLog::record('connexion.reussie', $member->id, ['methode' => 'mot_de_passe']);
        ActivityLog::record('connexion.echec', null, ['methode' => 'mot_de_passe', 'raison' => 'identifiants', 'courriel' => 'ab***@x.com']);

        $visit = fn (string $visitor, string $session, string $path, int $minutesAgo) => DB::table('site_visits')->insert([
            'visitor' => str_pad($visitor, 16, '0'), 'session' => str_pad($session, 16, '0'), 'path' => $path, 'source' => 'direct',
            'device' => 'mobile', 'browser' => 'Safari', 'os' => 'iOS', 'country' => 'CA', 'created_at' => now()->subMinutes($minutesAgo),
        ]);
        $visit('v1', 's1', '/', 20);
        $visit('v1', 's1', '/services', 18);
        $visit('v2', 's2', '/groups/service/netflix', 3);
    }
}

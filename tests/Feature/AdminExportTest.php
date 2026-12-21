<?php

namespace Tests\Feature;

use App\Features\Admin\Services\ActivityLog;
use App\Features\Admin\Services\SpreadsheetExport;
use App\Models\Dispute;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use OpenSpout\Reader\XLSX\Reader;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AdminExportTest extends TestCase
{
    use RefreshDatabase;

    private const SHEETS = ['À lire', 'Résumé', 'Par jour', 'Revenus par jour', 'Membres', 'Groupes', 'Adhésions', 'Services', 'Paiements', 'Litiges', 'Pages vues', 'Connexions'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    private function admin(): User
    {
        $admin = User::factory()->create(['name' => 'Admin Test', 'email' => 'admin@example.test']);
        $admin->forceFill(['is_admin' => true])->save();

        return $admin;
    }

    public function test_export_is_reserved_to_admins(): void
    {
        $urls = ['/admin/export', '/admin/export/excel'];
        foreach ($urls as $url) {
            $this->get($url)->assertRedirect('/login');
        }
        $member = User::factory()->create();
        foreach ($urls as $url) {
            $this->actingAs($member)->get($url)->assertForbidden();
        }
    }

    public function test_export_page_lists_the_periods(): void
    {
        $this->actingAs($this->admin())->get('/admin/export')->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Admin/Export')
                ->has('periods', count(SpreadsheetExport::PERIODS))
                ->where('periods.4.key', 'tout'));
    }

    public static function periods(): array
    {
        return [['7j'], ['30j'], ['90j'], ['12m'], ['tout'], ['nimporte']];
    }

    #[DataProvider('periods')]
    public function test_download_is_a_workbook_with_every_sheet(string $period): void
    {
        $this->seedActivity();

        $sheets = $this->download($this->admin(), '?periode='.$period);

        $this->assertSame(self::SHEETS, array_keys($sheets));
        foreach (array_slice(self::SHEETS, 1) as $name) {
            $this->assertNotEmpty($sheets[$name][0], "En-tête manquant : {$name}");
        }
        // Les jeux de données de la période contiennent l'activité semée.
        $this->assertCount(User::withTrashed()->count() + 1, $sheets['Membres']);
        $this->assertGreaterThanOrEqual(2, count($sheets['Paiements']) - 1);
        $this->assertCount(4, $sheets['Pages vues']);
    }

    public function test_values_are_typed_for_analysis(): void
    {
        $this->seedActivity();

        $sheets = $this->download($this->admin(), '?periode=30j');

        $payments = $this->table($sheets['Paiements']);
        $paid = collect($payments)->firstWhere('Statut', 'Réussi');
        $this->assertSame(50.0, (float) $paid['Montant']);
        $this->assertSame(2.5, (float) $paid['Commission Equitab']);
        $this->assertSame(47.5, (float) $paid['Net propriétaire']);
        $this->assertSame('CAD', $paid['Devise']);
        $this->assertInstanceOf(\DateTimeInterface::class, $paid['Payé le']);

        $revenue = $this->table($sheets['Revenus par jour']);
        $this->assertSame(100.0, (float) array_sum(array_column($revenue, 'Volume encaissé')));
        $this->assertInstanceOf(\DateTimeInterface::class, $revenue[0]['Date']);

        $days = $this->table($sheets['Par jour']);
        $this->assertCount(30, $days);
        $this->assertSame(3, (int) array_sum(array_column($days, 'Pages vues')));
        $this->assertSame(1, (int) array_sum(array_column($days, 'Litiges')));

        $disputes = $this->table($sheets['Litiges']);
        $this->assertSame('Pas d’accès au service', $disputes[0]['Motif']);
    }

    public function test_identities_are_left_out_unless_asked(): void
    {
        $this->seedActivity();
        $admin = $this->admin();

        $without = $this->download($admin, '?periode=30j');
        $this->assertNotContains('Courriel', $without['Membres'][0]);
        $this->assertNotContains('Adresse IP', $without['Connexions'][0]);
        $this->assertStringNotContainsString('admin@example.test', json_encode($without, JSON_UNESCAPED_UNICODE));

        $with = $this->download($admin, '?periode=30j&identites=1');
        $this->assertContains('Courriel', $with['Membres'][0]);
        $this->assertContains('Adresse IP', $with['Connexions'][0]);
        $this->assertContains('admin@example.test', array_column($this->table($with['Membres']), 'Courriel'));

        $logged = DB::table('audit_logs')->where('action', 'admin.export_excel')->orderBy('id')->get();
        $this->assertCount(2, $logged);
        $this->assertFalse(json_decode($logged[0]->metadata, true)['identites']);
        $this->assertTrue(json_decode($logged[1]->metadata, true)['identites']);
    }

    public function test_member_text_is_never_read_as_a_formula(): void
    {
        $owner = User::factory()->create();
        Group::factory()->create(['owner_id' => $owner->id, 'name' => '=HYPERLINK("http://evil.test","clic")']);
        User::factory()->create(['name' => '=1+1']);

        $path = $this->downloadPath($this->admin(), '?periode=30j&identites=1');

        // Aucune cellule formule (<f>) dans le classeur : le texte reste du texte pour Excel.
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($path));
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (str_starts_with($name, 'xl/worksheets/')) {
                $this->assertStringNotContainsString('<f>', $zip->getFromIndex($i), $name);
            }
        }
        $zip->close();

        $groups = $this->table($this->read($path)['Groupes']);
        $this->assertContains('=HYPERLINK("http://evil.test","clic")', array_column($groups, 'Nom du groupe'));
    }

    public function test_download_is_throttled(): void
    {
        $admin = $this->admin();
        for ($i = 0; $i < 10; $i++) {
            $this->actingAs($admin)->get('/admin/export/excel?periode=7j')->assertOk();
        }
        $this->actingAs($admin)->get('/admin/export/excel?periode=7j')->assertStatus(429);
    }

    // ── Outils ─────────────────────────────────────────────────────────────

    private function downloadPath(User $admin, string $query): string
    {
        $response = $this->actingAs($admin)->get('/admin/export/excel'.$query);
        $response->assertOk()->assertDownload();
        $this->assertStringStartsWith('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $response->headers->get('Content-Type'));

        $path = tempnam(sys_get_temp_dir(), 'export-test-');
        copy($response->baseResponse->getFile()->getPathname(), $path);

        return $path;
    }

    /** @return array<string, list<list<mixed>>> */
    private function download(User $admin, string $query): array
    {
        return $this->read($this->downloadPath($admin, $query));
    }

    /** @return array<string, list<list<mixed>>> */
    private function read(string $path): array
    {
        $reader = new Reader();
        $reader->open($path);
        $sheets = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            $rows = [];
            foreach ($sheet->getRowIterator() as $row) {
                $rows[] = $row->toArray();
            }
            $sheets[$sheet->getName()] = $rows;
        }
        $reader->close();

        return $sheets;
    }

    /** Lignes de données indexées par en-tête. */
    private function table(array $rows): array
    {
        $header = array_shift($rows);

        return array_map(fn ($r) => array_combine($header, array_pad($r, count($header), null)), $rows);
    }

    private function seedActivity(): void
    {
        $member = User::factory()->create(['created_at' => now()->subDays(3)]);
        $group = Group::factory()->create();
        GroupMember::factory()->create(['group_id' => $group->id, 'user_id' => $member->id, 'role' => 'member', 'status' => 'active', 'created_at' => now()->subDays(2)]);
        $paid = Payment::factory()->create(['user_id' => $member->id, 'group_id' => $group->id, 'paid_at' => now()->subDays(2), 'amount' => 5000, 'platform_fee_amount' => 250, 'currency' => 'CAD']);
        Payment::factory()->create(['paid_at' => now()->subDays(1), 'amount' => 5000, 'platform_fee_amount' => 250, 'currency' => 'CAD']);
        Payment::factory()->create(['status' => 'failed', 'paid_at' => null, 'updated_at' => now()->subDays(1)]);
        Dispute::create(['payment_id' => $paid->id, 'user_id' => $member->id, 'group_id' => $group->id, 'reason' => 'no_access', 'status' => 'open']);
        ActivityLog::record('connexion.reussie', $member->id, ['methode' => 'mot_de_passe']);
        ActivityLog::record('connexion.echec', null, ['methode' => 'mot_de_passe', 'raison' => 'identifiants']);

        $visit = fn (string $visitor, string $session, string $path, int $minutesAgo) => DB::table('site_visits')->insert([
            'visitor' => str_pad($visitor, 16, '0'), 'session' => str_pad($session, 16, '0'), 'path' => $path, 'source' => 'direct',
            'device' => 'mobile', 'browser' => 'Safari', 'os' => 'iOS', 'country' => 'CA', 'created_at' => now()->subMinutes($minutesAgo),
        ]);
        $visit('v1', 's1', '/', 20);
        $visit('v1', 's1', '/services', 18);
        $visit('v2', 's2', '/groups/service/netflix', 3);
    }
}

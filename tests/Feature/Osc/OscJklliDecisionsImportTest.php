<?php

declare(strict_types=1);

namespace Tests\Feature\Osc;

use App\Enums\ApplicationStage;
use App\Enums\ApplicationStatus;
use App\Models\Application;
use App\Models\User;
use App\Services\Osc\OscPhase4JklliService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class OscJklliDecisionsImportTest extends TestCase
{
    use RefreshDatabase;

    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->tempDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'osc_phase4_test_'.uniqid('', true);
        mkdir($this->tempDir, 0777, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->tempDir.DIRECTORY_SEPARATOR.'*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->tempDir);
        parent::tearDown();
    }

    public function test_imports_jklli_decisions_geolocates_and_surfaces_nearby_context_on_pkp_show(): void
    {
        $now = now();

        // Seed a PKP (Road & Drainage) application near Jalan Kendi, Simpang Ampat
        $pkpId = (string) Str::ulid();
        $siteId = (string) Str::ulid();
        DB::table('core.applications')->insert([
            'id' => $pkpId,
            'application_type_id' => 'PKP',
            'application_reference' => 'PKP/2025/00001',
            'external_reference' => 'MBSP/50/10-72/188',
            'title' => 'Pelan Jalan & Parit — Taman Tambun Jaya, Simpang Ampat',
            'submission_date' => '2025-03-10',
            'submission_year' => 2025,
            'responsible_department_id' => 'JKEJ',
            'current_stage' => ApplicationStage::DocumentVerification->value,
            'current_status' => ApplicationStatus::InReview->value,
            'priority' => 'normal',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('core.sites')->insert([
            'id' => $siteId,
            'development_address' => 'Jalan Kendi, Taman Tambun Jaya, Simpang Ampat',
            'district' => 'Seberang Perai Selatan',
            'mukim' => 'Mukim 14',
            'state' => 'Pulau Pinang',
            'latitude' => 5.2751000,
            'longitude' => 100.4481000,
            'boundary_status' => 'missing',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::statement('UPDATE core.sites SET location = ST_SetSRID(ST_MakePoint(100.4481000, 5.2751000), 4326) WHERE id = ?', [$siteId]);
        DB::table('core.application_sites')->insert([
            'application_id' => $pkpId,
            'site_id' => $siteId,
            'is_primary' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $decisions = [
            [
                'canonical_key' => 'PAPER:JKLLI/KM/24/2024',
                'phase' => '4A',
                'source_kind' => 'jklli_kep',
                'source_table' => 'MEETING',
                'source_id' => 1123,
                'paper_number' => 'JKLLI/KM/24/2024',
                'file_reference' => 'MBSP/50/1-18/220',
                'meeting_number' => '4/2024',
                'decision_date' => '2024-04-03',
                'category' => 'aliran_lalulintas',
                'title' => 'Cadangan Penambahbaikan Aliran Lalulintas Jalan Sehala Di Jalan Kendi Dan Lorong Tambun Jaya 1, Taman Tambun Jaya, Simpang Ampat',
                'road_name' => 'Jalan Kendi',
                'road_names' => ['Jalan Kendi', 'Lorong Tambun Jaya 1'],
                'taman_or_precinct' => 'Taman Tambun Jaya',
                'mukim' => 'Mukim 14',
                'district' => 'Seberang Perai Selatan',
                'applicant_or_agency' => 'Jabatan Kejuruteraan MBSP',
                'decision_code' => 'LULUS',
                'summary_text' => 'Memberikan aliran lalulintas yang teratur dan mengurangkan kesesakan.',
                'decision_text' => 'Jawatankuasa bersetuju memperakukan untuk kelulusan Majlis Penuh.',
                'latitude' => 5.2753000,
                'longitude' => 100.4482000,
                'local_attachment_path' => null,
                'sha256' => null,
            ],
        ];

        file_put_contents(
            $this->tempDir.'/phase4_decisions.jsonl',
            implode("\n", array_map(fn ($r) => json_encode($r, JSON_UNESCAPED_UNICODE), $decisions))."\n",
        );

        $service = app(OscPhase4JklliService::class);
        $stats = $service->importAndGeolocate($this->tempDir);

        $this->assertSame(1, $stats['created']);
        $this->assertSame(1, $stats['geolocated_by_paper_coords']);
        $this->assertDatabaseCount('kejuruteraan.traffic_infrastructure_decisions', 1);

        // Engineering officer viewing the PKP application sees the nearby JKLLI traffic decision card
        $admin = User::factory()->create(['department_id' => 'JKEJ', 'role' => 'system_admin']);
        $this->actingAs($admin)
            ->get(route('kejuruteraan.show', Application::findOrFail($pkpId)))
            ->assertOk()
            ->assertSee('JKLLI/KM/24/2024')
            ->assertSee('Aliran Lalu Lintas &amp; Persimpangan', false)
            ->assertSee('Jalan Kendi');

        // Re-running is idempotent (updates in place, 0 duplicates)
        $rerun = $service->importAndGeolocate($this->tempDir);
        $this->assertSame(0, $rerun['created']);
        $this->assertSame(1, $rerun['updated']);
        $this->assertDatabaseCount('kejuruteraan.traffic_infrastructure_decisions', 1);
    }
}

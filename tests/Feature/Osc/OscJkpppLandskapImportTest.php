<?php

declare(strict_types=1);

namespace Tests\Feature\Osc;

use App\Enums\ApplicationStatus;
use App\Models\Application;
use App\Models\User;
use App\Services\Osc\OscPhase2JkpppLandskapService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class OscJkpppLandskapImportTest extends TestCase
{
    use RefreshDatabase;

    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->tempDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'osc_phase2_test_'.uniqid('', true);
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

    public function test_imports_jkppp_tree_felling_and_landscape_cases_with_species_counts_and_documents_idempotently(): void
    {
        $dummyRel = 'output/jkppp-landskap/attachments/_test_jkppp_'.uniqid().'.pdf';
        $dummyAbs = base_path($dummyRel);
        @mkdir(dirname($dummyAbs), 0777, true);
        file_put_contents($dummyAbs, "%PDF-1.4\n%JKPPPTest\n");
        $dummySha = hash_file('sha256', $dummyAbs);

        try {
            $cases = [
                [
                    'phase' => '2B',
                    'source_kind' => 'jkppp_paper',
                    'source_table' => 'MEETING_OLD',
                    'source_id' => 9101,
                    'meeting_number' => '04/2022',
                    'meeting_date' => '2022-04-07',
                    'paper_code' => 'JKPPP/KM/7/2022',
                    'file_reference' => 'MBSP/45/500-2/1/10',
                    'title' => 'Permohonan Kebenaran Menebang Pokok-Pokok Sediada Bagi Cadangan Pelebaran Jalan Tok Kangar Ke Jalan Juru Estet, Seberang Perai Tengah',
                    'landscape_category' => 'Kebenaran Menebang Pokok Teduhan',
                    'applicant_name' => 'Jabatan Kerja Raya Pulau Pinang',
                    'submitted_at' => '2022-01-07',
                    'address' => 'Persimpangan Jalan Tok Kangar, Kebun Baru ke Jalan Juru Estet',
                    'district' => 'Seberang Perai Tengah',
                    'mukim' => 'Mukim 12',
                    'lots' => [],
                    'latitude' => 5.318500,
                    'longitude' => 100.431200,
                    'decision_code' => 'LULUS',
                    'open_space_area' => null,
                    'existing_trees' => 110,
                    'retained_trees' => 14,
                    'proposed_trees' => 96,
                    'proposed_species' => 'Pterocarpus indicus (Angsana), Tabebuia rosea (Tecoma), Khaya senegalensis (Khaya)',
                    'recreation_facilities' => null,
                    'replacement_conditions' => '[Mesyuarat JKPPP 04/2022 · 2022-04-07] JKPPP/KM/7/2022 — Status: LULUS · Kadar tanaman gantian: 1:1.',
                    'local_attachment_path' => $dummyRel,
                    'sha256' => $dummySha,
                    'size_bytes' => filesize($dummyAbs),
                ],
                [
                    'phase' => '2A',
                    'source_kind' => 'jkppp_minute',
                    'source_table' => 'MEETING',
                    'source_id' => 1261,
                    'meeting_number' => '05/2024',
                    'meeting_date' => '2024-05-15',
                    'paper_code' => 'JKPPP/KM/12/2024',
                    'file_reference' => 'MBSP/45/300-4/2/8',
                    'title' => 'Cadangan Program Pengindahan Landskap Secara 7Ps Di Atas Lot 3433, Seksyen 3, Bandar Butterworth, Seberang Perai Utara',
                    'landscape_category' => 'Program Pengindahan Landskap & Kerjasama Komuniti',
                    'applicant_name' => 'Jabatan Landskap MBSP',
                    'submitted_at' => '2024-05-02',
                    'address' => 'Atas Lot 3433, Seksyen 3, Bandar Butterworth',
                    'district' => 'Seberang Perai Utara',
                    'mukim' => 'Bandar Butterworth Seksyen 3',
                    'lots' => ['Lot 3433'],
                    'latitude' => null,
                    'longitude' => null,
                    'decision_code' => 'LULUS',
                    'open_space_area' => 1850.50,
                    'existing_trees' => null,
                    'retained_trees' => null,
                    'proposed_trees' => 25,
                    'proposed_species' => 'Bucida molineti (Bucida), Hopea odorata (Merawan Siput Jantan)',
                    'recreation_facilities' => 'Trek joging / laluan pejalan kaki, Bangku taman & perabot jalan',
                    'replacement_conditions' => '[Mesyuarat JKPPP 05/2024 · 2024-05-15] — Status: LULUS',
                    'local_attachment_path' => null,
                    'sha256' => null,
                    'size_bytes' => null,
                ],
            ];

            file_put_contents(
                $this->tempDir.'/phase2_landskap_cases.jsonl',
                implode("\n", array_map(fn ($r) => json_encode($r, JSON_UNESCAPED_UNICODE), $cases))."\n",
            );

            $service = app(OscPhase2JkpppLandskapService::class);
            $stats = $service->importAndEnrich($this->tempDir);

            $this->assertSame(2, $stats['new_pl_registered']);
            $this->assertSame(1, $stats['tree_felling_cases']);
            $this->assertSame(1, $stats['beautification_and_park_cases']);
            $this->assertSame(1, $stats['documents_attached']);

            $fellingApp = Application::query()
                ->where('external_reference', 'MBSP/45/500-2/1/10')
                ->with(['landscape', 'currentDocuments', 'applicationParties', 'sites'])
                ->firstOrFail();

            $this->assertSame('JLAND', $fellingApp->responsible_department_id);
            $this->assertSame(ApplicationStatus::Approved, $fellingApp->current_status);
            $this->assertSame('Kebenaran Menebang Pokok Teduhan', $fellingApp->landscape->landscape_category);
            $this->assertSame(110, $fellingApp->landscape->existing_trees);
            $this->assertSame(14, $fellingApp->landscape->retained_trees);
            $this->assertSame(96, $fellingApp->landscape->proposed_trees);
            $this->assertStringContainsString('Angsana', (string) $fellingApp->landscape->proposed_species);
            $this->assertSame('Jabatan Kerja Raya Pulau Pinang', $fellingApp->applicationParties->first()->submitted_snapshot['name']);
            $this->assertCount(1, $fellingApp->currentDocuments);

            // Officer can view show page and download the jkppp:// attachment
            $admin = User::factory()->create(['department_id' => 'JLAND', 'role' => 'system_admin']);
            $this->actingAs($admin)
                ->get(route('landskap.show', $fellingApp))
                ->assertOk()
                ->assertSee('Kebenaran Menebang Pokok Teduhan')
                ->assertSee('110')
                ->assertSee('Muat turun Kertas / Minit JKPPP');

            $doc = $fellingApp->currentDocuments->first();
            $this->actingAs($admin)
                ->get(route('landskap.documents.download', [$fellingApp, $doc]))
                ->assertOk();

            // Re-running is 100% idempotent
            $rerun = $service->importAndEnrich($this->tempDir);
            $this->assertSame(0, $rerun['new_pl_registered']);
            $this->assertSame(0, $rerun['documents_attached']);
            $this->assertDatabaseCount('core.applications', 2);
        } finally {
            @unlink($dummyAbs);
        }
    }
}

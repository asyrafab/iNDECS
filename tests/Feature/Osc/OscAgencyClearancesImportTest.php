<?php

declare(strict_types=1);

namespace Tests\Feature\Osc;

use App\Enums\ApplicationStage;
use App\Enums\ApplicationStatus;
use App\Models\Application;
use App\Models\ApplicationDocument;
use App\Models\PkmApplication;
use App\Models\PkmTechnicalReview;
use App\Models\User;
use App\Services\Osc\OscPhase6AgencyClearancesService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\TestCase;

final class OscAgencyClearancesImportTest extends TestCase
{
    use RefreshDatabase;

    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();

        $this->tempDir = storage_path('framework/testing/phase6-agency-test-'.uniqid('', true));
        File::ensureDirectoryExists($this->tempDir.'/pdfs');
        config()->set('filesystems.disks.surat_agensi.root', $this->tempDir);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->tempDir);
        parent::tearDown();
    }

    public function test_imports_external_agency_clearances_across_departments_and_streams_verified_pdfs(): void
    {
        $pkmApp = $this->createSampleApp('PKM', 'JPBD', 'MBSP/70/39-73/47');
        PkmApplication::query()->create([
            'application_id' => $pkmApp->id,
            'permission_category' => 'Kebenaran Merancang',
            'permission_type' => 'Pendirian Bangunan',
            'existing_land_use' => 'Pertanian',
            'proposed_land_use' => 'Perindustrian',
        ]);

        $pbApp = $this->createSampleApp('PB', 'JBANG', 'MBSP/40/20-73/12');
        DB::table('bangunan.app_pb_applications')->updateOrInsert(
            ['application_id' => $pbApp->id],
            [
                'building_category' => 'Perindustrian',
                'building_use' => 'Kilang Setingkat',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        );

        $pkpApp = $this->createSampleApp('PKP', 'JKEJ', 'MBSP/50/10-73/99');

        $pdfBytes1 = "%PDF-1.4\n1 0 obj<< /Type /Catalog >>endobj\ntrailer<<>>\n%%EOF\n";
        $pdfBytes2 = "%PDF-1.4\n2 0 obj<< /Type /Catalog >>endobj\ntrailer<<>>\n%%EOF\n";
        $pdfBytes3 = "%PDF-1.4\n3 0 obj<< /Type /Catalog >>endobj\ntrailer<<>>\n%%EOF\n";

        File::put($this->tempDir.'/pdfs/SURAT_901.pdf', $pdfBytes1);
        File::put($this->tempDir.'/pdfs/SURAT_902.pdf', $pdfBytes2);
        File::put($this->tempDir.'/pdfs/SURAT_903.pdf', $pdfBytes3);

        $rows = [
            [
                'surat_pk' => '901',
                'esurat_code' => 'S2611240961',
                'application_id' => $pkmApp->id,
                'match_tier' => 'tier1_ref',
                'matched_ref' => 'MBSP/70/39-73/47',
                'agency_code' => 'JPS',
                'agency_name' => 'Jabatan Pengairan dan Saliran (JPS)',
                'agency_ref_no' => 'JPS.SPT.SB.800-1/8/1548(8)',
                'letter_date' => '2026-11-24',
                'subject' => 'PERMOHONAN KEBENARAN MERANCANG CADANGAN MEMBINA GUDANG',
                'stance' => 'tiada_halangan',
                'summary' => 'Jabatan ini tiada halangan dengan syarat kolam takungan mematuhi MSMA Edisi Ke-2.',
                'local_pdf_rel' => 'pdfs/SURAT_901.pdf',
                'pdf_size_bytes' => strlen($pdfBytes1),
                'pdf_sha256' => hash('sha256', $pdfBytes1),
            ],
            [
                'surat_pk' => '902',
                'esurat_code' => 'S2611200816',
                'application_id' => $pbApp->id,
                'match_tier' => 'tier1_ref',
                'matched_ref' => 'MBSP/40/20-73/12',
                'agency_code' => 'JBPM',
                'agency_name' => 'Jabatan Bomba dan Penyelamat Malaysia (JBPM)',
                'agency_ref_no' => 'JBPM/PP/BKK:700-5/1/22',
                'letter_date' => '2026-11-20',
                'subject' => 'SOKONGAN PELAN BANGUNAN KESELAMATAN KEBAKARAN',
                'stance' => 'tiada_halangan',
                'summary' => 'Pelan bangunan disokong mengikut kehendak UBBL 1984.',
                'local_pdf_rel' => 'pdfs/SURAT_902.pdf',
                'pdf_size_bytes' => strlen($pdfBytes2),
                'pdf_sha256' => hash('sha256', $pdfBytes2),
            ],
            [
                'surat_pk' => '903',
                'esurat_code' => 'S2611191002',
                'application_id' => $pkpApp->id,
                'match_tier' => 'tier1_ref',
                'matched_ref' => 'MBSP/50/10-73/99',
                'agency_code' => 'JKR',
                'agency_name' => 'Jabatan Kerja Raya (JKR)',
                'agency_ref_no' => 'PKR.PP.(8)A/17/14/14386',
                'letter_date' => '2026-11-19',
                'subject' => 'CADANGAN PELAN JALAN DAN PARIT',
                'stance' => 'bersyarat',
                'summary' => 'Kelulusan bersyarat tertakluk kepada penyediaan jalan susur keluar masuk.',
                'local_pdf_rel' => 'pdfs/SURAT_903.pdf',
                'pdf_size_bytes' => strlen($pdfBytes3),
                'pdf_sha256' => hash('sha256', $pdfBytes3),
            ],
        ];

        $jsonl = implode("\n", array_map(static fn (array $r): string => json_encode($r, JSON_UNESCAPED_UNICODE), $rows))."\n";
        File::put($this->tempDir.'/phase6_clearances.jsonl', $jsonl);

        // Verify --export-index works cleanly
        $indexFile = $this->tempDir.'/exported_index.json';
        $this->artisan('osc:import-agency-clearances', ['--export-index' => $indexFile])
            ->assertExitCode(0);
        $this->assertFileExists($indexFile);

        // Run Phase 6 importer
        $this->artisan('osc:import-agency-clearances', ['--dir' => $this->tempDir])
            ->assertExitCode(0);

        $this->assertSame(3, ApplicationDocument::query()->where('storage_path', 'like', 'surat-agensi://%')->count());

        // Verify PKM technical review row created
        $pkmReview = PkmTechnicalReview::query()->where('application_id', $pkmApp->id)->firstOrFail();
        $this->assertSame('JPS', $pkmReview->agency_code);
        $this->assertSame('tiada_halangan', $pkmReview->stance);
        $this->assertSame('JPS.SPT.SB.800-1/8/1548(8)', $pkmReview->reference_no);

        // Verify Engineering native-show renders agency clearance card and downloads verified PDF
        $jkejAdmin = User::factory()->create([
            'department_id' => 'JKEJ',
            'role' => 'system_admin',
        ]);
        $jkejDoc = ApplicationDocument::query()->where('application_id', $pkpApp->id)->firstOrFail();

        $this->actingAs($jkejAdmin)
            ->get(route('kejuruteraan.show', $pkpApp->id))
            ->assertOk()
            ->assertSee('Surat Ulasan Agensi Teknikal')
            ->assertSee('Jabatan Kerja Raya (JKR)');

        $this->actingAs($jkejAdmin)
            ->get(route('kejuruteraan.documents.show', [$pkpApp->id, $jkejDoc->id]))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');

        // Re-running is 100% idempotent
        $secondStats = app(OscPhase6AgencyClearancesService::class)->importAndLink($this->tempDir);
        $this->assertSame(0, $secondStats['documents_attached']);
        $this->assertSame(3, $secondStats['skipped_existing']);
        $this->assertSame(0, $secondStats['pkm_technical_reviews_upserted']);
    }

    private function createSampleApp(string $typeId, string $deptId, string $extRef): Application
    {
        $templateId = DB::table('core.workflow_templates')
            ->where('application_type_id', $typeId)
            ->where('is_active', true)
            ->value('id');

        $app = new Application;
        $app->forceFill([
            'id' => (string) Str::ulid(),
            'application_reference' => "MBSP/{$typeId}/2026/".random_int(10000, 99999),
            'external_reference' => $extRef,
            'application_type_id' => $typeId,
            'responsible_department_id' => $deptId,
            'workflow_template_id' => $templateId,
            'title' => "Permohonan Uji {$typeId}",
            'current_stage' => ApplicationStage::Registration->value,
            'current_status' => ApplicationStatus::Submitted->value,
            'submission_year' => 2026,
            'submission_date' => '2026-11-01',
        ])->save();

        $siteId = (string) Str::ulid();
        DB::table('core.sites')->insert([
            'id' => $siteId,
            'development_address' => 'Lot 100, Mukim 14, Seberang Perai Tengah',
            'district' => 'Seberang Perai Tengah',
            'mukim' => 'Mukim 14',
            'state' => 'Pulau Pinang',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('core.application_sites')->insert([
            'application_id' => $app->id,
            'site_id' => $siteId,
            'is_primary' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $app;
    }
}

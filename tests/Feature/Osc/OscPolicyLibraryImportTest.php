<?php

declare(strict_types=1);

namespace Tests\Feature\Osc;

use App\Models\AuditLog;
use App\Models\LibraryDocument;
use App\Models\LibraryDocumentVersion;
use App\Models\User;
use App\Services\Amira\LibraryRetriever;
use App\Services\Osc\OscPhase5PolicyLibraryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

final class OscPolicyLibraryImportTest extends TestCase
{
    use RefreshDatabase;

    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        Storage::fake('local');

        $this->tempDir = storage_path('framework/testing/phase5-policy-test-'.uniqid('', true));
        File::ensureDirectoryExists($this->tempDir.'/pdfs');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->tempDir);
        parent::tearDown();
    }

    public function test_imports_internal_mmk_and_council_policies_across_all_four_departments_idempotently(): void
    {
        $pdfSample = "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n";

        File::put($this->tempDir.'/pdfs/DOK_101.pdf', $pdfSample);
        File::put($this->tempDir.'/pdfs/OLD_202.pdf', $pdfSample);
        File::put($this->tempDir.'/pdfs/DOK_303.pdf', $pdfSample);
        File::put($this->tempDir.'/pdfs/OLD_404.pdf', $pdfSample);

        $rows = [
            [
                'source_id' => 'DOK_101',
                'source_kind' => 'POL_DOK',
                'committee' => 'Potongan Minit MMK',
                'doc_date' => '2024-06-12',
                'meeting_no' => '18/2024',
                'reference_no' => 'MMK/PP/18/2024',
                'title' => '[MMK 18/2024] Garis Panduan Perancangan Asrama Pekerja Di Seberang Perai',
                'canonical_key' => 'JPBD|GARISPANDUANPERANCANGANASRAMAPEKERJA',
                'department_id' => 'JPBD',
                'application_types' => ['PKM'],
                'category' => 'garis_panduan',
                'original_format' => 'pdf',
                'original_name' => 'mmk_asrama_pekerja.pdf',
                'pdf_rel_path' => 'output/policy-library/pdfs/DOK_101.pdf',
                'pages' => [
                    "Garis panduan perancangan asrama pekerja berpusat menetapkan anjakan minimum 12 meter dan penyediaan ruang rekreasi.\n\nNisbah plot maksimum hendaklah mematuhi Rancangan Tempatan Seberang Perai.",
                ],
            ],
            [
                'source_id' => 'OLD_202',
                'source_kind' => 'POL_OLD',
                'committee' => 'JK Pusat Setempat (OSC)',
                'doc_date' => '2008-10-10',
                'meeting_no' => '',
                'reference_no' => 'KMP/BGN/2008',
                'title' => 'Garis Panduan Anjakan Bangunan Bagi Kediaman Bertingkat Di Seberang Perai',
                'canonical_key' => 'JBANG|GARISPANDUANANJAKANBANGUNANBERTINGKAT',
                'department_id' => 'JBANG',
                'application_types' => ['PB', 'PBK'],
                'category' => 'piawaian',
                'original_format' => 'doc',
                'original_name' => 'anjakan_kediaman_bertingkat.pdf',
                'pdf_rel_path' => 'output/policy-library/pdfs/OLD_202.pdf',
                'pages' => [
                    'Anjakan bangunan kediaman bertingkat melebihi 5 tingkat memerlukan ruang kelegaan tepi 6 meter.',
                ],
            ],
            [
                'source_id' => 'DOK_303',
                'source_kind' => 'POL_DOK',
                'committee' => 'Keputusan MMK',
                'doc_date' => '2023-09-14',
                'meeting_no' => '29/2023',
                'reference_no' => 'MMK/SSP/2023',
                'title' => '[MMK 29/2023] Pelaksanaan Garis Panduan Pemasangan Smart Street Pole (SSP)',
                'canonical_key' => 'JKEJ|GARISPANDUANPEMASANGANSMARTSTREETPOLE',
                'department_id' => 'JKEJ',
                'application_types' => ['LJUP', 'PKP'],
                'category' => 'garis_panduan',
                'original_format' => 'pdf',
                'original_name' => 'smart_street_pole.pdf',
                'pdf_rel_path' => 'output/policy-library/pdfs/DOK_303.pdf',
                'pages' => [
                    'Pemasangan tiang lampu pintar Smart Street Pole di rizab jalan awam MBSP tertakluk kepada kelulusan Jabatan Kejuruteraan.',
                ],
            ],
            [
                'source_id' => 'OLD_404',
                'source_kind' => 'POL_OLD',
                'committee' => 'JK Pembangunan & Pengindahan',
                'doc_date' => '2018-01-11',
                'meeting_no' => '',
                'reference_no' => 'MBSP/LAND/2018',
                'title' => 'Garis Panduan Penebangan, Penggantian Dan Pengekalan Pokok Dalam Pembangunan',
                'canonical_key' => 'JLAND|GARISPANDUANPENEBANGANPOKOK',
                'department_id' => 'JLAND',
                'application_types' => ['PL'],
                'category' => 'garis_panduan',
                'original_format' => 'doc',
                'original_name' => 'gp_penebangan_pokok.pdf',
                'pdf_rel_path' => 'output/policy-library/pdfs/OLD_404.pdf',
                'pages' => [
                    'Setiap pokok teduhan yang ditebang dengan ukur lilit melebihi 0.8 meter wajib digantikan mengikut nisbah 1:3.',
                ],
            ],
        ];

        $jsonl = implode("\n", array_map(static fn (array $r): string => json_encode($r, JSON_UNESCAPED_UNICODE), $rows))."\n";
        File::put($this->tempDir.'/phase5_policies.jsonl', $jsonl);

        $this->artisan('osc:import-policy-library', ['--dir' => $this->tempDir])
            ->assertExitCode(0);

        $this->assertDatabaseCount('core.library_documents', 4);
        $this->assertDatabaseCount('core.library_document_versions', 4);
        $this->assertSame(4, AuditLog::query()->where('event', 'library_document_imported')->count());

        // Confidentiality invariant (ADR-362 & ADR-369):
        // 1. Every imported MMK/Council policy MUST be internal ('Dalaman'), NEVER exposed on public portal.
        $this->assertSame(0, LibraryDocument::query()->where('visibility', 'public')->count());
        $this->assertSame(4, LibraryDocument::query()->where('visibility', 'internal')->count());
        $this->assertSame([], LibraryDocument::query()->publicFor('PKM')->get()->all());
        $this->assertSame([], app(LibraryRetriever::class)->search('asrama pekerja anjakan', 'PKM', 5));

        // 2. Staff reference scope & staff chunk search find internal policies per department & application type.
        $this->assertCount(1, LibraryDocument::query()->forReference('JPBD', 'PKM')->get());
        $this->assertCount(1, LibraryDocument::query()->forReference('JBANG', 'PB')->get());
        $this->assertCount(1, LibraryDocument::query()->forReference('JKEJ', 'LJUP')->get());
        $this->assertCount(1, LibraryDocument::query()->forReference('JLAND', 'PL')->get());

        $service = app(OscPhase5PolicyLibraryService::class);
        $jpbdHits = $service->searchStaffReference('JPBD', 'Berapa anjakan minimum asrama pekerja?', 'PKM', 3);
        $this->assertNotEmpty($jpbdHits);
        $this->assertStringContainsString('12 meter', $jpbdHits[0]['excerpt']);
        $this->assertSame('internal', $jpbdHits[0]['visibility']);

        // 3. Authenticated staff officer can view library index and stream/download imported v1 PDF.
        $officer = User::factory()->create([
            'department_id' => 'JKEJ',
            'role' => 'penolong_pengarah',
        ]);
        $jkejDoc = LibraryDocument::query()->where('department_id', 'JKEJ')->firstOrFail();
        Storage::disk('local')->assertExists("library/JKEJ/{$jkejDoc->id}/v1.pdf");

        $this->actingAs($officer)
            ->get(route('library.index', ['department' => 'JKEJ']))
            ->assertOk()
            ->assertSee('Smart Street Pole');

        $this->actingAs($officer)
            ->get(route('library.download', [$jkejDoc, 1]))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');

        // 4. Re-running importer is 100% idempotent and never triggers append-only guard on library_document_versions.
        $secondStats = $service->importPolicies($this->tempDir);
        $this->assertSame(0, $secondStats['documents_created']);
        $this->assertSame(4, $secondStats['skipped_existing']);
        $this->assertDatabaseCount('core.library_documents', 4);
        $this->assertDatabaseCount('core.library_document_versions', 4);
        $this->assertSame(4, LibraryDocumentVersion::query()->count());
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature\Library;

use App\Models\LibraryDocument;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class BengkelUrsLibraryImportTest extends TestCase
{
    use RefreshDatabase;

    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        Storage::fake('local');
        $this->tempDir = storage_path('framework/testing/bengkel-urs-'.uniqid());
        File::ensureDirectoryExists($this->tempDir);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->tempDir);
        parent::tearDown();
    }

    public function test_imports_authoritative_pdfs_excludes_applicant_samples_and_deduplicates_sha(): void
    {
        $pdfHeader = "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n";

        $files = [
            '01 Jabatan Perancang Bandar/03 Akta Dasar dan Garis Panduan/Anjakan Bangunan Sokongan.pdf' => $pdfHeader.'ANJAKAN-2022',
            '01 Jabatan Perancang Bandar/03 Akta Dasar dan Garis Panduan/MEMO - Kuatkuasa GP EVCB.pdf' => $pdfHeader.'EVCB-MEMO',
            '01 Jabatan Perancang Bandar/03 Akta Dasar dan Garis Panduan/Bayaran Fee.pdf' => $pdfHeader.'JPN-1-2025-FEE',
            // Exact duplicate SHA in 07 Fi Bayaran dan Tempoh Proses must be skipped
            '01 Jabatan Perancang Bandar/07 Fi Bayaran dan Tempoh Proses/Copy of Bayaran Fee.pdf' => $pdfHeader.'JPN-1-2025-FEE',
            // Non-PDF files must be skipped cleanly
            '01 Jabatan Perancang Bandar/03 Akta Dasar dan Garis Panduan/Insentif Tadika Taska Pusat Jagaan - TTPJ.jpeg' => 'JPEGDATA',
            // Applicant sample submissions in 04 MUST NEVER enter the library
            '01 Jabatan Perancang Bandar/04 Contoh Pelan dan Dokumen Permohonan/Dokumen Submission PKM/PRIMAWANGI - KEDIAMAN/GERAN_HAKMILIK.pdf' => $pdfHeader.'PRIVATE-PII-TITLE',
            '01 Jabatan Perancang Bandar/04 Contoh Pelan dan Dokumen Permohonan/Contoh Pelan Berlulus PKM/70-16_63-4.pdf' => $pdfHeader.'PRIVATE-PLAN',
        ];

        foreach ($files as $rel => $content) {
            $full = $this->tempDir.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $rel);
            File::ensureDirectoryExists(dirname($full));
            File::put($full, $content);
        }

        $this->artisan('library:import-bengkel-urs', ['--dir' => $this->tempDir])->assertSuccessful();
        $this->assertDatabaseCount('core.library_documents', 3);
        $this->assertDatabaseCount('core.library_document_versions', 3);

        // Idempotent re-run
        $this->artisan('library:import-bengkel-urs', ['--dir' => $this->tempDir])->assertSuccessful();
        $this->assertDatabaseCount('core.library_documents', 3);
        $this->assertDatabaseCount('core.library_document_versions', 3);

        // Internal visibility only (never public portal leak)
        $this->assertSame(0, LibraryDocument::query()->publicFor('PKM')->count());
        $this->assertSame(3, LibraryDocument::query()->where('department_id', 'JPBD')->where('visibility', 'internal')->count());

        $feeDoc = LibraryDocument::query()
            ->where('department_id', 'JPBD')
            ->where('category', 'fi_bayaran')
            ->firstOrFail();
        $this->assertStringContainsString('JPN Bil. 1/2025', $feeDoc->title);
        $this->assertSame(['PKM'], $feeDoc->applicationTypes->pluck('id')->all());

        $evcbDoc = LibraryDocument::query()
            ->where('department_id', 'JPBD')
            ->where('title', 'like', '%EVCB%')
            ->firstOrFail();
        $this->assertEqualsCanonicalizing(['PKM', 'PB', 'PMT'], $evcbDoc->applicationTypes->pluck('id')->all());

        $planner = User::query()->where('email', 'pegawai@indecs.test')->firstOrFail();
        $this->actingAs($planner)
            ->get(route('library.index', ['department' => 'JPBD']))
            ->assertOk()
            ->assertSee('JPN Bil. 1/2025')
            ->assertDontSee('GERAN_HAKMILIK');
    }
}

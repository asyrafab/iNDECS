<?php

declare(strict_types=1);

namespace Tests\Feature\Library;

use App\Models\LibraryDocument;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MbspFormsLibraryImportTest extends TestCase
{
    use RefreshDatabase;

    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        Storage::fake('local');
        $this->tempDir = storage_path('framework/testing/mbsp-forms-'.uniqid());
        File::ensureDirectoryExists($this->tempDir);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->tempDir);
        parent::tearDown();
    }

    public function test_imports_formal_mbsp_pdfs_idempotently_and_filters_by_document_type(): void
    {
        $pdfContent = "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n";

        $entries = [
            [
                'rel_path' => '01-borang-permohonan/perancang/MBSP-JPBD-PKM-Borang-B-Kebenaran-Merancang.pdf',
                'document_type' => '01-borang-permohonan',
                'document_type_label' => 'Borang Permohonan, Perakuan & Notis',
                'department_folder' => 'perancang',
                'formal_filename' => 'MBSP-JPBD-PKM-Borang-B-Kebenaran-Merancang.pdf',
                'app_code' => 'PKM',
                'title' => 'Borang B Kebenaran Merancang',
                'url' => 'https://www.mbsp.gov.my/brgonline/perancangbandar/pkm-borang-b.pdf',
            ],
            [
                'rel_path' => '06-fi-bayaran-dan-cagaran/bangunan/MBSP-JBANG-UMUM-Panduan-Kaedah-Pembayaran-Secara-EFT.pdf',
                'document_type' => '06-fi-bayaran-dan-cagaran',
                'document_type_label' => 'Fi, Bayaran & Tuntutan Wang Cagaran',
                'department_folder' => 'bangunan',
                'formal_filename' => 'MBSP-JBANG-UMUM-Panduan-Kaedah-Pembayaran-Secara-EFT.pdf',
                'app_code' => 'PB / PBK / PBS / PMT',
                'title' => 'Kaedah Pembayaran Secara EFT (Jabatan Bangunan)',
                'url' => 'https://www.mbsp.gov.my/brgonline/bangunan/pembayaran-eft.pdf',
            ],
            [
                'rel_path' => '02-senarai-semak/osc/MBSP-OSC-JKR-Senarai-Semak-Dokumen-Permohonan-Kerja-Tanah.pdf',
                'document_type' => '02-senarai-semak',
                'document_type_label' => 'Senarai Semak Permohonan & Agensi Teknikal',
                'department_folder' => 'osc',
                'formal_filename' => 'MBSP-OSC-JKR-Senarai-Semak-Dokumen-Permohonan-Kerja-Tanah.pdf',
                'app_code' => 'PKT / OSC',
                'title' => 'Borang JKR : Senarai Semakan Dokumen Permohonan Kerja Tanah',
                'url' => 'https://www.mbsp.gov.my/brgonline/OSC/ktup/jkr-kerja-tanah.pdf',
            ],
            [
                'rel_path' => '01-borang-permohonan/kejuruteraan/MBSP-JKEJ-PKP-Borang-JP-9-Rekod-Jalan-MARRIS.xls',
                'document_type' => '01-borang-permohonan',
                'document_type_label' => 'Borang Permohonan, Perakuan & Notis',
                'department_folder' => 'kejuruteraan',
                'formal_filename' => 'MBSP-JKEJ-PKP-Borang-JP-9-Rekod-Jalan-MARRIS.xls',
                'app_code' => 'PKP',
                'title' => 'Borang JP 9 : MARRIS (0 - 5)',
                'url' => 'https://www.mbsp.gov.my/brgonline/kej/jalanparit/jp9-marris.xls',
            ],
        ];

        foreach ($entries as $entry) {
            $full = $this->tempDir.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $entry['rel_path']);
            File::ensureDirectoryExists(dirname($full));
            File::put($full, str_ends_with($entry['formal_filename'], '.pdf') ? $pdfContent.$entry['formal_filename'] : 'XLS');
        }

        File::put($this->tempDir.DIRECTORY_SEPARATOR.'manifest.json', json_encode(['documents' => $entries], JSON_PRETTY_PRINT));

        $this->artisan('library:import-mbsp-forms', ['--dir' => $this->tempDir])->assertSuccessful();
        $this->assertDatabaseCount('core.library_documents', 3);

        // Re-running must be completely idempotent and never mutate version rows
        $this->artisan('library:import-mbsp-forms', ['--dir' => $this->tempDir])->assertSuccessful();
        $this->assertDatabaseCount('core.library_documents', 3);
        $this->assertDatabaseCount('core.library_document_versions', 3);

        $pkmDoc = LibraryDocument::query()->where('department_id', 'JPBD')->firstOrFail();
        $this->assertSame('borang_permohonan', $pkmDoc->category);
        $this->assertSame('public', $pkmDoc->visibility);
        $this->assertSame(['PKM'], $pkmDoc->applicationTypes->pluck('id')->all());
        $this->assertTrue(LibraryDocument::query()->publicFor('PKM')->whereKey($pkmDoc->id)->exists());

        $oscKejDoc = LibraryDocument::query()->where('department_id', 'JKEJ')->firstOrFail();
        $this->assertSame('senarai_semak', $oscKejDoc->category);
        $this->assertSame(['PKT'], $oscKejDoc->applicationTypes->pluck('id')->all());

        $officer = User::factory()->create(['department_id' => 'JBANG', 'role' => 'building_officer']);
        $this->actingAs($officer)
            ->get(route('library.index', ['department' => 'JBANG', 'category' => 'fi_bayaran']))
            ->assertOk()
            ->assertSee('library-category-tabs', false)
            ->assertSee('aria-current="page"', false)
            ->assertDontSee('<select name="category"', false)
            ->assertSee('Fi & bayaran')
            ->assertSee('Kaedah Pembayaran Secara EFT');

        $jbangDoc = LibraryDocument::query()->where('department_id', 'JBANG')->firstOrFail();
        $download = $this->actingAs($officer)->get(route('library.download', [$jbangDoc, 1]))->assertOk();
        $this->assertStringContainsString('MBSP-JBANG-UMUM-Panduan-Kaedah-Pembayaran-Secara-EFT.pdf', (string) $download->headers->get('Content-Disposition'));
    }
}

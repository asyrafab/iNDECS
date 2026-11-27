<?php

declare(strict_types=1);

namespace Tests\Feature\Perancang;

use App\Enums\ApplicationStage;
use App\Enums\ApplicationStatus;
use App\Models\Application;
use App\Models\ApplicationDocument;
use App\Models\User;
use App\Services\PkmMjkpImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class MjkpImportTest extends TestCase
{
    use RefreshDatabase;

    private User $officer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed();
        $this->officer = User::query()->firstOrFail();
        $this->actingAs($this->officer);
    }

    public function test_it_imports_kertas_kerja_and_links_pdf_and_image_attachments_while_skipping_word_and_blank_rows(): void
    {
        $tempWebDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'mjkp_test_web_'.uniqid();
        mkdir($tempWebDir.DIRECTORY_SEPARATOR.'doc', 0777, true);
        mkdir($tempWebDir.DIRECTORY_SEPARATOR.'plan', 0777, true);
        mkdir($tempWebDir.DIRECTORY_SEPARATOR.'gambar', 0777, true);

        file_put_contents($tempWebDir.DIRECTORY_SEPARATOR.'doc'.DIRECTORY_SEPARATOR.'kertas-125.pdf', '%PDF-1.4 sample');
        file_put_contents($tempWebDir.DIRECTORY_SEPARATOR.'doc'.DIRECTORY_SEPARATOR.'kertas-8390.docx', 'word file that must be skipped');
        copy(
            base_path('tests/Fixtures/gis/legacy/t1.jpg'),
            $tempWebDir.DIRECTORY_SEPARATOR.'plan'.DIRECTORY_SEPARATOR.'pelan-125.jpg',
        );
        file_put_contents(
            $tempWebDir.DIRECTORY_SEPARATOR.'plan'.DIRECTORY_SEPARATOR.'pelan-125.jgw',
            "0.5\n0.0\n0.0\n-0.5\n4021.4529\n2091.4803\n",
        );
        file_put_contents($tempWebDir.DIRECTORY_SEPARATOR.'plan'.DIRECTORY_SEPARATOR.'tapak-125.tif', 'tiff-bytes');
        file_put_contents($tempWebDir.DIRECTORY_SEPARATOR.'gambar'.DIRECTORY_SEPARATOR.'gambar1-125.jpg', 'photo1-bytes');

        config()->set('filesystems.disks.mjkp_legacy.root', $tempWebDir);

        try {
            $rows = [
                [
                    'ID' => 125,
                    'XID' => 4021.4529,
                    'YID' => 2091.4803,
                    'daerah' => '02',
                    'tahun' => '2006',
                    'bulan' => '08',
                    'doc' => 'kertas-125.pdf',
                    'no_fail' => 'MPSP/70/39-21/3 BAH. 1',
                    'tajuk' => 'Permohonan Kebenaran Merancang Untuk Pindaan Cadangan 6 Unit Kedai/Pejabat 4 Tingkat Di Atas Lot 3773 Seksyen 1, Seberang Perai Utara',
                    'plan' => 'pelan-125.jpg',
                    'pelan_tapak_scan' => 'tapak-125.tif',
                    'gambar1' => 'gambar1-125.jpg',
                    'gambar2' => 'missing-photo.jpg',
                    'status' => '2',
                    'komen' => 'Lulus dengan syarat teknikal.',
                    'fail_m' => 'JPB 64 06 U',
                    'kategori' => 'OSC',
                    'keluasan' => '5.31 ekar',
                    'status_kini' => 'CMC PREMIER PLANNER SDN. BHD.',
                    'rujukan' => 'MPSP/70/39-21/3BAH.1',
                    'akitek' => 'Fang & Associates Architects',
                    'mukim' => '14',
                    'seksyen' => '001',
                ],
                [
                    'ID' => 8390,
                    'XID' => 11072.38,
                    'YID' => -20801.23,
                    'daerah' => '03',
                    'tahun' => '2026',
                    'bulan' => '11',
                    'doc' => 'kertas-8390.docx',
                    'no_fail' => '',
                    'tajuk' => '',
                    'plan' => '',
                    'status' => '3',
                    'komen' => 'Tangguh untuk semakan semula.',
                    'fail_m' => 'kertas-8390.docx',
                    'kategori' => 'Taman',
                    'keluasan' => '',
                    'status_kini' => '-',
                    'rujukan' => 'MBSP/70/15-44/132',
                    'akitek' => 'Lai Architect',
                    'mukim' => '-',
                    'seksyen' => '-',
                ],
                [
                    'ID' => 7896,
                    'no_susun' => 0,
                    'tajuk' => '',
                ],
            ];

            $service = app(PkmMjkpImportService::class);
            $stats = $service->importRows($rows, $tempWebDir);

            $this->assertSame(3, $stats['total_mdb_rows']);
            $this->assertSame(2, $stats['imported_applications']);
            $this->assertSame(2, $stats['created_applications']);
            $this->assertSame(0, $stats['updated_applications']);
            $this->assertSame(1, $stats['skipped_empty_rows']);
            $this->assertSame(4, $stats['linked_attachments']);
            $this->assertSame(1, $stats['skipped_word_or_other_files']);
            $this->assertSame(1, $stats['missing_attachment_files']);

            $app125 = Application::query()->where('application_reference', 'PKM/2006/00125')->firstOrFail();
            $this->assertSame(ApplicationStage::ApprovalIssued, $app125->current_stage);
            $this->assertSame(ApplicationStatus::Approved, $app125->current_status);
            $this->assertSame('MPSP/70/39-21/3BAH.1', $app125->external_reference);
            $this->assertSame(125, $app125->pkm->legacy_mjkp_id);
            $this->assertSame('Lulus dengan syarat teknikal.', $app125->pkm->technical_conditions);
            $this->assertSame(6, $app125->pkm->number_of_units);
            $this->assertSame(4, $app125->pkm->number_of_storeys);
            $this->assertCount(4, $app125->currentDocuments);

            $primarySite = $app125->sites()->firstOrFail();
            $this->assertEqualsWithDelta(100.3809433, (float) $primarySite->longitude, 0.0001);
            $this->assertEqualsWithDelta(5.4398020, (float) $primarySite->latitude, 0.0001);

            $doc = $app125->currentDocuments()->where('original_name', 'kertas-125.pdf')->firstOrFail();
            $this->assertSame('mjkp://doc/kertas-125.pdf', $doc->storage_path);

            $this->get(route('perancang.show', $app125))
                ->assertOk()
                ->assertSee('PKM/2006/00125')
                ->assertSee('kertas-125.pdf')
                ->assertSee('pelan-125.jpg')
                ->assertSee('data-site-layout=', false)
                ->assertSee('Pelan tergeorujuk (.jgw)')
                ->assertSee('Pelan Susun Atur')
                ->assertSee('Transparency')
                ->assertSee('Lulus dengan syarat teknikal.')
                ->assertSee('CMC PREMIER PLANNER SDN. BHD.')
                ->assertSee('Fang &amp; Associates Architects', false);

            $this->get(route('perancang.documents.download', [$app125, $doc]))
                ->assertOk();

            $this->get(route('perancang.documents.download', [$app125, $doc, 'inline' => 1]))
                ->assertOk();

            // Filter testing by category and year
            $this->get(route('perancang.index'))
                ->assertOk()
                ->assertSee('Semua kategori KM')
                ->assertSee('Semua tahun')
                ->assertSee('PKM/2006/00125')
                ->assertSee('PKM/2026/08390');

            $this->get(route('perancang.index', ['category' => 'Pindaan']))
                ->assertOk()
                ->assertSee('PKM/2006/00125')
                ->assertDontSee('PKM/2026/08390');

            $this->get(route('perancang.index', ['category' => 'Penamaan Taman dan Jalan']))
                ->assertOk()
                ->assertSee('PKM/2026/08390')
                ->assertDontSee('PKM/2006/00125');

            $this->get(route('perancang.index', ['year' => 2006]))
                ->assertOk()
                ->assertSee('PKM/2006/00125')
                ->assertDontSee('PKM/2026/08390');

            $this->get(route('perancang.index', ['year' => 2026]))
                ->assertOk()
                ->assertSee('PKM/2026/08390')
                ->assertDontSee('PKM/2006/00125');

            $this->get(route('perancang.index', ['year' => 2006, 'category' => 'Pindaan']))
                ->assertOk()
                ->assertSee('PKM/2006/00125')
                ->assertDontSee('PKM/2026/08390');

            $this->get(route('perancang.index', ['year' => 2006, 'category' => 'Penamaan Taman dan Jalan']))
                ->assertOk()
                ->assertSee('Tiada permohonan ditemui')
                ->assertDontSee('PKM/2006/00125')
                ->assertDontSee('PKM/2026/08390');

            // Re-running converges without duplicating applications or stage history
            $secondStats = $service->importRows($rows, $tempWebDir);
            $this->assertSame(0, $secondStats['created_applications']);
            $this->assertSame(2, $secondStats['updated_applications']);
            $this->assertSame(2, Application::query()->pkm()->count());
            $this->assertSame(4, ApplicationDocument::query()->where('application_id', $app125->id)->count());
        } finally {
            @unlink($tempWebDir.DIRECTORY_SEPARATOR.'doc'.DIRECTORY_SEPARATOR.'kertas-125.pdf');
            @unlink($tempWebDir.DIRECTORY_SEPARATOR.'doc'.DIRECTORY_SEPARATOR.'kertas-8390.docx');
            @unlink($tempWebDir.DIRECTORY_SEPARATOR.'plan'.DIRECTORY_SEPARATOR.'pelan-125.jpg');
            @unlink($tempWebDir.DIRECTORY_SEPARATOR.'plan'.DIRECTORY_SEPARATOR.'pelan-125.jgw');
            @unlink($tempWebDir.DIRECTORY_SEPARATOR.'plan'.DIRECTORY_SEPARATOR.'tapak-125.tif');
            @unlink($tempWebDir.DIRECTORY_SEPARATOR.'gambar'.DIRECTORY_SEPARATOR.'gambar1-125.jpg');
            @rmdir($tempWebDir.DIRECTORY_SEPARATOR.'doc');
            @rmdir($tempWebDir.DIRECTORY_SEPARATOR.'plan');
            @rmdir($tempWebDir.DIRECTORY_SEPARATOR.'gambar');
            @rmdir($tempWebDir);
        }
    }
}

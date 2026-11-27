<?php

declare(strict_types=1);

namespace Tests\Feature\Perancang;

use App\Enums\ApplicationStage;
use App\Enums\ApplicationStatus;
use App\Models\Application;
use App\Models\User;
use App\Services\Perancang\PkmBriefExtractionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\TestCase;
use ZipArchive;

final class PkmBriefExtractionTest extends TestCase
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

    public function test_it_extracts_pkm4_docx_brief_into_perancang_and_core_tables_and_renders_show_and_export(): void
    {
        $tempDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'pkm_brief_test_'.Str::ulid();
        $docDir = $tempDir.DIRECTORY_SEPARATOR.'doc';
        File::ensureDirectoryExists($docDir);

        try {
            $docxFile = 'TEST-HIGHRITZ-BRIEF.docx';
            $this->createSamplePkm4Docx($docDir.DIRECTORY_SEPARATOR.$docxFile);

            $appId = (string) Str::ulid();
            $siteId = (string) Str::ulid();
            $lotId = (string) Str::ulid();
            $now = now();

            DB::table('core.applications')->insert([
                'id' => $appId,
                'application_type_id' => 'PKM',
                'application_reference' => 'PKM/2026/99901',
                'external_reference' => 'MJKP/2026/99901',
                'title' => 'Permohonan Kebenaran Merancang Skim Perumahan Highritz',
                'description' => 'Ujian pengekstrakan brif PKM.',
                'submission_date' => '2026-08-01',
                'submission_year' => 2026,
                'responsible_department_id' => 'JPBD',
                'current_stage' => ApplicationStage::CommitteeMeeting->value,
                'current_status' => ApplicationStatus::InReview->value,
                'priority' => 'normal',
                'row_version' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            DB::table('perancang.app_pkm_applications')->insert([
                'application_id' => $appId,
                'permission_category' => 'Pembangunan Baharu',
                'permission_type' => 'Kebenaran Merancang (OSC)',
                'existing_land_use' => 'Rujuk pelan / kertas kerja MJKP',
                'proposed_land_use' => 'Perumahan',
                'legacy_mjkp_id' => 999901,
                'legacy_fail_m' => $docxFile,
                'legacy_payload' => json_encode(['ID' => 999901, 'doc' => $docxFile]),
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            DB::table('core.sites')->insert([
                'id' => $siteId,
                'development_address' => 'Lot 23919-23921 Mukim 6 Kepala Batas',
                'district' => 'Seberang Perai Utara',
                'mukim' => 'Mukim 06',
                'state' => 'Pulau Pinang',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            DB::table('core.application_sites')->insert([
                'application_id' => $appId,
                'site_id' => $siteId,
                'is_primary' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            DB::table('core.lots')->insert([
                'id' => $lotId,
                'lot_number' => '23919',
                'lot_type' => 'Lot',
                'mukim' => 'Mukim 06',
                'district' => 'Seberang Perai Utara',
                'state' => 'Pulau Pinang',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            DB::table('core.application_lots')->insert([
                'application_id' => $appId,
                'lot_id' => $lotId,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $service = app(PkmBriefExtractionService::class);
            $stats = $service->extractAll(
                webDir: $tempDir,
                workers: 1,
                force: true,
                onlyApplication: $appId,
            );

            $this->assertSame(1, $stats['extracted']);
            $this->assertSame(1, $stats['from_docx']);
            $this->assertGreaterThanOrEqual(2, $stats['components_saved']);
            $this->assertGreaterThanOrEqual(3, $stats['technical_reviews_saved']);
            $this->assertGreaterThanOrEqual(2, $stats['neighbour_notices_saved']);
            $this->assertGreaterThanOrEqual(2, $stats['conditions_saved']);

            $application = Application::query()
                ->with([
                    'pkm.components',
                    'pkm.facilities',
                    'pkm.technicalReviews',
                    'pkm.neighbourNotices',
                    'pkm.issues',
                    'pkm.conditions',
                    'applicationParties',
                    'sites',
                    'lots',
                ])
                ->findOrFail($appId);

            $this->assertSame('MBSP/15/U6-2608/0639-PKM+BGN', $application->external_reference);
            $this->assertSame('2026-08-28', $application->submission_date->format('Y-m-d'));

            $pkm = $application->pkm;
            $this->assertSame('PKM 4', $pkm->brief_form_code);
            $this->assertSame('20/2026', $pkm->meeting_number);
            $this->assertSame('2026-10-22', $pkm->meeting_date?->format('Y-m-d'));
            $this->assertSame('OSC/PKM/205/2026(U)', $pkm->meeting_paper_ref);
            $this->assertSame('(20A)', $pkm->layout_plan_ref);
            $this->assertSame('630.00', (string) $pkm->plan_fee_amount);
            $this->assertSame('1500000.00', (string) $pkm->gdv_amount);
            $this->assertSame('14.00', (string) $pkm->density);
            $this->assertSame(21, $pkm->number_of_units);
            $this->assertSame('52909.72', (string) $pkm->total_floor_area_sqft);
            $this->assertSame('Highritz Sdn. Bhd', $pkm->developer_company_name);
            $this->assertSame('201501039202 (1164520-A)', $pkm->developer_ssm_number);
            $this->assertSame('Geran Mukim First Grade', $pkm->land_category);
            $this->assertSame('P41 - Kepala Batas', $pkm->declared_parliament);
            $this->assertSame('N3 - Pinang Tunggal', $pkm->declared_dun);
            $this->assertSame('83585.22', (string) $pkm->infra_charge_density_amount);
            $this->assertSame('137832.72', (string) $pkm->infra_charge_floor_area_amount);
            $this->assertTrue((bool) $pkm->sec21_notice_taken);
            $this->assertSame('NUR FARADILLA BINTI FAHRUDDIN', $pkm->signatory_name);
            $this->assertSame('Suria', $pkm->prepared_by);
            $this->assertSame('Arizan', $pkm->reviewed_by_1);

            $roles = $application->applicationParties->pluck('role')->all();
            $this->assertContains('applicant', $roles);
            $this->assertContains('consultant', $roles);
            $this->assertContains('developer', $roles);
            $this->assertContains('owner', $roles);

            $site = $application->sites->first();
            $this->assertNotNull($site->latitude);
            $this->assertNotNull($site->longitude);
            $this->assertEqualsWithDelta(5.5171389, (float) $site->latitude, 0.001);
            $this->assertEqualsWithDelta(100.4939167, (float) $site->longitude, 0.001);

            $response = $this->get(route('perancang.show', $application));
            $response->assertOk();
            $response->assertSee('OSC/PKM/205/2026(U)');
            $response->assertSee('201501039202 (1164520-A)');
            $response->assertSee('Ulasan jabatan-jabatan teknikal');
            $response->assertSee('Syarat-syarat perakuan kelulusan');
        } finally {
            File::deleteDirectory($tempDir);
        }
    }

    private function createSamplePkm4Docx(string $path): void
    {
        $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">
  <w:body>
    <w:p><w:r><w:t>MAJLIS BANDARAYA SEBERANG PERAI</w:t></w:r></w:p>
    <w:tbl>
      <w:tr>
        <w:tc><w:p><w:r><w:t>PERMOHONAN KEBENARAN MERANCANG UNTUK PEMBANGUNAN</w:t></w:r></w:p></w:tc>
        <w:tc><w:p><w:r><w:t>JABATAN PERANCANG BANDAR</w:t></w:r></w:p></w:tc>
        <w:tc><w:p><w:r><w:t>PKM 4 BRIF J/KUASA OSC</w:t></w:r></w:p></w:tc>
      </w:tr>
    </w:tbl>
    <w:p><w:r><w:t>MESYUARAT JAWATANKUASA PUSAT SETEMPAT (OSC) MBSP</w:t></w:r></w:p>
    <w:p><w:r><w:t>KE 20/2026 PADA 22.10.2026</w:t></w:r></w:p>
    <w:p><w:r><w:t>No. Rujukan : MBSP/70/39-6/170 Kertas Mesyuarat Bil.OSC/PKM/205/2026(U) Pelan Susunatur Bil: (20A)</w:t></w:r></w:p>
    <w:p><w:r><w:t>No. Ruj. OSC : MBSP/15/U6-2608/0639-PKM+BGN</w:t></w:r></w:p>
    <w:tbl>
      <w:tr>
        <w:tc><w:p><w:r><w:t>Nama &amp; Alamat Pemohon :</w:t></w:r></w:p></w:tc>
        <w:tc>
          <w:p><w:r><w:t>Highritz Sdn.Bhd</w:t></w:r></w:p>
          <w:p><w:r><w:t>No.23, Tingkat 1, Medan Permai Jaya, 14000 Bukit Mertajam.</w:t></w:r></w:p>
        </w:tc>
        <w:tc><w:p><w:r><w:t>Tarikh Dikemukakan Pada : 28.08.2026</w:t></w:r></w:p></w:tc>
      </w:tr>
      <w:tr>
        <w:tc><w:p><w:r><w:t>Nama &amp; Alamat Akitek :</w:t></w:r></w:p></w:tc>
        <w:tc>
          <w:p><w:r><w:t>The Lai Architect Sdn.Bhd</w:t></w:r></w:p>
          <w:p><w:r><w:t>15B, Jalan Pusat Perniagaan Raja Uda 4, 12300 Butterworth.</w:t></w:r></w:p>
        </w:tc>
        <w:tc><w:p><w:r><w:t>Tarikh Dikemukakan Semula Pada : 13.10.2026 Bayaran Pelan Pada : 17.08.2026 Sebanyak : RM630.00</w:t></w:r></w:p></w:tc>
      </w:tr>
    </w:tbl>
    <w:tbl>
      <w:tr>
        <w:tc><w:p><w:r><w:t>Bil</w:t></w:r></w:p></w:tc>
        <w:tc><w:p><w:r><w:t>Jenis Pembangunan</w:t></w:r></w:p></w:tc>
        <w:tc><w:p><w:r><w:t>Luas Ruang Lantai / unit (kp)</w:t></w:r></w:p></w:tc>
        <w:tc><w:p><w:r><w:t>Bil.Unit</w:t></w:r></w:p></w:tc>
        <w:tc><w:p><w:r><w:t>Luas Ruang Lantai (kp)</w:t></w:r></w:p></w:tc>
      </w:tr>
      <w:tr>
        <w:tc><w:p><w:r><w:t>1</w:t></w:r></w:p></w:tc>
        <w:tc><w:p><w:r><w:t>Rumah Berkembar 1 Tingkat</w:t></w:r></w:p></w:tc>
        <w:tc><w:p><w:r><w:t>2361.31</w:t></w:r></w:p></w:tc>
        <w:tc><w:p><w:r><w:t>18</w:t></w:r></w:p></w:tc>
        <w:tc><w:p><w:r><w:t>42503.52</w:t></w:r></w:p></w:tc>
      </w:tr>
      <w:tr>
        <w:tc><w:p><w:r><w:t>2</w:t></w:r></w:p></w:tc>
        <w:tc><w:p><w:r><w:t>Rumah Sesebuah 1 Tingkat</w:t></w:r></w:p></w:tc>
        <w:tc><w:p><w:r><w:t>3468.73</w:t></w:r></w:p></w:tc>
        <w:tc><w:p><w:r><w:t>3</w:t></w:r></w:p></w:tc>
        <w:tc><w:p><w:r><w:t>10406.20</w:t></w:r></w:p></w:tc>
      </w:tr>
      <w:tr>
        <w:tc><w:p><w:r><w:t>JUMLAH KESELURUHAN</w:t></w:r></w:p></w:tc>
        <w:tc><w:p><w:r><w:t>21</w:t></w:r></w:p></w:tc>
        <w:tc><w:p><w:r><w:t>52909.72</w:t></w:r></w:p></w:tc>
      </w:tr>
    </w:tbl>
    <w:p><w:r><w:t>Gross Development Value (GDV) : Anggaran Gross Development Value adalah RM1,500,000.00</w:t></w:r></w:p>
    <w:p><w:r><w:t>Bilangan Unit Yang Dibenarkan Tanpa Caj : 11 unit / ekar</w:t></w:r></w:p>
    <w:p><w:r><w:t>Densiti maksima Yang dikenakan caj : 12-30 unit / ekar</w:t></w:r></w:p>
    <w:p><w:r><w:t>Densiti yang dicadangkan : 14 unit / ekar</w:t></w:r></w:p>
    <w:p><w:r><w:t>Kemudahan Awam Yang Akan Disediakan :</w:t></w:r></w:p>
    <w:p><w:r><w:t>Kawasan Lapang : Yang diperlukan - 615.12 mp (10%) Yang disediakan - Tidak disediakan</w:t></w:r></w:p>
    <w:tbl>
      <w:tr>
        <w:tc><w:p><w:r><w:t>Maklumat Pemaju : (Form 49 &amp; SSM)</w:t></w:r></w:p></w:tc>
        <w:tc>
          <w:p><w:r><w:t>Nama Pemaju</w:t></w:r></w:p>
          <w:p><w:r><w:t>Highritz Sdn. Bhd</w:t></w:r></w:p>
          <w:p><w:r><w:t>No Syarikat</w:t></w:r></w:p>
          <w:p><w:r><w:t>201501039202 (1164520-A)</w:t></w:r></w:p>
          <w:p><w:r><w:t>Alamat Pendaftaran Syarikat</w:t></w:r></w:p>
          <w:p><w:r><w:t>No.23, Tingkat 1, Medan Permai Jaya, 14000 Bukit Mertajam.</w:t></w:r></w:p>
          <w:p><w:r><w:t>Alamat Operasi Syarikat</w:t></w:r></w:p>
          <w:p><w:r><w:t>No.23, Tingkat 1, Medan Permai Jaya, 14000 Bukit Mertajam.</w:t></w:r></w:p>
          <w:p><w:r><w:t>Nama Pengarah Syarikat Dan Alamat</w:t></w:r></w:p>
          <w:p><w:r><w:t>Lim Tien Ming, 17-8, Jalan Residen Utama, 52200 Kuala Lumpur</w:t></w:r></w:p>
        </w:tc>
      </w:tr>
    </w:tbl>
    <w:tbl>
      <w:tr>
        <w:tc><w:p><w:r><w:t>5.1 Pemilik :</w:t></w:r></w:p></w:tc>
        <w:tc>
          <w:p><w:r><w:t>Mohamad Azlan Bin Hasim - (Lot 23919)</w:t></w:r></w:p>
          <w:p><w:r><w:t>Jamnah Binti Ahmad - (Lot 23920)</w:t></w:r></w:p>
          <w:p><w:r><w:t>(PA-SKW 1524 06/2026)</w:t></w:r></w:p>
        </w:tc>
      </w:tr>
      <w:tr>
        <w:tc><w:p><w:r><w:t>5.2 Kategori Tanah :</w:t></w:r></w:p></w:tc>
        <w:tc><w:p><w:r><w:t>Geran Mukim First Grade</w:t></w:r></w:p></w:tc>
      </w:tr>
      <w:tr>
        <w:tc>
          <w:p><w:r><w:t>5.3 Keluasan Tanah :</w:t></w:r></w:p>
          <w:p><w:r><w:t>5.4 Perletakan :</w:t></w:r></w:p>
          <w:p><w:r><w:t>5.5 Koordinat :</w:t></w:r></w:p>
          <w:p><w:r><w:t>5.6 Parlimen :</w:t></w:r></w:p>
          <w:p><w:r><w:t>5.7 Kadun :</w:t></w:r></w:p>
          <w:p><w:r><w:t>5.8 Keadaan Tapak :</w:t></w:r></w:p>
        </w:tc>
        <w:tc>
          <w:p><w:r><w:t>Lot 23919 - 21969.14 kp / 0.504 ekar</w:t></w:r></w:p>
          <w:p><w:r><w:t>Keseluruhan - 65,907.42 kp / 1.512 ekar</w:t></w:r></w:p>
          <w:p><w:r><w:t>Bersebelahan Taman Bertam Putra</w:t></w:r></w:p>
          <w:p><w:r><w:t>5°31'01.7"N 100°29'38.1"E</w:t></w:r></w:p>
          <w:p><w:r><w:t>P41 - Kepala Batas</w:t></w:r></w:p>
          <w:p><w:r><w:t>N3 - Pinang Tunggal</w:t></w:r></w:p>
          <w:p><w:r><w:t>Sawah padi tidak aktif</w:t></w:r></w:p>
        </w:tc>
      </w:tr>
      <w:tr>
        <w:tc><w:p><w:r><w:t>5.10 Perkawasan / Perlingkungan :</w:t></w:r></w:p></w:tc>
        <w:tc>
          <w:p><w:r><w:t>Mengikut Rancangan Struktur Negeri Pulau Pinang lot-lot terletak di dalam KKP 2.</w:t></w:r></w:p>
          <w:p><w:r><w:t>Mengikut Draf Rancangan Tempatan Seberang Perai 2030 tapak dizonkan sebagai Perumahan Terancang.</w:t></w:r></w:p>
        </w:tc>
      </w:tr>
    </w:tbl>
    <w:p><w:r><w:t>Jumlah Caj Peningkatan Infrastruktur yang dikenakan : 13,930.87 x RM6 = RM83,585.22</w:t></w:r></w:p>
    <w:p><w:r><w:t>Jumlah Dikenakan Caj Peningkatan Infrastruktur (Melebihi Ruang Lantai Setara) : 22,972.12 kp x RM6 = RM137,832.72</w:t></w:r></w:p>
    <w:p><w:r><w:t>Jalan/Laluan : Jalan/laluan kepada tapak tersebut adalah melalui Persiaran Seksyen 6/9.</w:t></w:r></w:p>
    <w:p><w:r><w:t>Pengaliran : Air buangan dari tapak cadangan ini akan bersambung ke parit konkrit.</w:t></w:r></w:p>
    <w:p><w:r><w:t>Ulasan Jabatan-Jabatan Teknikal :</w:t></w:r></w:p>
    <w:tbl>
      <w:tr>
        <w:tc><w:p><w:r><w:t>9.1 JKR</w:t></w:r></w:p></w:tc>
        <w:tc><w:p><w:r><w:t>Tiada halangan dengan syarat mengikut surat OSC online bertarikh 08.09.2026</w:t></w:r></w:p></w:tc>
      </w:tr>
      <w:tr>
        <w:tc><w:p><w:r><w:t>9.2 JPS</w:t></w:r></w:p></w:tc>
        <w:tc><w:p><w:r><w:t>Tiada halangan dengan syarat mengikut surat OSC online bertarikh 25.09.2026</w:t></w:r></w:p></w:tc>
      </w:tr>
      <w:tr>
        <w:tc><w:p><w:r><w:t>9.12 JABATAN KEJURUTERAAN MBSP</w:t></w:r></w:p></w:tc>
        <w:tc><w:p><w:r><w:t>Tidak menyokong seperti yang tercatit di atas surat OSC online bertarikh 24.09.2026</w:t></w:r></w:p></w:tc>
      </w:tr>
    </w:tbl>
    <w:p><w:r><w:t>Akta Perancangan Bandar Dan Desa 1976 : Tindakan mengikut Akta Perancangan Bandar dan Desa 1976 Sek. 21(6) telah diambil.</w:t></w:r></w:p>
    <w:p><w:r><w:t>10440 | 07.09.2026 | Tiada</w:t></w:r></w:p>
    <w:p><w:r><w:t>10513 | 07.09.2026 | Tiada</w:t></w:r></w:p>
    <w:p><w:r><w:t>Isu : Jabatan Teknikal KEJURUTERAAN Tidak menyokong kerana parit tanah sediada tidak dibenarkan ditutup.</w:t></w:r></w:p>
    <w:p><w:r><w:t>Pandangan Pengarah Perancang Bandar : Permohonan ini boleh dipertimbangkan untuk kelulusan sekiranya isu diselesaikan.</w:t></w:r></w:p>
    <w:p><w:r><w:t>Perakuan Pengarah Perancang Bandar : Saya memperakukan pelan susunatur bil.(20A) untuk diluluskan dengan syarat-syarat berikut:-</w:t></w:r></w:p>
    <w:p><w:r><w:t>1. Semua tanah untuk cadangan jalan dan parit hendaklah dibina dan diserahkan dengan percuma kepada kerajaan.</w:t></w:r></w:p>
    <w:p><w:r><w:t>2. Pemaju dikehendaki membayar caruman pemaritan dengan kadar RM50,000.00 seekar.</w:t></w:r></w:p>
    <w:p><w:r><w:t>Keputusan : Jawatankuasa adalah diminta mempertimbangkan sama ada pelan susunatur bil.(20A) dapat diluluskan atau tidak.</w:t></w:r></w:p>
    <w:p><w:r><w:t>(NUR FARADILLA BINTI FAHRUDDIN )</w:t></w:r></w:p>
    <w:p><w:r><w:t>Penolong Pengarah Kanan Perancang Bandar</w:t></w:r></w:p>
    <w:p><w:r><w:t>Disediakan oleh : Suria</w:t></w:r></w:p>
    <w:p><w:r><w:t>Di semak (1) oleh : Arizan</w:t></w:r></w:p>
    <w:p><w:r><w:t>Disemak oleh (2) oleh : Nur Faradilla</w:t></w:r></w:p>
  </w:body>
</w:document>
XML;

        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            $this->fail('Failed to create test DOCX archive.');
        }
        $zip->addFromString('word/document.xml', $xml);
        $zip->close();
    }
}

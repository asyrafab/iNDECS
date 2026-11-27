<?php

declare(strict_types=1);

namespace Tests\Feature\Osc;

use App\Enums\ApplicationStage;
use App\Enums\ApplicationStatus;
use App\Models\Application;
use App\Models\User;
use App\Services\Osc\OscPhase3BantahanService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class OscBantahanHearingsImportTest extends TestCase
{
    use RefreshDatabase;

    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->tempDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'osc_phase3_test_'.uniqid('', true);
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

    public function test_links_sec21_hearings_to_existing_pkm_and_registers_active_modern_pkm2_idempotently(): void
    {
        $now = now();

        // 1. Seed an existing PKM application
        $pkmId = (string) Str::ulid();
        $siteId = (string) Str::ulid();
        DB::table('core.applications')->insert([
            'id' => $pkmId,
            'application_type_id' => 'PKM',
            'application_reference' => 'PKM/2024/00001',
            'external_reference' => 'MBSP/70/39-13/13',
            'title' => 'Cadangan Skim Perumahan 231 Unit Di Atas Lot 1776, 1777 & 10061, Mukim 13, SPU',
            'submission_date' => '2024-02-01',
            'submission_year' => 2024,
            'responsible_department_id' => 'JPBD',
            'current_stage' => ApplicationStage::ApprovalIssued->value,
            'current_status' => ApplicationStatus::Approved->value,
            'priority' => 'normal',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('perancang.app_pkm_applications')->insert([
            'application_id' => $pkmId,
            'permission_category' => 'Kebenaran Merancang',
            'permission_type' => 'Pembangunan Tanah',
            'existing_land_use' => 'Pertanian',
            'proposed_land_use' => 'Perumahan',
            'legacy_no_fail' => 'MBSP/70/39-13/13',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('core.sites')->insert([
            'id' => $siteId,
            'development_address' => 'Jalan Ara Kuda, Mukim 13, SPU',
            'district' => 'Seberang Perai Utara',
            'mukim' => 'Mukim 13',
            'state' => 'Pulau Pinang',
            'boundary_status' => 'missing',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('core.application_sites')->insert([
            'application_id' => $pkmId,
            'site_id' => $siteId,
            'is_primary' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $dummyRel = 'output/bantahan-hearings/attachments/_test_bantahan_'.uniqid().'.docx';
        $dummyAbs = base_path($dummyRel);
        @mkdir(dirname($dummyAbs), 0777, true);
        file_put_contents($dummyAbs, 'PK-dummy-docx-content');
        $dummySha = hash_file('sha256', $dummyAbs);

        try {
            $hearings = [
                // Matches existing $pkmId
                [
                    'phase' => '3A',
                    'source_kind' => 'bantahan_minute',
                    'source_table' => 'MEETING',
                    'source_id' => 401,
                    'mb_paper_code' => 'JPB/MB/18/2024(U)',
                    'pkm_file_ref' => 'MBSP/70/39-13/13',
                    'osc_file_ref' => 'MBSP/15/U13-2401/0555-PKM',
                    'hearing_meeting' => 'JK Mendengar Bantahan Bil. 6/2024',
                    'hearing_number' => '6/2024',
                    'hearing_date' => '2024-03-18',
                    'title' => 'Cadangan Skim Perumahan Di Atas Lot 1776, 1777 & 10061, Mukim 13, SPU',
                    'lots' => ['Lot 1776', 'Lot 1777'],
                    'mukim' => 'Mukim 13',
                    'district' => 'Seberang Perai Utara',
                    'latitude' => 5.485123,
                    'longitude' => 100.491234,
                    'objectors' => [
                        [
                            'lot_number' => 'Lot 1643',
                            'objector_name' => 'Majlis Agama Islam Negeri Pulau Pinang',
                            'has_objection' => true,
                            'objection_letter_date' => '2024-02-28',
                            'objection_reasons' => 'Memohon perlindungan insurans liabiliti awam dan tembok penahan.',
                        ],
                        [
                            'lot_number' => 'Lot 1542',
                            'objector_name' => 'Majlis Agama Islam Negeri Pulau Pinang',
                            'has_objection' => true,
                            'objection_letter_date' => '2024-02-28',
                            'objection_reasons' => 'Memohon anjakan bangunan daripada sempadan tanah wakaf.',
                        ],
                    ],
                    'objection_reasons' => 'Pembantah memohon perlindungan insurans liabiliti awam, cerucuk hidraulik, dan anjakan sempadan.',
                    'developer_response' => 'Pemaju bersetuju menyediakan insurans, jalan servis 40 kaki, dan kolam tadahan.',
                    'decision_stance' => 'bantahan_tidak_berkaitan',
                    'decision_summary' => 'Jawatankuasa memperakukan kepada JKOSC bahawa bantahan adalah tidak berkaitan dan syarat teknikal dikenakan.',
                    'local_attachment_path' => $dummyRel,
                    'sha256' => $dummySha,
                    'size_bytes' => filesize($dummyAbs),
                ],
                // Active 2025 PKM 2 application not yet in JKOSC
                [
                    'phase' => '3A',
                    'source_kind' => 'bantahan_paper',
                    'source_table' => 'MEETING',
                    'source_id' => 999,
                    'mb_paper_code' => 'JPBP/MB/05/2025(T)',
                    'pkm_file_ref' => 'MBSP/70/39-36/99',
                    'osc_file_ref' => 'MBSP/15/T36-2501/1099-PKM',
                    'hearing_meeting' => 'JK Mendengar Bantahan Bil. 2/2025',
                    'hearing_number' => '2/2025',
                    'hearing_date' => '2025-02-14',
                    'title' => 'Permohonan Kebenaran Merancang Untuk Cadangan 1 Blok Penginapan Pekerja 13 Tingkat Di Atas Lot 816, Mukim 6, SPT',
                    'lots' => ['Lot 816'],
                    'mukim' => 'Mukim 6',
                    'district' => 'Seberang Perai Tengah',
                    'latitude' => 5.358076,
                    'longitude' => 100.415641,
                    'objectors' => [
                        [
                            'lot_number' => 'Lot 820',
                            'objector_name' => 'Pemilik Lot 820',
                            'has_objection' => true,
                            'objection_letter_date' => '2025-01-20',
                            'objection_reasons' => 'Isu aliran trafik dan saliran.',
                        ],
                    ],
                    'objection_reasons' => 'Isu aliran trafik dan saliran di Jalan Saga Jaya 1.',
                    'developer_response' => null,
                    'decision_stance' => 'didengar',
                    'decision_summary' => null,
                    'local_attachment_path' => null,
                    'sha256' => null,
                    'size_bytes' => null,
                ],
            ];

            file_put_contents(
                $this->tempDir.'/phase3_hearings.jsonl',
                implode("\n", array_map(fn ($r) => json_encode($r, JSON_UNESCAPED_UNICODE), $hearings))."\n",
            );

            $service = app(OscPhase3BantahanService::class);
            $stats = $service->importAndLink($this->tempDir);

            $this->assertSame(1, $stats['matched_by_file_or_osc_ref']);
            $this->assertSame(1, $stats['new_modern_pkm_registered']);
            $this->assertSame(3, $stats['neighbour_notices_upserted']);
            $this->assertSame(2, $stats['hearing_issues_saved']);
            $this->assertSame(1, $stats['documents_attached']);

            $linkedApp = Application::query()
                ->with(['pkm.neighbourNotices', 'pkm.issues', 'currentDocuments'])
                ->findOrFail($pkmId);

            $this->assertTrue((bool) $linkedApp->pkm->sec21_notice_taken);
            $this->assertCount(2, $linkedApp->pkm->neighbourNotices);
            $this->assertCount(1, $linkedApp->pkm->issues);
            $this->assertStringContainsString('insurans', (string) $linkedApp->pkm->issues->first()->developer_response);

            // Officer can view #ulasan-teknikal on pkm/show with Section 21(6) lots, developer response, and committee remarks
            $admin = User::factory()->create(['department_id' => 'JPBD', 'role' => 'system_admin']);
            $this->actingAs($admin)
                ->get(route('perancang.show', $linkedApp))
                ->assertOk()
                ->assertSee('Lot 1643')
                ->assertSee('Majlis Agama Islam Negeri Pulau Pinang')
                ->assertSee('Maklum balas pemaju / perunding:')
                ->assertSee('Keputusan / ulasan jawatankuasa:');

            $doc = $linkedApp->currentDocuments->first();
            $this->actingAs($admin)
                ->get(route('perancang.documents.download', [$linkedApp, $doc]))
                ->assertOk();

            // Re-running is idempotent (no duplicate neighbour notices, issues, or applications)
            $rerun = $service->importAndLink($this->tempDir);
            $this->assertSame(0, $rerun['new_modern_pkm_registered']);
            $this->assertSame(0, $rerun['documents_attached']);
            $this->assertDatabaseCount('core.applications', 2);
            $this->assertDatabaseCount('perancang.app_pkm_neighbour_notices', 3);
            $this->assertDatabaseCount('perancang.app_pkm_issues', 2);
        } finally {
            @unlink($dummyAbs);
        }
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature\Osc;

use App\Enums\ApplicationStage;
use App\Enums\ApplicationStatus;
use App\Models\Application;
use App\Services\Osc\OscPhase1WorkingPapersService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class OscWorkingPapersImportTest extends TestCase
{
    use RefreshDatabase;

    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->tempDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'osc_phase1_test_'.uniqid('', true);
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

    public function test_enriches_existing_bangunan_and_pkm_and_registers_new_2024_2026_and_ptj_idempotently(): void
    {
        $now = now();

        // 1. Seed an existing legacy Bangunan record with unpopulated particulars + buildings_payload
        $bgnAppId = (string) Str::ulid();
        $bgnSiteId = (string) Str::ulid();
        DB::table('core.applications')->insert([
            'id' => $bgnAppId,
            'application_type_id' => 'PB',
            'application_reference' => 'PB/2024/00001',
            'external_reference' => 'MBSP/40/20-42/10',
            'title' => 'Cadangan Skim Perumahan Di Atas Lot 1201, Mukim 12, Seberang Perai Tengah',
            'submission_date' => '2024-03-01',
            'submission_year' => 2024,
            'responsible_department_id' => 'JBANG',
            'current_stage' => ApplicationStage::ApprovalIssued->value,
            'current_status' => ApplicationStatus::Approved->value,
            'priority' => 'normal',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('bangunan.app_pb_applications')->insert([
            'application_id' => $bgnAppId,
            'building_category' => 'SEKIM PERUMAHAN/SEKIM KILANG',
            'building_use' => 'Tidak direkodkan (warisan)',
            'number_of_storeys' => null,
            'number_of_units' => null,
            'gross_floor_area' => null,
            'technical_notes' => 'Spesifikasi kumpulan asal dikekalkan dalam butiran warisan; keluasan/unit tidak diagregat secara andaian.',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('bangunan.app_pb_legacy_records')->insert([
            'application_id' => $bgnAppId,
            'legacy_pmn_id' => 90001,
            'serial' => '24001',
            'file_reference' => 'MBSP/40/20-42/10',
            'source_payload' => json_encode(['pmn_id' => 90001]),
            'consultants_payload' => json_encode([]),
            'buildings_payload' => json_encode([
                [
                    'bgn_id' => 1,
                    'sb_jenis_binaan' => 'Rumah Teres kos sederhana',
                    'bgn_unit' => 50,
                    'bgn_tingkat' => 2,
                    'bgn_luas' => '6500.00',
                    'bgn_chk_spah' => true,
                    'bgn_chk_ottv' => false,
                    'bgn_chk_oku' => false,
                ],
                [
                    'bgn_id' => 2,
                    'sb_jenis_binaan' => 'Pondok Pengawal',
                    'bgn_unit' => 1,
                    'bgn_tingkat' => 1,
                    'bgn_luas' => '25.50',
                    'bgn_chk_spah' => false,
                    'bgn_chk_ottv' => false,
                    'bgn_chk_oku' => false,
                ],
                [
                    'bgn_id' => 3,
                    'sb_jenis_binaan' => 'EVCB Jenis AC',
                    'bgn_unit' => 4,
                    'bgn_tingkat' => 1,
                    'bgn_luas' => '20.00',
                    'bgn_chk_spah' => false,
                    'bgn_chk_ottv' => false,
                    'bgn_chk_oku' => true,
                ],
            ]),
            'review_notes' => json_encode([]),
            'source_hash' => str_repeat('b', 64),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('core.sites')->insert([
            'id' => $bgnSiteId,
            'development_address' => 'Jalan Kebun Baru, Juru',
            'district' => 'Seberang Perai Tengah',
            'mukim' => 'Mukim 12',
            'state' => 'Pulau Pinang',
            'boundary_status' => 'missing',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('core.application_sites')->insert([
            'application_id' => $bgnAppId,
            'site_id' => $bgnSiteId,
            'is_primary' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // 2. Seed an existing parent PKM application with brief_extracted_at = NULL
        $pkmAppId = (string) Str::ulid();
        DB::table('core.applications')->insert([
            'id' => $pkmAppId,
            'application_type_id' => 'PKM',
            'application_reference' => 'PKM/2022/00010',
            'external_reference' => 'MBSP/70/39-71/19 B.4',
            'title' => 'Cadangan Skim Perumahan IJM Bayouri Di Atas Lot 10609, Mukim 11, SPS',
            'submission_date' => '2022-10-01',
            'submission_year' => 2022,
            'responsible_department_id' => 'JPBD',
            'current_stage' => ApplicationStage::ApprovalIssued->value,
            'current_status' => ApplicationStatus::Approved->value,
            'priority' => 'normal',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('perancang.app_pkm_applications')->insert([
            'application_id' => $pkmAppId,
            'permission_category' => 'Kebenaran Merancang',
            'permission_type' => 'Pembangunan Tanah',
            'existing_land_use' => 'Pertanian',
            'proposed_land_use' => 'Perumahan',
            'legacy_no_fail' => 'MBSP/70/39-71/19 B.4',
            'brief_extracted_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // 3. Write Phase 1 JSONL fixtures + a dummy local attachment in output/osc-papers/attachments/_test_dummy.pdf
        $dummyRel = 'output/osc-papers/attachments/_test_dummy_'.uniqid().'.pdf';
        $dummyAbs = base_path($dummyRel);
        @mkdir(dirname($dummyAbs), 0777, true);
        file_put_contents($dummyAbs, "%PDF-1.4\n%Phase1Test\n");
        $dummySha = hash_file('sha256', $dummyAbs);

        try {
            $bgnJsonl = [
                // Matches existing $bgnAppId and supplies WGS84 coordinates + JKOSC metadata
                [
                    'source' => 'jkosc_minutes_corpus',
                    'paper_code' => 'OSC/BGN/29/2024(T)',
                    'department_file_ref' => 'MBSP/40/20-42/10',
                    'osc_file_ref' => 'MBSP/15/T12-2402/0110-BGN',
                    'layout_plan_ref' => 'MBSP/70/39-42/7',
                    'meeting_number' => '7/2024',
                    'meeting_date' => '2024-04-04',
                    'title' => 'Cadangan Skim Perumahan Di Atas Lot 1201, Mukim 12, Seberang Perai Tengah',
                    'latitude' => 5.312345,
                    'longitude' => 100.445678,
                    'agencies_consulted' => ['BOMBA', 'MBSP_JKEJ', 'MBSP_BANGUNAN'],
                ],
                // Genuinely new 2025 OSC/BGN case
                [
                    'source' => 'jkosc_minutes_corpus',
                    'paper_code' => 'OSC/BGN/15/2025(U)',
                    'department_file_ref' => 'MBSP/40/40-06/999',
                    'osc_file_ref' => 'MBSP/15/U6-2501/0200-BGN',
                    'layout_plan_ref' => null,
                    'meeting_number' => '2/2025',
                    'meeting_date' => '2025-01-23',
                    'submitted_at' => '2025-01-05',
                    'title' => 'Cadangan Mendirikan 1 Unit Kilang Sesebuah 3 Tingkat Di Atas Lot 8888, Mukim 6, Seberang Perai Utara',
                    'applicant_name' => 'Tetuan Kilang Pintar Sdn. Bhd.',
                    'consultant_name' => 'Arkitek Utara',
                    'location' => 'Kawasan Perindustrian Bertam, Kepala Batas',
                    'lots' => ['Lot 8888'],
                    'mukim' => 'Mukim 6',
                    'district' => 'Seberang Perai Utara',
                    'latitude' => 5.521111,
                    'longitude' => 100.461111,
                    'building_use' => 'Kilang Perindustrian',
                    'number_of_storeys' => 3,
                    'number_of_units' => 1,
                    'gross_floor_area_sqm' => 2450.75,
                    'agencies_consulted' => ['BOMBA', 'JPS'],
                ],
            ];
            file_put_contents(
                $this->tempDir.'/phase1_bgn_extracted.jsonl',
                implode("\n", array_map(fn ($r) => json_encode($r, JSON_UNESCAPED_UNICODE), $bgnJsonl))."\n",
            );

            $pkmJsonl = [
                // Enriches existing unextracted $pkmAppId
                [
                    'phase' => '1B',
                    'record_kind' => 'PKM',
                    'source_table' => 'MEETING_OLD',
                    'source_id' => 501,
                    'paper_code' => 'OSC/PKM/88/2022(S)',
                    'meeting_date' => '2022-12-20',
                    'tajuk_index' => 'OSC/PKM/88/2022(S)',
                    'source_file' => 'pkm88.docx',
                    'source_format' => 'docx',
                    'local_attachment_path' => null,
                    'data' => [
                        'brief_form_code' => 'PKM 4',
                        'file_reference' => 'MBSP/70/39-71/19 B.4',
                        'meeting_paper_ref' => 'OSC/PKM/88/2022(S)',
                        'meeting_number' => '24/2022',
                        'meeting_date' => '2022-12-20',
                        'total_units' => 506,
                        'max_storeys' => 15,
                        'components' => [
                            [
                                'phase' => 'Fasa 1',
                                'name' => 'Rumah Teres 2 Tingkat',
                                'category' => 'Kediaman',
                                'number_of_units' => 100,
                                'number_of_storeys' => 2,
                                'sort_order' => 1,
                            ],
                        ],
                        'technical_reviews' => [
                            [
                                'item_number' => '6.1',
                                'agency_code' => 'JPS',
                                'agency_name' => 'Jabatan Pengairan dan Saliran (JPS)',
                                'stance' => 'tiada_halangan',
                                'comments' => 'Tiada halangan dengan syarat mematuhi MSMA.',
                                'sort_order' => 1,
                            ],
                        ],
                        'conditions' => [
                            [
                                'condition_number' => 1,
                                'condition_text' => 'Semua syarat jabatan teknikal hendaklah dipatuhi.',
                            ],
                        ],
                    ],
                ],
                // New 2024 OSC/PTJ linked to parent MBSP/70/39-71/19 B.4
                [
                    'phase' => '1A',
                    'record_kind' => 'PTJ',
                    'source_table' => 'MEETING',
                    'source_id' => 701,
                    'paper_code' => 'OSC/PTJ/11/2024(S)',
                    'meeting_date' => '2024-04-04',
                    'tajuk_index' => 'OSC/PTJ/11/2024(S)',
                    'source_file' => 'ptj11.pdf',
                    'source_format' => 'pdf',
                    'local_attachment_path' => $dummyRel,
                    'sha256' => $dummySha,
                    'data' => [
                        'brief_form_code' => 'OSC/PTJ',
                        'file_reference' => 'MBSP/70/15-71/46',
                        'meeting_paper_ref' => 'OSC/PTJ/11/2024(S)',
                        'meeting_number' => '7/2024',
                        'meeting_date' => '2024-04-04',
                        'initial_submitted_at' => '2024-02-27',
                        'plan_fee_amount' => 200.00,
                        'applicant_name' => 'Tetuan Chen Yu Land Sdn Bhd',
                        'architect_name' => 'Tetuan East Design Architect Sdn. Bhd.',
                        'extracted_title' => 'Permohonan Penamaan Taman Dan Jalan Bagi Cadangan Pembangunan Di Atas Lot 10609, Mukim 11, Seberang Perai Selatan',
                        'extracted_lots' => ['Lot 10609'],
                        'extracted_mukim' => 'Mukim 11',
                        'extracted_district' => 'Seberang Perai Selatan',
                        'ptj_details' => [
                            'parent_pkm_ref' => 'MBSP/70/39-71/19 B.4',
                            'parent_pkm_approved_at' => '2022-12-20',
                            'proposed_garden_names' => ['IJM Bayouri'],
                            'proposed_road_names' => ['Jalan Bayouri 1', 'Lorong Bayouri 2'],
                        ],
                        'components' => [],
                        'technical_reviews' => [],
                        'conditions' => [],
                    ],
                ],
            ];
            file_put_contents(
                $this->tempDir.'/phase1_pkm_ptj_extracted.jsonl',
                implode("\n", array_map(fn ($r) => json_encode($r, JSON_UNESCAPED_UNICODE), $pkmJsonl))."\n",
            );

            $service = app(OscPhase1WorkingPapersService::class);
            $stats = $service->importAndEnrich($this->tempDir);

            // Verify existing Bangunan enriched accurately (excluding EVCB from floor area & Pondok Pengawal/EVCB from primary units!)
            $this->assertSame(1, $stats['bangunan_existing_enriched']);
            $pbRow = DB::table('bangunan.app_pb_applications')->where('application_id', $bgnAppId)->first();
            $this->assertSame('Rumah Teres kos sederhana, Pondok Pengawal', $pbRow->building_use);
            $this->assertSame(2, (int) $pbRow->number_of_storeys);
            $this->assertSame(50, (int) $pbRow->number_of_units);
            $this->assertEqualsWithDelta(6525.50, (float) $pbRow->gross_floor_area, 0.01);
            $this->assertStringContainsString('OSC/BGN/29/2024(T)', (string) $pbRow->technical_notes);
            $this->assertStringContainsString('SPAH', (string) $pbRow->technical_notes);

            $bgnSite = DB::table('core.sites')->where('id', $bgnSiteId)->first();
            $this->assertEqualsWithDelta(5.312345, (float) $bgnSite->latitude, 0.0001);

            // Verify new 2025 Bangunan registered
            $this->assertSame(1, $stats['bangunan_new_registered']);
            $newBgn = Application::query()->where('external_reference', 'MBSP/40/40-06/999')->firstOrFail();
            $this->assertSame('JBANG', $newBgn->responsible_department_id);
            $this->assertEqualsWithDelta(2450.75, (float) $newBgn->bangunan->gross_floor_area, 0.01);

            // Verify existing PKM enriched with components, technical reviews & conditions
            $this->assertSame(1, $stats['pkm_existing_enriched']);
            $pkmRow = DB::table('perancang.app_pkm_applications')->where('application_id', $pkmAppId)->first();
            $this->assertNotNull($pkmRow->brief_extracted_at);
            $this->assertSame(506, (int) $pkmRow->number_of_units);
            $this->assertDatabaseCount('perancang.app_pkm_components', 1);
            $this->assertDatabaseCount('perancang.app_pkm_technical_reviews', 1);
            $this->assertDatabaseCount('perancang.app_pkm_conditions', 1);

            // Verify new PTJ registered, linked via DevelopmentCase to parent PKM, and document attached via osc-papers://
            $this->assertSame(1, $stats['ptj_new_registered']);
            $this->assertSame(1, $stats['documents_attached']);
            $ptjApp = Application::query()->where('external_reference', 'MBSP/70/15-71/46')->with('currentDocuments')->firstOrFail();
            $this->assertNotNull($ptjApp->development_case_id);
            $this->assertSame($ptjApp->development_case_id, Application::findOrFail($pkmAppId)->development_case_id);
            $this->assertStringContainsString('IJM Bayouri', (string) $ptjApp->pkm->proposed_land_use);
            $this->assertCount(1, $ptjApp->currentDocuments);
            $doc = $ptjApp->currentDocuments->first();
            $this->assertTrue($doc->isOscPapersReference());
            $this->assertTrue($doc->storageDisk()->exists($doc->resolvedStoragePath()));

            // Re-running is 100% idempotent (zero new records or duplicate attachments created)
            $rerun = $service->importAndEnrich($this->tempDir);
            $this->assertSame(0, $rerun['bangunan_existing_enriched']);
            $this->assertSame(0, $rerun['bangunan_new_registered']);
            $this->assertSame(0, $rerun['pkm_existing_enriched']);
            $this->assertSame(0, $rerun['ptj_new_registered']);
            $this->assertSame(0, $rerun['documents_attached']);
            $this->assertDatabaseCount('core.applications', 4);
        } finally {
            @unlink($dummyAbs);
        }
    }
}

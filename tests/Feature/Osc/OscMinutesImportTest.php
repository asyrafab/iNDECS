<?php

declare(strict_types=1);

namespace Tests\Feature\Osc;

use App\Enums\ApplicationStage;
use App\Enums\ApplicationStatus;
use App\Models\Application;
use App\Services\Osc\OscMinutesImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class OscMinutesImportTest extends TestCase
{
    use RefreshDatabase;

    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->tempDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'osc_minutes_test_'.uniqid('', true);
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

    public function test_imports_meetings_decisions_and_formal_pkt_pkp_pl_applications_idempotently(): void
    {
        // Existing PKM application to verify read-only 1:1 crosswalk without mutating PKM state
        $pkm = Application::query()->create([
            'application_type_id' => 'PKM',
            'application_reference' => 'PKM/2026/00001',
            'external_reference' => 'MBSP/70/39-73/56',
            'title' => 'Cadangan Stesen Minyak Asal',
            'submission_date' => '2026-07-01',
            'submission_year' => 2026,
            'responsible_department_id' => 'JPBD',
            'current_stage' => ApplicationStage::Registration->value,
            'current_status' => ApplicationStatus::Submitted->value,
        ]);

        file_put_contents($this->tempDir.'/manifest.jsonl', json_encode([
            'local_path' => 'output/osc-minutes/attachments/files/sample.pdf',
            'sha256' => str_repeat('a', 64),
        ])."\n");

        file_put_contents($this->tempDir.'/meetings_parsed.jsonl', json_encode([
            'canonical_meeting_key' => 'JKOSC-2026-19',
            'meeting_number' => '19/2026',
            'year' => 2026,
            'meeting_date' => '2026-10-07',
            'is_special' => false,
            'venue' => 'Dewan Kenanga',
            'chairperson' => 'Datuk Bandar',
            'source' => 'MEETING',
            'source_record_id' => 14041,
            'source_title' => 'MINIT MESYUARAT JK OSC BIL.19/2026',
            'local_path' => 'output/osc-minutes/attachments/files/sample.pdf',
            'extract_status' => 'ok_pdf',
            'paper_decisions_count' => 1,
            'table_decisions_count' => 4,
        ])."\n");

        $candidates = [
            [
                'application_type_id' => 'PKT',
                'department_id' => 'JKEJ',
                'sub_type' => 'KTUP',
                'canonical_source_key' => 'PKT:50/9-72/139',
                'department_file_ref' => '50/9-72/139',
                'osc_file_ref' => '15/S72-2608/1085-KTUP',
                'paper_code' => null,
                'title' => 'Pelan Kerja Tanah (KTUP) — Mforce Bike Holdings Sdn. Bhd.',
                'related_project_title' => 'Cadangan Kilang Mforce',
                'applicant_name' => 'Mforce Bike Holdings Sdn. Bhd.',
                'consultant_name' => null,
                'district' => 'Seberang Perai Selatan',
                'mukim' => 'Mukim 12',
                'lots' => ['1222-1224'],
                'location' => 'Lot 1222-1224, Mukim 12, Seberang Perai Selatan',
                'first_meeting_date' => '2026-10-07',
                'latest_decision_date' => '2026-10-07',
                'latest_decision_code' => 'LULUS',
                'latest_decision_text' => 'LULUS',
                'latest_conditions_text' => null,
                'latest_meeting_number' => '19/2026',
                'osc_events' => [[
                    'meeting_number' => '19/2026',
                    'decision_date' => '2026-10-07',
                    'decision_code' => 'LULUS',
                    'decision_text' => 'LULUS',
                    'conditions_text' => null,
                ]],
            ],
            [
                'application_type_id' => 'PKP',
                'department_id' => 'JKEJ',
                'sub_type' => 'JP',
                'canonical_source_key' => 'PKP:50/10-72/188',
                'department_file_ref' => '50/10-72/188',
                'osc_file_ref' => '15/S72-2608/1085-JP',
                'paper_code' => null,
                'title' => 'Pelan Jalan dan Parit (JP) — Mforce Bike Holdings Sdn. Bhd.',
                'related_project_title' => null,
                'applicant_name' => 'Mforce Bike Holdings Sdn. Bhd.',
                'consultant_name' => null,
                'district' => 'Seberang Perai Selatan',
                'mukim' => 'Mukim 12',
                'lots' => ['1222-1224'],
                'location' => 'Lot 1222-1224, Mukim 12, Seberang Perai Selatan',
                'first_meeting_date' => '2026-10-07',
                'latest_decision_date' => '2026-10-07',
                'latest_decision_code' => 'BATAL',
                'latest_decision_text' => 'BATAL',
                'latest_conditions_text' => null,
                'latest_meeting_number' => '19/2026',
                'osc_events' => [[
                    'meeting_number' => '19/2026',
                    'decision_date' => '2026-10-07',
                    'decision_code' => 'BATAL',
                    'decision_text' => 'BATAL',
                    'conditions_text' => null,
                ]],
            ],
            [
                'application_type_id' => 'PL',
                'department_id' => 'JLAND',
                'sub_type' => 'PL',
                'canonical_source_key' => 'PL:45/200-3/6/59',
                'department_file_ref' => 'MBSP/45/200-3/6/59',
                'osc_file_ref' => 'MBSP/15/U6-2608/0166-PL',
                'paper_code' => null,
                'title' => 'Pelan Landskap (PL) — Tetuan Gandingan Semangat Sdn. Bhd.',
                'related_project_title' => null,
                'applicant_name' => 'Tetuan Gandingan Semangat Sdn. Bhd.',
                'consultant_name' => 'Tetuan Environmental Design Architects',
                'district' => 'Seberang Perai Utara',
                'mukim' => 'Mukim 6',
                'lots' => ['916', '917'],
                'location' => 'Lot 916, 917, Mukim 6, Seberang Perai Utara',
                'first_meeting_date' => '2026-10-07',
                'latest_decision_date' => '2026-10-07',
                'latest_decision_code' => 'LULUS',
                'latest_decision_text' => 'LULUS',
                'latest_conditions_text' => null,
                'latest_meeting_number' => '19/2026',
                'osc_events' => [[
                    'meeting_number' => '19/2026',
                    'decision_date' => '2026-10-07',
                    'decision_code' => 'LULUS',
                    'decision_text' => 'LULUS',
                    'conditions_text' => null,
                ]],
            ],
            [
                'application_type_id' => 'LJUP',
                'department_id' => 'JKEJ',
                'sub_type' => 'LJUP',
                'canonical_source_key' => 'LJUP:50/23-71/35',
                'department_file_ref' => '50/23-71/35',
                'osc_file_ref' => '15/S71-2609/0658-LJUP',
                'paper_code' => null,
                'title' => 'Pelan Lampu Jalan (LJUP) — Capaian Setia Sdn. Bhd.',
                'applicant_name' => 'Capaian Setia Sdn. Bhd.',
                'district' => 'Seberang Perai Selatan',
                'mukim' => 'Mukim 11',
                'lots' => ['2607'],
                'first_meeting_date' => '2026-10-07',
                'latest_decision_date' => '2026-10-07',
                'latest_decision_code' => 'LULUS_BERSYARAT',
                'latest_meeting_number' => '19/2026',
                'osc_events' => [],
            ],
        ];
        file_put_contents($this->tempDir.'/kejuruteraan_landskap_candidates.jsonl', implode("\n", array_map('json_encode', $candidates))."\n");

        $decisions = [
            [
                'item_kind' => 'paper',
                'canonical_meeting_key' => 'JKOSC-2026-19',
                'department_id' => 'JPBD',
                'application_type_id' => 'PKM',
                'sub_type' => 'PKM',
                'section_no' => '5.1',
                'paper_code' => 'OSC/PKM/183/2026(S)',
                'department_file_ref' => 'MBSP/70/39-73/56',
                'osc_file_ref' => 'MBSP/15/S73-2607/1081',
                'title' => 'Cadangan Stesen Minyak',
                'applicant_name' => 'Boustead Petroleum',
                'district' => 'Seberang Perai Selatan',
                'mukim' => 'Mukim 13',
                'lots' => ['PT 6206'],
                'decision_code' => 'LULUS_BERSYARAT',
                'decision_date' => '2026-10-07',
                'decision_text' => 'Jawatankuasa bersetuju MELULUSKAN dengan syarat.',
            ],
            [
                'item_kind' => 'table_decision',
                'canonical_meeting_key' => 'JKOSC-2026-19',
                'department_id' => 'JKEJ',
                'application_type_id' => 'PKT',
                'sub_type' => 'KTUP',
                'section_no' => '8.1',
                'paper_code' => null,
                'department_file_ref' => '50/9-72/139',
                'osc_file_ref' => '15/S72-2608/1085-KTUP',
                'title' => 'Pelan Kerja Tanah (KTUP) — Mforce Bike Holdings Sdn. Bhd.',
                'applicant_name' => 'Mforce Bike Holdings Sdn. Bhd.',
                'district' => 'Seberang Perai Selatan',
                'mukim' => 'Mukim 12',
                'lots' => ['1222-1224'],
                'decision_code' => 'LULUS',
                'decision_date' => '2026-10-07',
                'decision_text' => 'LULUS',
            ],
            [
                'item_kind' => 'table_decision',
                'canonical_meeting_key' => 'JKOSC-2026-19',
                'department_id' => 'JLAND',
                'application_type_id' => 'PL',
                'sub_type' => 'PL',
                'section_no' => '8.2',
                'paper_code' => null,
                'department_file_ref' => 'MBSP/45/200-3/6/59',
                'osc_file_ref' => 'MBSP/15/U6-2608/0166-PL',
                'title' => 'Pelan Landskap (PL) — Tetuan Gandingan Semangat Sdn. Bhd.',
                'applicant_name' => 'Tetuan Gandingan Semangat Sdn. Bhd.',
                'consultant_name' => 'Tetuan Environmental Design Architects',
                'district' => 'Seberang Perai Utara',
                'mukim' => 'Mukim 6',
                'lots' => ['916', '917'],
                'decision_code' => 'LULUS',
                'decision_date' => '2026-10-07',
                'decision_text' => 'LULUS',
            ],
            [
                'item_kind' => 'table_decision',
                'canonical_meeting_key' => 'JKOSC-2026-19',
                'department_id' => 'JKEJ',
                'application_type_id' => 'LJUP',
                'sub_type' => 'LJUP',
                'section_no' => '8.1',
                'paper_code' => null,
                'department_file_ref' => '50/23-71/35',
                'osc_file_ref' => '15/S71-2609/0658-LJUP',
                'title' => 'Pelan Lampu Jalan (LJUP) — Capaian Setia Sdn. Bhd.',
                'applicant_name' => 'Capaian Setia Sdn. Bhd.',
                'district' => 'Seberang Perai Selatan',
                'mukim' => 'Mukim 11',
                'lots' => ['2607'],
                'decision_code' => 'LULUS_BERSYARAT',
                'decision_date' => '2026-10-07',
                'decision_text' => 'LULUS BERSYARAT',
            ],
        ];
        file_put_contents($this->tempDir.'/decisions.jsonl', implode("\n", array_map('json_encode', $decisions))."\n");

        $service = app(OscMinutesImportService::class);
        $first = $service->import($this->tempDir);

        $this->assertSame(1, $first['meetings_imported']);
        $this->assertSame(1, $first['formal_pkt_created']);
        $this->assertSame(1, $first['formal_pkp_created']);
        $this->assertSame(1, $first['formal_pl_created']);
        $this->assertSame(1, $first['ljup_archived_decisions_only']);
        $this->assertSame(1, $first['decisions_crosswalked_pkm']);
        $this->assertSame(0, Application::query()->where('application_type_id', 'LJUP')->count());

        $pkt = Application::query()->where('application_type_id', 'PKT')->firstOrFail();
        $this->assertSame('2026-08-01', $pkt->submission_date->toDateString());
        $this->assertSame(ApplicationStatus::Approved, $pkt->current_status);
        $this->assertDatabaseHas('kejuruteraan.app_pkt_applications', ['application_id' => $pkt->id]);
        $this->assertSame(1, $pkt->lots()->count());

        $pl = Application::query()->where('application_type_id', 'PL')->firstOrFail();
        $this->assertSame(2, $pl->applicationParties()->count());
        $this->assertDatabaseHas('landskap.app_pl_applications', ['application_id' => $pl->id]);

        // Existing PKM stage/status remains untouched while linked in osc_minute_decisions
        $this->assertSame(ApplicationStatus::Submitted, $pkm->fresh()->current_status);
        $this->assertDatabaseHas('core.osc_minute_decisions', [
            'paper_code' => 'OSC/PKM/183/2026(S)',
            'application_id' => $pkm->id,
            'match_method' => 'exact_unique_reference',
        ]);

        // Second run is completely idempotent
        $second = $service->import($this->tempDir);
        $this->assertSame(0, $second['formal_pkt_created']);
        $this->assertSame(0, $second['formal_pkp_created']);
        $this->assertSame(0, $second['formal_pl_created']);
        $this->assertSame(3, $second['formal_existing_skipped']);
        $this->assertSame(4, DB::table('core.osc_minute_decisions')->count());
    }
}

<?php

namespace Tests\Feature\Perancang;

use App\Models\Application;
use App\Models\PkmApplication;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\Support\PkmPayload;
use Tests\TestCase;

/** Workshop PRC-005: Perancang dashboard by Kategori KM, OSC meetings and applications in process. */
class PerancangDashboardTest extends TestCase
{
    use PkmPayload;
    use RefreshDatabase;

    private const COMMITTEE = 'MESYUARAT JAWATANKUASA PUSAT SETEMPAT (OSC) MBSP';

    private User $planner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed();
        Notification::fake();
        $this->planner = User::query()->where('email', 'pegawai@indecs.test')->firstOrFail();
    }

    private function pkm(string $title, string $category, string $status, ?array $meeting = null, string $stage = 'planning_assessment'): Application
    {
        $this->actingAs($this->planner)->post(route('perancang.store'), $this->pkmPayload([], ['application_title' => $title]))->assertSessionHasNoErrors();
        $application = Application::query()->where('title', $title)->sole();
        $application->forceFill(['current_status' => $status, 'current_stage' => $stage])->save();
        PkmApplication::query()->whereKey($application->id)->update(['permission_category' => $category] + ($meeting === null ? [] : [
            'committee_name' => self::COMMITTEE, 'meeting_number' => $meeting[0], 'meeting_date' => $meeting[1],
        ]));

        return $application->fresh();
    }

    private function scenario(): array
    {
        return [
            $this->pkm('Kediaman Taman Alpha', 'Pembangunan Baharu', 'in_review'),
            $this->pkm('Pindaan Pelan Beta', 'Pindaan', 'approved', ['22/2026', '2026-11-26'], 'approval_issued'),
            $this->pkm('Kedai Pejabat Gamma', 'Pembangunan Baharu', 'rejected', ['22/2026', '2026-11-26'], 'decision'),
        ];
    }

    public function test_dashboard_splits_pkm_by_kategori_km(): void
    {
        $this->scenario();

        $response = $this->actingAs($this->planner)->get(route('perancang.dashboard'))->assertOk()
            ->assertSee('Mengikut Kategori KM')->assertSee('Pembangunan Baharu')->assertSee('Pindaan');
        $rows = $response->viewData('perancang')['categories']->keyBy('category');
        $this->assertSame(['in_process' => 1, 'approved' => 0, 'rejected' => 1, 'other' => 0, 'total' => 2],
            array_intersect_key($rows['Pembangunan Baharu'], array_flip(['in_process', 'approved', 'rejected', 'other', 'total'])));
        $this->assertSame(1, $rows['Pindaan']['approved']);
        $response->assertSee(route('perancang.index', ['category' => 'Pembangunan Baharu']), false);
    }

    public function test_meetings_list_papers_and_status_breakdown(): void
    {
        [, $beta, $gamma] = $this->scenario();

        $this->actingAs($this->planner)->get(route('perancang.dashboard'))->assertSee('22/2026')->assertSee(route('perancang.meetings.index'), false);
        $list = $this->actingAs($this->planner)->get(route('perancang.meetings.index'))->assertOk()->assertSee('22/2026')->assertSee('26/11/2026');
        $meeting = $list->viewData('history')->first();
        $this->assertSame([2, 1, 1], [(int) $meeting->papers, (int) $meeting->approved, (int) $meeting->rejected]);

        $this->actingAs($this->planner)->get(route('perancang.meetings.show', $meeting->key))->assertOk()
            ->assertSee('Pindaan Pelan Beta')->assertSee('Kedai Pejabat Gamma')->assertDontSee('Kediaman Taman Alpha')
            ->assertSee(route('perancang.show', $beta), false)->assertSee('Diluluskan')->assertSee('Ditolak');

        $this->actingAs($this->planner)->get(route('perancang.meetings.index', ['year' => 2025]))->assertOk()->assertDontSee('22/2026');
        $this->actingAs($this->planner)->get(route('perancang.meetings.show', 'h-'.str_repeat('0', 32)))->assertNotFound();
    }

    public function test_an_iNDECS_meeting_shows_papers_of_every_department_linking_only_what_the_user_can_open(): void
    {
        $alpha = $this->scenario()[0];
        $builder = User::factory()->create(['department_id' => 'JBANG', 'role' => 'building_officer']);
        $this->actingAs($builder)->post(route('bangunan.store'), [
            'application_type_id' => 'PB', 'application_title' => 'Bangunan Pejabat Delta', 'submission_date' => '2026-10-01',
            'external_reference' => 'OSC/2026/001', 'priority' => 'normal',
            'applicant' => ['party_type' => 'organisation', 'name' => 'Pemohon Ujian', 'registration_number' => 'TEST-001'],
            'consultant' => ['party_type' => 'individual', 'name' => 'Perunding Ujian'],
            'site' => ['development_address' => 'Jalan Ujian', 'district' => 'Seberang Perai Tengah', 'mukim' => 'Mukim 11'],
            'lots' => [['lot_number' => '101']],
            'bangunan' => ['building_category' => 'Komersial', 'building_use' => 'Pejabat', 'number_of_storeys' => 2, 'gross_floor_area' => 100.5],
        ])->assertSessionHasNoErrors();
        $delta = Application::query()->where('title', 'Bangunan Pejabat Delta')->sole();
        $meetingId = (string) Str::ulid();
        DB::table('core.osc_meetings')->insert(['id' => $meetingId, 'meeting_type' => 'jawatankuasa_osc', 'number' => 'Bil. 23/2026',
            'scheduled_at' => '2026-12-03 01:30:00+00', 'venue' => 'Bilik Gerakan', 'proposal_cutoff_at' => '2026-11-26 01:30:00+00',
            'paper_cutoff_at' => '2026-11-28 01:30:00+00', 'status' => 'agenda_published', 'agenda_version' => 1, 'created_by' => $builder->id,
            'created_at' => now(), 'updated_at' => now()]);
        foreach ([[$delta, 'JBANG'], [$alpha, 'JPBD']] as $i => [$application, $department]) {
            DB::table('core.osc_agenda_items')->insert(['id' => (string) Str::ulid(), 'meeting_id' => $meetingId, 'application_id' => $application->id,
                'department_id' => $department, 'application_type_id' => $application->application_type_id, 'title' => $application->title,
                'purpose' => 'permohonan', 'presenter_id' => $builder->id, 'proposed_by' => $builder->id, 'status' => 'accepted', 'position' => $i + 1,
                'created_at' => now(), 'updated_at' => now()]);
        }

        $this->actingAs($this->planner)->get(route('perancang.meetings.index'))->assertSee('Bil. 23/2026');
        $this->actingAs($this->planner)->get(route('perancang.meetings.show', 'm-'.$meetingId))->assertOk()
            ->assertSee('Bangunan Pejabat Delta')->assertSee('Jabatan Bangunan')->assertDontSee(route('bangunan.show', $delta), false)
            ->assertSee('Kediaman Taman Alpha')->assertSee(route('perancang.show', $alpha), false);

        // Only papers accepted onto the agenda count; proposed or returned ones are not shown.
        DB::table('core.osc_agenda_items')->insert(['id' => (string) Str::ulid(), 'meeting_id' => $meetingId, 'application_id' => null, 'standalone_type' => 'Kertas makluman',
            'department_id' => 'JLAND', 'title' => 'Kertas Sulit Dicadang', 'purpose' => 'permohonan', 'presenter_id' => $builder->id,
            'proposed_by' => $builder->id, 'status' => 'proposed', 'position' => 3, 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($this->planner)->get(route('perancang.meetings.show', 'm-'.$meetingId))->assertDontSee('Kertas Sulit Dicadang');
        $native = $this->actingAs($this->planner)->get(route('perancang.meetings.index'))->viewData('native')->firstWhere('key', 'm-'.$meetingId);
        $this->assertSame(2, $native->papers);

        // A draft meeting is never shown outside the OSC module.
        $draftId = (string) Str::ulid();
        DB::table('core.osc_meetings')->insert(['id' => $draftId, 'meeting_type' => 'jawatankuasa_osc', 'number' => 'Bil. DRAF/2026',
            'scheduled_at' => '2026-11-20 01:30:00+00', 'venue' => 'Bilik Gerakan', 'proposal_cutoff_at' => '2026-11-13 01:30:00+00',
            'paper_cutoff_at' => '2026-11-15 01:30:00+00', 'status' => 'draft', 'agenda_version' => 0, 'created_by' => $builder->id,
            'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($this->planner)->get(route('perancang.meetings.index'))->assertDontSee('Bil. DRAF/2026');
        $this->actingAs($this->planner)->get(route('perancang.dashboard'))->assertDontSee('Bil. DRAF/2026');
        $this->actingAs($this->planner)->get(route('perancang.meetings.show', 'm-'.$draftId))->assertNotFound();

        // iNDECS meetings sit in their own table on page 1 only.
        $this->actingAs($this->planner)->get(route('perancang.meetings.index', ['page' => 2]))->assertDontSee('Bil. 23/2026');
    }

    public function test_meetings_without_a_number_or_committee_keep_their_own_papers(): void
    {
        $this->pkm('Tanpa Bil A', 'Pembangunan Baharu', 'approved', ['22/2026', '2026-11-26'], 'approval_issued');
        $b = $this->pkm('Tanpa Bil B', 'Pembangunan Baharu', 'approved', null, 'approval_issued');
        PkmApplication::query()->whereKey($b->id)->update(['committee_name' => self::COMMITTEE, 'meeting_number' => null, 'meeting_date' => '2026-11-26']);
        $c = $this->pkm('Tanpa Bil C', 'Pembangunan Baharu', 'approved', null, 'approval_issued');
        PkmApplication::query()->whereKey($c->id)->update(['committee_name' => self::COMMITTEE, 'meeting_number' => '', 'meeting_date' => '2026-11-26']);

        $history = $this->actingAs($this->planner)->get(route('perancang.meetings.index'))->viewData('history');
        $this->assertSame(2, $history->total(), 'NULL and blank meeting numbers are one meeting');
        $this->assertSame($history->pluck('key')->unique()->count(), $history->count());
    }

    public function test_in_process_lists_undecided_pkm_with_filters(): void
    {
        [$alpha] = $this->scenario();
        $late = $this->pkm('Gudang Epsilon', 'Pembangunan Baharu', 'in_review', null, 'document_verification');
        $late->forceFill(['due_date' => '2026-01-05', 'activated_at' => '2025-12-01 01:00:00+00'])->save();

        $page = $this->actingAs($this->planner)->get(route('perancang.in-process'))->assertOk()
            ->assertSee('Kediaman Taman Alpha')->assertSee('Gudang Epsilon')->assertDontSee('Pindaan Pelan Beta')->assertDontSee('Kedai Pejabat Gamma');
        $this->assertSame(2, $page->viewData('applications')->total());
        $this->actingAs($this->planner)->get(route('perancang.in-process', ['stage' => 'document_verification']))
            ->assertSee('Gudang Epsilon')->assertDontSee('Kediaman Taman Alpha');
        $this->actingAs($this->planner)->get(route('perancang.in-process', ['overdue' => 1]))
            ->assertSee('Gudang Epsilon')->assertSee('Lewat')->assertDontSee('Kediaman Taman Alpha');
        $this->actingAs($this->planner)->get(route('perancang.in-process', ['category' => 'Pindaan']))->assertDontSee('Gudang Epsilon');

        $dashboard = $this->actingAs($this->planner)->get(route('perancang.dashboard'))->assertSee('Dalam proses mengikut peringkat');
        $this->assertSame(1, $dashboard->viewData('perancang')['stages']->firstWhere('stage', 'document_verification')['count']);
        $dashboard->assertSee(route('perancang.in-process', ['stage' => 'document_verification']), false);
    }

    public function test_in_process_respects_the_district_scope_and_access(): void
    {
        $this->scenario();
        $utara = User::factory()->create(['role' => 'planning_officer', 'department_id' => 'JPBD', 'district' => 'Seberang Perai Utara']);
        $landskap = User::factory()->create(['role' => 'landscape_officer', 'department_id' => 'JLAND']);

        $this->actingAs($utara)->get(route('perancang.in-process'))->assertOk()->assertDontSee('Kediaman Taman Alpha');
        $this->actingAs($landskap)->get(route('perancang.in-process'))->assertForbidden();
        $this->actingAs($landskap)->get(route('perancang.meetings.index'))->assertForbidden();
    }
}

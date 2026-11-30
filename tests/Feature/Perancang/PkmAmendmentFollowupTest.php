<?php

namespace Tests\Feature\Perancang;

use App\Models\Application;
use App\Models\AuditLog;
use App\Models\Osc\AgendaItem;
use App\Models\Osc\Meeting;
use App\Models\User;
use App\Services\Osc\MeetingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\Support\PkmPayload;
use Tests\TestCase;

/** Workshop PRC-008: "Lulus dengan pindaan" goes back to the next OSC meetings; after the final one, a rejection is recommended. */
class PkmAmendmentFollowupTest extends TestCase
{
    use PkmPayload;
    use RefreshDatabase;

    private User $planner;

    private User $secretary;

    private User $chair;

    private Application $application;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed();
        Notification::fake();
        Carbon::setTestNow('2026-12-01 09:00:00');
        $this->planner = User::query()->where('email', 'pegawai@indecs.test')->firstOrFail();
        $this->secretary = User::factory()->create(['role' => 'osc_secretary', 'department_id' => 'JPBD']);
        $this->chair = User::factory()->create(['role' => 'senior_planning_officer', 'department_id' => 'JPBD']);
        $this->actingAs($this->planner)->post(route('perancang.store'), $this->pkmPayload())->assertSessionHasNoErrors();
        $this->application = Application::query()->latest('created_at')->firstOrFail();
        $this->application->forceFill(['base_file_reference' => 'MBSP/70/39/1', 'current_status' => 'in_review', 'current_stage' => 'committee_meeting',
            'assigned_to' => $this->planner->id])->save();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function meeting(string $number, string $date): Meeting
    {
        $at = Carbon::parse($date.' 09:30:00', 'Asia/Kuala_Lumpur');

        return app(MeetingService::class)->create(['number' => $number, 'scheduled_at' => $at, 'venue' => 'Bilik OSC',
            'proposal_cutoff_at' => $at->copy()->subDays(5), 'paper_cutoff_at' => $at->copy()->subDays(3),
            'chair_id' => $this->chair->id, 'secretary_id' => $this->secretary->id], $this->secretary);
    }

    private function record(array $overrides = [])
    {
        return $this->actingAs($this->planner)->post(route('perancang.amendment.store', $this->application), [
            'decided_on' => '2026-11-26', 'meeting_number' => '22/2026', 'amendments' => 'Pinda susun atur tempat letak kereta mengikut ulasan JKR.', ...$overrides,
        ]);
    }

    private function followup(): object
    {
        return DB::table('perancang.pkm_amendment_followups')->where('application_id', $this->application->id)->latest('created_at')->first();
    }

    private function items(): \Illuminate\Support\Collection
    {
        return AgendaItem::query()->where('application_id', $this->application->id)->with('meeting')->orderBy('created_at')->get();
    }

    private function advance(): void
    {
        // OSC endorses and accepts proposed papers as usual (returned ones stay returned).
        DB::table('core.osc_agenda_items')->where('application_id', $this->application->id)->where('status', 'proposed')->update(['status' => 'accepted']);
        $this->artisan('pkm:amendment-followups')->assertSuccessful();
    }

    public function test_recording_the_decision_puts_the_pkm_on_the_next_open_meeting(): void
    {
        $this->meeting('Bil. 23/2026', '2026-12-17');
        $this->meeting('Bil. 24/2026', '2027-01-07');

        $this->record(['amendments' => ''])->assertSessionHasErrors('amendments', null, 'pindaan');
        $this->record()->assertSessionHasNoErrors();

        $this->assertSame(['returned_for_amendment', 'committee_meeting'], [$this->application->fresh()->current_status->value, $this->application->fresh()->current_stage->value]);
        $followup = $this->followup();
        $this->assertSame(['dalam_agenda', 1], [$followup->state, (int) $followup->current_round]);
        $item = $this->items()->sole();
        $this->assertSame(['Bil. 23/2026', 'pindaan', 'proposed', $this->planner->id], [$item->meeting->number, $item->purpose->value, $item->status->value, $item->presenter_id]);
        $this->assertTrue(AuditLog::query()->where('event', 'pkm_amendment_recorded')->exists());
        $this->actingAs($this->planner)->get(route('perancang.show', $this->application))->assertOk()
            ->assertSee('Lulus dengan pindaan')->assertSee('Pinda susun atur tempat letak kereta')->assertSee('Bil. 23/2026')->assertSee('Pusingan 1 daripada 2');
        $this->record()->assertSessionHasErrors('amendments', null, 'pindaan');
    }

    public function test_it_waits_for_a_meeting_and_proposes_once_one_is_scheduled(): void
    {
        $this->record()->assertSessionHasNoErrors();
        $this->assertSame('menunggu_mesyuarat', $this->followup()->state);
        $this->actingAs($this->planner)->get(route('perancang.dashboard'))->assertSee('Lulus dengan pindaan')->assertSee('MBSP/70/39/1');

        $this->meeting('Bil. 23/2026', '2026-12-17');
        $this->advance();

        $this->assertSame('dalam_agenda', $this->followup()->state);
        $this->assertCount(1, $this->items());
    }

    public function test_not_complied_after_the_first_meeting_goes_to_a_final_second_meeting_then_rejection_is_recommended(): void
    {
        $this->meeting('Bil. 23/2026', '2026-12-17');
        $this->meeting('Bil. 24/2026', '2027-01-07');
        $this->record();

        Carbon::setTestNow('2026-12-18 09:00:00');
        $this->advance();
        $this->assertSame([2, 'dalam_agenda'], [(int) $this->followup()->current_round, $this->followup()->state]);
        $this->assertSame(['Bil. 23/2026', 'Bil. 24/2026'], $this->items()->map(fn ($item) => $item->meeting->number)->all());
        $this->advance();
        $this->assertCount(2, $this->items(), 'running again does not propose twice');
        $this->actingAs($this->planner)->get(route('perancang.show', $this->application))->assertSee('Mesyuarat akhir');

        Carbon::setTestNow('2027-01-05 09:00:00');
        $this->advance();
        $this->assertSame('disyorkan_tolak', $this->followup()->state);
        $this->assertStringStartsWith('Syor: Tolak — pindaan tidak dipatuhi', $this->items()->last()->title);
        $this->assertSame('returned_for_amendment', $this->application->fresh()->current_status->value, 'iNDECS never rejects by itself');
        $this->actingAs($this->planner)->get(route('perancang.dashboard'))->assertSee('Disyorkan tolak');
    }

    public function test_compliance_closes_the_follow_up_and_approves_the_application(): void
    {
        $this->meeting('Bil. 23/2026', '2026-12-17');
        $this->meeting('Bil. 24/2026', '2027-01-07');
        $this->record();

        $this->actingAs($this->planner)->post(route('perancang.amendment.comply', $this->application), ['complied_on' => '2026-11-30', 'plan_reference' => ''])
            ->assertSessionHasErrors('plan_reference', null, 'pindaan');
        $this->actingAs($this->planner)->post(route('perancang.amendment.comply', $this->application), ['complied_on' => '2026-11-30', 'plan_reference' => 'PSA/2026/88 (pindaan 1)'])
            ->assertSessionHasNoErrors();

        $this->assertSame('dipatuhi', $this->followup()->state);
        $this->assertSame(['approved', 'approval_issued'], [$this->application->fresh()->current_status->value, $this->application->fresh()->current_stage->value]);
        Carbon::setTestNow('2026-12-18 09:00:00');
        $this->advance();
        $this->assertCount(1, $this->items());
    }

    public function test_committee_decision_after_a_recommended_rejection(): void
    {
        $this->meeting('Bil. 23/2026', '2026-12-17');
        $this->meeting('Bil. 24/2026', '2027-01-07');
        $this->meeting('Bil. 25/2026', '2027-01-28');
        $this->record();
        Carbon::setTestNow('2026-12-18 09:00:00');
        $this->advance();
        Carbon::setTestNow('2027-01-05 09:00:00');
        $this->advance();

        Carbon::setTestNow('2027-01-08 09:00:00');
        $this->actingAs($this->planner)->post(route('perancang.amendment.decide', $this->application), ['decision' => 'tambah_masa', 'decided_on' => '2027-01-07'])->assertSessionHasNoErrors();
        $this->assertSame([3, 3, 'dalam_agenda'], [(int) $this->followup()->current_round, (int) $this->followup()->max_rounds, $this->followup()->state]);
        $this->assertSame('Bil. 25/2026', $this->items()->last()->meeting->number);

        Carbon::setTestNow('2027-01-26 09:00:00');
        $this->advance();
        $this->assertSame('disyorkan_tolak', $this->followup()->state);
        Carbon::setTestNow('2027-01-29 09:00:00');
        $this->actingAs($this->planner)->post(route('perancang.amendment.decide', $this->application), ['decision' => 'tolak', 'decided_on' => '2027-01-28'])->assertSessionHasNoErrors();

        $this->assertSame('ditolak', $this->followup()->state);
        $this->assertSame('rejected', $this->application->fresh()->current_status->value);
        $this->assertTrue(AuditLog::query()->where('event', 'pkm_amendment_committee_decided')->exists());
    }

    public function test_a_proposal_that_cannot_be_made_is_flagged_for_manual_action(): void
    {
        $this->meeting('Bil. 23/2026', '2026-12-17');
        DB::table('core.role_permissions')->where('role_id', 'planning_officer')->where('permission_name', 'osc.agenda.propose')->delete();

        $this->record()->assertSessionHasNoErrors();

        $this->assertSame('perlu_manual', $this->followup()->state);
        $this->actingAs($this->planner)->get(route('perancang.show', $this->application))->assertSee('Perlu dicadangkan secara manual');
    }

    public function test_a_returned_paper_is_proposed_again_instead_of_counting_as_a_round(): void
    {
        $this->meeting('Bil. 23/2026', '2026-12-17');
        $this->meeting('Bil. 24/2026', '2027-01-07');
        $this->record();
        $first = $this->items()->sole();
        DB::table('core.osc_agenda_items')->where('id', $first->id)->update(['status' => 'returned', 'return_reason' => 'Kertas tidak lengkap']);

        Carbon::setTestNow('2026-12-18 09:00:00');
        $this->advance();

        $this->assertSame(1, (int) $this->followup()->current_round, 'a returned paper is not a round held');
        $this->assertSame('Bil. 24/2026', $this->items()->last()->meeting->number);
    }

    public function test_a_paper_tabled_by_hand_is_linked_not_duplicated(): void
    {
        $meeting = $this->meeting('Bil. 23/2026', '2026-12-17');
        app(\App\Services\Osc\AgendaService::class)->proposeLinked($meeting, $this->application, \App\Enums\Osc\TablingPurpose::Pindaan, $this->planner, $this->planner);

        $this->record()->assertSessionHasNoErrors();

        $this->assertCount(1, $this->items());
        $this->assertSame('dalam_agenda', $this->followup()->state);
    }

    public function test_proposals_fall_back_to_the_pic_when_the_recording_officer_has_left(): void
    {
        $this->meeting('Bil. 23/2026', '2026-12-17');
        $this->meeting('Bil. 24/2026', '2027-01-07');
        $this->actingAs($this->chair)->post(route('perancang.amendment.store', $this->application), [
            'decided_on' => '2026-11-26', 'meeting_number' => '22/2026', 'amendments' => 'Pinda pelan.',
        ])->assertSessionHasNoErrors();
        $this->chair->forceFill(['is_active' => false])->save();

        Carbon::setTestNow('2026-12-18 09:00:00');
        $this->advance();

        $this->assertSame([2, 'dalam_agenda'], [(int) $this->followup()->current_round, $this->followup()->state]);
        $this->assertSame($this->planner->id, $this->items()->last()->proposed_by);
    }

    public function test_viewing_the_pkm_page_never_proposes(): void
    {
        $this->record();
        $this->meeting('Bil. 23/2026', '2026-12-17');

        $this->actingAs($this->planner)->get(route('perancang.show', $this->application))->assertOk();

        $this->assertCount(0, $this->items());
    }

    public function test_status_changes_write_stage_history_and_only_open_pkms_can_be_recorded(): void
    {
        $this->meeting('Bil. 23/2026', '2026-12-17');
        $this->record();
        $this->actingAs($this->planner)->post(route('perancang.amendment.comply', $this->application), ['complied_on' => '2026-11-30', 'plan_reference' => 'PSA/1']);

        $actions = DB::table('stage_histories')->where('application_id', $this->application->id)->pluck('action')->all();
        $this->assertContains('pkm_amendment_recorded', $actions);
        $this->assertContains('pkm_amendment_complied', $actions);
        $this->assertStringStartsWith('Makluman: pindaan dipatuhi', $this->items()->sole()->title);

        $this->application->forceFill(['current_status' => 'rejected'])->save();
        $this->record()->assertSessionHasErrors('amendments', null, 'pindaan');
    }

    public function test_only_officers_with_the_permission_record_and_decide(): void
    {
        $intake = User::factory()->create(['role' => 'intake_officer', 'department_id' => 'JPBD']);

        $this->actingAs($intake)->post(route('perancang.amendment.store', $this->application), ['decided_on' => '2026-11-26', 'meeting_number' => '22/2026', 'amendments' => 'X'])
            ->assertForbidden();
        $this->record();
        $this->actingAs($intake)->post(route('perancang.amendment.comply', $this->application), ['complied_on' => '2026-11-30', 'plan_reference' => 'X'])->assertForbidden();
        $this->actingAs($this->planner)->post(route('perancang.amendment.decide', $this->application), ['decision' => 'tolak', 'decided_on' => '2026-11-30'])
            ->assertSessionHasErrors('decision', null, 'pindaan');
    }
}

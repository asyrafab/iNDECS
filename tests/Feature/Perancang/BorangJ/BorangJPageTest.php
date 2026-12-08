<?php

declare(strict_types=1);

namespace Tests\Feature\Perancang\BorangJ;

use App\Models\Application;
use App\Models\User;
use App\Services\Perancang\BorangJ\FollowupService;
use App\Services\Perancang\PkmAmendmentFollowupService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\Support\PkmPayload;
use Tests\TestCase;

/** Borang J on the PKM page (section, actions) and the Perancang dashboard panel. */
final class BorangJPageTest extends TestCase
{
    use PkmPayload;
    use RefreshDatabase;

    private User $planner;

    private Application $application;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        Notification::fake();
        Carbon::setTestNow(Carbon::parse('2026-12-09 10:00:00+08:00'));
        $this->planner = User::query()->where('email', 'pegawai@indecs.test')->firstOrFail();
        $this->application = $this->pkm('Kediaman Taman Alpha', 'MBSP/70/39/1');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function pkm(string $title, string $fileReference): Application
    {
        $this->actingAs($this->planner)->post(route('perancang.store'), $this->pkmPayload([], ['application_title' => $title]))->assertSessionHasNoErrors();
        $application = Application::query()->where('title', $title)->sole();
        $application->forceFill(['base_file_reference' => $fileReference, 'current_status' => 'in_review', 'current_stage' => 'committee_meeting',
            'assigned_to' => $this->planner->id])->save();

        return $application->fresh();
    }

    private function start(Application $application, string $meetingOn, string $text = 'Kemukakan pelan saliran kepada JPS.'): string
    {
        return app(FollowupService::class)->startManual($this->planner, $application, ['source_meeting_on' => $meetingOn,
            'source_meeting_number' => '22/2026', 'decision_text' => $text]);
    }

    private function items(string $followupId)
    {
        return DB::table('perancang.pkm_condition_items')->where('followup_id', $followupId)->orderBy('position')->get();
    }

    public function test_section_shows_items_deadline_and_state(): void
    {
        $this->actingAs($this->planner)->get(route('perancang.show', $this->application))->assertOk()
            ->assertSee('id="borang-j"', false)->assertSee('action="'.route('perancang.borang-j.start', $this->application).'"', false);

        $followupId = $this->start($this->application, '2026-11-26');
        $item = $this->items($followupId)->sole();

        $this->actingAs($this->planner)->get(route('perancang.show', $this->application))->assertOk()
            ->assertSee('id="borang-j"', false)
            ->assertSee('Menunggu maklum balas')
            ->assertSee('21/03/2027')
            ->assertSee('102 hari lagi')
            ->assertSee('Kemukakan pelan saliran kepada JPS.')
            ->assertSee('JPS')
            ->assertSee('22/2026')
            ->assertSee(route('perancang.borang-j.mark', [$this->application, $item->id]), false)
            ->assertSee(route('perancang.borang-j.items', $this->application), false)
            ->assertSee(route('perancang.borang-j.assess', $this->application), false)
            ->assertSee(route('perancang.borang-j.decide', $this->application), false)
            ->assertSee(route('perancang.borang-j.withdraw', $this->application), false)
            ->assertDontSee('action="'.route('perancang.borang-j.start', $this->application).'"', false)
            ->assertDontSee('id="lulus-pindaan"', false);
    }

    public function test_officer_actions_update_the_followup_and_return_to_the_section(): void
    {
        $followupId = $this->start($this->application, '2026-11-26');
        $item = $this->items($followupId)->sole();
        $back = route('perancang.show', $this->application);

        $this->actingAs($this->planner)->from($back)->post(route('perancang.borang-j.items', $this->application), ['items' => [
            ['label' => '(a)', 'text' => 'Kemukakan pelan saliran kepada JPS.', 'parties' => ['agency|JPS']],
            ['label' => '(b)', 'text' => 'Jelaskan bayaran sumbangan.', 'parties' => ['pemaju|PEMAJU', 'department|JKEJ']],
            ['label' => '', 'text' => '   ', 'parties' => []],
        ]])->assertRedirect($back.'#borang-j')->assertSessionHasNoErrors();
        $items = $this->items($followupId);
        $this->assertSame(['(a)', '(b)'], $items->pluck('label')->all());
        $this->assertSame(['JKEJ', 'PEMAJU'], DB::table('perancang.pkm_condition_item_parties')->where('item_id', $items[1]->id)->orderBy('party_code')->pluck('party_code')->all());

        foreach ($items as $row) {
            $this->actingAs($this->planner)->from($back)->post(route('perancang.borang-j.mark', [$this->application, $row->id]), ['status' => 'dipatuhi'])
                ->assertRedirect($back.'#borang-j');
        }
        $this->assertSame('sedia_diperaku', DB::table('perancang.pkm_condition_followups')->where('id', $followupId)->value('state'));

        $this->actingAs($this->planner)->from($back)->post(route('perancang.borang-j.assess', $this->application),
            ['perancang_note' => 'Semua syarat dipatuhi.', 'recommendation' => 'lulus', 'issue_type' => 'I05'])->assertRedirect($back.'#borang-j');
        $this->assertSame(['lulus', 'I05'], [DB::table('perancang.pkm_condition_followups')->where('id', $followupId)->value('recommendation'),
            DB::table('perancang.pkm_condition_followups')->where('id', $followupId)->value('issue_type')]);

        $this->actingAs($this->planner)->from($back)->post(route('perancang.borang-j.decide', $this->application),
            ['decision' => 'tangguh', 'decided_on' => '2026-12-09', 'meeting_number' => '23/2026'])->assertRedirect($back.'#borang-j');
        $this->actingAs($this->planner)->get($back)->assertSee('Tangguh')->assertSee('23/2026')->assertSee('Sedia diperaku');

        $this->actingAs($this->planner)->from($back)->post(route('perancang.borang-j.withdraw', $this->application),
            ['letter_on' => '2026-12-08', 'letter_reference' => 'PSB/2026/77'])->assertRedirect($back.'#borang-j');
        $this->assertSame('withdrawn', $this->application->fresh()->current_status->value);
        $this->actingAs($this->planner)->get($back)->assertSee('Selesai')->assertDontSee(route('perancang.borang-j.decide', $this->application), false);
    }

    public function test_start_form_creates_followup_and_reports_errors(): void
    {
        $back = route('perancang.show', $this->application);

        $this->actingAs($this->planner)->from($back)->post(route('perancang.borang-j.start', $this->application), ['source_meeting_on' => '2026-11-26'])
            ->assertSessionHasErrors('decision_text', null, 'borangj');
        $this->actingAs($this->planner)->from($back)->post(route('perancang.borang-j.start', $this->application), ['source_meeting_on' => '2026-11-26',
            'source_meeting_number' => '22/2026', 'agenda_number' => '4', 'decision_text' => 'Patuhi syarat JKR.'])->assertRedirect($back.'#borang-j');

        $this->assertSame('4', DB::table('perancang.pkm_condition_followups')->where('application_id', $this->application->id)->value('agenda_number'));
    }

    public function test_officer_without_permission_gets_403_on_actions(): void
    {
        $followupId = $this->start($this->application, '2026-11-26');
        $itemId = $this->items($followupId)->sole()->id;
        $intake = User::factory()->create(['role' => 'intake_officer', 'department_id' => 'JPBD']);

        $routes = [route('perancang.borang-j.start', $this->application), route('perancang.borang-j.items', $this->application),
            route('perancang.borang-j.mark', [$this->application, $itemId]), route('perancang.borang-j.assess', $this->application),
            route('perancang.borang-j.decide', $this->application), route('perancang.borang-j.withdraw', $this->application)];
        foreach ($routes as $url) {
            $this->actingAs($intake)->post($url, ['status' => 'dipatuhi', 'decision' => 'lulus', 'decided_on' => '2026-12-09'])->assertForbidden();
        }
        $this->assertSame('belum', $this->items($followupId)->sole()->status);
        $this->assertSame('menunggu_maklumbalas', DB::table('perancang.pkm_condition_followups')->where('id', $followupId)->value('state'));
    }

    public function test_section_is_read_only_without_the_permission(): void
    {
        $this->start($this->application, '2026-11-26');
        $reader = User::factory()->create(['role' => 'intake_officer', 'department_id' => 'JPBD']);
        $this->assertFalse($reader->canPerformPkm('perancang.km.amendment'));

        $this->actingAs($reader)->get(route('perancang.show', $this->application))->assertOk()
            ->assertSee('id="borang-j"', false)->assertSee('Kemukakan pelan saliran kepada JPS.')
            ->assertDontSee(route('perancang.borang-j.items', $this->application), false)
            ->assertDontSee(route('perancang.borang-j.decide', $this->application), false);
    }

    public function test_prc008_history_stays_readable(): void
    {
        $this->actingAs($this->planner)->get(route('perancang.show', $this->application))->assertOk()->assertDontSee('Sejarah PRC-008');

        $meetingId = (string) Str::ulid();
        $at = Carbon::parse('2026-10-15 09:30:00', 'Asia/Kuala_Lumpur');
        DB::table('core.osc_meetings')->insert(['id' => $meetingId, 'number' => 'Bil. 19/2026', 'scheduled_at' => $at, 'venue' => 'Bilik OSC',
            'proposal_cutoff_at' => $at->copy()->subDays(5), 'paper_cutoff_at' => $at->copy()->subDays(3),
            'created_by' => $this->planner->id, 'created_at' => now(), 'updated_at' => now()]);
        $legacyId = (string) Str::ulid();
        DB::table('perancang.pkm_amendment_followups')->insert(['id' => $legacyId, 'application_id' => $this->application->id, 'decided_on' => '2026-09-24',
            'meeting_number' => '18/2026', 'amendments' => 'Pinda anjakan bangunan mengikut ulasan JKR.', 'presenter_id' => $this->planner->id,
            'recorded_by' => $this->planner->id, 'state' => 'diluluskan', 'closed_by' => $this->planner->id, 'closed_at' => Carbon::parse('2026-10-20 12:00:00+08:00'),
            'created_at' => now(), 'updated_at' => now()]);
        DB::table('perancang.pkm_amendment_rounds')->insert(['followup_id' => $legacyId, 'round' => 1, 'meeting_id' => $meetingId, 'is_final' => false,
            'created_at' => now(), 'updated_at' => now()]);
        $this->application->forceFill(['current_status' => 'approved', 'current_stage' => 'approval_issued'])->save();

        $this->actingAs($this->planner)->get(route('perancang.show', $this->application))->assertOk()
            ->assertSee('id="borang-j"', false)
            ->assertSeeInOrder(['Sejarah PRC-008', 'Diluluskan oleh jawatankuasa', '24/09/2026', '18/2026', 'Pinda anjakan bangunan mengikut ulasan JKR.', '20/10/2026',
                'Bil. 19/2026', '15/10/2026'])
            ->assertDontSee(route('perancang.borang-j.start', $this->application), false);
        $this->assertSame('Dipindahkan ke Borang J', PkmAmendmentFollowupService::STATES['dipindahkan']);
    }

    public function test_paused_followup_shows_it_waits_for_the_next_meeting(): void
    {
        $this->start($this->application, '2026-06-01');
        app(FollowupService::class)->recordDecision($this->planner, $this->application, ['decision' => 'tangguh', 'decided_on' => '2026-12-09']);

        $this->actingAs($this->planner)->get(route('perancang.show', $this->application))->assertOk()
            ->assertSee('Syor tarik balik ditangguhkan sehingga mesyuarat JK OSC seterusnya (belum dijadualkan).');
    }

    public function test_dashboard_lists_recommended_withdrawal_first(): void
    {
        $waiting = $this->pkm('Kedai Pejabat Beta', 'MBSP/70/39/2');
        $overdue = $this->pkm('Gudang Gamma', 'MBSP/70/39/3');
        $this->start($waiting, '2026-11-26');
        $this->start($overdue, '2026-06-01');
        $this->start($this->application, '2026-11-20');

        $this->assertSame('disyorkan_tarik_balik', DB::table('perancang.pkm_condition_followups')->where('application_id', $overdue->id)->value('state'));

        $this->actingAs($this->planner)->get(route('perancang.dashboard'))->assertOk()
            ->assertSee(route('perancang.show', $overdue).'#borang-j', false)
            ->assertSeeInOrder(['MBSP/70/39/3', 'Disyorkan tarik balik', '24/09/2026', 'MBSP/70/39/1', '15/03/2027', 'MBSP/70/39/2', '21/03/2027'])
            ->assertDontSee('#lulus-pindaan', false);
    }
}

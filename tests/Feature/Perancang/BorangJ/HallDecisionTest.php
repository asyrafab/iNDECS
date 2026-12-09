<?php

declare(strict_types=1);

namespace Tests\Feature\Perancang\BorangJ;

use App\Models\Application;
use App\Models\AuditLog;
use App\Models\Osc\Meeting;
use App\Models\User;
use App\Services\Osc\MeetingService;
use App\Services\Perancang\BorangJ\FollowupService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Tests\Support\PkmPayload;
use Tests\TestCase;

final class HallDecisionTest extends TestCase
{
    use PkmPayload;
    use RefreshDatabase;

    private User $planner;

    private Application $application;

    private string $followupId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        Notification::fake();
        Carbon::setTestNow(Carbon::parse('2026-12-09 10:00:00+08:00'));
        $this->planner = User::query()->where('email', 'pegawai@indecs.test')->firstOrFail();
        $this->actingAs($this->planner)->post(route('perancang.store'), $this->pkmPayload())->assertSessionHasNoErrors();
        $this->application = Application::query()->latest('created_at')->latest('id')->firstOrFail();
        $this->application->forceFill(['current_status' => 'in_review'])->save();
        $this->followupId = app(FollowupService::class)->startManual($this->planner, $this->application, [
            'source_meeting_on' => '2026-06-01', 'decision_text' => 'Patuhi syarat JPS.',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function service(): FollowupService
    {
        return app(FollowupService::class);
    }

    private function followup(): object
    {
        return DB::table('perancang.pkm_condition_followups')->where('id', $this->followupId)->first();
    }

    private function meeting(string $number, string $date): Meeting
    {
        $secretary = User::factory()->create(['role' => 'osc_secretary', 'department_id' => 'JPBD']);
        $chair = User::factory()->create(['role' => 'senior_planning_officer', 'department_id' => 'JPBD']);
        $at = Carbon::parse($date.' 09:30:00', 'Asia/Kuala_Lumpur');

        return app(MeetingService::class)->create(['number' => $number, 'scheduled_at' => $at, 'venue' => 'Bilik OSC',
            'proposal_cutoff_at' => $at->copy()->subDays(5), 'paper_cutoff_at' => $at->copy()->subDays(3),
            'chair_id' => $chair->id, 'secretary_id' => $secretary->id], $secretary);
    }

    private function decide(array $input): void
    {
        $this->service()->recordDecision($this->planner, $this->application, $input + ['decided_on' => '2026-12-09']);
    }

    public function test_lulus_closes_and_approves(): void
    {
        $this->decide(['decision' => 'lulus', 'meeting_number' => 'OSC 9/2026', 'note' => 'Syarat dipatuhi.']);

        $followup = $this->followup();
        $this->assertSame('selesai', $followup->state);
        $this->assertSame('lulus', $followup->closed_reason);
        $this->assertSame($this->planner->id, $followup->closed_by);
        $this->assertNotNull($followup->closed_at);
        $application = $this->application->fresh();
        $this->assertSame('approved', $application->current_status->value);
        $this->assertSame('approval_issued', $application->current_stage->value);
        $this->assertTrue($application->stageHistory()->where('action', 'borang_j_committee_approved')->exists());
        $decision = DB::table('perancang.pkm_condition_decisions')->where('followup_id', $this->followupId)->first();
        $this->assertSame('lulus', $decision->decision);
        $this->assertSame('OSC 9/2026', $decision->meeting_number);
        $this->assertSame(1, AuditLog::query()->where('event', 'borang_j_committee_decided')->count());
    }

    public function test_tolak_rejects_application(): void
    {
        $this->decide(['decision' => 'tolak']);

        $this->assertSame('tolak', $this->followup()->closed_reason);
        $application = $this->application->fresh();
        $this->assertSame('rejected', $application->current_status->value);
        $this->assertSame('decision', $application->current_stage->value);
        $this->assertTrue($application->stageHistory()->where('action', 'borang_j_committee_rejected')->exists());
    }

    public function test_tarik_balik_withdraws_application(): void
    {
        $this->decide(['decision' => 'tarik_balik']);

        $this->assertSame('selesai', $this->followup()->state);
        $this->assertSame('tarik_balik', $this->followup()->closed_reason);
        $application = $this->application->fresh();
        $this->assertSame('withdrawn', $application->current_status->value);
        $this->assertSame('decision', $application->current_stage->value);
        $this->assertTrue($application->stageHistory()->where('action', 'borang_j_committee_withdrawn')->exists());
    }

    public function test_tambah_masa_requires_new_deadline_and_moves_it(): void
    {
        try {
            $this->decide(['decision' => 'tambah_masa']);
            $this->fail('Expected a ValidationException.');
        } catch (ValidationException $e) {
            $this->assertSame('borangj', $e->errorBag);
            $this->assertArrayHasKey('new_deadline_on', $e->errors());
        }
        try {
            $this->decide(['decision' => 'tambah_masa', 'new_deadline_on' => '2026-12-09']);
            $this->fail('Expected a ValidationException.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('new_deadline_on', $e->errors());
        }

        $this->decide(['decision' => 'tambah_masa', 'new_deadline_on' => '2027-01-31']);

        $followup = $this->followup();
        $this->assertSame('2027-01-31', substr((string) $followup->deadline_on, 0, 10));
        $this->assertSame('menunggu_maklumbalas', $followup->state);
        $this->assertNull($followup->closed_reason);
        $this->assertSame('tambah_masa', DB::table('perancang.pkm_condition_decisions')->where('followup_id', $this->followupId)->value('decision'));
    }

    public function test_tangguh_pauses_flag_until_next_meeting(): void
    {
        $this->assertSame('disyorkan_tarik_balik', $this->followup()->state);
        $this->meeting('OSC 12/2026', '2026-12-15');

        $this->decide(['decision' => 'tangguh']);

        $this->assertSame('2026-12-09', substr((string) $this->followup()->paused_after_on, 0, 10));
        $this->assertSame('menunggu_maklumbalas', $this->followup()->state);

        Carbon::setTestNow(Carbon::parse('2026-12-16 10:00:00+08:00'));
        $this->artisan('pkm:borang-j')->assertSuccessful();

        $this->assertSame('disyorkan_tarik_balik', $this->followup()->state);
        $this->assertSame('returned_for_amendment', $this->application->fresh()->current_status->value);
    }

    public function test_tangguh_without_a_later_meeting_stays_paused_until_one_passes(): void
    {
        $this->decide(['decision' => 'rujuk_spc']);

        $this->assertSame('2026-12-09', substr((string) $this->followup()->paused_after_on, 0, 10));
        $this->assertSame('menunggu_maklumbalas', $this->followup()->state);

        Carbon::setTestNow(Carbon::parse('2026-12-20 10:00:00+08:00'));
        $this->service()->refreshAll();
        $this->assertSame('menunggu_maklumbalas', $this->followup()->state);

        $this->meeting('OSC 13/2026', '2026-12-23');
        Carbon::setTestNow(Carbon::parse('2026-12-23 15:00:00+08:00'));
        $this->service()->refreshAll();
        $this->assertSame('menunggu_maklumbalas', $this->followup()->state);

        Carbon::setTestNow(Carbon::parse('2026-12-24 09:00:00+08:00'));
        $this->artisan('pkm:borang-j')->assertSuccessful();
        $this->assertSame('disyorkan_tarik_balik', $this->followup()->state);
    }

    public function test_a_meeting_on_the_decision_day_does_not_end_the_pause(): void
    {
        $this->meeting('OSC 11/2026', '2026-12-09');

        $this->decide(['decision' => 'rujuk_jpn']);

        Carbon::setTestNow(Carbon::parse('2026-12-10 10:00:00+08:00'));
        $this->service()->refreshAll();
        $this->assertSame('menunggu_maklumbalas', $this->followup()->state);
    }

    public function test_tambah_masa_and_closing_clear_the_pause(): void
    {
        $this->decide(['decision' => 'tangguh']);
        $this->decide(['decision' => 'tambah_masa', 'new_deadline_on' => '2027-01-31']);
        $this->assertNull($this->followup()->paused_after_on);

        $this->decide(['decision' => 'tangguh']);
        $this->decide(['decision' => 'lulus']);
        $this->assertNull($this->followup()->paused_after_on);
    }

    public function test_decision_audit_records_the_resulting_state(): void
    {
        $this->decide(['decision' => 'tangguh']);

        $audit = AuditLog::query()->where('event', 'borang_j_committee_decided')->sole();
        $this->assertSame('disyorkan_tarik_balik', $audit->before_values['state']);
        $this->assertSame('menunggu_maklumbalas', $audit->after_values['state']);
        $this->assertSame('2026-12-09', $audit->after_values['paused_after_on']);
    }

    public function test_decision_needs_open_followup_and_valid_input(): void
    {
        try {
            $this->decide(['decision' => 'mungkin']);
            $this->fail('Expected a ValidationException.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('decision', $e->errors());
        }
        try {
            $this->service()->recordDecision($this->planner, $this->application, ['decision' => 'lulus', 'decided_on' => '2026-12-10']);
            $this->fail('Expected a ValidationException.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('decided_on', $e->errors());
        }

        $this->decide(['decision' => 'lulus']);
        $this->expectException(ValidationException::class);
        $this->decide(['decision' => 'tolak']);
    }

    public function test_developer_withdrawal_closes(): void
    {
        $this->service()->recordDeveloperWithdrawal($this->planner, $this->application, ['letter_on' => '2026-12-08', 'letter_reference' => 'SURAT/123']);

        $followup = $this->followup();
        $this->assertSame('selesai', $followup->state);
        $this->assertSame('ditarik_pemaju', $followup->closed_reason);
        $this->assertSame($this->planner->id, $followup->closed_by);
        $application = $this->application->fresh();
        $this->assertSame('withdrawn', $application->current_status->value);
        $this->assertSame(0, DB::table('perancang.pkm_condition_decisions')->where('followup_id', $this->followupId)->count());
        $this->assertSame(1, AuditLog::query()->where('event', 'borang_j_developer_withdrawn')->count());
    }

    public function test_developer_withdrawal_validates_letter(): void
    {
        try {
            $this->service()->recordDeveloperWithdrawal($this->planner, $this->application, ['letter_on' => '2026-12-10', 'letter_reference' => '']);
            $this->fail('Expected a ValidationException.');
        } catch (ValidationException $e) {
            $this->assertSame('borangj', $e->errorBag);
            $this->assertArrayHasKey('letter_on', $e->errors());
            $this->assertArrayHasKey('letter_reference', $e->errors());
        }
        $this->assertSame('disyorkan_tarik_balik', $this->followup()->state);
    }

    public function test_refresh_all_counts_open_followups_only(): void
    {
        $this->assertSame(1, $this->service()->refreshAll());
        $this->decide(['decision' => 'lulus']);
        $this->assertSame(0, $this->service()->refreshAll());
    }
}

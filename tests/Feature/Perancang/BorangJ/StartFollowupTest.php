<?php

declare(strict_types=1);

namespace Tests\Feature\Perancang\BorangJ;

use App\Enums\Osc\TablingPurpose;
use App\Models\Application;
use App\Models\AuditLog;
use App\Models\Osc\AgendaItem;
use App\Models\Osc\ApplicationDecisionReceipt;
use App\Models\Osc\Meeting;
use App\Models\User;
use App\Services\Osc\AgendaService;
use App\Services\Osc\MeetingService;
use App\Services\Perancang\BorangJ\FollowupService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Tests\Support\PkmPayload;
use Tests\TestCase;

final class StartFollowupTest extends TestCase
{
    use PkmPayload;
    use RefreshDatabase;

    private const REFUSAL = 'Tindakan susulan Borang J bagi PKM ini masih terbuka.';

    private User $secretary;

    private User $chair;

    private User $planner;

    private Meeting $meeting;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        Notification::fake();
        Carbon::setTestNow(Carbon::parse('2026-09-17 10:00:00+08:00'));
        $this->secretary = User::factory()->create(['role' => 'osc_secretary', 'department_id' => 'JPBD']);
        $this->chair = User::factory()->create(['role' => 'intake_officer', 'department_id' => 'JPBD']);
        $this->planner = User::query()->where('email', 'pegawai@indecs.test')->firstOrFail();
        $this->meeting = app(MeetingService::class)->create([
            'number' => 'Bil. 21/2026', 'scheduled_at' => now()->addWeek(), 'venue' => 'Bilik OSC',
            'proposal_cutoff_at' => now()->addDays(2), 'paper_cutoff_at' => now()->addDays(4),
            'chair_id' => $this->chair->id, 'secretary_id' => $this->secretary->id,
        ], $this->secretary);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function pkm(): Application
    {
        $this->actingAs($this->planner)->post(route('perancang.store'), $this->pkmPayload())->assertSessionHasNoErrors();

        return Application::query()->latest('created_at')->latest('id')->firstOrFail();
    }

    private function agendaItem(Application $application): AgendaItem
    {
        $service = app(AgendaService::class);
        $item = $service->proposeLinked($this->meeting, $application, TablingPurpose::Permohonan, $this->planner, $this->secretary);

        return $service->accept($item, $item->row_version, $this->secretary);
    }

    /** An in-memory receipt for service-level tests that do not need the NADI hall (the write-back path is covered below). */
    private function receipt(Application $application, string $outcome = 'approved_with_conditions', ?string $conditions = 'Kemukakan ulasan JKR bagi pelan saliran.'): ApplicationDecisionReceipt
    {
        $receipt = new ApplicationDecisionReceipt;
        $receipt->forceFill([
            'decision_id' => (string) Str::ulid(), 'application_id' => $application->id, 'outcome' => $outcome, 'proposal' => 'Cadangan',
            'conditions' => $conditions, 'confirmed_by' => $this->chair->id, 'meeting_number' => 'Bil. 21/2026', 'agenda_version' => 1,
            'item_position' => 3, 'confirmed_at' => Carbon::parse('2026-09-17 10:00:00+08:00'), 'acknowledged_at' => now(),
        ]);

        return $receipt;
    }

    private function followups(Application $application)
    {
        return DB::table('perancang.pkm_condition_followups')->where('application_id', $application->id)->get();
    }

    private function decision(string $action, array $command): TestResponse
    {
        return $this->postJson(route('nadi.decision.change', ['meeting' => $this->meeting, 'action' => $action]), $command);
    }

    public function test_conditional_nadi_receipt_starts_followup_with_deadline_and_suggested_parties(): void
    {
        $application = $this->pkm();
        $item = $this->agendaItem($application);
        app(AgendaService::class)->publish($this->meeting, $this->meeting->fresh()->row_version, $this->secretary);
        $hall = route('nadi.hall.state', $this->meeting);
        $this->actingAs($this->secretary)->putJson($hall, ['expected_revision' => 0, 'version' => 1, 'view' => 'waiting'])->assertOk();
        $this->putJson($hall, ['expected_revision' => 1, 'version' => 1, 'item' => $item->id, 'view' => 'summary'])->assertOk();
        $terms = 'Kemukakan ulasan JKR bagi pelan saliran.';
        $packet = ['item' => $item->id, 'presentation_revision' => 2];
        $proposed = ['outcome' => 'approved_with_conditions', 'conditions' => $terms, 'text' => 'Cadangan Perancang'];
        $this->actingAs($this->planner)->decision('proposal', $packet + ['proposal_revision' => 0] + $proposed)->assertOk();
        $peraku = $this->decision('peraku', $packet + ['proposal_revision' => 1])->assertOk()->json('peraku_id');
        $confirmation = $packet + ['proposal_revision' => 1, 'peraku_id' => $peraku, 'outcome' => 'approved_with_conditions'];
        $id = $this->actingAs($this->chair)->decision('confirm', $confirmation)->assertOk()->json('decision_id');

        $rows = $this->followups($application);
        $this->assertCount(1, $rows);
        $followup = $rows->first();
        $this->assertSame($id, $followup->decision_id);
        $this->assertSame('nadi', $followup->source);
        $this->assertSame('2027-01-10', $followup->deadline_on);
        $this->assertSame('menunggu_maklumbalas', $followup->state);
        $this->assertSame($terms, $followup->decision_text);
        $items = DB::table('perancang.pkm_condition_items')->where('followup_id', $followup->id)->get();
        $this->assertCount(1, $items);
        $this->assertSame($terms, $items->first()->text);
        $this->assertDatabaseHas('perancang.pkm_condition_item_parties', ['item_id' => $items->first()->id, 'party_type' => 'agency', 'party_code' => 'JKR']);
        $this->assertSame('returned_for_amendment', $application->fresh()->current_status->value);
        $this->assertDatabaseHas('core.stage_histories', ['application_id' => $application->id, 'action' => 'borang_j_started']);
        $this->assertSame(1, AuditLog::query()->where('event', 'borang_j_started')->count());
    }

    public function test_receipt_followup_has_the_decision_dates_and_deadline(): void
    {
        $application = $this->pkm();
        $id = app(FollowupService::class)->startFromReceipt($this->receipt($application));

        $followup = DB::table('perancang.pkm_condition_followups')->where('id', $id)->first();
        $this->assertSame('2026-09-17', $followup->source_meeting_on);
        $this->assertSame('2027-01-10', $followup->deadline_on);
        $this->assertSame('Bil. 21/2026', $followup->source_meeting_number);
        $this->assertSame('3', $followup->agenda_number);
        $this->assertSame($id, app(FollowupService::class)->current($application)->id);
    }

    public function test_replayed_receipt_does_not_duplicate(): void
    {
        $application = $this->pkm();
        $receipt = $this->receipt($application);
        $service = app(FollowupService::class);

        $first = $service->startFromReceipt($receipt);
        $this->assertSame($first, $service->startFromReceipt($receipt));
        $this->assertCount(1, $this->followups($application));
    }

    public function test_unconditional_outcome_starts_nothing(): void
    {
        $application = $this->pkm();

        $this->assertNull(app(FollowupService::class)->startFromReceipt($this->receipt($application, 'approved', null)));
        $this->assertCount(0, $this->followups($application));
    }

    public function test_receipt_for_another_decision_while_open_returns_existing_without_new_row(): void
    {
        $application = $this->pkm();
        $service = app(FollowupService::class);
        $first = $service->startFromReceipt($this->receipt($application));
        $second = $this->receipt($application);

        $this->assertSame($first, $service->startFromReceipt($second));
        $this->assertCount(1, $this->followups($application));
        $audit = AuditLog::query()->where('event', 'borang_j_receipt_not_attached')->sole();
        $this->assertSame(['decision_id' => $second->decision_id, 'followup_id' => $first], $audit->after_values);
    }

    public function test_receipt_for_a_decided_application_starts_followup_without_changing_status(): void
    {
        $application = $this->pkm();
        $application->forceFill(['current_status' => 'approved', 'current_stage' => 'approval_issued'])->save();

        $id = app(FollowupService::class)->startFromReceipt($this->receipt($application));

        $this->assertNotNull($id);
        $this->assertCount(1, $this->followups($application));
        $fresh = $application->fresh();
        $this->assertSame(['approved', 'approval_issued'], [$fresh->current_status->value, $fresh->current_stage->value]);
        $this->assertFalse($fresh->stageHistory()->where('action', 'borang_j_started')->exists());
        $audit = AuditLog::query()->where('event', 'borang_j_started')->sole();
        $this->assertTrue($audit->after_values['status_unchanged']);
    }

    public function test_receipt_without_condition_text_gets_a_placeholder_item(): void
    {
        $application = $this->pkm();

        $id = app(FollowupService::class)->startFromReceipt($this->receipt($application, 'approved_with_conditions', '  '));

        $this->assertSame('Syarat tidak dinyatakan dalam keputusan.', DB::table('perancang.pkm_condition_items')->where('followup_id', $id)->value('text'));
    }

    public function test_manual_start_refused_while_prc008_followup_not_converted(): void
    {
        $application = $this->pkm();
        $application->forceFill(['current_status' => 'in_review'])->save();
        DB::table('perancang.pkm_amendment_followups')->insert(['id' => (string) Str::ulid(), 'application_id' => $application->id, 'decided_on' => '2026-08-20',
            'amendments' => 'Pinda pelan.', 'presenter_id' => $this->planner->id, 'recorded_by' => $this->planner->id, 'state' => 'dalam_agenda',
            'created_at' => now(), 'updated_at' => now()]);

        try {
            app(FollowupService::class)->startManual($this->planner, $application, ['source_meeting_on' => '2026-09-01', 'decision_text' => 'Syarat.']);
            $this->fail('Expected a ValidationException.');
        } catch (ValidationException $exception) {
            $this->assertSame('borangj', $exception->errorBag);
            $this->assertSame('PKM ini masih mempunyai tindakan susulan PRC-008 yang belum dipindahkan ke Borang J. Jalankan pemindahan dahulu.',
                $exception->errors()['decision_text'][0]);
        }
        $this->assertCount(0, $this->followups($application));
    }

    public function test_manual_start_creates_followup_with_item(): void
    {
        $application = $this->pkm();
        $application->forceFill(['current_status' => 'in_review'])->save();

        $id = app(FollowupService::class)->startManual($this->planner, $application, [
            'source_meeting_on' => '2026-09-01', 'source_meeting_number' => '20/2026', 'agenda_number' => '5', 'decision_text' => 'Patuhi syarat JPS.',
        ]);

        $followup = DB::table('perancang.pkm_condition_followups')->where('id', $id)->first();
        $this->assertSame('manual', $followup->source);
        $this->assertNull($followup->decision_id);
        $this->assertSame('2026-12-25', $followup->deadline_on);
        $this->assertSame($this->planner->id, $followup->recorded_by);
        $this->assertSame(1, DB::table('perancang.pkm_condition_items')->where('followup_id', $id)->count());
        $this->assertSame('returned_for_amendment', $application->fresh()->current_status->value);
    }

    public function test_manual_start_refused_while_nadi_followup_open(): void
    {
        $application = $this->pkm();
        app(FollowupService::class)->startFromReceipt($this->receipt($application));
        $application->forceFill(['current_status' => 'in_review'])->save();

        try {
            app(FollowupService::class)->startManual($this->planner, $application, ['source_meeting_on' => '2026-09-01', 'decision_text' => 'Syarat.']);
            $this->fail('Expected a ValidationException.');
        } catch (ValidationException $exception) {
            $this->assertSame('borangj', $exception->errorBag);
            $this->assertSame(self::REFUSAL, collect($exception->errors())->flatten()->first());
        }
        $this->assertCount(1, $this->followups($application));
    }

    public function test_manual_start_validates_input_and_status(): void
    {
        $application = $this->pkm();
        $application->forceFill(['current_status' => 'in_review'])->save();
        $service = app(FollowupService::class);

        foreach ([['source_meeting_on' => '2026-09-18', 'decision_text' => 'x'], ['source_meeting_on' => '2026-09-01', 'decision_text' => '']] as $input) {
            try {
                $service->startManual($this->planner, $application, $input);
                $this->fail('Expected a ValidationException.');
            } catch (ValidationException $exception) {
                $this->assertSame('borangj', $exception->errorBag);
            }
        }
        $application->forceFill(['current_status' => 'approved'])->save();
        $this->expectException(ValidationException::class);
        $service->startManual($this->planner, $application, ['source_meeting_on' => '2026-09-01', 'decision_text' => 'x']);
    }
}

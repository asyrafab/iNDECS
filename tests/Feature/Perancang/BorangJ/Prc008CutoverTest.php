<?php

declare(strict_types=1);

namespace Tests\Feature\Perancang\BorangJ;

use App\Enums\Osc\TablingPurpose;
use App\Models\Application;
use App\Models\AuditLog;
use App\Models\Osc\AgendaItem;
use App\Models\Osc\Meeting;
use App\Models\User;
use App\Services\Osc\AgendaService;
use App\Services\Osc\MeetingService;
use App\Services\Perancang\BorangJ\FollowupService;
use App\Services\Perancang\BorangJ\Prc008Cutover;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\Support\PkmPayload;
use Tests\TestCase;

final class Prc008CutoverTest extends TestCase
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
        Carbon::setTestNow(Carbon::parse('2026-12-08 10:00:00+08:00'));
        $this->planner = User::query()->where('email', 'pegawai@indecs.test')->firstOrFail();
        $this->secretary = User::factory()->create(['role' => 'osc_secretary', 'department_id' => 'JPBD']);
        $this->chair = User::factory()->create(['role' => 'senior_planning_officer', 'department_id' => 'JPBD']);
        $this->actingAs($this->planner)->post(route('perancang.store'), $this->pkmPayload())->assertSessionHasNoErrors();
        $this->application = Application::query()->latest('created_at')->firstOrFail();
        $this->application->forceFill(['current_status' => 'returned_for_amendment', 'current_stage' => 'committee_meeting'])->save();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function today(): CarbonImmutable
    {
        return CarbonImmutable::now('Asia/Kuala_Lumpur');
    }

    private function meeting(string $number, string $date): Meeting
    {
        $at = Carbon::parse($date.' 09:30:00', 'Asia/Kuala_Lumpur');

        return app(MeetingService::class)->create(['number' => $number, 'scheduled_at' => $at, 'venue' => 'Bilik OSC',
            'proposal_cutoff_at' => $at->copy()->subDays(5), 'paper_cutoff_at' => $at->copy()->subDays(3),
            'chair_id' => $this->chair->id, 'secretary_id' => $this->secretary->id], $this->secretary);
    }

    private function legacy(string $decidedOn = '2026-11-26', string $state = 'menunggu_mesyuarat'): string
    {
        $id = (string) Str::ulid();
        DB::table('perancang.pkm_amendment_followups')->insert(['id' => $id, 'application_id' => $this->application->id, 'decided_on' => $decidedOn,
            'meeting_number' => '22/2026', 'amendments' => 'Pinda susun atur tempat letak kereta mengikut ulasan JKR.',
            'presenter_id' => $this->planner->id, 'recorded_by' => $this->planner->id, 'state' => $state, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function round(string $legacyId, Meeting $meeting, AgendaItem $item, int $round): void
    {
        DB::table('perancang.pkm_amendment_rounds')->insert(['followup_id' => $legacyId, 'round' => $round, 'meeting_id' => $meeting->id,
            'agenda_item_id' => $item->id, 'is_final' => false, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function borangJ(): Collection
    {
        return DB::table('perancang.pkm_condition_followups')->where('application_id', $this->application->id)->get();
    }

    public function test_open_prc008_followup_is_converted_once(): void
    {
        $legacy = $this->legacy();

        $first = app(Prc008Cutover::class)->run($this->today());
        $second = app(Prc008Cutover::class)->run($this->today());

        $this->assertSame(1, $first['converted']);
        $this->assertSame(['converted' => 0, 'returned_items' => 0, 'skipped' => 0], $second);
        $row = $this->borangJ()->sole();
        $this->assertSame([$legacy, 'manual', '2026-11-26', '22/2026'], [$row->legacy_followup_id, $row->source, $row->source_meeting_on, $row->source_meeting_number]);
        $this->assertSame('Pinda susun atur tempat letak kereta mengikut ulasan JKR.', $row->decision_text);
        $this->assertSame(1, DB::table('perancang.pkm_condition_items')->where('followup_id', $row->id)->count());
        $closed = DB::table('perancang.pkm_amendment_followups')->where('id', $legacy)->first();
        $this->assertSame(['dipindahkan', 'Dipindahkan ke Borang J', null], [$closed->state, $closed->manual_reason, $closed->closed_by]);
        $this->assertNotNull($closed->closed_at);
        $this->assertSame('returned_for_amendment', $this->application->fresh()->current_status->value);
    }

    public function test_unpublished_agenda_item_is_returned_published_one_untouched(): void
    {
        $draft = $this->meeting('Bil. 23/2026', '2026-12-17');
        $published = $this->meeting('Bil. 24/2026', '2027-01-07');
        $service = app(AgendaService::class);
        $draftItem = $service->proposeLinked($draft, $this->application, TablingPurpose::Pindaan, $this->planner, $this->secretary);
        $publishedItem = $service->proposeLinked($published->fresh(), $this->application, TablingPurpose::Pindaan, $this->planner, $this->secretary);
        DB::table('core.osc_meetings')->where('id', $published->id)->update(['status' => 'agenda_published']);
        $legacy = $this->legacy('2026-11-26', 'dalam_agenda');
        $this->round($legacy, $draft, $draftItem, 1);
        $this->round($legacy, $published, $publishedItem, 2);

        $result = app(Prc008Cutover::class)->run($this->today());

        $this->assertSame(['converted' => 1, 'returned_items' => 1, 'skipped' => 0], $result);
        $returned = $draftItem->fresh();
        $this->assertSame(['returned', 'Digantikan oleh Borang J', $draftItem->row_version + 1], [$returned->status->value, $returned->return_reason, $returned->row_version]);
        $this->assertSame([$publishedItem->status->value, $publishedItem->row_version], [$publishedItem->fresh()->status->value, $publishedItem->fresh()->row_version]);
        $audit = AuditLog::query()->where('event', 'osc_item_returned')->where('auditable_id', $draftItem->id)->sole();
        $this->assertSame('borang_j_cutover', $audit->after_values['source']);
    }

    public function test_recommended_rejection_becomes_recommended_withdrawal(): void
    {
        $this->legacy('2026-11-26', 'disyorkan_tolak');

        app(Prc008Cutover::class)->run($this->today());

        $this->assertSame('disyorkan_tarik_balik', $this->borangJ()->sole()->state);
    }

    public function test_recommended_withdrawal_survives_the_next_refresh(): void
    {
        $this->meeting('Bil. 23/2026', '2026-12-17');
        $this->meeting('Bil. 24/2027', '2027-01-07');
        $this->legacy('2026-06-01', 'disyorkan_tolak');
        $recent = $this->pkmWithLegacy('2026-11-26', 'disyorkan_tolak');

        app(Prc008Cutover::class)->run($this->today());
        app(FollowupService::class)->refreshAll();
        $this->artisan('pkm:borang-j')->assertSuccessful();

        $old = $this->borangJ()->sole();
        $this->assertSame(['disyorkan_tarik_balik', '2026-09-24'], [$old->state, substr((string) $old->deadline_on, 0, 10)]);
        $this->assertSame('disyorkan_tarik_balik', DB::table('perancang.pkm_condition_followups')->where('application_id', $recent->id)->value('state'));
    }

    private function pkmWithLegacy(string $decidedOn, string $state): Application
    {
        $this->actingAs($this->planner)->post(route('perancang.store'), $this->pkmPayload([], ['application_title' => 'Kediaman Taman Beta']))->assertSessionHasNoErrors();
        $application = Application::query()->where('title', 'Kediaman Taman Beta')->sole();
        DB::table('perancang.pkm_amendment_followups')->insert(['id' => (string) Str::ulid(), 'application_id' => $application->id, 'decided_on' => $decidedOn,
            'meeting_number' => '22/2026', 'amendments' => 'Pinda pelan.', 'presenter_id' => $this->planner->id, 'recorded_by' => $this->planner->id,
            'state' => $state, 'created_at' => now(), 'updated_at' => now()]);

        return $application;
    }

    public function test_converted_deadline_gets_grace_until_second_meeting(): void
    {
        // Decided 2026-06-01: 115 days is long past, so the second upcoming meeting sets the deadline.
        $this->meeting('Bil. 22/2026', '2026-12-03');
        $this->meeting('Bil. 23/2026', '2026-12-17');
        $this->meeting('Bil. 24/2027', '2027-01-07');
        $this->meeting('Bil. 25/2027', '2027-01-28');
        $this->legacy('2026-06-01');

        app(Prc008Cutover::class)->run($this->today());

        $row = $this->borangJ()->sole();
        $this->assertSame('2027-01-07', substr((string) $row->deadline_on, 0, 10));
        $this->assertSame('menunggu_maklumbalas', $row->state);
    }

    public function test_deadline_falls_back_to_four_weeks_and_never_shortens_the_115_days(): void
    {
        $this->legacy('2026-06-01');
        app(Prc008Cutover::class)->run($this->today());
        $this->assertSame('2027-01-05', substr((string) $this->borangJ()->sole()->deadline_on, 0, 10));

        DB::table('perancang.pkm_condition_items')->delete();
        DB::table('perancang.pkm_condition_followups')->delete();
        DB::table('perancang.pkm_amendment_followups')->delete();
        $this->legacy('2026-11-26');
        app(Prc008Cutover::class)->run($this->today());
        $this->assertSame('2027-03-21', substr((string) $this->borangJ()->sole()->deadline_on, 0, 10));
    }

    public function test_existing_open_borang_j_skips_the_row(): void
    {
        $legacy = $this->legacy();
        DB::table('perancang.pkm_condition_followups')->insert(['id' => (string) Str::ulid(), 'application_id' => $this->application->id, 'source' => 'manual',
            'source_meeting_on' => '2026-11-20', 'decision_text' => 'X', 'deadline_on' => '2027-03-15', 'state' => 'menunggu_maklumbalas',
            'created_at' => now(), 'updated_at' => now()]);

        $result = app(Prc008Cutover::class)->run($this->today());

        $this->assertSame(['converted' => 0, 'returned_items' => 0, 'skipped' => 1], $result);
        $this->assertSame('menunggu_mesyuarat', DB::table('perancang.pkm_amendment_followups')->where('id', $legacy)->value('state'));
        $this->assertCount(1, $this->borangJ());
    }

    public function test_command_prints_counts(): void
    {
        $this->legacy();

        $this->artisan('pkm:borang-j-cutover')->expectsOutputToContain('converted: 1')->assertSuccessful();
    }
}

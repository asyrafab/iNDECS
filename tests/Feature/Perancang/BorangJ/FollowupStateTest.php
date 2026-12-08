<?php

namespace Tests\Feature\Perancang\BorangJ;

use App\Models\Application;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\Perancang\BorangJ\FollowupState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\PkmPayload;
use Tests\TestCase;

class FollowupStateTest extends TestCase
{
    use PkmPayload;
    use RefreshDatabase;

    private Application $application;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed();
        Carbon::setTestNow('2026-12-01 09:00:00');
        $planner = User::query()->where('email', 'pegawai@indecs.test')->firstOrFail();
        $this->actingAs($planner)->post(route('perancang.store'), $this->pkmPayload())->assertSessionHasNoErrors();
        $this->application = Application::query()->latest('created_at')->firstOrFail();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function followup(string $deadline, ?string $pausedAfter = null, string $state = 'menunggu_maklumbalas'): string
    {
        $id = (string) Str::ulid();
        DB::table('perancang.pkm_condition_followups')->insert([
            'id' => $id, 'application_id' => $this->application->id, 'source' => 'manual', 'source_meeting_on' => '2026-09-01',
            'decision_text' => 'Lulus bersyarat.', 'deadline_on' => $deadline, 'state' => $state,
            'paused_after_on' => $pausedAfter, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    private function item(string $followupId, int $position, string $status): void
    {
        DB::table('perancang.pkm_condition_items')->insert(['followup_id' => $followupId, 'position' => $position, 'text' => 'Syarat '.$position,
            'status' => $status, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function meeting(string $date): string
    {
        $id = (string) Str::ulid();
        $at = Carbon::parse($date.' 09:30:00', 'Asia/Kuala_Lumpur');
        DB::table('core.osc_meetings')->insert(['id' => $id, 'number' => 'T '.$date, 'scheduled_at' => $at, 'venue' => 'Bilik OSC',
            'proposal_cutoff_at' => $at->copy()->subDays(5), 'paper_cutoff_at' => $at->copy()->subDays(3),
            'created_by' => User::query()->firstOrFail()->id, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    public function test_all_items_met_is_ready(): void
    {
        $id = $this->followup('2026-11-01');
        $this->item($id, 1, 'dipatuhi');
        $this->item($id, 2, 'tidak_berkaitan');

        $this->assertSame('sedia_diperaku', FollowupState::refresh($id));
        $this->assertSame('sedia_diperaku', DB::table('perancang.pkm_condition_followups')->where('id', $id)->value('state'));
        $audit = AuditLog::query()->where('event', 'borang_j_state_changed')->firstOrFail();
        $this->assertSame('menunggu_maklumbalas', $audit->before_values['state']);
        $this->assertSame('sedia_diperaku', $audit->after_values['state']);
    }

    public function test_overdue_unmet_is_recommended_for_withdrawal(): void
    {
        $id = $this->followup('2026-11-30');
        $this->item($id, 1, 'belum');

        $this->assertSame('disyorkan_tarik_balik', FollowupState::refresh($id));
    }

    public function test_paused_until_next_meeting_then_flag_returns(): void
    {
        $this->meeting('2026-11-28');
        $this->meeting('2026-12-02');
        $id = $this->followup('2026-11-30', '2026-11-28');
        $this->item($id, 1, 'belum');

        $this->assertSame('menunggu_maklumbalas', FollowupState::refresh($id));

        Carbon::setTestNow('2026-12-03 09:00:00');
        $this->assertSame('disyorkan_tarik_balik', FollowupState::refresh($id));
    }

    public function test_paused_with_no_later_meeting_stays_paused(): void
    {
        $this->meeting('2026-11-20');
        $id = $this->followup('2026-11-30', '2026-11-25');
        $this->item($id, 1, 'belum');

        $this->assertSame('menunggu_maklumbalas', FollowupState::refresh($id));
    }

    public function test_no_items_is_waiting(): void
    {
        $id = $this->followup('2027-01-10');

        $this->assertSame('menunggu_maklumbalas', FollowupState::refresh($id));
    }

    public function test_selesai_and_menunggu_keputusan_stay(): void
    {
        $id = $this->followup('2026-11-01', null, 'menunggu_keputusan');
        $this->item($id, 1, 'dipatuhi');

        $this->assertSame('menunggu_keputusan', FollowupState::refresh($id));
        $this->assertSame(0, AuditLog::query()->where('event', 'borang_j_state_changed')->count());
    }
}

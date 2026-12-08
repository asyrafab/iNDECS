<?php

namespace Tests\Feature\Perancang;

use App\Models\Application;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\Support\PkmPayload;
use Tests\TestCase;

/** Workshop PRC-008 is retired: the amendment form starts a Borang J follow-up, and the old compliance and decision routes are gone (410). */
class PkmAmendmentFollowupTest extends TestCase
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
        Carbon::setTestNow('2026-12-01 09:00:00');
        $this->planner = User::query()->where('email', 'pegawai@indecs.test')->firstOrFail();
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

    private function record(array $overrides = [])
    {
        return $this->actingAs($this->planner)->post(route('perancang.amendment.store', $this->application), [
            'decided_on' => '2026-11-26', 'meeting_number' => '22/2026', 'amendments' => 'Pinda susun atur tempat letak kereta mengikut ulasan JKR.', ...$overrides,
        ]);
    }

    public function test_amendment_store_route_creates_borang_j_followup(): void
    {
        $this->record(['amendments' => ''])->assertSessionHasErrors('decision_text', null, 'borangj');
        $this->record()->assertSessionHasNoErrors();

        $followup = DB::table('perancang.pkm_condition_followups')->where('application_id', $this->application->id)->sole();
        $this->assertSame(['manual', '2026-11-26', '22/2026', 'Pinda susun atur tempat letak kereta mengikut ulasan JKR.'],
            [$followup->source, $followup->source_meeting_on, $followup->source_meeting_number, $followup->decision_text]);
        $this->assertSame('returned_for_amendment', $this->application->fresh()->current_status->value);
        $this->assertSame(0, DB::table('perancang.pkm_amendment_followups')->count());
        $this->record()->assertSessionHasErrors('decision_text', null, 'borangj');
    }

    public function test_only_officers_with_the_permission_record(): void
    {
        $intake = User::factory()->create(['role' => 'intake_officer', 'department_id' => 'JPBD']);

        $this->actingAs($intake)->post(route('perancang.amendment.store', $this->application), ['decided_on' => '2026-11-26', 'amendments' => 'X'])->assertForbidden();
    }

    public function test_comply_and_decide_are_retired(): void
    {
        $this->actingAs($this->planner)->post(route('perancang.amendment.comply', $this->application), ['complied_on' => '2026-11-30', 'plan_reference' => 'PSA/1'])->assertStatus(410);
        $this->actingAs($this->planner)->post(route('perancang.amendment.decide', $this->application), ['decision' => 'tolak', 'decided_on' => '2026-11-30'])->assertStatus(410);
    }
}

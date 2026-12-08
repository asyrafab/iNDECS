<?php

declare(strict_types=1);

namespace Tests\Feature\Perancang\BorangJ;

use App\Models\Application;
use App\Models\User;
use App\Services\Perancang\BorangJ\FollowupService;
use App\Services\Perancang\KmValidityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Tests\Support\PkmPayload;
use Tests\TestCase;

final class C1HoldTest extends TestCase
{
    use PkmPayload;
    use RefreshDatabase;

    private const MESSAGE = 'Borang C1 tidak boleh direkodkan selagi tindakan susulan Borang J belum diputuskan oleh Jawatankuasa OSC.';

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

    private function assertRefused(): void
    {
        try {
            app(KmValidityService::class)->issue($this->planner, $this->application, ['km_issued_on' => '2026-12-01']);
            $this->fail('Expected a ValidationException.');
        } catch (ValidationException $e) {
            $this->assertSame('km', $e->errorBag);
            $this->assertSame([self::MESSAGE], $e->errors()['km_issued_on']);
        }
        $this->assertNull(DB::table('perancang.app_pkm_applications')->where('application_id', $this->application->id)->value('km_issued_on'));
    }

    public function test_issue_refused_while_followup_open(): void
    {
        $this->assertRefused();
    }

    public function test_issue_refused_in_sedia_diperaku_state(): void
    {
        DB::table('perancang.pkm_condition_followups')->where('id', $this->followupId)->update(['state' => 'sedia_diperaku']);

        $this->assertRefused();
    }

    public function test_issue_allowed_after_lulus_decision(): void
    {
        app(FollowupService::class)->recordDecision($this->planner, $this->application, ['decision' => 'lulus', 'decided_on' => '2026-12-09']);

        app(KmValidityService::class)->issue($this->planner, $this->application->fresh(), ['km_issued_on' => '2026-12-01']);

        $this->assertSame('2026-12-01', substr((string) DB::table('perancang.app_pkm_applications')->where('application_id', $this->application->id)->value('km_issued_on'), 0, 10));
    }
}

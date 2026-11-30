<?php

namespace Tests\Feature\Perancang;

use App\Models\Application;
use App\Models\AuditLog;
use App\Models\PkmApplication;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\Support\PkmPayload;
use Tests\TestCase;

/** Workshop PRC-003 Part 1: KM validity, officer-recorded extensions, Bangunan link and Borang B. */
class KmValidityTest extends TestCase
{
    use PkmPayload;
    use RefreshDatabase;

    private User $planner;

    private User $senior;

    private User $builder;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed();
        Notification::fake();
        Carbon::setTestNow('2026-11-30 10:00:00');
        $this->planner = User::query()->where('email', 'pegawai@indecs.test')->firstOrFail();
        $this->senior = User::factory()->create(['role' => 'senior_planning_officer', 'department_id' => 'JPBD']);
        $this->builder = User::factory()->create(['role' => 'building_officer', 'department_id' => 'JBANG']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function pkm(string $file = 'MBSP/70/39/1'): Application
    {
        $this->actingAs($this->planner)->post(route('perancang.store'), $this->pkmPayload())->assertSessionHasNoErrors();
        $application = Application::query()->latest('created_at')->latest('id')->firstOrFail();
        $application->forceFill(['base_file_reference' => $file, 'current_status' => 'approved', 'current_stage' => 'approval_issued'])->save();

        return $application->fresh();
    }

    private function issue(Application $application, string $date, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->planner)->post(route('perancang.km.issue', $application), ['km_issued_on' => $date]);
    }

    private function extend(Application $application, string $approvedOn, string $letter = 'MBSP/70/39/1(5)')
    {
        return $this->actingAs($this->planner)->post(route('perancang.km.extend', $application), ['approved_on' => $approvedOn, 'letter_reference' => $letter]);
    }

    private function km(Application $application): PkmApplication
    {
        return PkmApplication::query()->findOrFail($application->id);
    }

    private function plan(): Application
    {
        $this->actingAs($this->builder)->post(route('bangunan.store'), [
            'application_type_id' => 'PB', 'application_title' => 'Rumah teres fasa 1', 'submission_date' => '2026-10-01',
            'external_reference' => 'OSC/2026/001', 'priority' => 'normal',
            'applicant' => ['party_type' => 'organisation', 'name' => 'Pemohon Ujian', 'registration_number' => 'TEST-001'],
            'consultant' => ['party_type' => 'individual', 'name' => 'Perunding Ujian'],
            'site' => ['development_address' => 'Jalan Ujian', 'district' => 'Seberang Perai Tengah', 'mukim' => 'Mukim 11'],
            'lots' => [['lot_number' => '101']],
            'bangunan' => ['building_category' => 'Kediaman', 'building_use' => 'Rumah teres', 'number_of_storeys' => 2, 'gross_floor_area' => 100.5],
        ])->assertSessionHasNoErrors();

        return Application::query()->where('application_type_id', 'PB')->latest('created_at')->firstOrFail();
    }

    public function test_recording_the_issue_date_starts_one_year_of_validity(): void
    {
        $application = $this->pkm();

        $this->issue($application, '2027-01-01')->assertSessionHasErrors('km_issued_on', null, 'km');
        $this->issue($application, '2026-03-01')->assertSessionHasNoErrors();

        $this->assertSame(['2026-03-01', '2027-02-28'], [$this->km($application)->km_issued_on->toDateString(), $this->km($application)->approval_valid_until->toDateString()]);
        $this->assertTrue(AuditLog::query()->where('event', 'km_issued_recorded')->where('auditable_id', $application->id)->exists());
        $this->actingAs($this->planner)->get(route('perancang.show', $application))->assertOk()
            ->assertSee('Tempoh sah KM')->assertSee('28/02/2027')->assertSee('Akan tamat')->assertSee('0 daripada 4');

        $this->issue($application, '2026-02-29')->assertSessionHasErrors('km_issued_on', null, 'km');
        $this->issue($application, '2025-12-15')->assertSessionHasNoErrors();
        $this->assertSame('2026-12-14', $this->km($application)->approval_valid_until->toDateString());
    }

    public function test_extensions_add_a_year_each_up_to_four_and_may_be_backdated(): void
    {
        $application = $this->pkm();
        $this->issue($application, '2022-06-01');

        $this->extend($application, '')->assertSessionHasErrors('approved_on', null, 'km');
        $this->extend($application, '2023-05-20', '')->assertSessionHasErrors('letter_reference', null, 'km');
        foreach (['2023-05-20', '2024-05-20', '2025-05-20', '2026-05-20'] as $date) {
            $this->extend($application, $date)->assertSessionHasNoErrors();
        }
        $this->assertSame('2027-05-31', $this->km($application)->approval_valid_until->toDateString());
        $this->assertSame([1, 2, 3, 4], DB::table('perancang.km_extensions')->where('application_id', $application->id)->orderBy('sequence')->pluck('sequence')->map(fn ($n) => (int) $n)->all());
        $fourth = DB::table('perancang.km_extensions')->where(['application_id' => $application->id, 'sequence' => 4])->first(['previous_valid_until', 'new_valid_until']);
        $this->assertSame(['2026-05-31', '2027-05-31'], [substr((string) $fourth->previous_valid_until, 0, 10), substr((string) $fourth->new_valid_until, 0, 10)]);

        $this->extend($application, '2026-11-01')->assertSessionHasErrors('approved_on', null, 'km');
        $this->issue($application, '2022-07-01')->assertSessionHasErrors('km_issued_on', null, 'km');
        $this->actingAs($this->planner)->get(route('perancang.show', $application))->assertSee('4 daripada 4')->assertSee('31/05/2027');
    }

    public function test_extension_needs_a_recorded_issue_date_and_only_seniors_remove_the_latest(): void
    {
        $application = $this->pkm();
        $this->extend($application, '2026-05-20')->assertSessionHasErrors('approved_on', null, 'km');

        $this->issue($application, '2025-01-10');
        $this->extend($application, '2025-12-01');
        $this->extend($application, '2026-11-01');
        $latest = DB::table('perancang.km_extensions')->where('application_id', $application->id)->where('sequence', 2)->value('id');
        $first = DB::table('perancang.km_extensions')->where('application_id', $application->id)->where('sequence', 1)->value('id');

        $this->actingAs($this->planner)->delete(route('perancang.km.extension.destroy', [$application, $latest]), ['reason' => 'Salah rekod'])->assertForbidden();
        $this->actingAs($this->senior)->delete(route('perancang.km.extension.destroy', [$application, $first]), ['reason' => 'Salah rekod'])
            ->assertSessionHasErrors('extension', null, 'km');
        $this->actingAs($this->senior)->delete(route('perancang.km.extension.destroy', [$application, $latest]), ['reason' => ''])
            ->assertSessionHasErrors('reason', null, 'km');
        $this->actingAs($this->senior)->delete(route('perancang.km.extension.destroy', [$application, $latest]), ['reason' => 'Salah rekod'])->assertSessionHasNoErrors();

        $this->assertSame('2027-01-09', $this->km($application)->approval_valid_until->toDateString());
        $this->assertTrue(AuditLog::query()->where('event', 'km_extension_removed')->exists());
    }

    public function test_states_and_the_expiry_list(): void
    {
        $soon = $this->pkm('MBSP/70/39/1');
        $this->issue($soon, '2026-01-15');
        $lapsed = $this->pkm('MBSP/70/39/2');
        $this->issue($lapsed, '2025-03-01');
        $valid = $this->pkm('MBSP/70/39/3');
        $this->issue($valid, '2026-10-01');
        $this->pkm('MBSP/70/39/4');

        $this->actingAs($this->planner)->get(route('perancang.km.index', ['state' => 'akan_tamat']))->assertOk()
            ->assertSee('MBSP/70/39/1')->assertDontSee('MBSP/70/39/2')->assertDontSee('MBSP/70/39/3')->assertDontSee('MBSP/70/39/4');
        $this->actingAs($this->planner)->get(route('perancang.km.index', ['state' => 'tamat']))->assertSee('MBSP/70/39/2')->assertDontSee('MBSP/70/39/1');
        $this->actingAs($this->planner)->get(route('perancang.km.index'))->assertSee('MBSP/70/39/3')->assertDontSee('MBSP/70/39/4');
        $this->actingAs($this->planner)->get(route('perancang.dashboard'))->assertSee('KM akan tamat dalam 90 hari')->assertSee('MBSP/70/39/1');
    }

    public function test_only_planners_with_the_permission_record_validity(): void
    {
        $application = $this->pkm();
        $landskap = User::factory()->create(['role' => 'landscape_officer', 'department_id' => 'JLAND']);
        $intake = User::factory()->create(['role' => 'intake_officer', 'department_id' => 'JPBD']);

        $this->issue($application, '2026-03-01', $landskap)->assertForbidden();
        $this->issue($application, '2026-03-01', $intake)->assertForbidden();
        $this->actingAs($intake)->get(route('perancang.show', $application))->assertOk()->assertSee('Tempoh sah KM')->assertDontSee('name="km_issued_on"', false);
    }

    public function test_a_bangunan_plan_links_to_its_pkm_and_borang_b_makes_the_km_permanent(): void
    {
        $application = $this->pkm();
        $this->issue($application, '2026-03-01');
        $plan = $this->plan();

        $this->actingAs($this->builder)->post(route('bangunan.pkm-link', $plan), ['pkm_reference' => 'MBSP/70/99/9'])->assertSessionHasErrors('pkm_reference', null, 'km');
        $this->actingAs($this->builder)->post(route('bangunan.pkm-link', $plan), ['pkm_reference' => ' mbsp/70/39/1 '])->assertSessionHasNoErrors();
        $this->actingAs($this->builder)->get(route('bangunan.show', $plan))->assertOk()->assertSee('MBSP/70/39/1')->assertSee('Akan tamat');

        $this->actingAs($this->builder)->post(route('bangunan.borang-b', $plan), ['borang_b_date' => '2026-11-20', 'work_started_on' => '2026-12-05'])
            ->assertSessionHasErrors('work_started_on', null, 'km');
        $this->actingAs($this->builder)->post(route('bangunan.borang-b', $plan), ['borang_b_date' => '2026-11-20', 'work_started_on' => '2026-11-25'])->assertSessionHasNoErrors();

        $km = $this->km($application);
        $this->assertNotNull($km->km_permanent_at);
        $this->assertSame($plan->id, $km->km_permanent_by_application_id);
        $this->actingAs($this->planner)->get(route('perancang.show', $application))->assertSee('Kekal')->assertSee($plan->application_reference);
        $this->extend($application, '2026-11-29')->assertSessionHasErrors('approved_on', null, 'km');
        $this->assertTrue(AuditLog::query()->where('event', 'km_made_permanent')->where('auditable_id', $application->id)->exists());
    }

    public function test_borang_b_after_the_km_expired_does_not_make_it_permanent(): void
    {
        $application = $this->pkm();
        $this->issue($application, '2025-01-10');
        $plan = $this->plan();
        $this->actingAs($this->builder)->post(route('bangunan.pkm-link', $plan), ['pkm_reference' => 'MBSP/70/39/1']);

        $this->actingAs($this->builder)->post(route('bangunan.borang-b', $plan), ['borang_b_date' => '2026-02-01', 'work_started_on' => '2026-02-10'])->assertSessionHasNoErrors();

        $this->assertNull($this->km($application)->km_permanent_at);
        $this->actingAs($this->builder)->get(route('bangunan.show', $plan))->assertSee('KM telah tamat tempoh sebelum tarikh Borang B');
        $this->actingAs($this->planner)->get(route('perancang.show', $application))->assertSee('KM telah tamat tempoh sebelum tarikh Borang B');
    }

    public function test_a_km_without_validity_or_with_borang_b_before_issue_is_never_made_permanent(): void
    {
        $untracked = $this->pkm('MBSP/70/39/1');
        $plan = $this->plan();
        $this->actingAs($this->builder)->post(route('bangunan.pkm-link', $plan), ['pkm_reference' => 'MBSP/70/39/1']);
        $this->actingAs($this->builder)->post(route('bangunan.borang-b', $plan), ['borang_b_date' => '2026-11-20', 'work_started_on' => '2026-11-25']);
        $this->assertNull($this->km($untracked)->km_permanent_at, 'no issue date recorded');

        $early = $this->pkm('MBSP/70/39/2');
        $this->issue($early, '2026-11-25');
        $second = $this->plan();
        $this->actingAs($this->builder)->post(route('bangunan.pkm-link', $second), ['pkm_reference' => 'MBSP/70/39/2']);
        $this->actingAs($this->builder)->post(route('bangunan.borang-b', $second), ['borang_b_date' => '2026-11-20', 'work_started_on' => '2026-11-25']);
        $this->assertNull($this->km($early)->km_permanent_at, 'Borang B before the KM was issued');
    }

    public function test_a_plan_cannot_link_to_a_pkm_in_another_district(): void
    {
        $this->pkm('MBSP/70/39/1');
        $pkmId = Application::query()->where('base_file_reference', 'MBSP/70/39/1')->value('id');
        DB::table('core.sites')->whereIn('id', DB::table('application_sites')->where('application_id', $pkmId)->pluck('site_id'))->update(['district' => 'Seberang Perai Utara']);
        DB::table('core.lots')->whereIn('id', DB::table('application_lots')->where('application_id', $pkmId)->pluck('lot_id'))->update(['district' => 'Seberang Perai Utara']);
        $plan = $this->plan();

        $this->actingAs($this->builder)->post(route('bangunan.pkm-link', $plan), ['pkm_reference' => 'MBSP/70/39/1'])->assertSessionHasErrors('pkm_reference', null, 'km');
        $this->assertNull(DB::table('bangunan.app_pb_applications')->where('application_id', $plan->id)->value('pkm_application_id'));
    }

    public function test_after_permanence_the_plan_link_and_borang_b_are_locked(): void
    {
        $application = $this->pkm('MBSP/70/39/1');
        $this->issue($application, '2026-03-01');
        $this->pkm('MBSP/70/39/2');
        $plan = $this->plan();
        $this->actingAs($this->builder)->post(route('bangunan.pkm-link', $plan), ['pkm_reference' => 'MBSP/70/39/1']);
        $this->actingAs($this->builder)->post(route('bangunan.borang-b', $plan), ['borang_b_date' => '2026-11-20', 'work_started_on' => '2026-11-25']);
        $this->assertNotNull($this->km($application)->km_permanent_at);

        $this->actingAs($this->builder)->post(route('bangunan.pkm-link', $plan), ['pkm_reference' => 'MBSP/70/39/2'])->assertSessionHasErrors('pkm_reference', null, 'km');
        $this->actingAs($this->builder)->post(route('bangunan.borang-b', $plan), ['borang_b_date' => '2026-11-21', 'work_started_on' => '2026-11-26'])->assertSessionHasErrors('borang_b_date', null, 'km');
        $this->assertSame('2026-11-20', DB::table('bangunan.app_pb_applications')->where('application_id', $plan->id)->value('borang_b_date'));
    }

    public function test_a_backdated_extension_covering_a_late_borang_b_makes_the_km_permanent(): void
    {
        $application = $this->pkm();
        $this->issue($application, '2025-01-10');
        $plan = $this->plan();
        $this->actingAs($this->builder)->post(route('bangunan.pkm-link', $plan), ['pkm_reference' => 'MBSP/70/39/1']);
        $this->actingAs($this->builder)->post(route('bangunan.borang-b', $plan), ['borang_b_date' => '2026-02-01', 'work_started_on' => '2026-02-10']);
        $this->assertNull($this->km($application)->km_permanent_at);

        $this->extend($application, '2026-01-05')->assertSessionHasNoErrors();

        $this->assertNotNull($this->km($application)->km_permanent_at);
    }

    public function test_extensions_follow_each_other_and_validity_routes_only_take_pkm(): void
    {
        $application = $this->pkm();
        $this->issue($application, '2024-01-10');
        $this->extend($application, '2025-01-05');
        $this->extend($application, '2024-12-01')->assertSessionHasErrors('approved_on', null, 'km');

        $plan = $this->plan();
        $this->issue($plan, '2026-03-01')->assertNotFound();
    }

    public function test_registration_can_link_the_pkm_and_only_building_officers_record_borang_b(): void
    {
        $application = $this->pkm();
        $payload = [
            'application_type_id' => 'PB', 'application_title' => 'Rumah teres fasa 2', 'submission_date' => '2026-10-01',
            'external_reference' => 'OSC/2026/002', 'priority' => 'normal',
            'applicant' => ['party_type' => 'organisation', 'name' => 'Pemohon Ujian', 'registration_number' => 'TEST-001'],
            'consultant' => ['party_type' => 'individual', 'name' => 'Perunding Ujian'],
            'site' => ['development_address' => 'Jalan Ujian', 'district' => 'Seberang Perai Tengah', 'mukim' => 'Mukim 11'],
            'lots' => [['lot_number' => '101']],
            'bangunan' => ['building_category' => 'Kediaman', 'building_use' => 'Rumah teres', 'pkm_reference' => 'TIADA/1'],
        ];
        $this->actingAs($this->builder)->post(route('bangunan.store'), $payload)->assertSessionHasErrors('bangunan.pkm_reference');
        $payload['bangunan']['pkm_reference'] = 'MBSP/70/39/1';
        $this->actingAs($this->builder)->post(route('bangunan.store'), $payload)->assertSessionHasNoErrors();

        $plan = Application::query()->where('title', 'Rumah teres fasa 2')->sole();
        $this->assertSame($application->id, DB::table('bangunan.app_pb_applications')->where('application_id', $plan->id)->value('pkm_application_id'));
        $this->actingAs($this->planner)->post(route('bangunan.borang-b', $plan), ['borang_b_date' => '2026-11-20', 'work_started_on' => '2026-11-25'])->assertForbidden();
    }
}

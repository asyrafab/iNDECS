<?php

namespace Tests\Feature\Osc;

use App\Enums\ApplicationStage;
use App\Enums\ApplicationStatus;
use App\Models\Application;
use App\Models\AuditLog;
use App\Models\OfficerTask;
use App\Models\User;
use App\Notifications\Perancang\PkmAssignedToPic;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\Support\PkmPayload;
use Tests\TestCase;

/** Workshop PRC-007 (ADR-433): Pra-rundingan, OSC activation, file number, district PIC rotation and timer. */
class PkmActivationTest extends TestCase
{
    use PkmPayload;
    use RefreshDatabase;

    private User $secretary;

    private User $planner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed();
        Notification::fake();
        $this->secretary = User::factory()->create(['role' => 'osc_secretary', 'department_id' => 'JPBD', 'name' => 'Setiausaha OSC']);
        $this->planner = User::query()->where('email', 'pegawai@indecs.test')->firstOrFail();
    }

    private function register(string $district = 'Seberang Perai Tengah', array $pkm = []): Application
    {
        $payload = $this->pkmPayload($pkm);
        $payload['site']['district'] = $district;
        $this->actingAs($this->planner)->post(route('perancang.store'), $payload)->assertSessionHasNoErrors();

        return Application::query()->latest('created_at')->latest('id')->firstOrFail();
    }

    private function officers(string $district, int $count): array
    {
        $officers = [];
        for ($i = 1; $i <= $count; $i++) {
            $officer = User::factory()->create(['role' => 'planning_officer', 'department_id' => 'JPBD', 'name' => "PIC {$district} {$i}"]);
            DB::table('perancang.pic_rotation_members')->insert(['district' => $district, 'user_id' => $officer->id, 'sort_order' => $i,
                'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
            $officers[] = $officer;
        }

        return $officers;
    }

    public function test_registration_waits_in_pra_rundingan_without_file_pic_or_timer(): void
    {
        $application = $this->register();

        $this->assertSame(ApplicationStage::PreConsultation, $application->current_stage);
        $this->assertNull($application->base_file_reference);
        $this->assertNull($application->assigned_to);
        $this->assertNull($application->due_date);
        $this->actingAs($this->planner)->post(route('perancang.start-review', $application))->assertSessionHas('error');
        $this->assertSame(ApplicationStage::PreConsultation, $application->fresh()->current_stage, 'completeness review waits for activation');
        $this->actingAs($this->planner)->get(route('perancang.show', $application))->assertSee('Pra-rundingan: menunggu Unit OSC');
    }

    public function test_osc_activation_numbers_the_file_assigns_the_pic_and_starts_the_timer(): void
    {
        [$pic] = $this->officers('Seberang Perai Tengah', 1);
        DB::table('applications')->insert($this->existingFile('39-75', '84'));
        $application = $this->register();

        $this->actingAs($this->secretary)->post(route('osc.applications.activate', $application), ['series' => '39-75'])
            ->assertRedirect(route('osc.applications.show', $application))->assertSessionHasNoErrors();

        $application->refresh();
        $this->assertSame('MBSP/70/39-75/85', $application->base_file_reference);
        $this->assertSame(['70', '39-75', '85'], [$application->file_department_code, $application->file_series_code, $application->file_serial_number]);
        $this->assertSame(ApplicationStage::Registration, $application->current_stage);
        $this->assertSame(ApplicationStatus::Submitted, $application->current_status);
        $this->assertSame($pic->id, $application->assigned_to);
        $this->assertSame($this->secretary->id, $application->activated_by);
        $this->assertSame(60, $application->timer_working_days);
        $this->assertNotNull($application->due_date);
        $this->assertTrue($application->due_date->greaterThan(now()->addDays(60)), '60 working days is longer than 60 calendar days');

        $task = OfficerTask::query()->where('application_id', $application->id)->firstOrFail();
        $this->assertSame([$pic->id, 'open', $application->due_date->toDateString()], [$task->assignee_id, $task->status, $task->due_date->toDateString()]);
        $this->assertDatabaseHas('stage_histories', ['application_id' => $application->id, 'action' => 'osc_activated', 'actor_id' => $this->secretary->id]);
        $this->assertTrue(AuditLog::query()->where('auditable_id', $application->id)->where('event', 'osc_activated')->exists());
        Notification::assertSentTo($pic, PkmAssignedToPic::class);

        $this->actingAs($this->secretary)->get(route('osc.applications.docket', $application))->assertOk()
            ->assertSee('MBSP/70/39-75/85')->assertSee($pic->name);
        $this->actingAs($pic)->get(route('osc.applications.docket', $application))->assertOk();
    }

    public function test_pic_rotation_cycles_in_order_per_district_and_skips_inactive_officers(): void
    {
        [$a, $b, $c] = $this->officers('Seberang Perai Utara', 3);
        [$south] = $this->officers('Seberang Perai Selatan', 1);
        DB::table('perancang.pic_rotation_members')->where('user_id', $b->id)->update(['is_active' => false]);

        $assigned = [];
        foreach (['Seberang Perai Utara', 'Seberang Perai Utara', 'Seberang Perai Selatan', 'Seberang Perai Utara'] as $district) {
            $application = $this->register($district);
            $this->actingAs($this->secretary)->post(route('osc.applications.activate', $application), ['series' => '30-36'])->assertSessionHasNoErrors();
            $assigned[] = $application->fresh()->assigned_to;
        }

        $this->assertSame([$a->id, $c->id, $south->id, $a->id], $assigned);
        $this->assertSame(['1', '2', '3', '4'], Application::query()->where('file_series_code', '30-36')
            ->orderBy('activated_at')->orderBy('file_serial_number')->pluck('file_serial_number')->all(), 'serials are shared across districts in one series');
    }

    public function test_longest_timer_of_category_and_add_ons_applies(): void
    {
        $this->officers('Seberang Perai Tengah', 1);
        DB::table('perancang.timer_settings')->where(['scope' => 'category', 'code' => 'Pembangunan Baharu'])->update(['working_days' => 40]);
        DB::table('perancang.timer_settings')->where(['scope' => 'addon', 'code' => 'pecah_sempadan'])->update(['working_days' => 75]);
        $application = $this->register(pkm: ['additional_applications' => ['pecah_sempadan']]);

        $this->actingAs($this->secretary)->post(route('osc.applications.activate', $application), ['series' => 'T44']);

        $this->assertSame(75, $application->fresh()->timer_working_days);
        $this->assertSame('MBSP/70/T44/1', $application->fresh()->base_file_reference);
    }

    public function test_activation_is_refused_without_permission_twice_or_with_no_district_officer(): void
    {
        $application = $this->register('Seberang Perai Selatan');

        $this->actingAs($this->planner)->post(route('osc.applications.activate', $application), ['series' => '39-75'])->assertForbidden();
        $this->actingAs($this->secretary)->post(route('osc.applications.activate', $application), ['series' => '39-75'])
            ->assertSessionHasErrors('district');
        $this->actingAs($this->secretary)->post(route('osc.applications.activate', $application), ['series' => 'not a series'])
            ->assertSessionHasErrors('series');
        $this->assertSame(ApplicationStage::PreConsultation, $application->fresh()->current_stage);
        $this->assertDatabaseCount('core.officer_tasks', 0);

        $this->officers('Seberang Perai Selatan', 1);
        $this->actingAs($this->secretary)->post(route('osc.applications.activate', $application), ['series' => '39-75'])->assertSessionHasNoErrors();
        $this->actingAs($this->secretary)->post(route('osc.applications.activate', $application), ['series' => '39-75'])
            ->assertSessionHasErrors('series');
        $this->assertSame('MBSP/70/39-75/1', $application->fresh()->base_file_reference);
    }

    public function test_settings_manage_rotation_and_timers(): void
    {
        $admin = User::factory()->create(['role' => 'system_admin', 'department_id' => 'JPBD']);
        [$one, $two] = [User::factory()->create(['role' => 'planning_officer', 'department_id' => 'JPBD']), User::factory()->create(['role' => 'planning_officer', 'department_id' => 'JPBD'])];

        $this->actingAs($admin)->put(route('perancang.settings.rotation', 'tengah'), ['add_user_id' => $one->id])->assertRedirect();
        $this->actingAs($admin)->put(route('perancang.settings.rotation', 'tengah'), [
            'members' => [['user_id' => $one->id, 'sort_order' => 1, 'is_active' => 1]], 'add_user_id' => $two->id,
        ])->assertSessionHasNoErrors();
        $this->assertSame([$one->id, $two->id], DB::table('perancang.pic_rotation_members')->where('district', 'Seberang Perai Tengah')
            ->orderBy('sort_order')->pluck('user_id')->map(fn ($id) => (int) $id)->all());
        $this->actingAs($admin)->put(route('perancang.settings.rotation', 'tengah'), [
            'members' => [['user_id' => $one->id, 'sort_order' => 0, 'is_active' => 1], ['user_id' => $two->id, 'sort_order' => 1, 'is_active' => 1]], 'remove' => $one->id,
        ])->assertSessionHasNoErrors();
        $this->assertSame([$two->id], DB::table('perancang.pic_rotation_members')->where('district', 'Seberang Perai Tengah')->pluck('user_id')->map(fn ($id) => (int) $id)->all());

        $timer = DB::table('perancang.timer_settings')->where(['scope' => 'category', 'code' => 'Pembangunan Baharu'])->first();
        $this->actingAs($admin)->put(route('perancang.settings.timers'), ['timers' => [$timer->id => ['working_days' => 45, 'is_confirmed' => 1]]])->assertSessionHasNoErrors();
        $this->assertSame([45, true], [(int) DB::table('perancang.timer_settings')->where('id', $timer->id)->value('working_days'),
            (bool) DB::table('perancang.timer_settings')->where('id', $timer->id)->value('is_confirmed')]);
        $this->actingAs($admin)->get(route('perancang.settings.index'))->assertOk()->assertSee('Seberang Perai Tengah')->assertSee('Disahkan');

        $this->actingAs($this->planner)->get(route('perancang.settings.index'))->assertForbidden();
    }

    private function existingFile(string $series, string $serial): array
    {
        return ['id' => (string) \Illuminate\Support\Str::ulid(), 'application_type_id' => 'PKM', 'application_reference' => 'PKM/2025/09999',
            'title' => 'Rekod sedia ada', 'submission_date' => '2025-01-01', 'submission_year' => 2025, 'responsible_department_id' => 'JPBD',
            'current_stage' => 'closed', 'current_status' => 'approved', 'priority' => 'normal',
            'base_file_reference' => "MBSP/70/{$series}/{$serial}", 'file_department_code' => '70', 'file_series_code' => $series,
            'file_serial_number' => $serial, 'created_at' => now(), 'updated_at' => now()];
    }
}

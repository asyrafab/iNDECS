<?php

namespace Tests\Feature\Osc;

use App\Models\Application;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Workshop OSC-001 (ADR-433): OSC retrieves every development application record, read-only. */
class OscApplicationRegisterTest extends TestCase
{
    use RefreshDatabase;

    private User $secretary;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed();
        $this->secretary = User::factory()->create(['role' => 'osc_secretary', 'department_id' => 'JPBD']);
        foreach ([['PKM', 'JPBD', 'Cadangan perumahan Bukit Tengah', 'pre_consultation', 'Seberang Perai Tengah'],
            ['PB', 'JBANG', 'Cadangan kilang Perai', 'registration', 'Seberang Perai Tengah'],
            ['PKT', 'JKEJ', 'Kerja tanah Nibong Tebal', 'technical_check', 'Seberang Perai Selatan'],
            ['PL', 'JLAND', 'Pelan landskap Butterworth', 'decision', 'Seberang Perai Utara']] as $i => [$type, $department, $title, $stage, $district]) {
            $id = (string) Str::ulid();
            DB::table('applications')->insert(['id' => $id, 'application_type_id' => $type, 'application_reference' => "{$type}/2026/0000".($i + 1),
                'title' => $title, 'submission_date' => '2026-11-0'.($i + 1), 'submission_year' => 2026, 'responsible_department_id' => $department,
                'current_stage' => $stage, 'current_status' => 'submitted', 'priority' => 'normal', 'created_at' => now(), 'updated_at' => now()]);
            if ($type === 'PKM') {
                DB::table('perancang.app_pkm_applications')->insert(['application_id' => $id, 'permission_category' => 'Pembangunan Baharu',
                    'permission_type' => 'Kebenaran Merancang Penuh', 'existing_land_use' => 'Pertanian', 'proposed_land_use' => 'Perumahan',
                    'created_at' => now(), 'updated_at' => now()]);
            }
            $site = (string) Str::ulid();
            DB::table('sites')->insert(['id' => $site, 'development_address' => $title, 'district' => $district, 'mukim' => 'Mukim 1', 'state' => 'Pulau Pinang',
                'created_at' => now(), 'updated_at' => now()]);
            DB::table('application_sites')->insert(['application_id' => $id, 'site_id' => $site, 'is_primary' => true, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function test_osc_sees_every_department_and_can_filter(): void
    {
        $this->actingAs($this->secretary)->get(route('osc.applications.index'))->assertOk()
            ->assertSee('Cadangan perumahan Bukit Tengah')->assertSee('Cadangan kilang Perai')
            ->assertSee('Kerja tanah Nibong Tebal')->assertSee('Pelan landskap Butterworth')
            ->assertSee('1 permohonan PKM menunggu pengaktifan');

        $this->actingAs($this->secretary)->get(route('osc.applications.index', ['department' => 'JKEJ']))
            ->assertSee('Kerja tanah Nibong Tebal')->assertDontSee('Cadangan kilang Perai');
        $this->actingAs($this->secretary)->get(route('osc.applications.index', ['district' => 'Seberang Perai Utara']))
            ->assertSee('Pelan landskap Butterworth')->assertDontSee('Cadangan perumahan Bukit Tengah');
        $this->actingAs($this->secretary)->get(route('osc.applications.index', ['queue' => 'pra-rundingan']))
            ->assertSee('Cadangan perumahan Bukit Tengah')->assertDontSee('Pelan landskap Butterworth');
        $this->actingAs($this->secretary)->get(route('osc.applications.index', ['search' => 'kilang']))
            ->assertSee('Cadangan kilang Perai')->assertDontSee('Kerja tanah Nibong Tebal');
    }

    public function test_osc_opens_a_read_only_summary_without_department_access(): void
    {
        $building = Application::query()->where('application_type_id', 'PB')->firstOrFail();

        $this->actingAs($this->secretary)->get(route('osc.applications.show', $building))->assertOk()
            ->assertSee('Cadangan kilang Perai')->assertSee('Seberang Perai Tengah')
            ->assertDontSee('Buka rekod jabatan')->assertDontSee('Aktifkan');
        $this->actingAs($this->secretary)->get(route('bangunan.show', $building))->assertForbidden();
    }

    public function test_the_register_exports_to_excel(): void
    {
        $this->actingAs($this->secretary)->get(route('osc.applications.export', ['department' => 'JLAND']))
            ->assertOk()->assertDownload();
    }

    public function test_department_officers_without_the_permission_cannot_open_the_register(): void
    {
        $planner = User::query()->where('email', 'pegawai@indecs.test')->firstOrFail();

        $this->actingAs($planner)->get(route('osc.applications.index'))->assertForbidden();
        $this->actingAs($planner)->get(route('osc.applications.show', Application::query()->firstOrFail()))->assertForbidden();
        $this->actingAs($planner)->get(route('perancang.index'))->assertDontSee('Daftar permohonan OSC');
        $this->actingAs($this->secretary)->get(route('osc.applications.index'))->assertSee('href="'.route('osc.applications.index').'"', false);
    }
}

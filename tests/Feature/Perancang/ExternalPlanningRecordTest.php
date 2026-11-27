<?php

namespace Tests\Feature\Perancang;

use App\Models\Application;
use App\Models\AuditLog;
use App\Models\ExternalPlanningRecord;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Workshop PRC-006: Rundingan Seksyen 20A and Pengecualian PKM kept outside the PKM workflow. */
class ExternalPlanningRecordTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed();
        Storage::fake('local');
        $this->actingAs(User::query()->firstOrFail());
    }

    private function payload(array $over = []): array
    {
        return [...[
            'kind' => 'rundingan_20a',
            'reference' => 'JPBD/20A/2026/014',
            'title' => 'Cadangan Klinik Kesihatan Kerajaan Persekutuan',
            'issuing_body' => 'Kementerian Kesihatan Malaysia',
            'decision_date' => '2026-10-02',
            'location' => 'Lot 5531, Mukim 13',
            'mukim' => 'Mukim 13',
            'notes' => 'Ulasan rundingan dikemukakan kepada PBN.',
        ], ...$over];
    }

    public function test_an_officer_records_a_20a_consultation_with_its_letter(): void
    {
        $response = $this->post(route('perancang.external.store'), $this->payload([
            'letter' => UploadedFile::fake()->create('surat-20a.pdf', 120, 'application/pdf'),
        ]));

        $record = ExternalPlanningRecord::query()->firstOrFail();
        $response->assertRedirect(route('perancang.external.show', $record));
        $this->assertSame('rundingan_20a', $record->kind);
        $this->assertSame('surat-20a.pdf', $record->letter_original_name);
        Storage::disk('local')->assertExists($record->letter_path);
        $this->assertDatabaseCount('applications', 0);
        $this->assertTrue(AuditLog::query()->where('auditable_id', $record->id)->where('event', 'created')->exists());

        $this->get(route('perancang.external.show', $record))
            ->assertOk()
            ->assertSee('Rundingan Seksyen 20A')
            ->assertSee('JPBD/20A/2026/014')
            ->assertSee('Kementerian Kesihatan Malaysia');
        $this->get(route('perancang.external.letter', $record))->assertOk()->assertDownload('surat-20a.pdf');
    }

    public function test_the_list_filters_by_kind_and_keeps_records_out_of_the_pkm_register(): void
    {
        $this->post(route('perancang.external.store'), $this->payload());
        $this->post(route('perancang.external.store'), $this->payload(['kind' => 'pengecualian_pkm', 'reference' => 'PENGECUALIAN/2026/03', 'title' => 'Pengecualian rumah ibadat']));

        $this->get(route('perancang.external.index'))->assertOk()->assertSee('JPBD/20A/2026/014')->assertSee('PENGECUALIAN/2026/03');
        $this->get(route('perancang.external.index', ['kind' => 'pengecualian_pkm']))
            ->assertOk()->assertSee('PENGECUALIAN/2026/03')->assertDontSee('JPBD/20A/2026/014');
        $this->get(route('perancang.external.index', ['search' => 'ibadat']))->assertSee('PENGECUALIAN/2026/03')->assertDontSee('JPBD/20A/2026/014');
        $this->get(route('perancang.index'))->assertOk()->assertDontSee('PENGECUALIAN/2026/03');
        $this->assertSame(0, Application::query()->count());
    }

    public function test_bad_input_is_rejected(): void
    {
        $this->post(route('perancang.external.store'), $this->payload([
            'kind' => 'rayuan', 'reference' => '', 'title' => '',
            'letter' => UploadedFile::fake()->create('virus.exe', 10, 'application/octet-stream'),
        ]))->assertSessionHasErrors(['kind', 'reference', 'title', 'letter']);

        $this->assertDatabaseCount('perancang.external_planning_records', 0);
    }

    public function test_the_same_reference_cannot_be_recorded_twice_for_a_kind(): void
    {
        $this->post(route('perancang.external.store'), $this->payload());
        $this->post(route('perancang.external.store'), $this->payload())->assertSessionHasErrors('reference');
        $this->post(route('perancang.external.store'), $this->payload(['kind' => 'pengecualian_pkm']))->assertSessionHasNoErrors();
    }

    public function test_viewing_needs_pkm_access_and_recording_needs_register_permission(): void
    {
        $this->post(route('perancang.external.store'), $this->payload());
        $record = ExternalPlanningRecord::query()->firstOrFail();

        DB::table('core.role_permissions')->where('role_id', 'planning_officer')
            ->where('permission_name', 'perancang.pkm.register')->delete();
        $officer = User::query()->where('email', 'pegawai@indecs.test')->firstOrFail();
        $this->actingAs($officer)->get(route('perancang.external.index'))->assertOk()
            ->assertDontSee('href="'.route('perancang.external.create').'"', false);
        $this->actingAs($officer)->get(route('perancang.external.show', $record))->assertOk();
        $this->actingAs($officer)->get(route('perancang.external.create'))->assertForbidden();
        $this->actingAs($officer)->post(route('perancang.external.store'), $this->payload(['reference' => 'X/1']))->assertForbidden();

        $outsider = User::factory()->create(['department_id' => 'JBANG', 'role' => 'building_officer']);
        $this->actingAs($outsider)->get(route('perancang.external.index'))->assertForbidden();
    }

    public function test_the_perancang_menu_links_the_register(): void
    {
        $this->get(route('perancang.index'))->assertOk()
            ->assertSee('Rekod luar MBSP')
            ->assertSee('href="'.route('perancang.external.index').'"', false);
    }
}

<?php

namespace Tests\Feature\Perancang;

use App\Models\Application;
use App\Models\AuditLog;
use App\Models\DocumentRequirement;
use App\Models\User;
use App\Services\Perancang\PkmDetailFields;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\PkmPayload;
use Tests\TestCase;

/** Workshop PRC-002: add-on applications, Penyerahan Hak and optional detail sections. */
class PkmRegistrationDetailsTest extends TestCase
{
    use PkmPayload;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed();
        $this->actingAs(User::query()->firstOrFail());
    }

    public function test_registration_stays_valid_without_any_detail_section(): void
    {
        $this->post(route('perancang.store'), $this->pkmPayload())->assertRedirect()->assertSessionHasNoErrors();

        $application = Application::query()->firstOrFail();
        $this->assertSame([], $application->pkm->additional_applications ?? []);
        $this->get(route('perancang.show', $application))
            ->assertOk()
            ->assertSee('Butiran belum diisi')
            ->assertSee('Perihal tanah')
            ->assertSee('href="'.route('perancang.details.edit', $application).'"', false);
    }

    public function test_add_ons_and_detail_sections_are_saved_at_registration(): void
    {
        $this->post(route('perancang.store'), $this->pkmPayload([
            'additional_applications' => ['pecah_sempadan', 'nama_taman_jalan'],
        ], [
            'details' => [
                'developer_company_name' => 'Pemaju Seberang Sdn. Bhd.',
                'developer_ssm_number' => '202601234567',
                'developer_form49_ref' => 'F49/2026/88',
                'developer_registered_address' => 'Perai, Pulau Pinang',
                'land_owner_type' => 'syarikat',
                'land_owners_text' => 'Pemaju Seberang Sdn. Bhd. (geran GRN 1234)',
                'land_category' => 'Bangunan',
                'declared_parliament' => 'P.045 Bukit Mertajam',
                'declared_dun' => 'N.13 Berapit',
                'local_plan_zoning' => 'Perumahan',
                'gdv_amount' => '125000000.50',
                'car_parking_required' => '240',
                'car_parking_provided' => '250',
                'development_charge_amount' => '350000',
                'development_charge_basis' => 'Pertambahan kepadatan 10 unit/ekar',
            ],
            'directors' => [
                ['name' => 'Tan Ah Kow', 'address' => 'Bukit Mertajam'],
                ['name' => '', 'address' => ''],
            ],
            'facilities' => [
                ['name' => 'Surau', 'facility_type' => 'kemudahan_awam', 'units_provided' => '1', 'area_text' => '0.2 ekar'],
            ],
        ]))->assertRedirect()->assertSessionHasNoErrors();

        $pkm = Application::query()->firstOrFail()->pkm->fresh(['facilities']);
        $this->assertSame(['pecah_sempadan', 'nama_taman_jalan'], $pkm->additional_applications);
        $this->assertSame('F49/2026/88', $pkm->developer_form49_ref);
        $this->assertSame('syarikat', $pkm->land_owner_type);
        $this->assertSame('125000000.50', $pkm->gdv_amount);
        $this->assertSame(250, $pkm->car_parking_provided);
        $this->assertSame('350000.00', $pkm->development_charge_amount);
        $this->assertSame([['name' => 'Tan Ah Kow', 'address' => 'Bukit Mertajam']], $pkm->developer_director_list);
        $this->assertSame(['Surau'], $pkm->facilities->pluck('name')->all());

        $this->get(route('perancang.show', $pkm->application_id))
            ->assertOk()
            ->assertSee('Pecah Sempadan')
            ->assertSee('Nama Taman &amp; Jalan', false)
            ->assertSee('F49/2026/88')
            ->assertSee('Tan Ah Kow')
            ->assertSee('Syarikat')
            ->assertSee('RM 350,000.00');

        $columns = app(\App\Services\ApplicationExportColumns::class);
        $wanted = collect($columns->columns('perancang'))->only(['pkm_additional_applications_text', 'pkm_directors_text', 'pkm_land_owner_type_text'])->all();
        $this->assertSame(['Pecah Sempadan; Nama Taman & Jalan', 'Tan Ah Kow — Bukit Mertajam', 'Syarikat'],
            $columns->values(Application::query()->firstOrFail()->load('pkm'), $wanted));
    }

    public function test_unknown_add_ons_and_bad_values_are_rejected(): void
    {
        $this->post(route('perancang.store'), $this->pkmPayload([
            'additional_applications' => ['pecah_sempadan', 'tukar_syarat_bogus'],
        ], ['details' => ['land_owner_type' => 'kerajaan', 'gdv_amount' => '-5']]))
            ->assertSessionHasErrors(['pkm.additional_applications.1', 'details.land_owner_type', 'details.gdv_amount']);

        $this->assertDatabaseCount('applications', 0);
    }

    public function test_penyerahan_hak_needs_the_original_km_and_both_parties(): void
    {
        $payload = $this->pkmPayload(['permission_category' => 'Penyerahan Hak Kebenaran Merancang']);
        $this->post(route('perancang.store'), $payload)
            ->assertSessionHasErrors(['details.related_km_reference', 'details.assignor_name', 'details.assignee_name']);

        $payload['details'] = ['related_km_reference' => 'PKM/2023/00412', 'assignor_name' => 'Syarikat Asal Sdn. Bhd.', 'assignee_name' => 'Syarikat Baharu Sdn. Bhd.'];
        $this->post(route('perancang.store'), $payload)->assertRedirect()->assertSessionHasNoErrors();

        $this->get(route('perancang.show', Application::query()->firstOrFail()))
            ->assertSee('Penyerahan hak')
            ->assertSee('Syarikat Asal Sdn. Bhd.')
            ->assertSee('PKM/2023/00412');
    }

    public function test_details_can_be_completed_later_and_the_change_is_audited(): void
    {
        $this->post(route('perancang.store'), $this->pkmPayload());
        $application = Application::query()->firstOrFail();
        $application->pkm->update(['developer_directors' => 'Imported free text', 'land_category' => 'Pertanian']);
        $facility = $application->pkm->facilities()->create(['facility_type' => 'tlk', 'name' => 'Imported TLK', 'units_required' => 10, 'units_provided' => 12, 'phase' => 'Fasa 1']);

        $this->get(route('perancang.details.edit', $application))
            ->assertOk()
            ->assertSee('Kemaskini butiran permohonan')
            ->assertSee('>Pertanian</textarea>', false)
            ->assertSee('Imported TLK');

        $this->put(route('perancang.details.update', $application), [
            'pkm' => ['additional_applications' => ['tukarguna']],
            'details' => ['land_category' => 'Bangunan', 'site_condition' => 'Tanah kosong'],
            'directors' => [['name' => 'Lim Mei Ling', 'address' => 'Butterworth']],
            'facilities' => [
                ['id' => $facility->id, 'name' => 'TLK Awam', 'facility_type' => 'tlk', 'units_required' => '10', 'units_provided' => '14', 'phase' => 'Fasa 1'],
                ['name' => 'Taman permainan', 'facility_type' => 'kawasan_lapang'],
            ],
        ])->assertRedirect(route('perancang.show', $application))->assertSessionHasNoErrors();

        $pkm = $application->pkm->fresh(['facilities']);
        $this->assertSame(['tukarguna'], $pkm->additional_applications);
        $this->assertSame('Bangunan', $pkm->land_category);
        $this->assertSame('Imported free text', $pkm->developer_directors, 'imported text is kept');
        $this->assertSame(['TLK Awam', 'Taman permainan'], $pkm->facilities->pluck('name')->all());
        $this->assertSame($facility->id, $pkm->facilities->first()->id, 'existing rows are updated in place');
        $this->assertSame(14, $pkm->facilities->first()->units_provided);

        $audit = AuditLog::query()->where('auditable_id', $application->id)->where('event', 'pkm_details_updated')->firstOrFail();
        $this->assertSame('Pertanian', $audit->before_values['land_category']);
        $this->assertSame('Bangunan', $audit->after_values['land_category']);
        $this->assertArrayNotHasKey('declared_dun', $audit->after_values, 'only changed fields are audited');
    }

    public function test_removing_a_facility_on_edit_deletes_only_that_row(): void
    {
        $this->post(route('perancang.store'), $this->pkmPayload());
        $application = Application::query()->firstOrFail();
        $keep = $application->pkm->facilities()->create(['facility_type' => 'tlk', 'name' => 'Kekal']);
        $application->pkm->facilities()->create(['facility_type' => 'tlk', 'name' => 'Buang']);

        $this->put(route('perancang.details.update', $application), [
            'facilities' => [['id' => $keep->id, 'name' => 'Kekal', 'facility_type' => 'tlk']],
        ])->assertSessionHasNoErrors();

        $this->assertSame(['Kekal'], $application->pkm->facilities()->pluck('name')->all());
    }

    public function test_a_facility_id_from_another_application_is_rejected(): void
    {
        $this->post(route('perancang.store'), $this->pkmPayload());
        $this->post(route('perancang.store'), $this->pkmPayload());
        [$first, $second] = Application::query()->orderBy('application_reference')->get()->all();
        $foreign = $second->pkm->facilities()->create(['facility_type' => 'tlk', 'name' => 'Milik lain']);

        $this->put(route('perancang.details.update', $first), [
            'facilities' => [['id' => $foreign->id, 'name' => 'Rampas', 'facility_type' => 'tlk']],
        ])->assertSessionHasErrors('facilities.0.id');

        $this->assertSame('Milik lain', $foreign->fresh()->name);
    }

    public function test_officers_without_register_permission_cannot_edit_details(): void
    {
        $this->post(route('perancang.store'), $this->pkmPayload());
        $application = Application::query()->firstOrFail();
        DB::table('core.role_permissions')->where('role_id', 'planning_officer')
            ->where('permission_name', 'perancang.pkm.register')->delete();
        $officer = User::query()->where('email', 'pegawai@indecs.test')->firstOrFail();

        $this->actingAs($officer)->get(route('perancang.details.edit', $application))->assertForbidden();
        $this->actingAs($officer)->put(route('perancang.details.update', $application), ['details' => ['land_category' => 'X']])->assertForbidden();
        $this->actingAs($officer)->get(route('perancang.show', $application))->assertOk()
            ->assertDontSee('href="'.route('perancang.details.edit', $application).'"', false);
    }

    public function test_values_longer_than_their_column_are_rejected_not_crashed(): void
    {
        $this->post(route('perancang.store'), $this->pkmPayload([], ['details' => [
            'developer_ssm_number' => str_repeat('1', 120),
            'density_allowed_without_charge' => str_repeat('a', 90),
            'plot_ratio_allowed_with_charge' => str_repeat('b', 70),
            'declared_dun' => str_repeat('c', 110),
        ], 'facilities' => [['name' => 'Surau', 'units_provided' => '3000000000']]]))
            ->assertSessionHasErrors(['details.developer_ssm_number', 'details.density_allowed_without_charge',
                'details.plot_ratio_allowed_with_charge', 'details.declared_dun', 'facilities.0.units_provided']);
        $this->assertDatabaseCount('applications', 0);
    }

    public function test_a_blank_added_facility_row_is_ignored(): void
    {
        $this->post(route('perancang.store'), $this->pkmPayload([], [
            'facilities' => [['name' => '', 'facility_type' => 'kemudahan_awam', 'units_required' => '', 'area_text' => '']],
        ]))->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(0, Application::query()->firstOrFail()->pkm->facilities()->count());
    }

    public function test_saving_imported_details_unchanged_changes_nothing(): void
    {
        $this->post(route('perancang.store'), $this->pkmPayload());
        $application = Application::query()->firstOrFail();
        $application->pkm->update(['site_condition' => "Baris1\nBaris2", 'land_category' => str_repeat('Bangunan', 40)]);
        $facility = $application->pkm->facilities()->create(['facility_type' => 'tlk', 'name' => 'TLK', 'notes' => str_repeat('n', 2500)]);

        // What the browser posts back for the unchanged form (textareas use CRLF).
        $this->put(route('perancang.details.update', $application), [
            'details' => ['site_condition' => "Baris1\r\nBaris2", 'land_category' => str_repeat('Bangunan', 40)],
            'facilities' => [['id' => $facility->id, 'name' => 'TLK', 'facility_type' => 'tlk']],
            'facilities_present' => '1', 'directors_present' => '1',
        ])->assertRedirect(route('perancang.show', $application))->assertSessionHasNoErrors();

        $this->assertSame("Baris1\nBaris2", $application->pkm->fresh()->site_condition);
        $this->assertSame(str_repeat('n', 2500), $facility->fresh()->notes, 'notes not on the form are kept');
        $this->assertFalse(AuditLog::query()->where('event', 'pkm_details_updated')->exists());
    }

    public function test_rows_removed_before_a_validation_error_stay_removed_on_redisplay(): void
    {
        $this->post(route('perancang.store'), $this->pkmPayload([], ['directors' => [['name' => 'Dibuang', 'address' => '']]]));
        $application = Application::query()->firstOrFail();

        $this->from(route('perancang.details.edit', $application))
            ->put(route('perancang.details.update', $application), ['details' => ['gdv_amount' => '-1'], 'directors_present' => '1', 'facilities_present' => '1'])
            ->assertSessionHasErrors('details.gdv_amount');
        $this->get(route('perancang.details.edit', $application))->assertOk()->assertDontSee('value="Dibuang"', false);
    }

    public function test_supporting_documents_are_offered_as_optional_pkm_documents(): void
    {
        $codes = DocumentRequirement::query()->where('application_type_id', 'PKM')->where('is_required', false)
            ->with('documentType')->get()->pluck('documentType.code')->all();

        foreach (['support_letter', 'special_approval_letter', 'impact_assessment', 'water_supply_approval'] as $code) {
            $this->assertContains($code, $codes);
        }
    }

    public function test_every_detail_field_is_fillable_and_listed_once(): void
    {
        $fields = app(PkmDetailFields::class)->fieldNames();
        $this->assertSame($fields, array_values(array_unique($fields)));
        $this->assertEmpty(array_diff($fields, (new \App\Models\PkmApplication)->getFillable()));
    }
}

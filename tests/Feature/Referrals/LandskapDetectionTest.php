<?php

namespace Tests\Feature\Referrals;

use App\Models\Application;
use App\Models\DepartmentReferral;
use App\Models\PkmCondition;
use App\Models\PkmFacility;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Support\PkmPayload;
use Tests\TestCase;

/** Workshop LSK-002 (Wave 3): Landskap words in an application raise an alert; the officer confirms. */
class LandskapDetectionTest extends TestCase
{
    use PkmPayload;
    use RefreshDatabase;

    private User $planner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed();
        Notification::fake();
        $this->planner = User::query()->where('email', 'pegawai@indecs.test')->firstOrFail();
    }

    private function pkm(string $description = 'Cadangan 120 unit kediaman berserta kemudahan.'): Application
    {
        $this->actingAs($this->planner)->post(route('perancang.store'), $this->pkmPayload([], ['application_description' => $description]))
            ->assertSessionHasNoErrors();

        return Application::query()->latest('created_at')->latest('id')->firstOrFail();
    }

    private function show(Application $application)
    {
        return $this->actingAs($this->planner)->get(route('perancang.show', $application))->assertOk();
    }

    public function test_landskap_words_raise_an_alert_naming_them(): void
    {
        $application = $this->pkm('Cadangan kediaman. Tapak melibatkan penebangan pokok dan perlebaran jalan.');

        $this->show($application)->assertSee('Perlu rujukan Landskap')->assertSee('perlebaran jalan')->assertSee('pokok')->assertSee('penebangan')
            ->assertSee('Rujuk kepada Landskap');
    }

    public function test_no_alert_without_whole_words_or_from_fixed_codes(): void
    {
        $application = $this->pkm('Cadangan di Taman Pokokasa berhampiran Jalan Landskapindah.');
        PkmFacility::query()->create(['application_id' => $application->id, 'facility_type' => 'kawasan_lapang', 'name' => 'Padang permainan', 'sort_order' => 1]);

        $this->show($application)->assertDontSee('Perlu rujukan Landskap');
    }

    public function test_conditions_and_facility_names_are_scanned(): void
    {
        $application = $this->pkm();
        PkmCondition::query()->create(['application_id' => $application->id, 'source' => 'km', 'condition_number' => '7', 'condition_text' => 'Pemaju hendaklah menanggung kos ubah tanam pokok sedia ada.']);

        $this->show($application)->assertSee('Perlu rujukan Landskap')->assertSee('ubah tanam');
    }

    public function test_referring_from_the_alert_records_the_words_and_silences_it(): void
    {
        $application = $this->pkm('Tapak melibatkan pokok sedia ada.');

        $this->actingAs($this->planner)->post(route('referrals.store', $application), [
            'to_department_id' => 'JLAND', 'reason' => 'Dikesan: pokok', 'from_detection' => 1,
        ])->assertSessionHasNoErrors();

        $referral = DepartmentReferral::query()->sole();
        $this->assertSame(['detection', ['pokok']], [$referral->trigger, $referral->matched_terms]);
        $this->show($application)->assertDontSee('Perlu rujukan Landskap');
    }

    public function test_dismissing_holds_until_the_matched_text_changes(): void
    {
        $application = $this->pkm('Tapak melibatkan pokok sedia ada.');
        $shown = app(\App\Services\Referrals\ReferralDetector::class)->detect($application, 'JLAND')['fingerprint'];
        $this->actingAs($this->planner)->post(route('referrals.dismiss', $application), ['fingerprint' => $shown])->assertSessionHasNoErrors();
        $this->show($application)->assertDontSee('Perlu rujukan Landskap');

        $application->forceFill(['description' => 'Tapak melibatkan pokok sedia ada dan perlebaran jalan.'])->save();
        $this->show($application)->assertSee('Perlu rujukan Landskap')->assertSee('perlebaran jalan');
    }

    public function test_a_reply_covers_the_text_it_was_sent_for(): void
    {
        $application = $this->pkm('Tapak melibatkan pokok sedia ada.');
        $this->actingAs($this->planner)->post(route('referrals.store', $application), ['to_department_id' => 'JLAND', 'reason' => 'Semak pokok', 'from_detection' => 1]);
        $referral = DepartmentReferral::query()->sole();
        $landskap = User::factory()->create(['role' => 'landscape_officer', 'department_id' => 'JLAND']);
        $this->actingAs($landskap)->post(route('referrals.reply', $referral), ['position' => 'tidak_berkaitan'])->assertSessionHasNoErrors();

        $this->show($application)->assertDontSee('Perlu rujukan Landskap');
        PkmCondition::query()->create(['application_id' => $application->id, 'source' => 'km', 'condition_number' => '9', 'condition_text' => 'Perlebaran jalan 20 kaki.']);
        $this->show($application)->assertSee('Perlu rujukan Landskap');
    }

    public function test_a_bangunan_plan_is_checked_against_its_pkm_conditions(): void
    {
        $pkm = $this->pkm();
        $pkm->forceFill(['base_file_reference' => 'MBSP/70/39/1'])->save();
        PkmCondition::query()->create(['application_id' => $pkm->id, 'source' => 'km', 'condition_number' => '3', 'condition_text' => 'Rizab perlebaran jalan hendaklah diserahkan.']);

        $builder = User::factory()->create(['department_id' => 'JBANG', 'role' => 'building_officer']);
        $this->actingAs($builder)->post(route('bangunan.store'), [
            'application_type_id' => 'PBK', 'application_title' => 'Ubahsuai rumah kedai', 'submission_date' => '2026-10-01',
            'external_reference' => 'OSC/2026/001', 'priority' => 'normal',
            'applicant' => ['party_type' => 'organisation', 'name' => 'Pemohon Ujian', 'registration_number' => 'TEST-001'],
            'consultant' => ['party_type' => 'individual', 'name' => 'Perunding Ujian'],
            'site' => ['development_address' => 'Jalan Ujian', 'district' => 'Seberang Perai Tengah', 'mukim' => 'Mukim 11'],
            'lots' => [['lot_number' => '101']],
            'bangunan' => ['building_category' => 'Komersial', 'building_use' => 'Kedai', 'number_of_storeys' => 2, 'gross_floor_area' => 100.5],
        ])->assertSessionHasNoErrors();
        $plan = Application::query()->where('application_type_id', 'PBK')->sole();
        $this->actingAs($builder)->get(route('bangunan.show', $plan))->assertOk()->assertDontSee('Perlu rujukan Landskap');

        $plan->forceFill(['base_file_reference' => 'MBSP/70/39/1'])->save();
        $this->actingAs($builder)->get(route('bangunan.show', $plan))->assertOk()
            ->assertSee('Perlu rujukan Landskap')->assertSee('perlebaran jalan')->assertSee('Syarat KM berkaitan');
    }

    public function test_dismissing_only_covers_the_text_that_was_shown(): void
    {
        $application = $this->pkm('Tapak melibatkan pokok sedia ada.');
        $shown = app(\App\Services\Referrals\ReferralDetector::class)->detect($application, 'JLAND')['fingerprint'];
        $application->forceFill(['description' => 'Tapak melibatkan pokok dan perlebaran jalan.'])->save();

        $this->actingAs($this->planner)->post(route('referrals.dismiss', $application), ['fingerprint' => $shown]);

        $this->show($application)->assertSee('Perlu rujukan Landskap')->assertSee('perlebaran jalan');
    }

    public function test_decided_or_closed_applications_raise_no_alert(): void
    {
        $application = $this->pkm('Tapak melibatkan pokok sedia ada.');
        foreach (['approved', 'rejected', 'withdrawn', 'closed'] as $status) {
            $application->forceFill(['current_status' => $status])->save();
            $this->show($application)->assertDontSee('Perlu rujukan Landskap');
        }
        $application->forceFill(['current_status' => 'in_review'])->save();
        $this->show($application)->assertSee('Perlu rujukan Landskap');
    }

    public function test_landskap_records_and_people_who_cannot_send_see_no_alert(): void
    {
        $application = $this->pkm('Tapak melibatkan pokok sedia ada.');
        $reader = User::factory()->create(['role' => 'planning_officer', 'department_id' => 'JPBD']);
        \Illuminate\Support\Facades\DB::table('core.role_permissions')->where('role_id', 'planning_officer')->where('permission_name', 'core.referrals.send')->delete();

        $this->actingAs($reader)->get(route('perancang.show', $application))->assertOk()->assertDontSee('Perlu rujukan Landskap');
    }
}

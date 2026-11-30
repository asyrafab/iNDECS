<?php

namespace Tests\Feature\Referrals;

use App\Models\Application;
use App\Models\AuditLog;
use App\Models\DepartmentReferral;
use App\Models\User;
use App\Notifications\Referrals\ReferralReplied;
use App\Notifications\Referrals\ReferralSent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Support\PkmPayload;
use Tests\TestCase;

/** Workshop LSK-001 (Wave 3): any department refers an application to another and gets a reply. */
class DepartmentReferralTest extends TestCase
{
    use PkmPayload;
    use RefreshDatabase;

    private User $planner;

    private User $landskapTengah;

    private User $landskapUtara;

    private User $landskapAll;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed();
        Notification::fake();
        $this->planner = User::query()->where('email', 'pegawai@indecs.test')->firstOrFail();
        $this->landskapTengah = User::factory()->create(['role' => 'landscape_officer', 'department_id' => 'JLAND', 'district' => 'Seberang Perai Tengah', 'name' => 'Landskap Tengah']);
        $this->landskapUtara = User::factory()->create(['role' => 'landscape_officer', 'department_id' => 'JLAND', 'district' => 'Seberang Perai Utara', 'name' => 'Landskap Utara']);
        $this->landskapAll = User::factory()->create(['role' => 'senior_landscape_officer', 'department_id' => 'JLAND', 'district' => null, 'name' => 'Landskap Kanan']);
    }

    private function pkm(string $district = 'Seberang Perai Tengah'): Application
    {
        $payload = $this->pkmPayload();
        $payload['site']['district'] = $district;
        $this->actingAs($this->planner)->post(route('perancang.store'), $payload)->assertSessionHasNoErrors();

        return Application::query()->latest('created_at')->latest('id')->firstOrFail();
    }

    private function send(Application $application, array $overrides = [], ?User $as = null)
    {
        return $this->actingAs($as ?? $this->planner)->post(route('referrals.store', $application), [
            'to_department_id' => 'JLAND', 'reason' => 'Mohon ulasan Landskap berkenaan pokok sedia ada.', 'reply_by' => '2026-12-15', ...$overrides,
        ]);
    }

    public function test_an_officer_refers_a_pkm_to_landskap_and_district_officers_are_emailed(): void
    {
        $application = $this->pkm();

        $this->send($application)->assertRedirect()->assertSessionHasNoErrors();

        $referral = DepartmentReferral::query()->sole();
        $this->assertSame(['JPBD', 'JLAND', 'menunggu', 'manual', $this->planner->id, '2026-12-15'],
            [$referral->from_department_id, $referral->to_department_id, $referral->status, $referral->trigger, $referral->requested_by, $referral->reply_by->toDateString()]);
        $this->assertTrue(AuditLog::query()->where('event', 'referral_sent')->where('auditable_id', $referral->id)->exists());
        Notification::assertSentTo([$this->landskapTengah, $this->landskapAll], ReferralSent::class);
        Notification::assertNotSentTo($this->landskapUtara, ReferralSent::class);
        $this->actingAs($this->planner)->get(route('perancang.show', $application))->assertOk()
            ->assertSee('Rujukan jabatan')->assertSee('Jabatan Landskap')->assertSee('Menunggu');
    }

    public function test_sending_is_validated(): void
    {
        $application = $this->pkm();

        $this->send($application, ['to_department_id' => 'JPBD'])->assertSessionHasErrors('to_department_id', null, 'referral');
        $this->send($application, ['to_department_id' => 'XXX'])->assertSessionHasErrors('to_department_id', null, 'referral');
        $this->send($application, ['reason' => ''])->assertSessionHasErrors('reason', null, 'referral');
        $this->send($application, ['reason' => str_repeat('a', 2001)])->assertSessionHasErrors('reason', null, 'referral');
        $this->send($application, ['reply_by' => '2020-01-01'])->assertSessionHasErrors('reply_by', null, 'referral');
        $this->send($application)->assertSessionHasNoErrors();
        $this->send($application)->assertSessionHasErrors('to_department_id', null, 'referral');
        $this->assertSame(1, DepartmentReferral::query()->count());
    }

    public function test_only_people_who_can_open_the_record_or_osc_can_send(): void
    {
        $application = $this->pkm();
        $utaraPlanner = User::factory()->create(['role' => 'planning_officer', 'department_id' => 'JPBD', 'district' => 'Seberang Perai Utara']);
        $builder = User::factory()->create(['role' => 'building_officer', 'department_id' => 'JBANG']);
        $osc = User::factory()->create(['role' => 'osc_secretary', 'department_id' => 'JPBD']);

        $this->send($application, [], $utaraPlanner)->assertForbidden();
        $this->send($application, [], $this->landskapTengah)->assertForbidden();
        $this->send($application, [], $builder)->assertForbidden();
        $this->send($application, ['to_department_id' => 'JKEJ'], $osc)->assertSessionHasNoErrors();
        $this->assertSame(['JKEJ'], DepartmentReferral::query()->pluck('to_department_id')->all());
        $this->actingAs($osc)->get(route('osc.applications.show', $application))->assertOk()->assertSee('Rujuk kepada jabatan');
    }

    public function test_landskap_sees_takes_and_answers_within_its_district(): void
    {
        $application = $this->pkm();
        $this->send($application);
        $referral = DepartmentReferral::query()->sole();

        $this->actingAs($this->landskapTengah)->get(route('referrals.index'))->assertOk()
            ->assertSee($application->title)->assertSee('Jabatan Perancang Bandar');
        $this->actingAs($this->landskapUtara)->get(route('referrals.index'))->assertOk()->assertDontSee($application->title);
        $this->actingAs($this->landskapUtara)->get(route('referrals.show', $referral))->assertNotFound();
        $this->actingAs($this->landskapTengah)->get(route('perancang.show', $application))->assertForbidden();

        $this->actingAs($this->landskapTengah)->get(route('referrals.show', $referral))->assertOk()
            ->assertSee($application->title)->assertSee('Lot 101')->assertSee('Mohon ulasan Landskap')
            ->assertDontSee(route('perancang.show', $application));

        $this->actingAs($this->landskapTengah)->post(route('referrals.take', $referral))->assertSessionHasNoErrors();
        $this->assertSame(['diambil', $this->landskapTengah->id], [$referral->fresh()->status, $referral->fresh()->taken_by]);

        $this->actingAs($this->landskapTengah)->post(route('referrals.reply', $referral), ['position' => 'disokong_bersyarat', 'comments' => ''])
            ->assertSessionHasErrors('comments');
        $this->actingAs($this->landskapUtara)->post(route('referrals.reply', $referral), ['position' => 'tiada_halangan', 'comments' => 'Ok'])->assertNotFound();
        $this->actingAs($this->landskapTengah)->post(route('referrals.reply', $referral), [
            'position' => 'disokong_bersyarat', 'comments' => 'Pokok matang perlu dikekalkan atau ditanam semula 1:2.',
        ])->assertSessionHasNoErrors();

        $referral->refresh();
        $this->assertSame(['dijawab', 'disokong_bersyarat', $this->landskapTengah->id], [$referral->status, $referral->position, $referral->replied_by]);
        Notification::assertSentTo($this->planner, ReferralReplied::class);
        $this->actingAs($this->landskapAll)->post(route('referrals.reply', $referral), ['position' => 'tidak_disokong', 'comments' => 'Ubah'])
            ->assertSessionHasErrors('referral', null, 'referral');
        $this->assertSame('disokong_bersyarat', $referral->fresh()->position);

        $this->actingAs($this->planner)->get(route('perancang.show', $application))->assertOk()
            ->assertSee('Disokong dengan syarat')->assertSee('Pokok matang perlu dikekalkan')->assertSee('Landskap Tengah');
    }

    public function test_not_relevant_needs_no_comment_and_a_new_referral_can_follow_a_reply(): void
    {
        $application = $this->pkm();
        $this->send($application);
        $referral = DepartmentReferral::query()->sole();

        $this->actingAs($this->landskapAll)->post(route('referrals.reply', $referral), ['position' => 'tidak_berkaitan', 'comments' => ''])->assertSessionHasNoErrors();
        $this->send($application)->assertSessionHasNoErrors();
        $this->assertSame(2, DepartmentReferral::query()->count());
    }

    public function test_the_sender_can_withdraw_only_an_open_referral(): void
    {
        $application = $this->pkm();
        $this->send($application);
        $referral = DepartmentReferral::query()->sole();

        $this->actingAs($this->landskapTengah)->post(route('referrals.withdraw', $referral))->assertForbidden();
        $this->actingAs($this->planner)->post(route('referrals.withdraw', $referral))->assertSessionHasNoErrors();
        $this->assertSame('ditarik_balik', $referral->fresh()->status);
        $this->actingAs($this->landskapTengah)->get(route('referrals.index'))->assertDontSee($application->title);
        $this->actingAs($this->landskapTengah)->post(route('referrals.reply', $referral), ['position' => 'tiada_halangan', 'comments' => 'Ok'])
            ->assertSessionHasErrors('referral', null, 'referral');

        $this->send($application);
        $second = DepartmentReferral::query()->where('status', 'menunggu')->sole();
        $this->actingAs($this->landskapTengah)->post(route('referrals.reply', $second), ['position' => 'tiada_halangan', 'comments' => 'Ok']);
        $this->actingAs($this->planner)->post(route('referrals.withdraw', $second))->assertSessionHasErrors('referral', null, 'referral');
        $this->assertSame('dijawab', $second->fresh()->status);
    }

    public function test_menu_badge_counts_open_referrals_to_the_users_department(): void
    {
        $this->send($this->pkm());
        $this->send($this->pkm('Seberang Perai Utara'));

        $this->actingAs($this->landskapTengah)->get(route('landskap.dashboard'))->assertOk()
            ->assertSee('Rujukan jabatan')->assertSee('data-referral-count="1"', false);
        $this->actingAs($this->landskapAll)->get(route('landskap.dashboard'))->assertSee('data-referral-count="2"', false);
        $this->actingAs($this->planner)->get(route('perancang.dashboard'))->assertDontSee('data-referral-count', false);
    }

    public function test_system_admin_sees_every_department_with_a_filter(): void
    {
        $admin = User::factory()->create(['role' => 'system_admin', 'department_id' => 'JBANG']);
        $first = $this->pkm();
        $this->send($first);
        $this->send($first, ['to_department_id' => 'JKEJ']);

        $this->actingAs($admin)->get(route('referrals.index'))->assertOk()->assertSee('Jabatan Landskap')->assertSee('Jabatan Kejuruteraan');
        $this->actingAs($admin)->get(route('referrals.index', ['jabatan' => 'JKEJ']))->assertOk()
            ->assertSee('Jabatan Kejuruteraan')->assertDontSee('<td>Jabatan Landskap</td>', false);
    }

    public function test_the_osc_export_shows_the_landskap_referral_status(): void
    {
        $application = $this->pkm();
        $this->send($application);
        $referral = DepartmentReferral::query()->sole();
        $this->actingAs($this->landskapTengah)->post(route('referrals.reply', $referral), ['position' => 'tiada_halangan', 'comments' => 'Tiada pokok terlibat.']);

        $exporter = app(\App\Services\ApplicationExportColumns::class);
        $columns = array_intersect_key($exporter->columns('osc'), array_flip(['referral_jland', 'referrals']));
        $this->assertSame(['Rujukan Landskap', 'Rujukan jabatan (semua)'], array_column(array_values($columns), 'label'));
        $loaded = Application::query()->with($exporter->relations('osc', $columns))->findOrFail($application->id);
        [$status, $all] = $exporter->values($loaded, $columns);
        $this->assertStringContainsString('Tiada halangan', $status);
        $this->assertStringContainsString('Tiada pokok terlibat.', $all);
        $this->assertArrayNotHasKey('referral_jland', $exporter->columns('perancang'));
    }

    public function test_records_without_a_site_still_reach_district_officers(): void
    {
        $application = $this->pkm();
        \Illuminate\Support\Facades\DB::table('application_lots')->where('application_id', $application->id)->delete();
        \Illuminate\Support\Facades\DB::table('application_sites')->where('application_id', $application->id)->delete();

        $this->send($application)->assertSessionHasNoErrors();

        Notification::assertSentTo([$this->landskapTengah, $this->landskapUtara, $this->landskapAll], ReferralSent::class);
        $this->actingAs($this->landskapUtara)->get(route('referrals.index'))->assertSee($application->title);
    }

    public function test_an_officer_cannot_take_over_a_referral_someone_else_holds(): void
    {
        $this->send($this->pkm());
        $referral = DepartmentReferral::query()->sole();
        $this->actingAs($this->landskapTengah)->post(route('referrals.take', $referral))->assertSessionHasNoErrors();

        $this->actingAs($this->landskapAll)->post(route('referrals.take', $referral))->assertSessionHasErrors('referral', null, 'referral');

        $this->assertSame($this->landskapTengah->id, $referral->fresh()->taken_by);
    }

    public function test_another_forms_reason_does_not_leak_into_the_referral_form(): void
    {
        $application = $this->pkm();

        $this->actingAs($this->planner)->withSession(['_old_input' => ['reason' => 'Sebab pembetulan medan lain']])
            ->get(route('perancang.show', $application))->assertOk()->assertDontSee('Sebab pembetulan medan lain');
    }

    public function test_people_without_respond_permission_have_no_inbox(): void
    {
        $public = User::factory()->create(['role' => 'planning_officer', 'department_id' => 'JPBD', 'account_type' => 'public']);

        $this->actingAs($public)->get(route('referrals.index'))->assertForbidden();
    }
}

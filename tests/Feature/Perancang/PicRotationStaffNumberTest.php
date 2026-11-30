<?php

namespace Tests\Feature\Perancang;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** ADR-433 follow-up: add PIC rotation officers by MBSP staff number through the MBSP staff directory. */
class PicRotationStaffNumberTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://mbsp-directory.test/staff';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed();
        config(['services.mbsp_staff_directory' => [
            'url' => self::URL, 'basic_username' => 'u', 'basic_password' => 'p', 'api_key' => 'k', 'api_token' => 't',
            'ca_bundle' => '', 'jpbd_department_code' => '105',
        ]]);
        $this->admin = User::factory()->create(['role' => 'system_admin', 'department_id' => 'JPBD']);
    }

    private function staff(array $overrides = []): array
    {
        return [
            'NOSTAFF' => '900525', 'NAMASTAFF' => 'NURUL AINI BINTI HASSAN', 'JAWATANSTAFF' => 'PEGAWAI PERANCANG BANDAR',
            'KODJABATANSTAFF' => '105', 'DESCJABATANSTAFF' => 'JAB PERANCANGAN PEMBANGUNAN', 'NOKPSTAFF' => '910609075153',
            'KODSTATUSGAJI' => '1', 'DESCSTATUSGAJI' => 'AKTIF', 'KUMPULANSTAFF' => 'A', 'TRKKHIDMATSTAFF' => '01-AUG-15',
            'TRKBERHENTISTAFF' => null, 'NOIC' => '910609075153', 'EMEL' => 'Nurul.Aini@mbsp.gov.my', 'KOD_JAWATAN' => 'J41',
            ...$overrides,
        ];
    }

    private function fakeDirectory(array|null $staff): void
    {
        Http::fake([self::URL => Http::response($staff ?? ['status' => 'success', 'message' => ['Endpoint executed successfully.'], 'data' => []])]);
    }

    private function members(string $district = 'Seberang Perai Tengah'): array
    {
        return DB::table('perancang.pic_rotation_members')->where('district', $district)->orderBy('sort_order')
            ->pluck('user_id')->map(fn ($id) => (int) $id)->all();
    }

    public function test_lookup_shows_the_officer_without_the_ic_number(): void
    {
        $this->fakeDirectory($this->staff());

        $response = $this->actingAs($this->admin)->post(route('perancang.settings.rotation.lookup', 'tengah'), ['staff_number' => '900525']);

        $response->assertRedirect(route('perancang.settings.index'))->assertSessionHasNoErrors();
        $lookup = session('staff_lookup');
        $this->assertSame('tengah', $lookup['district']);
        $this->assertSame('NURUL AINI BINTI HASSAN', $lookup['name']);
        $this->assertTrue($lookup['eligible']);
        $this->assertStringNotContainsString('910609075153', json_encode(session()->all()));
        Http::assertSent(fn ($request) => $request['nostaff'] === '900525' && $request['k'] === 't' && $request->hasHeader('Authorization'));

        $this->actingAs($this->admin)->get(route('perancang.settings.index'))->assertOk()
            ->assertSee('NURUL AINI BINTI HASSAN')->assertSee('PEGAWAI PERANCANG BANDAR')->assertSee('Tambah ke giliran')
            ->assertDontSee('910609075153');
    }

    public function test_adding_an_unknown_officer_registers_a_jpbd_account_and_adds_them(): void
    {
        $this->fakeDirectory($this->staff());

        $this->actingAs($this->admin)->post(route('perancang.settings.rotation.add', 'tengah'), ['staff_number' => '900525'])
            ->assertRedirect(route('perancang.settings.index'))->assertSessionHasNoErrors()->assertSessionHas('success');

        $user = User::query()->where('staff_number', '900525')->firstOrFail();
        $this->assertSame(['NURUL AINI BINTI HASSAN', 'nurul.aini@mbsp.gov.my', 'JPBD', 'planning_officer', 'staff', true, false],
            [$user->name, $user->email, $user->department_id, $user->role, $user->account_type, $user->is_active, $user->has_password]);
        $this->assertSame([$user->id], $this->members());
        $this->assertTrue(AuditLog::query()->where('event', 'staff_account_registered_from_mbsp')->where('auditable_id', $user->id)->exists());
        $this->assertStringNotContainsString('910609075153', json_encode(DB::table('users')->where('id', $user->id)->first()));
        $this->assertStringNotContainsString('910609075153', json_encode(DB::table('audit_logs')->get()));
        $this->assertStringNotContainsString('910609075153', json_encode(session()->all()));
    }

    public function test_adding_an_officer_with_a_linked_account_reuses_it(): void
    {
        $officer = User::factory()->create(['role' => 'planning_officer', 'department_id' => 'JPBD', 'staff_number' => '900525']);
        $this->fakeDirectory($this->staff());
        $count = User::query()->count();

        $this->actingAs($this->admin)->post(route('perancang.settings.rotation.add', 'tengah'), ['staff_number' => '900525'])->assertSessionHasNoErrors();

        $this->assertSame($count, User::query()->count());
        $this->assertSame([$officer->id], $this->members());
    }

    public function test_officers_from_another_mbsp_department_are_refused(): void
    {
        $this->fakeDirectory($this->staff(['KODJABATANSTAFF' => '112', 'DESCJABATANSTAFF' => 'JAB PELESENAN']));

        $this->actingAs($this->admin)->post(route('perancang.settings.rotation.add', 'tengah'), ['staff_number' => '900525'])
            ->assertSessionHasErrors('staff_number');

        $this->assertSame([], $this->members());
        $this->assertFalse(User::query()->where('staff_number', '900525')->exists());
    }

    public function test_officers_who_are_not_active_or_have_left_are_refused(): void
    {
        foreach ([['KODSTATUSGAJI' => '2', 'DESCSTATUSGAJI' => 'BERHENTI'], ['TRKBERHENTISTAFF' => '31-MAY-25'],
            ['KODSTATUSGAJI' => '1', 'DESCSTATUSGAJI' => 'BERHENTI'], ['TRKBERHENTISTAFF' => '2025-05-31'], ['TRKBERHENTISTAFF' => '31-FEB-25'],
            ['NAMASTAFF' => '']] as $overrides) {
            $this->fakeDirectory($this->staff($overrides));
            $this->actingAs($this->admin)->post(route('perancang.settings.rotation.add', 'tengah'), ['staff_number' => '900525'])
                ->assertSessionHasErrors('staff_number');
            Http::clearResolvedInstances();
        }

        $this->assertSame([], $this->members());
    }

    public function test_unknown_staff_numbers_and_unreachable_directory_are_reported(): void
    {
        $this->fakeDirectory(null);
        $this->actingAs($this->admin)->post(route('perancang.settings.rotation.add', 'tengah'), ['staff_number' => '123'])
            ->assertSessionHasErrors('staff_number');

        Http::fake([self::URL => Http::response('', 503)]);
        $this->actingAs($this->admin)->post(route('perancang.settings.rotation.lookup', 'tengah'), ['staff_number' => '900525'])
            ->assertSessionHasErrors('staff_number');

        $this->actingAs($this->admin)->post(route('perancang.settings.rotation.add', 'tengah'), ['staff_number' => 'abc'])
            ->assertSessionHasErrors('staff_number');
        $this->assertSame([], $this->members());
    }

    public function test_without_a_configured_code_the_reference_officers_department_is_used(): void
    {
        config(['services.mbsp_staff_directory.jpbd_department_code' => '', 'services.mbsp_staff_directory.reference_staff.JPBD' => '70537']);
        Http::fake([self::URL => fn ($request) => Http::response($request['nostaff'] === '70537'
            ? $this->staff(['NOSTAFF' => '70537', 'KODJABATANSTAFF' => '105', 'EMEL' => 'rujukan@mbsp.gov.my'])
            : $this->staff())]);

        // The admin is in JBANG: the department comes from the reference officer, not from the person adding.
        $outsider = User::factory()->create(['role' => 'system_admin', 'department_id' => 'JBANG']);
        $this->actingAs($outsider)->post(route('perancang.settings.rotation.add', 'tengah'), ['staff_number' => '900525'])->assertSessionHasNoErrors();
        $this->assertCount(1, $this->members());
        $this->assertFalse(User::query()->where('staff_number', '70537')->exists(), 'the reference officer is not registered');
    }

    public function test_without_a_code_or_serving_reference_officer_adding_is_refused(): void
    {
        config(['services.mbsp_staff_directory.jpbd_department_code' => '', 'services.mbsp_staff_directory.reference_staff.JPBD' => '']);
        $planner = User::factory()->create(['role' => 'senior_planning_officer', 'department_id' => 'JPBD', 'staff_number' => '700100']);
        $this->fakeDirectory($this->staff());
        $this->actingAs($planner)->post(route('perancang.settings.rotation.add', 'tengah'), ['staff_number' => '900525'])
            ->assertSessionHasErrors('staff_number');

        config(['services.mbsp_staff_directory.reference_staff.JPBD' => '70537']);
        Http::fake([self::URL => fn ($request) => Http::response($request['nostaff'] === '70537'
            ? $this->staff(['NOSTAFF' => '70537', 'DESCSTATUSGAJI' => 'BERHENTI', 'KODSTATUSGAJI' => '2'])
            : $this->staff())]);
        $this->actingAs($planner)->post(route('perancang.settings.rotation.add', 'tengah'), ['staff_number' => '900525'])
            ->assertSessionHasErrors('staff_number');
        $this->assertSame([], $this->members());
    }

    public function test_conflicting_local_accounts_are_referred_to_the_admin(): void
    {
        $this->fakeDirectory($this->staff());
        User::factory()->create(['email' => 'Nurul.Aini@MBSP.gov.my', 'staff_number' => null, 'department_id' => 'JPBD']);
        $this->actingAs($this->admin)->post(route('perancang.settings.rotation.add', 'tengah'), ['staff_number' => '900525'])
            ->assertSessionHasErrors('staff_number');

        $this->fakeDirectory($this->staff(['NOSTAFF' => '900600']));
        User::factory()->create(['staff_number' => '900600', 'department_id' => 'JBANG', 'role' => 'building_officer']);
        $this->actingAs($this->admin)->post(route('perancang.settings.rotation.add', 'tengah'), ['staff_number' => '900600'])
            ->assertSessionHasErrors('staff_number');

        $this->assertSame([], $this->members());
        $this->assertStringNotContainsString('nurul.aini@mbsp.gov.my', strtolower(json_encode(session('errors')?->all() ?? [])), 'another account email is not revealed');
    }

    public function test_when_mbsp_has_no_email_the_planner_types_the_official_one(): void
    {
        $this->fakeDirectory($this->staff(['EMEL' => '']));

        $this->actingAs($this->admin)->post(route('perancang.settings.rotation.lookup', 'tengah'), ['staff_number' => '900525']);
        $lookup = session('staff_lookup');
        $this->assertTrue($lookup['eligible']);
        $this->assertTrue($lookup['needs_email']);
        $this->actingAs($this->admin)->get(route('perancang.settings.index'))->assertSee('name="email"', false)->assertDontSee('tidak dapat didaftarkan');

        foreach (['', 'nurul@gmail.com', 'bukan-emel'] as $email) {
            $this->actingAs($this->admin)->post(route('perancang.settings.rotation.add', 'tengah'), ['staff_number' => '900525', 'email' => $email])
                ->assertSessionHasErrors('staff_number');
        }
        $this->assertSame([], $this->members());

        $this->actingAs($this->admin)->post(route('perancang.settings.rotation.add', 'tengah'), ['staff_number' => '900525', 'email' => ' Nurul.Hassan@MBSP.gov.my '])
            ->assertSessionHasNoErrors();
        $user = User::query()->where('staff_number', '900525')->firstOrFail();
        $this->assertSame(['nurul.hassan@mbsp.gov.my', null], [$user->email, $user->email_verified_at]);
        $this->assertSame([$user->id], $this->members());
        $this->assertSame('typed_by_planner', AuditLog::query()->where('event', 'staff_account_registered_from_mbsp')->firstOrFail()->after_values['email_source']);
    }

    public function test_a_typed_email_never_replaces_the_mbsp_one(): void
    {
        $this->fakeDirectory($this->staff());

        $this->actingAs($this->admin)->post(route('perancang.settings.rotation.add', 'tengah'), ['staff_number' => '900525', 'email' => 'lain@mbsp.gov.my'])
            ->assertSessionHasNoErrors();

        $this->assertSame('nurul.aini@mbsp.gov.my', User::query()->where('staff_number', '900525')->value('email'));
    }

    public function test_officers_can_no_longer_be_added_by_account_id(): void
    {
        $officer = User::factory()->create(['role' => 'planning_officer', 'department_id' => 'JPBD']);

        $this->actingAs($this->admin)->put(route('perancang.settings.rotation', 'tengah'), ['add_user_id' => $officer->id]);

        $this->assertSame([], $this->members());
    }

    public function test_a_duplicate_add_is_reported_not_a_server_error(): void
    {
        $this->fakeDirectory($this->staff());
        $this->actingAs($this->admin)->post(route('perancang.settings.rotation.add', 'tengah'), ['staff_number' => '900525'])->assertSessionHasNoErrors();

        $this->actingAs($this->admin)->post(route('perancang.settings.rotation.add', 'tengah'), ['staff_number' => '900525'])
            ->assertRedirect()->assertSessionHasErrors('staff_number');
        $this->assertCount(1, $this->members());
    }

    public function test_only_settings_managers_can_look_up_staff(): void
    {
        $this->fakeDirectory($this->staff());
        $officer = User::query()->where('email', 'pegawai@indecs.test')->firstOrFail();

        $this->actingAs($officer)->post(route('perancang.settings.rotation.lookup', 'tengah'), ['staff_number' => '900525'])->assertForbidden();
        Http::assertNothingSent();
    }
}

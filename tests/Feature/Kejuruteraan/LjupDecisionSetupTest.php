<?php

declare(strict_types=1);

namespace Tests\Feature\Kejuruteraan;

use App\Contracts\StaffAuthenticator;
use App\Models\Application;
use App\Models\User;
use App\Support\LjupDecisionPermissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** KEJ-001 Task 3: approver role, LJUP workflow and password confirmation before issuing. */
final class LjupDecisionSetupTest extends TestCase
{
    use BuildsHandedOverLjup, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLjupOfficerWorld();
    }

    public function test_decide_permission_and_role_seeded_idempotently(): void
    {
        LjupDecisionPermissions::apply();
        LjupDecisionPermissions::apply();

        $this->assertSame(1, DB::table('core.permissions')->where('name', 'kejuruteraan.ljup.decide')->count());
        $this->assertSame(1, DB::table('core.roles')->where('id', 'kejuruteraan_ljup_approver')->count());
        $holders = DB::table('core.role_permissions')->where('permission_name', 'kejuruteraan.ljup.decide')
            ->orderBy('role_id')->get(['role_id', 'department_id', 'application_type_id'])->map(fn ($r) => (array) $r)->all();
        $this->assertSame([
            ['role_id' => 'kejuruteraan_ljup_approver', 'department_id' => 'JKEJ', 'application_type_id' => 'LJUP'],
            ['role_id' => 'system_admin', 'department_id' => null, 'application_type_id' => null],
        ], $holders);
        foreach (['kejuruteraan.ljup.access', 'kejuruteraan.ljup.review'] as $permission) {
            $this->assertTrue(DB::table('core.role_permissions')->where(['role_id' => 'kejuruteraan_ljup_approver',
                'permission_name' => $permission, 'department_id' => 'JKEJ', 'application_type_id' => 'LJUP'])->exists());
        }
    }

    public function test_only_approvers_can_decide(): void
    {
        $this->assertFalse($this->engineer('engineering_officer')->canDecideLjup());
        $this->assertFalse($this->engineer('senior_engineering_officer')->canDecideLjup());
        $this->assertTrue($this->engineer('kejuruteraan_ljup_approver')->canDecideLjup());
    }

    public function test_ljup_workflow_transitions_seeded_and_backfilled(): void
    {
        [$application] = $this->paidLjup();
        DB::table('core.applications')->where('id', $application->id)->update(['workflow_template_id' => null]);

        LjupDecisionPermissions::apply();

        $template = DB::table('core.workflow_templates')->where('application_type_id', 'LJUP')->where('version', 1)->first();
        $this->assertNotNull($template);
        $this->assertSame($template->id, Application::query()->findOrFail($application->id)->workflow_template_id);
        $transitions = DB::table('core.workflow_transitions')->where('workflow_template_id', $template->id)->get();
        $this->assertCount(6, $transitions);
        $this->assertSame(['kejuruteraan.ljup.decide'], $transitions->pluck('permission_name')->unique()->values()->all());
        $this->assertTrue($transitions->contains(fn ($t) => $t->action === 'ljup_issue_approval' && $t->from_stage === 'technical_circulation'
            && $t->from_status === 'submitted' && $t->to_stage === 'approval_issued' && $t->to_status === 'approved'));
        $this->assertTrue($transitions->contains(fn ($t) => $t->action === 'ljup_issue_refusal' && $t->from_stage === 'approval_issued'
            && $t->from_status === 'approved' && $t->to_stage === 'decision' && $t->to_status === 'rejected'));
    }

    public function test_new_ljup_applications_get_the_workflow_template(): void
    {
        [$application] = $this->paidLjup();

        $this->assertNotNull($application->workflow_template_id);
    }

    public function test_can_access_application_covers_ljup_in_department_and_district(): void
    {
        [$application] = $this->paidLjup();

        $this->assertTrue($this->engineer('engineering_officer')->canAccessApplication($application));
        $this->assertTrue($this->engineer('engineering_officer', 'Seberang Perai Tengah')->canAccessApplication($application));
        $this->assertFalse($this->engineer('engineering_officer', 'Seberang Perai Utara')->canAccessApplication($application));
        $this->assertFalse(User::factory()->create(['department_id' => 'JBANG', 'role' => 'building_officer'])->canAccessApplication($application));
    }

    public function test_password_confirm_with_local_driver(): void
    {
        config(['indecs.staff_auth_driver' => 'local']);
        $officer = $this->engineer('kejuruteraan_ljup_approver');
        $officer->forceFill(['password' => Hash::make('betul-123456')])->save();

        $this->actingAs($officer)->get(route('password.confirm'))->assertOk()->assertSee('Sahkan kata laluan anda untuk meneruskan.');
        $this->actingAs($officer)->post(route('password.confirm.store'), ['password' => 'salah'])->assertSessionHasErrors('password');
        $this->assertNull(session('auth.password_confirmed_at'));
        $this->actingAs($officer)->withSession(['url.intended' => '/kejuruteraan/dashboard'])
            ->post(route('password.confirm.store'), ['password' => 'betul-123456'])->assertRedirect('/kejuruteraan/dashboard');
        $this->assertNotNull(session('auth.password_confirmed_at'));
    }

    public function test_password_confirm_with_mbsp_driver_checks_staff_number(): void
    {
        config(['indecs.staff_auth_driver' => 'mbsp']);
        $officer = $this->engineer('kejuruteraan_ljup_approver');
        $officer->forceFill(['staff_number' => '99001'])->save();
        $this->app->instance(StaffAuthenticator::class, new class implements StaffAuthenticator
        {
            public function authenticate(string $staffNumber, #[\SensitiveParameter] string $password): ?array
            {
                return $staffNumber === '99001' && $password === 'mbsp-betul' ? ['staff_number' => '99001'] : null;
            }
        });

        $this->actingAs($officer)->post(route('password.confirm.store'), ['password' => 'salah'])->assertSessionHasErrors('password');
        $this->actingAs($officer)->post(route('password.confirm.store'), ['password' => 'mbsp-betul'])->assertRedirect();
        $this->assertNotNull(session('auth.password_confirmed_at'));
    }

    public function test_password_confirm_is_rate_limited(): void
    {
        config(['indecs.staff_auth_driver' => 'local']);
        $officer = $this->engineer('kejuruteraan_ljup_approver');
        $officer->forceFill(['password' => Hash::make('betul-123456')])->save();

        foreach (range(1, 5) as $ignored) {
            $this->actingAs($officer)->post(route('password.confirm.store'), ['password' => 'salah']);
        }
        $this->actingAs($officer)->post(route('password.confirm.store'), ['password' => 'betul-123456'])->assertSessionHasErrors('password');
        $this->assertNull(session('auth.password_confirmed_at'));
    }

    public function test_remove_undoes_the_workflow_so_rollback_can_drop_the_ljup_type(): void
    {
        [$application] = $this->paidLjup();

        LjupDecisionPermissions::remove();

        $this->assertFalse(DB::table('core.workflow_templates')->where('application_type_id', 'LJUP')->exists());
        $this->assertNull(Application::query()->findOrFail($application->id)->workflow_template_id);
        $this->assertFalse(DB::table('core.permissions')->whereIn('name', ['kejuruteraan.ljup.decide', 'kejuruteraan.ljup.register'])->exists());
    }

    public function test_system_admin_holds_the_portal_only_register_permission(): void
    {
        $this->assertTrue(DB::table('core.role_permissions')->where(['role_id' => 'system_admin', 'permission_name' => 'kejuruteraan.ljup.register'])->exists());
    }
}

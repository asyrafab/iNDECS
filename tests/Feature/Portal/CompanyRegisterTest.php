<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Models\ApplicantDraft;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\CompanyMember;
use App\Models\User;
use App\Services\Portal\CompanyService;
use App\Services\Portal\DraftAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** PRC-001 Part 1 Task 5: MBSP's register of portal companies. */
final class CompanyRegisterTest extends TestCase
{
    use BuildsApplicants, RefreshDatabase;

    private User $staff;

    private User $admin;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        Notification::fake();
        $this->staff = User::factory()->create(['role' => 'system_admin', 'department_id' => null]);
        $this->admin = $this->applicant('admin@psp.test', name: 'Pentadbir Asal');
        $this->company = app(CompanyService::class)->register($this->admin, 'psp', 'Perunding Daftar', '202001012345');
    }

    public function test_only_system_admin_sees_register(): void
    {
        $this->actingAs($this->staff)->get(route('admin.companies.index'))->assertOk()
            ->assertSee('Perunding Daftar')->assertSee('202001012345')->assertSee('Pentadbir Asal');
        $this->actingAs($this->staff)->get(route('admin.companies.index', ['q' => '2020010']))->assertOk()->assertSee('Perunding Daftar');
        $this->actingAs($this->staff)->get(route('admin.companies.show', $this->company))->assertOk()->assertSee('admin@psp.test');
        $officer = User::factory()->create(['role' => 'planning_officer', 'department_id' => 'JPBD']);
        $this->actingAs($officer)->get(route('admin.companies.index'))->assertForbidden();
        $this->actingAs($this->admin)->get(route('admin.companies.index'))->assertForbidden();
    }

    public function test_suspend_blocks_member_access_and_reactivate_restores_it(): void
    {
        $draft = new ApplicantDraft(['application_type_id' => 'PKM', 'title' => 'Draf syarikat']);
        $draft->user_id = $this->admin->id;
        $draft->version = 1;
        $draft->save();
        app(DraftAccess::class)->attachNewDraft($this->admin, $draft);

        $this->actingAs($this->staff)->post(route('admin.companies.suspend', $this->company), ['reason' => ''])->assertSessionHasErrors('reason', null, 'company');
        $this->actingAs($this->staff)->post(route('admin.companies.suspend', $this->company), ['reason' => 'Aduan pemilikan'])->assertRedirect();
        $this->assertSame('suspended', $this->company->fresh()->status);
        $this->actingAs($this->admin)->get(route('portal.drafts.edit', $draft))->assertNotFound();

        $this->actingAs($this->staff)->post(route('admin.companies.reactivate', $this->company))->assertRedirect();
        $this->actingAs($this->admin)->get(route('portal.drafts.edit', $draft))->assertOk();
    }

    public function test_transfer_admin_promotes_and_optionally_demotes_others(): void
    {
        $other = $this->applicant('other@psp.test');
        app(CompanyService::class)->approve($this->admin, app(CompanyService::class)->requestJoin($other, '202001012345')->id);

        $this->actingAs($this->staff)->post(route('admin.companies.transfer', $this->company), ['user_id' => $other->id, 'demote_others' => '1'])->assertRedirect();

        $this->assertSame('admin', CompanyMember::query()->where('user_id', $other->id)->value('role'));
        $this->assertSame('member', CompanyMember::query()->where('user_id', $this->admin->id)->value('role'));
        $this->actingAs($this->staff)->post(route('admin.companies.transfer', $this->company), ['user_id' => $this->staff->id])
            ->assertSessionHasErrors('user_id', null, 'company');
    }

    public function test_actions_are_audited(): void
    {
        $this->actingAs($this->staff)->post(route('admin.companies.suspend', $this->company), ['reason' => 'Semakan']);
        $this->actingAs($this->staff)->post(route('admin.companies.reactivate', $this->company));

        foreach (['company_suspended', 'company_reactivated'] as $event) {
            $this->assertTrue(AuditLog::query()->where('event', $event)->where('actor_id', $this->staff->id)->exists(), $event);
        }
    }
}

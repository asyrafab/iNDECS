<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Models\CompanyMember;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** PRC-001 Part 1 Task 2: the portal company page. */
final class PortalCompanyPagesTest extends TestCase
{
    use BuildsApplicants, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        Notification::fake();
    }

    private function registered(string $email = 'admin@example.test'): User
    {
        $admin = $this->applicant($email);
        $this->actingAs($admin)->post(route('portal.company.register'), ['type' => 'psp', 'name' => 'Perunding Ujian Sdn Bhd', 'ssm_number' => '202001012345'])
            ->assertRedirect(route('portal.company'));

        return $admin;
    }

    public function test_page_shows_register_and_join_forms_without_membership(): void
    {
        $this->actingAs($this->applicant())->get(route('portal.company'))->assertOk()
            ->assertSee('Daftar syarikat')->assertSee('Sertai syarikat')->assertSee('name="ssm_number"', false);
    }

    public function test_register_and_join_flow_through_the_pages(): void
    {
        $admin = $this->registered();
        $this->actingAs($admin)->get(route('portal.company'))->assertOk()->assertSee('Perunding Ujian Sdn Bhd')->assertSee('202001012345')->assertSee('Pentadbir');

        $joiner = $this->applicant('joiner@example.test', name: 'Ahli Baharu');
        $this->actingAs($joiner)->post(route('portal.company.join'), ['ssm_number' => '202001012345'])->assertRedirect(route('portal.company'));
        $this->actingAs($joiner)->get(route('portal.company'))->assertSee('Menunggu kelulusan pentadbir');
    }

    public function test_admin_sees_pending_requests_and_can_approve(): void
    {
        $admin = $this->registered();
        $joiner = $this->applicant('joiner@example.test', name: 'Ahli Baharu');
        $this->actingAs($joiner)->post(route('portal.company.join'), ['ssm_number' => '202001012345']);
        $member = CompanyMember::query()->where('user_id', $joiner->id)->sole();

        $this->actingAs($admin)->get(route('portal.company'))->assertSee('Ahli Baharu')->assertSee('Luluskan');
        $this->actingAs($admin)->post(route('portal.company.approve', $member->id))->assertRedirect(route('portal.company'));
        $this->assertSame('active', $member->fresh()->status);

        $this->actingAs($admin)->post(route('portal.company.role', $member->id), ['role' => 'admin'])->assertRedirect();
        $this->assertSame('admin', $member->fresh()->role);
    }

    public function test_non_admin_cannot_post_admin_actions(): void
    {
        $this->registered();
        $joiner = $this->applicant('joiner@example.test');
        $this->actingAs($joiner)->post(route('portal.company.join'), ['ssm_number' => '202001012345']);
        $member = CompanyMember::query()->where('user_id', $joiner->id)->sole();

        $this->actingAs($joiner)->post(route('portal.company.approve', $member->id))->assertForbidden();
        $this->actingAs($this->applicant('stranger@example.test'))->post(route('portal.company.remove', $member->id))->assertForbidden();
    }

    public function test_errors_show_in_the_company_bag(): void
    {
        $this->actingAs($this->applicant())->post(route('portal.company.register'), ['type' => 'psp', 'name' => 'X', 'ssm_number' => '12'])
            ->assertSessionHasErrors('ssm_number', null, 'company');
    }

    public function test_leave_returns_to_the_forms(): void
    {
        $admin = $this->registered();
        $joiner = $this->applicant('joiner@example.test');
        $this->actingAs($joiner)->post(route('portal.company.join'), ['ssm_number' => '202001012345']);
        $this->actingAs($admin)->post(route('portal.company.approve', CompanyMember::query()->where('user_id', $joiner->id)->value('id')));

        $this->actingAs($joiner)->post(route('portal.company.leave'))->assertRedirect(route('portal.company'));
        $this->actingAs($joiner)->get(route('portal.company'))->assertSee('Daftar syarikat');
    }

    public function test_unverified_and_staff_accounts_are_refused(): void
    {
        $this->actingAs($this->applicant('unverified@example.test', verified: false))->get(route('portal.company'))->assertForbidden();
        $staff = User::factory()->create(['department_id' => 'JPBD', 'role' => 'planning_officer']);
        $this->actingAs($staff)->get(route('portal.company'))->assertStatus(403);
    }

    public function test_account_page_links_to_company_page(): void
    {
        $this->actingAs($this->applicant())->get(route('portal.account'))->assertSee(route('portal.company'));
    }
}

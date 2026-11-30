<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Models\AuditLog;
use App\Models\Company;
use App\Models\CompanyMember;
use App\Notifications\Portal\CompanyJoinRequested;
use App\Notifications\Portal\CompanyMembershipDecided;
use App\Services\Portal\CompanyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/** PRC-001 Part 1 Task 1: companies and membership approvals. */
final class CompanyServiceTest extends TestCase
{
    use BuildsApplicants, RefreshDatabase;

    private CompanyService $companies;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->companies = app(CompanyService::class);
    }

    private function rejects(callable $call, string $field): void
    {
        try {
            $call();
            $this->fail('Expected a validation error on '.$field);
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($field, $e->errors());
            $this->assertSame('company', $e->errorBag);
        }
    }

    public function test_register_makes_creator_active_admin_and_normalises_ssm(): void
    {
        $user = $this->applicant('psp@example.test');

        $company = $this->companies->register($user, 'psp', 'Perunding Ujian Sdn Bhd', ' 2020-0101 2345 ');

        $this->assertSame('202001012345', $company->ssm_number);
        $this->assertSame('active', $company->status);
        $member = $user->fresh()->activeMembership();
        $this->assertNotNull($member);
        $this->assertSame([$company->id, 'admin', 'active'], [$member->company_id, $member->role, $member->status]);
    }

    public function test_invalid_or_duplicate_ssm_is_rejected(): void
    {
        $this->rejects(fn () => $this->companies->register($this->applicant('a@example.test'), 'psp', 'A', '12345'), 'ssm_number');
        $this->companies->register($this->applicant('b@example.test'), 'developer', 'B', '1234567-X');
        $this->assertSame('1234567X', Company::query()->sole()->ssm_number);
        $this->rejects(fn () => $this->companies->register($this->applicant('c@example.test'), 'psp', 'C', '1234567x'), 'ssm_number');
        $this->rejects(fn () => $this->companies->register($this->applicant('d@example.test'), 'kontraktor', 'D', '202001012345'), 'type');
    }

    public function test_one_company_per_user(): void
    {
        $user = $this->applicant('one@example.test');
        $this->companies->register($user, 'psp', 'Satu', '202001012345');
        $this->companies->register($this->applicant('other@example.test'), 'developer', 'Dua', '202001012346');

        $this->rejects(fn () => $this->companies->register($user, 'psp', 'Tiga', '202001012347'), 'company');
        $this->rejects(fn () => $this->companies->requestJoin($user, '202001012346'), 'company');
    }

    public function test_join_request_is_pending_and_notifies_admins(): void
    {
        Notification::fake();
        $admin = $this->applicant('admin@example.test');
        $this->companies->register($admin, 'psp', 'Perunding', '202001012345');
        $joiner = $this->applicant('joiner@example.test');

        $member = $this->companies->requestJoin($joiner, '2020 0101 2345');

        $this->assertSame(['pending', 'member'], [$member->status, $member->role]);
        $this->assertNull($joiner->fresh()->activeMembership());
        Notification::assertSentTo($admin, CompanyJoinRequested::class);
        $this->rejects(fn () => $this->companies->requestJoin($this->applicant('x@example.test'), '999999999999'), 'ssm_number');
    }

    public function test_only_an_active_admin_of_that_company_can_approve_or_reject(): void
    {
        Notification::fake();
        $admin = $this->applicant('admin@example.test');
        $this->companies->register($admin, 'psp', 'Perunding', '202001012345');
        $otherAdmin = $this->applicant('other@example.test');
        $this->companies->register($otherAdmin, 'developer', 'Pemaju', '202001012346');
        $joiner = $this->applicant('joiner@example.test');
        $member = $this->companies->requestJoin($joiner, '202001012345');

        $this->expectsAbort(fn () => $this->companies->approve($otherAdmin, $member->id));
        $this->expectsAbort(fn () => $this->companies->approve($joiner, $member->id));

        $this->companies->approve($admin, $member->id);
        $this->assertSame('active', $member->fresh()->status);
        Notification::assertSentTo($joiner, CompanyMembershipDecided::class);
    }

    public function test_rejected_and_removed_members_are_not_active(): void
    {
        Notification::fake();
        $admin = $this->applicant('admin@example.test');
        $this->companies->register($admin, 'psp', 'Perunding', '202001012345');
        $rejected = $this->applicant('rejected@example.test');
        $this->companies->reject($admin, $this->companies->requestJoin($rejected, '202001012345')->id);
        $removed = $this->applicant('removed@example.test');
        $member = $this->companies->requestJoin($removed, '202001012345');
        $this->companies->approve($admin, $member->id);
        $this->companies->remove($admin, $member->id);

        $this->assertNull($rejected->fresh()->activeMembership());
        $this->assertNull($removed->fresh()->activeMembership());
        // A rejected or removed user may join again.
        $this->assertSame('pending', $this->companies->requestJoin($rejected, '202001012345')->status);
    }

    public function test_last_admin_cannot_leave_be_removed_or_demoted(): void
    {
        Notification::fake();
        $admin = $this->applicant('admin@example.test');
        $company = $this->companies->register($admin, 'psp', 'Perunding', '202001012345');
        $adminRow = CompanyMember::query()->where('user_id', $admin->id)->sole();

        $this->rejects(fn () => $this->companies->leave($admin), 'company');
        $this->rejects(fn () => $this->companies->setRole($admin, $adminRow->id, 'member'), 'company');
        $this->rejects(fn () => $this->companies->remove($admin, $adminRow->id), 'company');

        $second = $this->applicant('second@example.test');
        $row = $this->companies->requestJoin($second, '202001012345');
        $this->companies->approve($admin, $row->id);
        $this->companies->setRole($admin, $row->id, 'admin');
        $this->companies->leave($admin);
        $this->assertNull($admin->fresh()->activeMembership());
        $this->assertSame(1, $company->activeAdmins()->count());
    }

    public function test_cannot_join_a_suspended_company(): void
    {
        $this->companies->register($this->applicant('admin@example.test'), 'psp', 'Perunding', '202001012345');
        Company::query()->update(['status' => 'suspended']);

        $this->rejects(fn () => $this->companies->requestJoin($this->applicant('j@example.test'), '202001012345'), 'ssm_number');
    }

    public function test_membership_changes_are_audited(): void
    {
        Notification::fake();
        $admin = $this->applicant('admin@example.test');
        $this->companies->register($admin, 'psp', 'Perunding', '202001012345');
        $member = $this->companies->requestJoin($this->applicant('j@example.test'), '202001012345');
        $this->companies->approve($admin, $member->id);

        foreach (['company_registered', 'company_join_requested', 'company_member_approved'] as $event) {
            $this->assertTrue(AuditLog::query()->where('event', $event)->exists(), $event);
        }
    }

    private function expectsAbort(callable $call): void
    {
        try {
            $call();
            $this->fail('Expected 403.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
    }
}

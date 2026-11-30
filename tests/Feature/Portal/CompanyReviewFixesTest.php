<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Models\ApplicantDraft;
use App\Models\CheckPayment;
use App\Models\CompanyMember;
use App\Models\User;
use App\Services\Portal\CompanyService;
use App\Services\Portal\DraftAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\Kejuruteraan\BuildsHandedOverLjup;
use Tests\TestCase;

/** PRC-001 Part 1 final review: rejoined admins, shared staging payments, board queries, stale handler rows. */
final class CompanyReviewFixesTest extends TestCase
{
    use BuildsHandedOverLjup, RefreshDatabase;

    private CompanyService $companies;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLjupOfficerWorld();
        Notification::fake();
        $this->companies = app(CompanyService::class);
        $this->admin = $this->applicant('admin@psp.test');
        $this->companies->register($this->admin, 'psp', 'Perunding', '202001012345');
    }

    private function join(User $user, ?User $approver = null): CompanyMember
    {
        $row = $this->companies->requestJoin($user, '202001012345');
        $this->companies->approve($approver ?? $this->admin, $row->id);

        return $row->fresh();
    }

    private function companyDraft(User $creator, string $title = 'Draf syarikat'): ApplicantDraft
    {
        $draft = $this->ljupDraft($creator);
        $draft->forceFill(['title' => $title])->save();
        app(DraftAccess::class)->attachNewDraft($creator, $draft);

        return $draft->fresh();
    }

    public function test_rejoined_member_promoted_to_admin_can_manage_members(): void
    {
        $b = $this->applicant('b@psp.test');
        $first = $this->join($b);
        $this->companies->remove($this->admin, $first->id);
        $second = $this->join($b);
        $this->companies->setRole($this->admin, $second->id, 'admin');
        $this->companies->leave($this->admin);

        $joiner = $this->applicant('joiner@psp.test');
        $row = $this->companies->requestJoin($joiner, '202001012345');
        $this->companies->approve($b, $row->id);

        $this->assertSame('active', $row->fresh()->status);
    }

    public function test_another_handler_can_open_and_confirm_a_colleagues_staging_payment(): void
    {
        $a = $this->applicant('a@psp.test');
        $this->join($a);
        $b = $this->applicant('b@psp.test');
        $this->join($b);
        $draft = $this->companyDraft($a);
        app(DraftAccess::class)->assignHandler($this->admin, $draft, $b->id);
        $this->ljupUpload($draft, 'pelan_lampu');
        $this->ljupUpload($draft, 'laporan_fotometrik');
        $this->actingAs($a)->post(route('portal.drafts.payment.start', $draft));
        $payment = CheckPayment::query()->where('draft_id', $draft->id)->sole();

        $this->actingAs($b)->post(route('portal.drafts.payment.start', $draft))->assertRedirect();
        $this->assertSame($b->id, $payment->fresh()->user_id, 'the pending payment moves to whoever continues it');
        $this->actingAs($b)->get(route('portal.payments.staging', $payment))->assertOk();
    }

    public function test_removed_member_cannot_open_or_confirm_a_staging_payment(): void
    {
        $a = $this->applicant('a@psp.test');
        $member = $this->join($a);
        $draft = $this->companyDraft($a);
        $this->ljupUpload($draft, 'pelan_lampu');
        $this->ljupUpload($draft, 'laporan_fotometrik');
        $this->actingAs($a)->post(route('portal.drafts.payment.start', $draft));
        $payment = CheckPayment::query()->where('draft_id', $draft->id)->sole();

        $this->companies->remove($this->admin, $member->id);

        $this->actingAs($a)->get(route('portal.payments.staging', $payment))->assertNotFound();
        $this->actingAs($a)->post(route('portal.payments.staging.confirm', $payment))->assertNotFound();
        $this->assertSame('pending', $payment->fresh()->status);
    }

    public function test_board_queries_do_not_grow_with_company_drafts(): void
    {
        $member = $this->applicant('m@psp.test');
        $this->join($member);
        $count = function () use ($member): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($member)->get(route('portal.home'))->assertOk();
            $queries = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $queries;
        };
        foreach (range(1, 3) as $i) {
            $this->companyDraft($this->admin, 'Draf '.$i);
        }
        $few = $count();
        foreach (range(4, 30) as $i) {
            $this->companyDraft($this->admin, 'Draf '.$i);
        }

        $this->assertLessThanOrEqual($few + 2, $count());
    }

    public function test_removed_member_who_rejoins_does_not_regain_old_handler_access(): void
    {
        $a = $this->applicant('a@psp.test');
        $first = $this->join($a);
        $draft = $this->companyDraft($a);
        $this->companies->remove($this->admin, $first->id);
        $this->join($a);

        $this->actingAs($a)->get(route('portal.drafts.edit', $draft))->assertNotFound();
        $this->assertFalse($draft->handlers()->where('user_id', $a->id)->exists());
    }

    public function test_member_who_leaves_loses_handler_rows(): void
    {
        $a = $this->applicant('a@psp.test');
        $this->join($a);
        $draft = $this->companyDraft($a);

        $this->companies->leave($a);

        $this->assertFalse($draft->handlers()->where('user_id', $a->id)->exists());
    }
}

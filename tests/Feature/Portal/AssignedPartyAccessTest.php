<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Models\CompanyMember;
use App\Models\DraftHandler;
use App\Models\DraftParty;
use App\Services\Portal\CompanyService;
use App\Services\Portal\DraftAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** PRC-001 Part 2 Task 2: what the assigned company may and may not do. */
final class AssignedPartyAccessTest extends TestCase
{
    use BuildsTwoCompanyDraft, RefreshDatabase;

    private DraftParty $party;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLjupOfficerWorld();
        Notification::fake();
        $this->setUpTwoCompanies();
        $this->party = $this->assignOtherParty();
    }

    public function test_assigned_admin_and_handler_can_view_and_upload(): void
    {
        $access = app(DraftAccess::class);
        foreach ([$this->devAdmin, $this->devHandler] as $user) {
            $this->assertTrue($access->can($user, $this->draft, 'view'));
            $this->assertTrue($access->can($user, $this->draft, 'upload'));
            $this->assertSame('assigned', $access->side($user, $this->draft));
            $this->actingAs($user)->get(route('portal.drafts.edit', $this->draft))->assertOk();
        }
        $this->assertSame('registering', $access->side($this->pspHandler, $this->draft));
        $this->assertSame($this->dev->id, $access->assignedCompanyId($this->draft));
    }

    public function test_assigned_side_cannot_edit_pay_or_manage_parties(): void
    {
        $access = app(DraftAccess::class);
        foreach (['edit', 'pay', 'manage_parties'] as $ability) {
            $this->assertFalse($access->can($this->devAdmin, $this->draft, $ability), $ability);
            $this->assertTrue($access->can($this->pspHandler, $this->draft, $ability), $ability);
        }
        $this->actingAs($this->devHandler)->put(route('portal.drafts.update', $this->draft), ['title' => 'Diubah', 'version' => 1])->assertForbidden();
        $this->actingAs($this->devHandler)->delete(route('portal.drafts.destroy', $this->draft), ['version' => 1])->assertForbidden();
        $this->actingAs($this->devHandler)->post(route('portal.drafts.payment.start', $this->draft))->assertForbidden();
        $this->actingAs($this->devHandler)->post(route('portal.drafts.type.confirm', $this->draft), ['application_type_id' => 'LJUP'])->assertForbidden();
        $this->assertSame('Lampu jalan Taman Uji', $this->draft->fresh()->title);
        $this->assertNotNull($this->draft->fresh());
    }

    public function test_assigned_side_cannot_extend_amend_or_submit(): void
    {
        $this->ljupUpload($this->draft, 'pelan_lampu');
        $this->ljupUpload($this->draft, 'laporan_fotometrik');
        $this->paidLjup($this->draft, handOver: false);

        $this->actingAs($this->devHandler)->post(route('portal.drafts.check.extend', $this->draft))->assertForbidden();
        $this->actingAs($this->devHandler)->post(route('portal.drafts.check.amend', $this->draft), ['confirm_amendment' => '1'])->assertForbidden();
        $this->actingAs($this->devHandler)->post(route('portal.drafts.check.submit', $this->draft))->assertForbidden();
        $partial = $this->actingAs($this->devHandler)->get(route('portal.drafts.check', $this->draft))->assertOk();
        $this->assertStringNotContainsString(route('portal.drafts.check.submit', $this->draft), $partial->getContent());
        $this->assertStringNotContainsString(route('portal.drafts.check.amend', $this->draft), $partial->getContent());
        $this->assertStringNotContainsString(route('portal.drafts.check.extend', $this->draft), $partial->getContent());
    }

    public function test_assigned_admin_manages_only_own_handlers(): void
    {
        $access = app(DraftAccess::class);
        $second = $this->memberOf('202001054321', $this->devAdmin, 'second@pemaju.test', 'Kedua Pemaju');
        $access->assignHandler($this->devAdmin, $this->draft, $second->id);
        $this->assertSame($this->dev->id, DraftHandler::query()->where('draft_id', $this->draft->id)->where('user_id', $second->id)->value('company_id'));

        try {
            $access->assignHandler($this->devAdmin, $this->draft, $this->pspMember->id);
            $this->fail('A member of the other company was assigned.');
        } catch (ValidationException $e) {
            $this->assertSame('handlers', $e->errorBag);
        }
        $access->removeHandler($this->devAdmin, $this->draft, $this->pspHandler->id);
        $this->assertTrue(DraftHandler::query()->where('draft_id', $this->draft->id)->where('user_id', $this->pspHandler->id)->exists());
    }

    public function test_assigned_handlers_section_shows_only_own_company_candidates(): void
    {
        $page = $this->actingAs($this->devAdmin)->get(route('portal.drafts.edit', $this->draft))->assertOk()->getContent();

        $this->assertStringContainsString('Ahli Pemaju', $page);
        $this->assertStringNotContainsString('Ahli Perunding', $page);
    }

    public function test_member_not_handler_of_assigned_company_gets_404(): void
    {
        $this->assertFalse(app(DraftAccess::class)->can($this->devMember, $this->draft, 'view'));
        $this->actingAs($this->devMember)->get(route('portal.drafts.edit', $this->draft))->assertNotFound();
    }

    public function test_withdrawn_or_declined_or_suspended_assignment_loses_access(): void
    {
        foreach (['withdrawn', 'declined'] as $status) {
            $this->party->forceFill(['status' => $status])->save();
            $this->actingAs($this->devHandler)->get(route('portal.drafts.edit', $this->draft))->assertNotFound();
            $this->actingAs($this->pspHandler)->get(route('portal.drafts.edit', $this->draft))->assertOk();
        }
        $this->party->forceFill(['status' => 'active'])->save();
        $this->actingAs($this->devHandler)->get(route('portal.drafts.edit', $this->draft))->assertOk();

        $staff = $this->engineer('system_admin');
        app(CompanyService::class)->suspend($staff, $this->dev->id, 'Ujian');
        $this->actingAs($this->devHandler)->get(route('portal.drafts.edit', $this->draft))->assertNotFound();
        $this->actingAs($this->devAdmin)->get(route('portal.drafts.edit', $this->draft))->assertNotFound();
        $this->actingAs($this->pspHandler)->get(route('portal.drafts.edit', $this->draft))->assertOk();
    }

    public function test_registering_company_suspended_keeps_assigned_access(): void
    {
        app(CompanyService::class)->suspend($this->engineer('system_admin'), $this->psp->id, 'Ujian');

        $this->actingAs($this->devHandler)->get(route('portal.drafts.edit', $this->draft))->assertOk();
        $this->actingAs($this->pspAdmin)->get(route('portal.drafts.edit', $this->draft))->assertNotFound();
    }

    public function test_leaving_assigned_company_drops_only_its_handler_rows(): void
    {
        app(CompanyService::class)->leave($this->devHandler);

        $this->assertFalse(DraftHandler::query()->where('draft_id', $this->draft->id)->where('user_id', $this->devHandler->id)->exists());
        $this->assertTrue(DraftHandler::query()->where('draft_id', $this->draft->id)->where('user_id', $this->pspHandler->id)->exists());
    }

    public function test_removed_registering_member_loses_only_own_rows(): void
    {
        app(CompanyService::class)->remove($this->pspAdmin, CompanyMember::query()->where('user_id', $this->pspHandler->id)->value('id'));

        $this->assertFalse(DraftHandler::query()->where('draft_id', $this->draft->id)->where('user_id', $this->pspHandler->id)->exists());
        $this->assertTrue(DraftHandler::query()->where('draft_id', $this->draft->id)->where('user_id', $this->devHandler->id)->exists());
    }

    public function test_board_lists_assigned_draft(): void
    {
        $this->actingAs($this->devHandler)->get(route('portal.home'))->assertOk()->assertSee('Lampu jalan Taman Uji');
    }
}

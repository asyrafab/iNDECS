<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Models\ApplicationDocument;
use App\Services\Portal\DocumentSharing;
use App\Services\Portal\DraftAccess;
use App\Services\Portal\DraftPartyService;
use App\Services\Precheck\DraftChecklist;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** PRC-001 Part 2 final review: moved drafts' files, AIRS poll queries, fail-closed checklist, stale invitations, dead controls. */
final class WorkingTogetherReviewFixesTest extends TestCase
{
    use BuildsTwoCompanyDraft, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLjupOfficerWorld();
        Notification::fake();
        $this->setUpTwoCompanies();
    }

    public function test_moved_draft_files_take_the_company_and_can_be_made_private(): void
    {
        $personal = $this->ljupDraft($this->pspHandler);
        $file = $this->ljupUpload($personal, 'pelan_lampu');
        $this->assertNull($file->company_id);

        app(DraftAccess::class)->moveToCompany($this->pspHandler, $personal);

        $this->assertSame($this->psp->id, $file->fresh()->company_id);
        app(DocumentSharing::class)->set($this->pspHandler, $file->fresh(), false);
        $this->assertFalse($file->fresh()->shared);
    }

    public function test_airs_result_queries_do_not_grow_with_documents(): void
    {
        $this->assignOtherParty();
        $this->ljupUpload($this->draft, 'pelan_lampu', null, ['company_id' => $this->psp->id]);
        $this->ljupUpload($this->draft, 'laporan_fotometrik', null, ['company_id' => $this->psp->id]);
        [$application] = $this->paidLjup($this->draft, handOver: false);
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($this->devHandler)->get(route('portal.drafts.check', $this->draft))->assertOk();
            $queries = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $queries;
        };
        $few = $count();
        $template = ApplicationDocument::query()->where('application_id', $application->id)->firstOrFail();
        foreach (range(1, 25) as $i) {
            $copy = $template->replicate();
            $copy->forceFill(['revision_number' => 100 + $i, 'is_current' => false, 'portal_shared' => $i % 2 === 0])->save();
        }

        $this->assertLessThanOrEqual($few + 2, $count());
    }

    public function test_checklist_for_someone_without_access_lists_no_files(): void
    {
        $this->assignOtherParty();
        $this->ljupUpload($this->draft, 'pelan_lampu', null, ['company_id' => $this->psp->id, 'original_name' => 'rahsia.pdf']);
        app(DraftPartyService::class)->withdraw($this->pspAdmin, $this->draft);

        $list = app(DraftChecklist::class)->forViewer($this->draft->fresh(), $this->devHandler);

        $this->assertSame([], $list['unsorted']);
        foreach ($list['items'] as $item) {
            $this->assertSame([], $item['documents']);
            $this->assertNull($item['document']);
        }
        $this->assertStringNotContainsString('rahsia.pdf', json_encode($list));
    }

    public function test_invitation_still_open_at_payment_leaves_the_board(): void
    {
        app(DraftPartyService::class)->invite($this->pspHandler, $this->draft, '202001054321');
        $this->ljupUpload($this->draft, 'pelan_lampu');
        $this->ljupUpload($this->draft, 'laporan_fotometrik');
        $this->paidLjup($this->draft, handOver: false);

        $this->assertCount(0, app(DraftPartyService::class)->pendingFor($this->devAdmin));
        $this->actingAs($this->devAdmin)->get(route('portal.home'))->assertOk()->assertDontSee('Jemputan pihak terlibat');
    }

    public function test_board_offers_draft_removal_to_the_registering_side_only(): void
    {
        $this->assignOtherParty();
        $remove = 'action="'.route('portal.drafts.destroy', $this->draft).'"'; // the edit link shares this URL's prefix

        $this->actingAs($this->devHandler)->get(route('portal.home'))->assertOk()
            ->assertSee('Lampu jalan Taman Uji')->assertDontSee($remove, false);
        $this->actingAs($this->pspHandler)->get(route('portal.home'))->assertOk()->assertSee($remove, false);
        $this->actingAs($this->devHandler)->get(route('portal.drafts.index'))->assertOk()
            ->assertSee('Lampu jalan Taman Uji')->assertDontSee($remove, false);
        $this->actingAs($this->pspHandler)->get(route('portal.drafts.index'))->assertOk()->assertSee($remove, false);
    }

    public function test_assigned_side_sees_no_pay_or_actions_on_registering_files(): void
    {
        config(['airs.modules.LJUP.enabled' => true]);
        $this->assignOtherParty();
        $this->ljupUpload($this->draft, 'pelan_lampu', null, ['company_id' => $this->psp->id, 'confirmed_at' => null, 'matched_keywords' => [], 'text_chars' => 200]);
        $this->ljupUpload($this->draft, 'laporan_fotometrik', null, ['company_id' => $this->psp->id]);

        $page = $this->actingAs($this->devHandler)->get(route('portal.drafts.edit', $this->draft))->assertOk()->getContent();

        $this->assertStringNotContainsString(route('portal.drafts.payment.start', $this->draft), $page);
        $this->assertStringNotContainsString(route('portal.drafts.documents.store', [$this->draft, 'pelan_lampu']), $page);
        $this->assertStringContainsString('Bayaran dibuat oleh Perunding', $page);
        $registering = $this->actingAs($this->pspHandler)->get(route('portal.drafts.edit', $this->draft))->getContent();
        $this->assertStringContainsString(route('portal.drafts.payment.start', $this->draft), $registering);
    }
}

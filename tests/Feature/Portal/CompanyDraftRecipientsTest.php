<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Models\ApplicantDraft;
use App\Models\ApplicationDocument;
use App\Models\CompanyMember;
use App\Models\IssuedLetter;
use App\Models\NotificationOutbox;
use App\Models\User;
use App\Notifications\Kejuruteraan\LjupLetterIssued;
use App\Services\Portal\CompanyService;
use App\Services\Portal\DraftAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\Kejuruteraan\BuildsIssuableLjup;
use Tests\TestCase;

/** PRC-001 Part 1 Task 4: notices go to the company's current people; documents keep their real uploader. */
final class CompanyDraftRecipientsTest extends TestCase
{
    use BuildsIssuableLjup, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLjupOfficerWorld();
        $this->approveTemplates();
        Notification::fake();
    }

    /** @return array{0: User, 1: User, 2: ApplicantDraft} admin, creator, company draft */
    private function companyLjupDraft(): array
    {
        $admin = $this->applicant('admin@psp.test');
        app(CompanyService::class)->register($admin, 'Perunding', '202001012345');
        $creator = $this->applicant('creator@psp.test');
        app(CompanyService::class)->approve($admin, app(CompanyService::class)->requestJoin($creator, '202001012345')->id);
        $draft = $this->ljupDraft($creator);
        app(DraftAccess::class)->attachNewDraft($creator, $draft, 'psp');
        $this->ljupUpload($draft, 'pelan_lampu');
        $this->ljupUpload($draft, 'laporan_fotometrik');

        return [$admin, $creator, $draft->fresh()];
    }

    private function issueFor($draft): void
    {
        [$application] = $this->paidLjup($draft);
        [, $decision, $approver] = $this->confirmedLjup('approve', $application);
        $this->actingAs($approver)->withSession(['auth.password_confirmed_at' => time()])
            ->post(route('kejuruteraan.letters.issue', [$application, $decision]));
        $this->assertSame('issued', IssuedLetter::query()->sole()->state);
    }

    public function test_letter_notice_goes_to_current_admins_and_handlers_not_former_creator(): void
    {
        [$admin, $creator, $draft] = $this->companyLjupDraft();
        $stayingHandler = $this->applicant('handler@psp.test');
        app(CompanyService::class)->approve($admin, app(CompanyService::class)->requestJoin($stayingHandler, '202001012345')->id);
        app(DraftAccess::class)->assignHandler($admin, $draft, $stayingHandler->id);
        $paidDraft = $draft;
        [$application] = $this->paidLjup($paidDraft, handOver: true);
        app(CompanyService::class)->remove($admin, CompanyMember::query()->where('user_id', $creator->id)->value('id'));

        [, $decision, $approver] = $this->confirmedLjup('approve', $application);
        $this->actingAs($approver)->withSession(['auth.password_confirmed_at' => time()])
            ->post(route('kejuruteraan.letters.issue', [$application, $decision]));

        $this->assertSame([$admin->id, $stayingHandler->id], $this->letterNotices()->orderBy('user_id')->pluck('user_id')->all());
        $this->assertFalse($this->letterNotices()->where('user_id', $creator->id)->exists());
    }

    public function test_personal_draft_notice_still_goes_to_owner(): void
    {
        $draft = $this->readyLjupDraft($this->applicant('solo@example.test'));

        $this->issueFor($draft);

        $this->assertSame([$draft->user_id], $this->letterNotices()->pluck('user_id')->all());
    }

    public function test_application_documents_record_the_actual_uploader(): void
    {
        [$admin, $creator] = $this->companyLjupDraft();
        $draft = $this->ljupDraft($creator);
        app(DraftAccess::class)->attachNewDraft($creator, $draft, 'psp');
        $this->ljupUpload($draft, 'pelan_lampu', null, ['uploaded_by' => $admin->id]);
        $this->ljupUpload($draft, 'laporan_fotometrik');

        [$application] = $this->paidLjup($draft, handOver: false);

        $byName = ApplicationDocument::query()->where('application_id', $application->id)->pluck('uploaded_by', 'original_name');
        $this->assertSame($admin->id, (int) $byName['pelan_lampu.pdf']);
        $this->assertSame($creator->id, (int) $byName['laporan_fotometrik.pdf']);
    }

    private function letterNotices()
    {
        return NotificationOutbox::query()->where('notification', LjupLetterIssued::class);
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Models\Application;
use App\Models\AuditLog;
use App\Models\IssuedLetter;
use App\Models\NotificationOutbox;
use App\Models\SignedDocument;
use App\Notifications\Kejuruteraan\LjupLetterIssued;
use App\Notifications\Portal\OutputReleased;
use App\Services\Portal\DraftAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** PRC-001 Part 2 Task 6: the PSP holds the approval letter and signed plans until it releases them to the developer. */
final class OutputHoldingTest extends TestCase
{
    use BuildsTwoCompanyDraft, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLjupOfficerWorld();
        $this->approveTemplates();
        Notification::fake();
    }

    /** Uploads, pays, hands over, confirms and issues: returns the application and its issued letter. */
    private function issue(?Application $application = null): array
    {
        if ($application === null) {
            $this->ljupUpload($this->draft, 'pelan_lampu');
            $this->ljupUpload($this->draft, 'laporan_fotometrik');
            [$application] = $this->paidLjup($this->draft);
        }
        [, $decision, $approver] = $this->confirmedLjup('approve', $application);
        $this->actingAs($approver)->withSession(['auth.password_confirmed_at' => time()])
            ->post(route('kejuruteraan.letters.issue', [$application, $decision]));
        $letter = IssuedLetter::query()->where('application_id', $application->id)->where('state', 'issued')->latest('issued_at')->latest('id')->firstOrFail();

        return [$application, $letter];
    }

    private function plan(IssuedLetter $letter): ?SignedDocument
    {
        return SignedDocument::query()->where('issued_letter_id', $letter->id)->where('kind', 'approved_plan')->whereNotNull('signed_sha256')->first();
    }

    public function test_psp_registering_holds_and_developer_sees_status_only(): void
    {
        $this->setUpTwoCompanies('psp');
        $this->assignOtherParty();
        [, $letter] = $this->issue();
        $download = route('portal.letters.download', [$this->draft, $letter]);

        $this->assertSame($this->psp->id, app(DraftAccess::class)->holdingCompanyId($this->draft));
        $this->actingAs($this->devHandler)->get(route('portal.drafts.edit', $this->draft))->assertOk()
            ->assertSee('Kelulusan telah dikeluarkan — dipegang oleh Perunding')->assertSee($letter->reference_no)
            ->assertSee(route('verify.show', $letter->verification_code), false)->assertDontSee($download, false)
            ->assertSee('Salinan diperakui boleh diperoleh di kaunter MBSP.');
        $this->actingAs($this->devHandler)->get($download)->assertNotFound();
        $this->actingAs($this->pspHandler)->get($download)->assertOk();
        $this->actingAs($this->pspHandler)->get(route('portal.drafts.edit', $this->draft))->assertSee($download, false)
            ->assertSee('Lepaskan kepada Pemaju')->assertSee('Pelepasan adalah muktamad.');
    }

    public function test_psp_assigned_still_holds_when_developer_registered(): void
    {
        $this->setUpTwoCompanies('developer');
        $this->assignOtherParty();
        [, $letter] = $this->issue();

        $this->assertSame($this->psp->id, app(DraftAccess::class)->holdingCompanyId($this->draft));
        $this->actingAs($this->pspHandler)->get(route('portal.letters.download', [$this->draft, $letter]))->assertOk();
        $this->actingAs($this->devHandler)->get(route('portal.letters.download', [$this->draft, $letter]))->assertNotFound();
        $this->assertSame([$this->pspAdmin->id, $this->pspHandler->id],
            NotificationOutbox::query()->where('notification', LjupLetterIssued::class)->orderBy('user_id')->pluck('user_id')->all());
    }

    public function test_release_lets_developer_download_and_is_final(): void
    {
        $this->setUpTwoCompanies('psp');
        $this->assignOtherParty();
        [, $letter] = $this->issue();

        $this->actingAs($this->pspHandler)->post(route('portal.letters.release', [$this->draft, $letter]))
            ->assertRedirect(route('portal.drafts.edit', $this->draft).'#surat-keputusan');

        $this->actingAs($this->devHandler)->get(route('portal.letters.download', [$this->draft, $letter]))->assertOk();
        if (($plan = $this->plan($letter)) !== null) {
            $this->actingAs($this->devHandler)->get(route('portal.letters.download', [$this->draft, $letter, $plan->id]))->assertOk();
        }
        $this->actingAs($this->pspHandler)->post(route('portal.letters.release', [$this->draft, $letter]))->assertStatus(409);
        $this->assertSame(1, AuditLog::query()->where('event', 'output_released')->count());
        $this->assertSame([$this->devAdmin->id, $this->devHandler->id],
            NotificationOutbox::query()->where('notification', OutputReleased::class)->orderBy('user_id')->pluck('user_id')->all());
        $this->actingAs($this->pspHandler)->get(route('portal.drafts.edit', $this->draft))->assertDontSee('Lepaskan kepada Pemaju')
            ->assertSee('Dilepaskan kepada Pemaju');
    }

    public function test_only_holding_side_can_release(): void
    {
        $this->setUpTwoCompanies('psp');
        $this->assignOtherParty();
        [, $letter] = $this->issue();

        $this->actingAs($this->devAdmin)->post(route('portal.letters.release', [$this->draft, $letter]))->assertForbidden();
        $this->actingAs($this->pspMember)->post(route('portal.letters.release', [$this->draft, $letter]))->assertNotFound();
        $this->assertSame(0, AuditLog::query()->where('event', 'output_released')->count());
    }

    public function test_release_without_other_party_is_409(): void
    {
        $this->setUpTwoCompanies('psp');
        [, $letter] = $this->issue();

        $this->actingAs($this->pspHandler)->post(route('portal.letters.release', [$this->draft, $letter]))->assertStatus(409);
        $this->actingAs($this->pspHandler)->get(route('portal.drafts.edit', $this->draft))->assertDontSee('Lepaskan kepada');
    }

    public function test_personal_draft_owner_holds_and_nothing_changes(): void
    {
        $solo = $this->applicant('solo@example.test');
        $this->draft = $this->ljupDraft($solo);
        [, $letter] = $this->issue();

        $this->assertNull(app(DraftAccess::class)->holdingCompanyId($this->draft));
        $this->actingAs($solo)->get(route('portal.letters.download', [$this->draft, $letter]))->assertOk();
        $this->actingAs($solo)->get(route('portal.drafts.edit', $this->draft))->assertDontSee('Lepaskan kepada')->assertDontSee('dipegang oleh');
    }

    public function test_new_letter_after_release_is_held_again(): void
    {
        $this->setUpTwoCompanies('psp');
        $this->assignOtherParty();
        [$application, $first] = $this->issue();
        $this->actingAs($this->pspHandler)->post(route('portal.letters.release', [$this->draft, $first]));

        [, $second] = $this->issue($application->fresh());

        $this->assertNotSame($first->id, $second->id);
        $this->actingAs($this->devHandler)->get(route('portal.letters.download', [$this->draft, $second]))->assertNotFound();
        $this->actingAs($this->devHandler)->get(route('portal.letters.download', [$this->draft, $first]))->assertOk();
    }
}

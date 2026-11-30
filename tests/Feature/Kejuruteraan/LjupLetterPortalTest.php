<?php

declare(strict_types=1);

namespace Tests\Feature\Kejuruteraan;

use App\Contracts\PdfSigner;
use App\Models\ApplicantDraft;
use App\Models\IssuedLetter;
use App\Models\NotificationOutbox;
use App\Models\PaidCheckJourney;
use App\Models\SignedDocument;
use App\Models\User;
use App\Notifications\Kejuruteraan\LjupLetterIssued;
use App\Support\Signing\SignatureRequest;
use App\Support\Signing\SignatureResult;
use App\Support\Signing\SigningFailed;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** KEJ-001 Task 7: the applicant downloads issued letters; the notice goes through a transactional outbox. */
final class LjupLetterPortalTest extends TestCase
{
    use BuildsIssuableLjup, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLjupOfficerWorld();
        $this->approveTemplates();
        config(['signing.approved_plan_types.LJUP' => ['kej_ljup_pelan_lampu']]);
    }

    /** @return array{0: IssuedLetter, 1: User} letter and the applicant (draft owner) */
    private function issued(): array
    {
        [$application, $decision, $approver] = $this->confirmedLjup();
        $this->actingAs($approver)->withSession(['auth.password_confirmed_at' => time()])
            ->post(route('kejuruteraan.letters.issue', [$application, $decision]));
        auth()->logout();
        $this->flushSession(); // the officer's flash message must not reach the applicant's request
        $letter = IssuedLetter::query()->latest('created_at')->firstOrFail();
        $owner = User::query()->findOrFail(ApplicantDraft::query()->whereKey($this->draftId($letter))->value('user_id'));

        return [$letter, $owner];
    }

    private function draftId(IssuedLetter $letter): string
    {
        return PaidCheckJourney::query()->where('application_id', $letter->application_id)->value('draft_id');
    }

    public function test_issue_queues_one_outbox_row_and_sweeper_sends_once(): void
    {
        Notification::fake();
        [$letter, $owner] = $this->issued();

        $row = NotificationOutbox::query()->sole();
        $this->assertSame($owner->id, $row->user_id);
        $this->assertSame(LjupLetterIssued::class, $row->notification);
        $this->assertNotNull($row->sent_at, 'sent right after the issuing transaction');
        Notification::assertSentToTimes($owner, LjupLetterIssued::class, 1);

        $this->artisan('notifications:outbox')->assertExitCode(0);
        Notification::assertSentToTimes($owner, LjupLetterIssued::class, 1);
    }

    public function test_unsent_outbox_rows_are_sent_by_the_sweeper(): void
    {
        Notification::fake();
        [$letter, $owner] = $this->issued();
        NotificationOutbox::query()->update(['sent_at' => null]);

        $this->artisan('notifications:outbox')->assertExitCode(0);

        Notification::assertSentToTimes($owner, LjupLetterIssued::class, 2);
        $this->assertNotNull(NotificationOutbox::query()->sole()->sent_at);
    }

    public function test_failed_letter_queues_no_notification(): void
    {
        Notification::fake();
        $this->app->instance(PdfSigner::class, new class implements PdfSigner
        {
            public function sign(string $inputPath, string $outputPath, SignatureRequest $request): SignatureResult
            {
                throw new SigningFailed('down');
            }
        });
        $this->issued();

        $this->assertSame(0, NotificationOutbox::query()->count());
        Notification::assertNothingSent();
    }

    public function test_mail_names_the_letter_and_links_to_the_portal(): void
    {
        [$letter, $owner] = $this->issued();

        $mail = (new LjupLetterIssued($letter->id))->toMail($owner);
        $this->assertStringContainsString($letter->reference_no, $mail->subject);
        $this->assertStringContainsString(route('portal.drafts.edit', $this->draftId($letter)), $mail->actionUrl);
    }

    public function test_portal_lists_only_issued_letters_for_owner(): void
    {
        [$letter, $owner] = $this->issued();

        $this->actingAs($owner)->get(route('portal.drafts.edit', $this->draftId($letter)))->assertOk()
            ->assertSee('Surat keputusan')->assertSee($letter->reference_no)->assertSee('Aktif')
            ->assertSee(route('portal.letters.download', [$this->draftId($letter), $letter]))
            ->assertSee(route('verify.show', $letter->verification_code));
    }

    public function test_other_applicant_gets_404(): void
    {
        [$letter] = $this->issued();

        $this->actingAs($this->applicant('lain@example.test'))->get(route('portal.letters.download', [$this->draftId($letter), $letter]))->assertNotFound();
    }

    public function test_pending_letter_hidden(): void
    {
        [$letter, $owner] = $this->issued();
        $letter->forceFill(['state' => 'pending'])->save();

        $this->actingAs($owner)->get(route('portal.drafts.edit', $this->draftId($letter)))->assertOk()->assertDontSee($letter->reference_no);
        $this->actingAs($owner)->get(route('portal.letters.download', [$this->draftId($letter), $letter]))->assertNotFound();
    }

    public function test_download_letter_and_signed_plan_with_integrity_check(): void
    {
        [$letter, $owner] = $this->issued();
        $plan = SignedDocument::query()->where('kind', 'approved_plan')->sole();
        $listed = SignedDocument::query()->where('kind', 'listed')->firstOrFail();

        $this->actingAs($owner)->get(route('portal.letters.download', [$this->draftId($letter), $letter]))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->actingAs($owner)->get(route('portal.letters.download', [$this->draftId($letter), $letter, $plan->id]))->assertOk();
        $this->actingAs($owner)->get(route('portal.letters.download', [$this->draftId($letter), $letter, $listed->id]))->assertNotFound();

        Storage::disk(config('signing.storage_disk'))->put($plan->storage_path, 'tampered');
        $this->actingAs($owner)->get(route('portal.letters.download', [$this->draftId($letter), $letter, $plan->id]))->assertStatus(409);
    }
}

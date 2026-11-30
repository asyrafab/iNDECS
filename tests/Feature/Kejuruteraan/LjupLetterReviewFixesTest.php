<?php

declare(strict_types=1);

namespace Tests\Feature\Kejuruteraan;

use App\Contracts\PdfSigner;
use App\Jobs\IssueLjupLetter;
use App\Models\IssuedLetter;
use App\Models\User;
use App\Services\Signing\FakePdfSigner;
use App\Services\Signing\VerificationPresenter;
use App\Support\Signing\SignatureRequest;
use App\Support\Signing\SignatureResult;
use App\Support\Signing\SigningFailed;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** KEJ-001 final review: duplicate jobs, stale retries, public title and IC-safe masking. */
final class LjupLetterReviewFixesTest extends TestCase
{
    use BuildsIssuableLjup, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLjupOfficerWorld();
        $this->approveTemplates();
        config(['signing.approved_plan_types.LJUP' => ['kej_ljup_pelan_lampu']]);
    }

    private function issue(User $approver, $decision)
    {
        return $this->actingAs($approver)->withSession(['auth.password_confirmed_at' => time()])
            ->post(route('kejuruteraan.letters.issue', [$decision->application_id, $decision->id]));
    }

    private function failingSigner(): void
    {
        $this->app->instance(PdfSigner::class, new class implements PdfSigner
        {
            public function sign(string $inputPath, string $outputPath, SignatureRequest $request): SignatureResult
            {
                throw new SigningFailed('down');
            }
        });
    }

    public function test_a_second_job_running_at_the_same_time_cannot_overwrite_the_issued_file(): void
    {
        // The first signing call starts a second job for the same letter, as a duplicate queue run would.
        $this->failingSigner();
        [$application, $decision, $approver] = $this->confirmedLjup();
        $this->issue($approver, $decision);
        $letter = IssuedLetter::query()->sole();
        $this->assertSame('pending', $letter->state);

        $signer = new class implements PdfSigner
        {
            public ?string $letterId = null;

            private bool $reentered = false;

            public function sign(string $inputPath, string $outputPath, SignatureRequest $request): SignatureResult
            {
                if (! $this->reentered && $this->letterId !== null) {
                    $this->reentered = true;
                    app()->call([new IssueLjupLetter($this->letterId), 'handle']);
                }
                (new FakePdfSigner)->sign($inputPath, $outputPath, $request);
                file_put_contents($outputPath, "\n%".uniqid('', true), FILE_APPEND);

                return new SignatureResult((string) hash_file('sha256', $outputPath), str_repeat('f', 64), 'CN=Fake', 'PAdES-B-B');
            }
        };
        $signer->letterId = $letter->id;
        $this->app->instance(PdfSigner::class, $signer);

        app()->call([new IssueLjupLetter($letter->id), 'handle']);

        $letter->refresh();
        $this->assertSame('issued', $letter->state);
        $disk = Storage::disk(config('signing.storage_disk'));
        $this->assertSame($letter->signed_sha256, hash('sha256', $disk->get($letter->storage_path)));
        $this->actingAs($this->engineer())->get(route('kejuruteraan.letters.download', [$application, $letter]))->assertOk();
        $this->assertCount(1, $disk->allFiles('signed/letters'), 'no orphan signed letter files');
    }

    public function test_failed_attempt_leaves_no_signed_letter_file(): void
    {
        $this->app->instance(PdfSigner::class, new FakePdfSigner);
        [$application, $decision, $approver] = $this->confirmedLjup();
        // The transition fails after signing: the approver lost the role between issue and job.
        $this->failingSigner();
        $this->issue($approver, $decision);
        $letter = IssuedLetter::query()->sole();
        $approver->forceFill(['role' => 'engineering_officer'])->save();
        $this->app->instance(PdfSigner::class, new FakePdfSigner);

        app()->call([new IssueLjupLetter($letter->id), 'handle']);

        $this->assertNotSame('issued', $letter->fresh()->state);
        $this->assertSame([], Storage::disk(config('signing.storage_disk'))->allFiles('signed/letters'));
    }

    public function test_stale_letter_retry_cannot_supersede_a_newer_letter(): void
    {
        $this->failingSigner();
        [$application, $first, $approver] = $this->confirmedLjup();
        $this->issue($approver, $first);
        $stale = IssuedLetter::query()->sole();

        $this->app->instance(PdfSigner::class, new FakePdfSigner);
        $second = $this->confirmLjup($approver, $application, $this->recommendLjup($this->engineer(), $application->fresh(), 'reject'));
        $this->issue($approver, $second);
        $current = IssuedLetter::query()->whereKeyNot($stale->id)->sole();
        $this->assertSame(['issued', 'active'], [$current->state, $current->status]);

        $this->artisan('letters:retry', ['--id' => $stale->id])->assertExitCode(0);

        $this->assertSame('failed', $stale->fresh()->state);
        $this->assertStringContainsString('lebih baharu', (string) $stale->fresh()->last_error);
        $this->assertSame(['issued', 'active'], [$current->fresh()->state, $current->fresh()->status]);
        $this->assertSame(['decision', 'rejected'], [$application->fresh()->current_stage->value, $application->fresh()->current_status->value]);
    }

    public function test_bulk_retry_skips_failed_letters(): void
    {
        $this->failingSigner();
        [, $decision, $approver] = $this->confirmedLjup();
        $this->issue($approver, $decision);
        IssuedLetter::query()->update(['state' => 'failed']);
        $this->app->instance(PdfSigner::class, new FakePdfSigner);

        $this->artisan('letters:retry')->assertExitCode(0);
        $this->assertSame('failed', IssuedLetter::query()->sole()->state);

        $this->artisan('letters:retry', ['--id' => IssuedLetter::query()->sole()->id])->assertExitCode(0);
        $this->assertSame('issued', IssuedLetter::query()->sole()->state);
    }

    public function test_retry_button_only_after_an_error_and_failure_is_labelled(): void
    {
        $this->failingSigner();
        [$application, $decision, $approver] = $this->confirmedLjup();
        $this->issue($approver, $decision);

        $this->actingAs($approver)->get(route('kejuruteraan.show', $application))
            ->assertSee('Gagal dikeluarkan')->assertSee('Cuba semula');

        IssuedLetter::query()->update(['last_error' => null, 'attempts' => 0]);
        $this->actingAs($approver)->get(route('kejuruteraan.show', $application))
            ->assertSee('Sedang disediakan')->assertDontSee('Cuba semula');
    }

    public function test_public_page_does_not_show_the_free_text_title(): void
    {
        [$application, $decision, $approver] = $this->confirmedLjup();
        DB::table('core.applications')->where('id', $application->id)->update(['title' => 'Cadangan di No. 12 Jalan SENTINEL-TAJUK']);
        $this->issue($approver, $decision);
        auth()->logout();
        $letter = IssuedLetter::query()->sole();

        $this->get(route('verify.show', $letter->verification_code))->assertOk()->assertDontSee('SENTINEL-TAJUK');
        $this->assertArrayNotHasKey('title', app(VerificationPresenter::class)->for($letter->verification_code));
    }

    public function test_mask_never_reveals_digits(): void
    {
        $this->assertSame('X A.', VerificationPresenter::mask('880101-07-5555 Ahmad'));
        $this->assertSame('Ahmad X.', VerificationPresenter::mask('Ahmad 880101075555'));
        $this->assertSame('Syarikat T. B. S. B.', VerificationPresenter::mask('Syarikat Taman Bukit Sdn Bhd'));
    }

    public function test_letters_reserved_in_the_same_second_still_supersede(): void
    {
        [$application, $first, $approver] = $this->confirmedLjup();
        $this->issue($approver, $first);
        $old = IssuedLetter::query()->sole();
        $second = $this->confirmLjup($approver, $application, $this->recommendLjup($this->engineer(), $application->fresh(), 'reject'));
        $this->failingSigner();
        $this->issue($approver, $second);
        $new = IssuedLetter::query()->whereKeyNot($old->id)->sole();
        DB::table('core.issued_letters')->where('id', $new->id)->update(['created_at' => $old->created_at]);
        $this->app->instance(PdfSigner::class, new FakePdfSigner);

        $this->artisan('letters:retry', ['--id' => $new->id])->assertExitCode(0);

        $this->assertSame(['issued', 'active'], [$new->fresh()->state, $new->fresh()->status]);
        $this->assertSame('superseded', $old->fresh()->status);
    }
}

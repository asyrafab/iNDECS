<?php

declare(strict_types=1);

namespace Tests\Feature\Kejuruteraan;

use App\Contracts\PdfSigner;
use App\Models\AuditLog;
use App\Models\IssuedLetter;
use App\Models\SignedDocument;
use App\Models\User;
use App\Services\Signing\FakePdfSigner;
use App\Services\Signing\LetterRenderer;
use App\Support\Signing\SignatureRequest;
use App\Support\Signing\SignatureResult;
use App\Support\Signing\SigningFailed;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** KEJ-001 Task 5: issuing signed LJUP letters with the approved plans. */
final class LjupLetterIssueTest extends TestCase
{
    use BuildsIssuableLjup, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLjupOfficerWorld();
        $this->approveTemplates();
        config(['signing.approved_plan_types.LJUP' => ['kej_ljup_pelan_lampu', 'kej_ljup_laporan_fotometrik', 'kej_ljup_gambar_tapak']]);
    }

    private function issue(User $approver, $decision)
    {
        return $this->actingAs($approver)->withSession(['auth.password_confirmed_at' => time()])
            ->post(route('kejuruteraan.letters.issue', [$decision->application_id, $decision->id]));
    }

    /** A signer that fails the first $failures calls, then behaves like the fake signer. */
    private function flakySigner(int $failures): void
    {
        $this->app->instance(PdfSigner::class, new class($failures) implements PdfSigner
        {
            public function __construct(private int $failures) {}

            public function sign(string $inputPath, string $outputPath, SignatureRequest $request): SignatureResult
            {
                if ($this->failures-- > 0) {
                    throw new SigningFailed('Signer unavailable.');
                }

                return (new FakePdfSigner)->sign($inputPath, $outputPath, $request);
            }
        });
    }

    public function test_unapproved_template_only_previews(): void
    {
        config(['signing.templates.ljup-lulus-v1.approved' => false]);
        [$application, $decision, $approver] = $this->confirmedLjup();

        $this->issue($approver, $decision)->assertStatus(409);
        $this->actingAs($approver)->get(route('kejuruteraan.letters.preview', [$application, $decision]))
            ->assertOk()->assertHeader('Content-Type', 'application/pdf');

        $this->assertSame(0, IssuedLetter::query()->count());
        $this->assertSame(0, DB::table('core.letter_sequences')->count());
        $html = app(LetterRenderer::class)->html('ljup-lulus-v1', ['reference_no' => null, 'plans' => []], null, true);
        $this->assertStringContainsString('DRAF — BUKAN SURAT RASMI', $html);
        $this->assertStringNotContainsString('/sahkan/', $html);
    }

    public function test_issue_requires_password_confirmation(): void
    {
        [, $decision, $approver] = $this->confirmedLjup();

        $this->actingAs($approver)->post(route('kejuruteraan.letters.issue', [$decision->application_id, $decision->id]))
            ->assertRedirect(route('password.confirm'));
        $this->assertSame(0, IssuedLetter::query()->count());
    }

    public function test_issue_reserves_reference_and_job_issues_lulus_letter(): void
    {
        [$application, $decision, $approver] = $this->confirmedLjup();

        $this->issue($approver, $decision)->assertRedirect();

        $letter = IssuedLetter::query()->sole();
        $this->assertSame('MBSP/JKEJ/LJUP/'.now()->year.'/00001', $letter->reference_no);
        $this->assertSame('issued', $letter->state);
        $this->assertSame('active', $letter->status);
        $this->assertSame('ljup-lulus-v1', $letter->template_key);
        $this->assertSame($approver->id, $letter->issued_by);
        $disk = Storage::disk(config('signing.storage_disk'));
        $this->assertTrue($disk->exists($letter->storage_path));
        $this->assertSame(hash('sha256', $disk->get($letter->storage_path)), $letter->signed_sha256);
        $this->assertNotSame($letter->unsigned_sha256, $letter->signed_sha256);
        $this->assertSame('PAdES-B-B', $letter->signature_level);
        $this->assertSame('Syarikat Ujian Lampu Sdn Bhd', $letter->content_snapshot['owner']);
        $this->assertSame('Ir. Penandatangan Ujian', $letter->content_snapshot['signatory']['name']);

        $fresh = $application->fresh();
        $this->assertSame('approval_issued', $fresh->current_stage->value);
        $this->assertSame('approved', $fresh->current_status->value);
        $this->assertTrue($fresh->stageHistory()->where('action', 'ljup_issue_approval')->where('actor_id', $approver->id)->exists());
        $this->assertTrue(AuditLog::query()->where('event', 'ljup_letter_issued')->exists());
        $letterRow = SignedDocument::query()->where('kind', 'letter')->sole();
        $this->assertSame($letter->verification_code, $letterRow->verification_code);
        $this->assertSame($letter->signed_sha256, $letterRow->signed_sha256);
    }

    public function test_lulus_signs_allowed_pdfs_and_lists_others(): void
    {
        $draft = $this->ljupDraft($this->applicant('psp'.uniqid().'@example.test'));
        $this->ljupUpload($draft, 'pelan_lampu');
        $this->ljupUpload($draft, 'laporan_fotometrik', "%PDF-1.4\n1 0 obj << /Encrypt 2 0 R >> endobj\n%%EOF");
        $this->ljupUpload($draft, 'gambar_tapak', "\xFF\xD8\xFFjpeg", ['mime' => 'image/jpeg', 'original_name' => 'tapak.jpg']);
        [$application] = $this->paidLjup($draft);
        [, $decision, $approver] = $this->confirmedLjup('approve', $application);

        $this->issue($approver, $decision)->assertRedirect();

        $plans = SignedDocument::query()->where('kind', '!=', 'letter')->get()->keyBy('file_name');
        $this->assertCount(3, $plans);
        $this->assertSame('approved_plan', $plans['pelan_lampu.pdf']->kind);
        $this->assertNotNull($plans['pelan_lampu.pdf']->signed_sha256);
        $this->assertTrue(Storage::disk(config('signing.storage_disk'))->exists($plans['pelan_lampu.pdf']->storage_path));
        $this->assertSame(['listed', 'encrypted'], [$plans['laporan_fotometrik.pdf']->kind, $plans['laporan_fotometrik.pdf']->not_signed_reason]);
        $this->assertNull($plans['laporan_fotometrik.pdf']->signed_sha256);
        $this->assertSame(['listed', 'not_pdf'], [$plans['tapak.jpg']->kind, $plans['tapak.jpg']->not_signed_reason]);
        $this->assertSame(3, collect($plans)->pluck('verification_code')->unique()->count());
        // The letter lists every file with its code.
        $listed = collect(IssuedLetter::query()->sole()->content_snapshot['plans'])->pluck('code')->sort()->values()->all();
        $this->assertSame($plans->pluck('verification_code')->sort()->values()->all(), $listed);
    }

    public function test_files_outside_the_allowed_types_are_listed_not_signed(): void
    {
        config(['signing.approved_plan_types.LJUP' => ['kej_ljup_pelan_lampu']]);
        [, $decision, $approver] = $this->confirmedLjup();

        $this->issue($approver, $decision)->assertRedirect();

        $this->assertSame(['listed', 'not_checklist'], [SignedDocument::query()->where('file_name', 'laporan_fotometrik.pdf')->sole()->kind,
            SignedDocument::query()->where('file_name', 'laporan_fotometrik.pdf')->sole()->not_signed_reason]);
    }

    public function test_tolak_moves_to_decision_rejected_and_signs_no_plans(): void
    {
        [$application, $decision, $approver] = $this->confirmedLjup('reject');

        $this->issue($approver, $decision)->assertRedirect();

        $this->assertSame('ljup-tolak-v1', IssuedLetter::query()->sole()->template_key);
        $this->assertSame(['decision', 'rejected'], [$application->fresh()->current_stage->value, $application->fresh()->current_status->value]);
        $this->assertSame(['letter'], SignedDocument::query()->pluck('kind')->all());
    }

    public function test_amend_decision_cannot_be_issued(): void
    {
        [, $decision, $approver] = $this->confirmedLjup('amend');

        $this->issue($approver, $decision)->assertStatus(409);
        $this->assertSame(0, IssuedLetter::query()->count());
    }

    public function test_officer_without_decide_cannot_issue(): void
    {
        [, $decision] = $this->confirmedLjup();

        $this->issue($this->engineer('senior_engineering_officer'), $decision)->assertForbidden();
    }

    public function test_double_issue_creates_one_letter(): void
    {
        [, $decision, $approver] = $this->confirmedLjup();

        $this->issue($approver, $decision)->assertRedirect();
        $this->issue($approver, $decision)->assertStatus(409);

        $this->assertSame(1, IssuedLetter::query()->count());
        $this->assertSame(1, (int) DB::table('core.letter_sequences')->value('last_number'));
    }

    public function test_signing_failure_keeps_pending_and_retry_reuses_reference(): void
    {
        $this->flakySigner(1);
        [$application, $decision, $approver] = $this->confirmedLjup();

        $this->issue($approver, $decision)->assertRedirect();
        $letter = IssuedLetter::query()->sole();
        $this->assertSame('pending', $letter->state);
        $this->assertStringContainsString('Signer unavailable', $letter->last_error);
        $this->assertSame(1, $letter->attempts);
        $this->assertSame('technical_circulation', $application->fresh()->current_stage->value);
        $codes = SignedDocument::query()->orderBy('id')->pluck('verification_code')->all();

        $this->actingAs($approver)->post(route('kejuruteraan.letters.retry', [$application, $letter]))->assertRedirect();

        $letter->refresh();
        $this->assertSame('issued', $letter->state);
        $this->assertSame('MBSP/JKEJ/LJUP/'.now()->year.'/00001', $letter->reference_no);
        $this->assertSame($codes, SignedDocument::query()->orderBy('id')->pluck('verification_code')->all());
        $this->assertSame(1, (int) DB::table('core.letter_sequences')->value('last_number'));
    }

    public function test_letter_fails_after_three_attempts_and_retry_command_resets_it(): void
    {
        $this->flakySigner(3);
        [$application, $decision, $approver] = $this->confirmedLjup();
        $this->issue($approver, $decision);
        $letter = IssuedLetter::query()->sole();
        foreach (range(1, 2) as $ignored) {
            $this->artisan('letters:retry', ['--id' => $letter->id])->assertExitCode(0);
        }
        $this->assertSame('failed', $letter->fresh()->state);

        $this->artisan('letters:retry', ['--id' => $letter->id])->assertExitCode(0);
        $this->assertSame('issued', $letter->fresh()->state);
    }

    public function test_approver_lost_permission_fails_visibly(): void
    {
        $this->flakySigner(1);
        [$application, $decision, $approver] = $this->confirmedLjup();
        $this->issue($approver, $decision);
        $approver->forceFill(['role' => 'engineering_officer'])->save();

        $this->artisan('letters:retry')->assertExitCode(0);

        $letter = IssuedLetter::query()->sole();
        $this->assertNotSame('issued', $letter->state);
        $this->assertNotNull($letter->last_error);
        $this->assertSame('technical_circulation', $application->fresh()->current_stage->value);
    }

    public function test_new_letter_supersedes_previous_only_when_issued(): void
    {
        [$application, $first, $approver] = $this->confirmedLjup();
        $this->issue($approver, $first)->assertRedirect();
        $old = IssuedLetter::query()->sole();

        $second = $this->confirmLjup($approver, $application, $this->recommendLjup($this->engineer(), $application->fresh(), 'reject'));
        $this->flakySigner(1);
        $this->issue($approver, $second)->assertRedirect();
        $new = IssuedLetter::query()->whereKeyNot($old->id)->sole();
        $this->assertSame('pending', $new->state);
        $this->assertSame('active', $old->fresh()->status);

        $this->actingAs($approver)->post(route('kejuruteraan.letters.retry', [$application, $new]))->assertRedirect();
        $this->assertSame('superseded', $old->fresh()->status);
        $this->assertSame($new->id, $old->fresh()->superseded_by);
        $this->assertSame(['issued', 'active'], [$new->fresh()->state, $new->fresh()->status]);
        $this->assertSame('MBSP/JKEJ/LJUP/'.now()->year.'/00002', $new->fresh()->reference_no);
        $this->assertSame(['decision', 'rejected'], [$application->fresh()->current_stage->value, $application->fresh()->current_status->value]);
    }

    public function test_revoke_requires_reason_and_marks_revoked(): void
    {
        [$application, $decision, $approver] = $this->confirmedLjup();
        $this->issue($approver, $decision);
        $letter = IssuedLetter::query()->sole();
        $revoke = fn (string $reason) => $this->actingAs($approver)->withSession(['auth.password_confirmed_at' => time()])
            ->post(route('kejuruteraan.letters.revoke', [$application, $letter]), ['reason' => $reason]);

        $revoke('')->assertSessionHasErrors('reason', null, 'letter');
        $revoke('Dikeluarkan atas maklumat yang salah.')->assertRedirect();

        $letter->refresh();
        $this->assertSame('revoked', $letter->status);
        $this->assertSame($approver->id, $letter->revoked_by);
        $this->assertSame('Dikeluarkan atas maklumat yang salah.', $letter->revoke_reason);
        $this->assertTrue(AuditLog::query()->where('event', 'ljup_letter_revoked')->exists());
        $this->assertSame('approval_issued', $application->fresh()->current_stage->value);
        $revoke('Lagi')->assertStatus(409);
    }

    public function test_download_requires_ljup_access_and_checks_integrity(): void
    {
        [$application, $decision, $approver] = $this->confirmedLjup();
        $this->issue($approver, $decision);
        $letter = IssuedLetter::query()->sole();

        $this->actingAs($this->engineer())->get(route('kejuruteraan.letters.download', [$application, $letter]))
            ->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->actingAs(User::factory()->create(['department_id' => 'JBANG', 'role' => 'building_officer']))
            ->get(route('kejuruteraan.letters.download', [$application, $letter]))->assertForbidden();

        Storage::disk(config('signing.storage_disk'))->put($letter->storage_path, 'tampered');
        $this->actingAs($this->engineer())->get(route('kejuruteraan.letters.download', [$application, $letter]))->assertStatus(409);
    }

    public function test_section_lists_issued_letter_for_officers(): void
    {
        [$application, $decision, $approver] = $this->confirmedLjup();
        $this->issue($approver, $decision);
        $letter = IssuedLetter::query()->sole();

        $this->actingAs($this->engineer())->get(route('kejuruteraan.show', $application))->assertOk()
            ->assertSee($letter->reference_no)->assertSee('Aktif')->assertDontSee('Batalkan surat');
        $this->actingAs($approver)->get(route('kejuruteraan.show', $application))->assertOk()->assertSee('Batalkan surat');
    }
}

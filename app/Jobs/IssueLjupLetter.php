<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Contracts\PdfSigner;
use App\Models\Application;
use App\Models\ApplicationDocument;
use App\Models\AuditLog;
use App\Models\IssuedLetter;
use App\Models\SignedDocument;
use App\Models\User;
use App\Notifications\Kejuruteraan\LjupLetterIssued;
use App\Services\NotificationOutboxService;
use App\Services\Signing\LetterRenderer;
use App\Services\WorkflowService;
use App\Support\Signing\SignatureRequest;
use App\Support\Signing\SigningFailed;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * KEJ-001: renders and signs a reserved letter, signs its approved plans, then in one transaction marks it
 * issued, supersedes the previous letter and moves the application through WorkflowService.
 * Idempotent: an issued letter is left alone, signed plans are kept, the reference and codes never change.
 * Failures are recorded on the letter (never thrown), so the request that issued it is not affected.
 */
final class IssueLjupLetter implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const MAX_ATTEMPTS = 3;

    public int $tries = 1;

    public function __construct(public readonly string $letterId) {}

    public function handle(PdfSigner $signer, LetterRenderer $renderer, WorkflowService $workflow, NotificationOutboxService $outbox): void
    {
        $letter = IssuedLetter::query()->find($this->letterId);
        if ($letter === null || $letter->state !== 'pending') {
            return;
        }
        $disk = Storage::disk((string) config('signing.storage_disk'));
        $temp = [];
        try {
            $request = new SignatureRequest('Dikeluarkan oleh iNDECS, '.$letter->reference_no, 'Seberang Perai');
            // Plans first: a plan found to be password-locked is listed, and the letter must say so.
            foreach (SignedDocument::query()->where('issued_letter_id', $letter->id)->where('kind', 'approved_plan')->whereNull('signed_sha256')->get() as $plan) {
                $this->signPlan($plan, $signer, $request, $disk, $temp);
            }
            $kinds = SignedDocument::query()->where('issued_letter_id', $letter->id)->pluck('kind', 'verification_code');
            $content = $letter->content_snapshot;
            $content['plans'] = array_map(fn (array $p): array => ['kind' => $kinds[$p['code']] ?? $p['kind']] + $p, $content['plans'] ?? []);
            $letter->forceFill(['content_snapshot' => $content])->save();

            $unsigned = $renderer->render($letter->template_key, $content, $letter->verification_code, false);
            $temp[] = $in = $this->tempFile($unsigned);
            $temp[] = $out = $this->tempFile('');
            $result = $signer->sign($in, $out, $request);
            $letterPath = 'signed/letters/'.$letter->created_at->format('Y').'/'.$letter->id.'.pdf';
            $disk->put($letterPath, (string) file_get_contents($out));

            DB::transaction(function () use ($letter, $result, $unsigned, $letterPath, $disk, $workflow, $outbox): void {
                $locked = IssuedLetter::query()->lockForUpdate()->findOrFail($letter->id);
                if ($locked->state !== 'pending') {
                    return;
                }
                $application = Application::query()->lockForUpdate()->findOrFail($locked->application_id);
                $previous = IssuedLetter::query()->where('application_id', $application->id)->whereKeyNot($locked->id)
                    ->where('state', 'issued')->where('status', 'active')->lockForUpdate()->get();
                foreach ($previous as $old) {
                    $old->forceFill(['status' => 'superseded', 'superseded_by' => $locked->id])->save();
                }
                $issuer = User::query()->findOrFail($locked->issued_by);
                $outcome = $locked->content_snapshot['outcome'] ?? null;
                $workflow->transition($application, $outcome === 'approve' ? 'ljup_issue_approval' : 'ljup_issue_refusal',
                    $application->row_version, $issuer, 'Surat '.$locked->reference_no);
                $locked->forceFill(['state' => 'issued', 'issued_at' => now(), 'unsigned_sha256' => hash('sha256', $unsigned),
                    'signed_sha256' => $result->signedSha256, 'storage_path' => $letterPath, 'byte_size' => $disk->size($letterPath),
                    'certificate_fingerprint' => $result->certificateFingerprint, 'certificate_subject' => $result->certificateSubject,
                    'signature_level' => $result->level, 'last_error' => null])->save();
                SignedDocument::query()->where('issued_letter_id', $locked->id)->where('kind', 'letter')->update([
                    'original_sha256' => hash('sha256', $unsigned), 'signed_sha256' => $result->signedSha256,
                    'storage_path' => $letterPath, 'byte_size' => $disk->size($letterPath)]);
                AuditLog::query()->create(['auditable_type' => IssuedLetter::class, 'auditable_id' => $locked->id, 'actor_id' => $issuer->id,
                    'event' => 'ljup_letter_issued', 'after_values' => ['reference_no' => $locked->reference_no, 'signed_sha256' => $result->signedSha256,
                        'signature_level' => $result->level, 'superseded' => $previous->modelKeys()]]);
                // ADR-392 outbox: the applicant notice commits with the issue, or not at all.
                $applicant = DB::table('core.paid_check_journeys as j')->join('core.applicant_drafts as d', 'd.id', '=', 'j.draft_id')
                    ->where('j.application_id', $locked->application_id)->value('d.user_id');
                if ($applicant !== null) {
                    $outbox->queue((int) $applicant, LjupLetterIssued::class, ['letterId' => $locked->id]);
                }
            });
            try {
                $outbox->sendDue();
            } catch (Throwable $e) {
                report($e); // the scheduled sweeper retries
            }
        } catch (Throwable $e) {
            $attempts = $letter->attempts + 1;
            IssuedLetter::query()->whereKey($letter->id)->where('state', 'pending')->update([
                'attempts' => $attempts, 'last_error' => mb_substr($e->getMessage() ?: $e::class, 0, 1000),
                'state' => $attempts >= self::MAX_ATTEMPTS ? 'failed' : 'pending', 'updated_at' => now()]);
            report($e);
        } finally {
            foreach ($temp as $file) {
                @unlink($file);
            }
        }
    }

    private function signPlan(SignedDocument $plan, PdfSigner $signer, SignatureRequest $request, $disk, array &$temp): void
    {
        $document = ApplicationDocument::query()->findOrFail($plan->application_document_id);
        $source = $document->storageDisk();
        $path = $document->resolvedStoragePath();
        if (! $source->exists($path)) {
            throw new RuntimeException("Fail pelan {$plan->file_name} tidak dijumpai.");
        }
        $bytes = (string) $source->get($path);
        if ($plan->original_sha256 !== null && ! hash_equals($plan->original_sha256, hash('sha256', $bytes))) {
            throw new RuntimeException("Integriti fail pelan {$plan->file_name} tidak sepadan.");
        }
        $temp[] = $in = $this->tempFile($bytes);
        $temp[] = $out = $this->tempFile('');
        try {
            $result = $signer->sign($in, $out, $request);
        } catch (SigningFailed $e) {
            if (! $e->isEncrypted()) {
                throw $e;
            }
            $plan->forceFill(['kind' => 'listed', 'not_signed_reason' => 'encrypted'])->save();

            return;
        }
        $target = 'signed/plans/'.$plan->issued_letter_id.'/'.$plan->application_document_id.'.pdf';
        $disk->put($target, (string) file_get_contents($out));
        $plan->forceFill(['signed_sha256' => $result->signedSha256, 'storage_path' => $target, 'byte_size' => $disk->size($target)])->save();
    }

    private function tempFile(string $bytes): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'indecs-sign');
        file_put_contents($path, $bytes);

        return $path;
    }
}

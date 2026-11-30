<?php

declare(strict_types=1);

namespace App\Services\Kejuruteraan;

use App\Jobs\IssueLjupLetter;
use App\Models\AcceptedSubmission;
use App\Models\Application;
use App\Models\ApplicationDecision;
use App\Models\ApplicationDocument;
use App\Models\ApplicationRecommendation;
use App\Models\AuditLog;
use App\Models\IssuedLetter;
use App\Models\SignedDocument;
use App\Models\User;
use App\Services\Signing\LetterReferenceSequence;
use App\Services\Signing\LetterRenderer;
use App\Services\Signing\VerificationCode;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * KEJ-001: reserves an official LJUP letter (reference, codes, frozen content) in one transaction and hands
 * rendering and signing to IssueLjupLetter. Only confirmed Lulus/Tolak decisions with an approved template issue.
 */
final class LjupLetterService
{
    public const TEMPLATES = ['approve' => 'ljup-lulus-v1', 'reject' => 'ljup-tolak-v1'];

    public function __construct(
        private readonly LetterReferenceSequence $references,
        private readonly LetterRenderer $renderer,
    ) {}

    /** Unsigned, watermarked preview: no reference, no code, no record. */
    public function preview(User $officer, string $applicationId, string $decisionId): string
    {
        abort_unless($officer->canPerformLjup('access') && ($officer->canPerformLjup('review') || $officer->canDecideLjup()), 403);
        $application = Application::query()->visibleToLjupOfficer($officer)->findOrFail($applicationId);
        $decision = ApplicationDecision::query()->where('application_id', $application->id)->findOrFail($decisionId);
        abort_unless($decision->isConfirmed() && isset(self::TEMPLATES[$decision->outcome]), 409, 'Tiada templat surat bagi keputusan ini.');
        $content = $this->content($application, $decision, null, $this->plans($decision, withCodes: false));

        return $this->renderer->render(self::TEMPLATES[$decision->outcome], $content, null, true);
    }

    public function issue(User $approver, string $applicationId, string $decisionId): IssuedLetter
    {
        abort_unless($approver->canPerformLjup('access') && $approver->canDecideLjup(), 403);

        $letter = DB::transaction(function () use ($approver, $applicationId, $decisionId): IssuedLetter {
            $application = Application::query()->visibleToLjupOfficer($approver)->lockForUpdate()->findOrFail($applicationId);
            $decision = ApplicationDecision::query()->where('application_id', $application->id)->lockForUpdate()->findOrFail($decisionId);
            abort_unless($decision->isConfirmed(), 409, 'Keputusan belum disahkan.');
            abort_unless(isset(self::TEMPLATES[$decision->outcome]), 409, 'Keputusan Perlu pindaan belum boleh dikeluarkan sebagai surat rasmi.');
            $template = self::TEMPLATES[$decision->outcome];
            abort_unless((bool) config("signing.templates.{$template}.approved"), 409, 'Templat surat belum diluluskan oleh jabatan. Gunakan pratonton sahaja.');
            $latest = ApplicationRecommendation::query()->where('application_id', $application->id)->max('revision');
            abort_unless((int) $latest === $decision->recommendation_revision, 409, 'Syor yang lebih baharu wujud. Keputusan ini tidak lagi terkini.');
            abort_if(IssuedLetter::query()->where('decision_id', $decision->id)->exists(), 409, 'Surat bagi keputusan ini telah dikeluarkan.');
            $recommender = ApplicationRecommendation::query()->whereKey($decision->recommendation_id)->value('actor_id');
            abort_if((int) $recommender === (int) $approver->id, 403, 'Pelulus mesti berbeza daripada pegawai yang menyediakan syor.');

            $code = VerificationCode::generate();
            $plans = $this->plans($decision, withCodes: true);
            $reference = $this->references->next('LJUP', now());
            $letter = new IssuedLetter;
            $letter->forceFill([
                'application_id' => $application->id, 'decision_id' => $decision->id, 'reference_no' => $reference,
                'template_key' => $template, 'template_version' => LetterRenderer::templateVersion($template),
                'content_snapshot' => $this->content($application, $decision, $reference, $plans),
                'verification_code' => $code, 'state' => 'pending', 'status' => 'active', 'issued_by' => $approver->id,
            ])->save();
            $this->document($letter, ['kind' => 'letter', 'file_name' => str_replace('/', '-', $reference).'.pdf', 'verification_code' => $code]);
            foreach ($plans as $plan) {
                $this->document($letter, ['kind' => $plan['kind'], 'application_document_id' => $plan['document_id'], 'file_name' => $plan['file_name'],
                    'verification_code' => $plan['code'], 'original_sha256' => $plan['sha256'], 'not_signed_reason' => $plan['reason']]);
            }
            AuditLog::query()->create(['auditable_type' => IssuedLetter::class, 'auditable_id' => $letter->id, 'actor_id' => $approver->id,
                'event' => 'ljup_letter_reserved', 'after_values' => ['application_id' => $application->id, 'decision_id' => $decision->id,
                    'reference_no' => $reference, 'template_key' => $template], 'ip_address' => request()?->ip()]);

            return $letter;
        });
        DB::afterCommit(fn () => IssueLjupLetter::dispatch($letter->id));

        return $letter;
    }

    /** Re-queues a pending or failed letter; a failed letter gets a fresh set of attempts. */
    public function retry(?User $officer, string $letterId): void
    {
        if ($officer !== null) {
            abort_unless($officer->canPerformLjup('access') && $officer->canDecideLjup(), 403);
        }
        $letter = DB::transaction(function () use ($letterId): IssuedLetter {
            $letter = IssuedLetter::query()->lockForUpdate()->findOrFail($letterId);
            abort_if($letter->state === 'issued', 409, 'Surat telah dikeluarkan.');
            if ($letter->state === 'failed') {
                $letter->forceFill(['state' => 'pending', 'attempts' => 0])->save();
            }

            return $letter;
        });
        IssueLjupLetter::dispatch($letter->id);
    }

    public function revoke(User $approver, string $applicationId, string $letterId, string $reason): void
    {
        abort_unless($approver->canPerformLjup('access') && $approver->canDecideLjup(), 403);
        Validator::make(['reason' => $reason], ['reason' => ['required', 'string', 'max:2000']], [], ['reason' => 'sebab pembatalan'])
            ->validateWithBag('letter');
        DB::transaction(function () use ($approver, $applicationId, $letterId, $reason): void {
            Application::query()->visibleToLjupOfficer($approver)->findOrFail($applicationId);
            $letter = IssuedLetter::query()->where('application_id', $applicationId)->lockForUpdate()->findOrFail($letterId);
            abort_unless($letter->isIssued() && $letter->status === 'active', 409, 'Hanya surat aktif yang telah dikeluarkan boleh dibatalkan.');
            $letter->forceFill(['status' => 'revoked', 'revoked_by' => $approver->id, 'revoked_at' => now(), 'revoke_reason' => $reason])->save();
            AuditLog::query()->create(['auditable_type' => IssuedLetter::class, 'auditable_id' => $letter->id, 'actor_id' => $approver->id,
                'event' => 'ljup_letter_revoked', 'after_values' => ['reference_no' => $letter->reference_no, 'reason' => $reason],
                'ip_address' => request()?->ip()]);
        });
    }

    /**
     * The accepted submission's files, classified for a Lulus letter. Tolak letters cover no plans.
     *
     * @return list<array{document_id: ?string, file_name: string, sha256: ?string, kind: string, reason: ?string, code: ?string}>
     */
    private function plans(ApplicationDecision $decision, bool $withCodes): array
    {
        if ($decision->outcome !== 'approve') {
            return [];
        }
        $manifest = AcceptedSubmission::query()->whereKey($decision->accepted_submission_id)->value('document_manifest');
        $manifest = is_string($manifest) ? json_decode($manifest, true) : ($manifest ?? []);
        $allowed = (array) config('signing.approved_plan_types.LJUP', []);
        $types = ApplicationDocument::query()->whereIn('core.application_documents.id', array_column($manifest, 'id'))
            ->join('core.document_types as t', 't.id', '=', 'core.application_documents.document_type_id')
            ->pluck('t.code', 'core.application_documents.id');

        return array_map(function (array $entry) use ($allowed, $types, $withCodes): array {
            $isPdf = ($entry['mime_type'] ?? '') === 'application/pdf';
            $inList = in_array($types[$entry['id']] ?? null, $allowed, true);
            $reason = ! $inList ? 'not_checklist' : (! $isPdf ? 'not_pdf' : null);

            return ['document_id' => $entry['id'], 'file_name' => (string) $entry['name'], 'sha256' => $entry['sha256'] ?? null,
                'kind' => $reason === null ? 'approved_plan' : 'listed', 'reason' => $reason, 'code' => $withCodes ? VerificationCode::generate() : null];
        }, array_values($manifest));
    }

    private function content(Application $application, ApplicationDecision $decision, ?string $reference, array $plans): array
    {
        $draft = ApplicationRecommendation::query()->whereKey($decision->recommendation_id)->with('letterDraft')->first()?->letterDraft?->content_snapshot ?? [];

        return [
            'reference_no' => $reference, 'issued_date' => now()->timezone('Asia/Kuala_Lumpur')->format('d/m/Y'),
            'application_reference' => $application->application_reference, 'title' => $application->title,
            'outcome' => $decision->outcome, 'outcome_label' => $decision->outcomeLabel(),
            'recipient' => $draft['recipient'] ?? '', 'subject' => $draft['subject'] ?? '', 'body' => $draft['body'] ?? '',
            'conditions' => $decision->outcome === 'approve' ? ($draft['conditions'] ?? null) : null,
            'owner' => $decision->particulars['owner'] ?? null, 'lots' => $decision->particulars['lots'] ?? [],
            'signatory' => (array) config('signing.signatories.LJUP'),
            'plans' => array_map(fn (array $p): array => ['file_name' => $p['file_name'], 'code' => $p['code'], 'kind' => $p['kind']], $plans),
        ];
    }

    private function document(IssuedLetter $letter, array $attributes): void
    {
        $document = new SignedDocument;
        $document->forceFill($attributes + ['issued_letter_id' => $letter->id, 'created_at' => now()])->save();
    }
}

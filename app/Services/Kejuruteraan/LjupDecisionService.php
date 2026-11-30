<?php

declare(strict_types=1);

namespace App\Services\Kejuruteraan;

use App\Models\Application;
use App\Models\ApplicationDecision;
use App\Models\ApplicationRecommendation;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\ApplicationRecommendationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * KEJ-001 (ADR-392 increment 2): a delegated approver, different from the recommending officer, confirms or
 * returns the latest LJUP recommendation. Confirming pins the evidence and the owner/lots; it issues nothing.
 */
final class LjupDecisionService
{
    public function __construct(
        private readonly LjupRecommendationSource $source,
        private readonly ApplicationRecommendationService $recommendations,
        private readonly LjupParticulars $particulars,
    ) {}

    public function confirm(User $approver, string $applicationId, string $recommendationId, int $expectedRevision, ?string $note): ApplicationDecision
    {
        return $this->decide($approver, $applicationId, $recommendationId, $expectedRevision, 'confirmed', $note);
    }

    public function return(User $approver, string $applicationId, string $recommendationId, int $expectedRevision, string $note): ApplicationDecision
    {
        return $this->decide($approver, $applicationId, $recommendationId, $expectedRevision, 'returned', $note);
    }

    public function correctParticulars(User $officer, string $applicationId, string $ownerName, array $lots): void
    {
        abort_unless($officer->canPerformLjup('access') && ($officer->canPerformLjup('review') || $officer->canDecideLjup()), 403);
        $data = Validator::make(['owner_name' => $ownerName, 'lots' => $lots], LjupParticulars::rules(), [], LjupParticulars::attributes())
            ->validateWithBag('particulars');

        DB::transaction(function () use ($officer, $applicationId, $data): void {
            $application = Application::query()->visibleToLjupOfficer($officer)->lockForUpdate()->findOrFail($applicationId);
            $latest = $this->latestRecommendation($application->id);
            abort_if($latest !== null && ApplicationDecision::query()->where('recommendation_id', $latest->id)->where('kind', 'confirmed')->exists(),
                409, 'Butiran pemilik dan lot telah dikunci oleh keputusan yang disahkan.');
            $this->particulars->link($application, $data['owner_name'], LjupParticulars::normaliseLots($data['lots']), $officer->id);
        });
    }

    private function decide(User $approver, string $applicationId, string $recommendationId, int $expectedRevision, string $kind, ?string $note): ApplicationDecision
    {
        abort_unless($approver->canPerformLjup('access') && $approver->canDecideLjup(), 403);
        Validator::make(['note' => $note], ['note' => [$kind === 'returned' ? 'required' : 'nullable', 'string', 'max:4000']],
            [], ['note' => 'catatan'])->validateWithBag('decision');

        return DB::transaction(function () use ($approver, $applicationId, $recommendationId, $expectedRevision, $kind, $note): ApplicationDecision {
            Application::query()->visibleToLjupOfficer($approver)->findOrFail($applicationId);
            // The same lock and hash the recommending officer used: changed evidence cannot be confirmed.
            $context = $this->recommendations->context($approver, $applicationId, $this->source);
            $latest = $this->latestRecommendation($applicationId, lock: true);
            abort_unless($latest !== null && $latest->id === $recommendationId && $latest->revision === $expectedRevision
                && $context['revision'] === $expectedRevision, 409, 'Syor telah dikemas kini. Muat semula sebelum membuat keputusan.');
            abort_if((int) $latest->actor_id === (int) $approver->id, 403, 'Pelulus mesti berbeza daripada pegawai yang menyediakan syor.');
            abort_if(ApplicationDecision::query()->where('recommendation_id', $latest->id)->exists(), 409, 'Syor ini telah diputuskan.');
            abort_unless(hash_equals($latest->source_hash, $context['source_hash']), 409, 'Bukti telah berubah sejak syor disediakan. Syor baharu diperlukan.');

            $particulars = $this->particulars->current(Application::query()->findOrFail($applicationId));
            if ($kind === 'confirmed') {
                if (blank($particulars['owner'])) {
                    throw ValidationException::withMessages(['owner_name' => 'Rekodkan nama pemilik / pemaju sebelum mengesahkan keputusan.'])->errorBag('decision');
                }
                if (! LjupParticulars::withinJurisdiction($particulars['lots'])) {
                    throw ValidationException::withMessages(['lots' => 'Rekodkan sekurang-kurangnya satu lot dalam daerah dan mukim Seberang Perai sebelum mengesahkan keputusan.'])->errorBag('decision');
                }
            }

            $snapshot = $latest->source_snapshot;
            $decision = new ApplicationDecision;
            $decision->forceFill([
                'application_id' => $applicationId, 'recommendation_id' => $latest->id, 'recommendation_revision' => $latest->revision,
                'source_hash' => $latest->source_hash, 'accepted_submission_id' => $snapshot['accepted_submission_id'],
                'document_set_hash' => $snapshot['document_set_hash'], 'outcome' => $latest->outcome, 'kind' => $kind,
                'note' => filled($note) ? $note : null, 'particulars' => $particulars, 'actor_id' => $approver->id, 'decided_at' => now(),
            ])->save();
            AuditLog::query()->create(['auditable_type' => ApplicationDecision::class, 'auditable_id' => $decision->id, 'actor_id' => $approver->id,
                'event' => $kind === 'confirmed' ? 'ljup_decision_confirmed' : 'ljup_decision_returned',
                'after_values' => ['application_id' => $applicationId, 'recommendation_id' => $latest->id, 'revision' => $latest->revision,
                    'outcome' => $latest->outcome, 'kind' => $kind], 'ip_address' => request()?->ip()]);

            return $decision;
        });
    }

    private function latestRecommendation(string $applicationId, bool $lock = false): ?ApplicationRecommendation
    {
        $query = ApplicationRecommendation::query()->where('application_id', $applicationId)->orderByDesc('revision');

        return ($lock ? $query->lockForUpdate() : $query)->first();
    }
}

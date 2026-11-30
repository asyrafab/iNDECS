<?php

declare(strict_types=1);

namespace Tests\Feature\Kejuruteraan;

use App\Models\Application;
use App\Models\ApplicationDecision;
use App\Models\ApplicationRecommendation;
use App\Models\User;
use App\Services\ApplicationRecommendationService;
use App\Services\Kejuruteraan\LjupDecisionService;
use App\Services\Kejuruteraan\LjupRecommendationSource;

/** KEJ-001: a handed-over LJUP with a recommendation confirmed by a separate approver. */
trait BuildsIssuableLjup
{
    use BuildsHandedOverLjup;

    protected function approveTemplates(): void
    {
        config(['signing.templates.ljup-lulus-v1.approved' => true, 'signing.templates.ljup-tolak-v1.approved' => true,
            'signing.signatories.LJUP' => ['name' => 'Ir. Penandatangan Ujian', 'post' => 'Pengarah Kejuruteraan', 'on_behalf' => 'b.p. Datuk Bandar'],
            'signing.verify_base_url' => 'https://indecs.test']);
    }

    protected function recommendLjup(User $actor, Application $application, string $outcome = 'approve'): ApplicationRecommendation
    {
        $source = app(LjupRecommendationSource::class);
        $context = app(ApplicationRecommendationService::class)->context($actor, $application->id, $source);

        return app(ApplicationRecommendationService::class)->record($actor, $application->id, $source, [
            'expected_revision' => $context['revision'], 'source_hash' => $context['source_hash'], 'outcome' => $outcome,
            'reasons' => 'Pelan mematuhi piawaian.', 'conditions' => 'Tiang mengikut pelan.', 'evidence_references' => 'Pelan lampu, hlm 1.',
            'missing_document_explanation' => 'Tiada.', 'recipient' => "Perunding Ujian\nJalan Ujian", 'subject' => 'Keputusan LJUP', 'letter_body' => 'Teks surat keputusan.',
        ]);
    }

    protected function confirmLjup(User $approver, Application $application, ApplicationRecommendation $recommendation): ApplicationDecision
    {
        return app(LjupDecisionService::class)->confirm($approver, $application->id, $recommendation->id, $recommendation->revision, null);
    }

    /** @return array{0: Application, 1: ApplicationDecision, 2: User} application, confirmed decision, approver */
    protected function confirmedLjup(string $outcome = 'approve', ?Application $application = null): array
    {
        $application ??= $this->paidLjup()[0];
        $approver = $this->engineer('kejuruteraan_ljup_approver');
        $decision = $this->confirmLjup($approver, $application, $this->recommendLjup($this->engineer(), $application, $outcome));

        return [$application->fresh(), $decision, $approver];
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Portal;

use App\Enums\AmiraMood;
use App\Enums\ApplicationStatus;
use App\Enums\PaidCheckState;
use App\Models\ApplicantDraft;
use App\Models\User;
use App\Services\Precheck\DraftChecklist;
use Illuminate\Support\Collection;

/**
 * Builds the applicant's "Fail saya" board and AMIRA's opening state.
 * Drafts with pre-check items needing the PSP move to "Perlu tindakan anda" (ADR-363);
 * formal files join the action/closed sections in later increments.
 */
final class PortalBoard
{
    public const ACTIVE_LIMIT = 20;

    public function __construct(private readonly DraftChecklist $checklists) {}

    /**
     * @return array{sections: array{action: Collection, active: Collection, closed: Collection}, draftCount: int, todos: list<array{text: string, href: string}>, progress: array<string, array{ready: int, total: int}>, mood: AmiraMood, greeting: string}
     */
    public function for(User $user, bool $justSaved = false, ?ApplicantDraft $focus = null): array
    {
        $drafts = ApplicantDraft::query()->accessibleBy($user);
        $todos = [];
        if (! $user->email_verified_at) {
            $todos[] = ['text' => 'Sahkan emel anda untuk mula menyediakan permohonan.', 'href' => route('portal.account')];
        }
        $shown = (clone $drafts)->with('applicationType')->orderByDesc('updated_at')->orderByDesc('id')->limit(self::ACTIVE_LIMIT)->get();
        $progress = [];
        $action = collect();
        $active = collect();
        foreach ($shown as $draft) {
            // Bounded: at most ACTIVE_LIMIT checklists per page view.
            $list = $this->checklists->for($draft);
            $needs = count(array_filter($list['items'], fn (array $item) => $item['label']->needsAction()));
            if ($list['available']) {
                $progress[$draft->id] = ['ready' => $list['required_ready'], 'total' => $list['required_total']];
            }
            $journey = $draft->journey()->first();
            if ($journey?->state === PaidCheckState::AwaitingApplicant) {
                $action->push($draft);
                $todos[] = ['text' => "{$draft->title}: keputusan semakan AIRS sedia", 'href' => route('portal.drafts.edit', $draft).'#semakan-airs'];
            } elseif ($journey !== null) {
                $active->push($draft);
            } elseif ($needs > 0) {
                $action->push($draft);
                $todos[] = ['text' => "{$draft->title}: {$needs} dokumen perlu tindakan", 'href' => route('portal.drafts.edit', $draft).'#dokumen'];
            } else {
                $active->push($draft);
            }
        }
        // PRC-001 Part 2: invitations to be the other party wait for the invited company's admins.
        $invitations = app(DraftPartyService::class)->pendingFor($user);
        foreach ($invitations as $invitation) {
            $todos[] = ['text' => "{$invitation->draft->title}: jemputan daripada {$invitation->draft->company->name}", 'href' => route('portal.home').'#jemputan-pihak'];
        }
        // PRC-001 Part 2: which side the user's company is on, per company draft shown.
        $myCompanyId = $user->activeMembership()?->company_id;
        $roles = $shown->filter(fn (ApplicantDraft $draft) => $draft->company_id !== null)
            ->mapWithKeys(fn (ApplicantDraft $draft) => [$draft->id => $draft->company_id === $myCompanyId
                ? 'Didaftar oleh syarikat anda' : 'Ditugaskan kepada syarikat anda'])->all();
        // Only an official returned application changes AMIRA's colour (ADR-415).
        // Scope through owned drafts, including when a focus is supplied; ignore the board display limit.
        $returnedForAmendment = (clone $drafts)
            ->when($focus, fn ($query) => $query->whereKey($focus->id))
            ->whereHas('journey.application', fn ($query) => $query->where('current_status', ApplicationStatus::ReturnedForAmendment->value))
            ->exists();

        return [
            'sections' => ['action' => $action, 'active' => $active, 'closed' => collect()],
            'draftCount' => (clone $drafts)->count(),
            'todos' => $todos,
            'progress' => $progress,
            'mood' => $returnedForAmendment ? AmiraMood::Alert : AmiraMood::Calm,
            'greeting' => 'Selamat datang, '.rtrim(trim($user->name), '.').'.',
            // PRC-001: the company's drafts, titles only; opening one still needs admin or handler access.
            'companyDrafts' => app(DraftAccess::class)->companyDraftTitles($user),
            'company' => $user->activeMembership()?->company,
            'roles' => $roles,
            // Drafts the user's company was assigned to: it cannot remove them (only the registering side edits).
            'assigned' => $shown->filter(fn (ApplicantDraft $draft) => $draft->company_id !== null && $draft->company_id !== $myCompanyId)
                ->modelKeys(),
            'invitations' => $invitations,
        ];
    }
}

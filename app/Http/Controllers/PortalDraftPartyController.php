<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\ApplicantDraft;
use App\Services\Portal\DraftPartyService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** PRC-001 Part 2: invite, withdraw, accept and decline the other party on a draft. Decisions live in DraftPartyService. */
final class PortalDraftPartyController extends Controller
{
    public function __construct(private readonly DraftPartyService $parties) {}

    public function invite(Request $request, string $draft): RedirectResponse
    {
        $record = ApplicantDraft::query()->accessibleBy($request->user())->findOrFail($draft);
        $party = $this->parties->invite($request->user(), $record, (string) $request->input('ssm_number', ''));

        return $this->back($record->id, 'Jemputan dihantar kepada '.$party->company->name.'.');
    }

    public function role(Request $request, string $draft): RedirectResponse
    {
        $record = ApplicantDraft::query()->accessibleBy($request->user())->findOrFail($draft);
        $this->parties->setRole($request->user(), $record, (string) $request->input('company_role', ''));

        return $this->back($record->id, 'Syarikat anda mewakili '.ApplicantDraft::COMPANY_ROLES[$record->company_role].' bagi draf ini.');
    }

    public function withdraw(Request $request, string $draft): RedirectResponse
    {
        $record = ApplicantDraft::query()->accessibleBy($request->user())->findOrFail($draft);
        $this->parties->withdraw($request->user(), $record);

        return $this->back($record->id, 'Pihak terlibat ditarik balik.');
    }

    public function accept(Request $request, int $party): RedirectResponse
    {
        $record = $this->parties->accept($request->user(), $party);

        return redirect()->route('portal.drafts.edit', $record->draft_id)->with('status', 'Jemputan diterima. Tugaskan pengendali syarikat anda di bahagian Pengendali draf.');
    }

    public function decline(Request $request, int $party): RedirectResponse
    {
        $this->parties->decline($request->user(), $party);

        return redirect()->route('portal.home')->with('status', 'Jemputan ditolak.');
    }

    private function back(string $draftId, string $status): RedirectResponse
    {
        return redirect()->to(route('portal.drafts.edit', $draftId).'#pihak')->with('status', $status);
    }
}

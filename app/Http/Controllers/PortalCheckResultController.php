<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\ApplicantDraft;
use App\Models\ApplicationDocument;
use App\Models\AuditLog;
use App\Models\PaidCheckJourney;
use App\Services\PaidCheck\ApplicantCheckPresenter;
use App\Services\PaidCheck\PaidCheckJourneyService;
use App\Services\Portal\DraftAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** The applicant's own AIRS check results and evidence documents. Owner only; everything else 404s. */
final class PortalCheckResultController extends Controller
{
    public function __construct(private readonly ApplicantCheckPresenter $presenter) {}

    public function show(Request $request, string $draft): Response
    {
        $journey = $this->journey($request, $draft);

        // The header lets the page poller tell this partial apart from, e.g., a login page after session expiry.
        return response()->view('public.drafts.partials.check-result', ['draft' => $journey->draft, 'result' => $this->presenter->for($journey, $request->user())])
            ->header('X-Airs-Partial', '1');
    }

    public function document(Request $request, string $draft, string $document): StreamedResponse
    {
        $journey = $this->journey($request, $draft);
        $file = ApplicationDocument::query()->where('application_id', $journey->application_id)->findOrFail($document);
        // PRC-001 Part 2: the registering company's private files do not exist for the assigned company.
        $access = app(DraftAccess::class);
        abort_unless($access->canSeeApplicationDocument($request->user(), $journey->draft, $file), 404);
        if ($access->side($request->user(), $journey->draft) === 'assigned' && $file->portal_company_id !== $access->actingCompanyId($request->user(), $journey->draft)) {
            AuditLog::query()->create(['auditable_type' => ApplicationDocument::class, 'auditable_id' => $file->id, 'actor_id' => $request->user()->id,
                'event' => 'application_document_downloaded_by_party', 'after_values' => ['draft_id' => $journey->draft_id], 'ip_address' => $request->ip()]);
        }

        return Storage::disk('local')->response($file->storage_path, $file->original_name, ['Content-Type' => $file->mime_type], 'inline');
    }

    public function extend(Request $request, string $draft, PaidCheckJourneyService $journeys): RedirectResponse
    {
        $journeys->extend($request->user(), $this->journey($request, $draft, 'pay'));

        return to_route('portal.drafts.edit', $draft)->with('status', 'Tempoh pindaan dilanjutkan 5 hari bekerja.');
    }

    public function amend(Request $request, string $draft, PaidCheckJourneyService $journeys): RedirectResponse
    {
        $journey = $this->journey($request, $draft, 'pay');
        // The single amendment cannot be undone: the applicant must confirm it explicitly.
        $request->validate(['confirm_amendment' => ['accepted']], ['confirm_amendment.accepted' => 'Sahkan bahawa anda faham hanya satu pindaan dibenarkan.']);
        $journeys->submitAmendment($request->user(), $journey);

        return to_route('portal.drafts.edit', $draft)->with('status', 'Pindaan dihantar. Semakan semula AIRS sedang dijalankan.');
    }

    public function submit(Request $request, string $draft, PaidCheckJourneyService $journeys): RedirectResponse
    {
        $journeys->submitAsIs($request->user(), $this->journey($request, $draft, 'pay'));

        return to_route('portal.drafts.edit', $draft)->with('status', 'Permohonan dihantar kepada Jabatan Kejuruteraan.');
    }

    private function journey(Request $request, string $draft, string $ability = 'view'): PaidCheckJourney
    {
        $owned = ApplicantDraft::query()->accessibleBy($request->user())->findOrFail($draft);
        app(DraftAccess::class)->authorize($request->user(), $owned, $ability);

        return PaidCheckJourney::query()->where('draft_id', $owned->id)->firstOrFail();
    }
}

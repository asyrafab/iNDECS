<?php

namespace App\Http\Controllers\Perancang;

use App\Http\Controllers\Controller;
use App\Models\Application;
use App\Services\Perancang\PkmAmendmentFollowupService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Workshop PRC-008: record "Lulus dengan pindaan", compliance and the committee's decision. */
class PkmAmendmentController extends Controller
{
    public function __construct(private readonly PkmAmendmentFollowupService $followups) {}

    public function store(Request $request, Application $application): RedirectResponse
    {
        $this->authorizeFor($request, $application);
        $this->followups->record($request->user(), $application, $request->only(['decided_on', 'meeting_number', 'amendments']));

        return back()->with('success', 'Keputusan lulus dengan pindaan direkodkan.')->withFragment('lulus-pindaan');
    }

    public function comply(Request $request, Application $application): RedirectResponse
    {
        $this->authorizeFor($request, $application);
        $this->followups->comply($request->user(), $application, $request->only(['complied_on', 'plan_reference']));

        return back()->with('success', 'Pindaan dipatuhi direkodkan. Permohonan diluluskan.')->withFragment('lulus-pindaan');
    }

    public function decide(Request $request, Application $application): RedirectResponse
    {
        $this->authorizeFor($request, $application);
        $this->followups->decide($request->user(), $application, $request->only(['decision', 'decided_on']));

        return back()->with('success', 'Keputusan jawatankuasa direkodkan.')->withFragment('lulus-pindaan');
    }

    private function authorizeFor(Request $request, Application $application): void
    {
        abort_unless($application->application_type_id === 'PKM', 404);
        abort_unless($request->user()->canAccessApplication($application) && $request->user()->canPerformPkm('perancang.km.amendment'), 403);
    }
}

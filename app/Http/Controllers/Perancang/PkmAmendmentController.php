<?php

namespace App\Http\Controllers\Perancang;

use App\Http\Controllers\Controller;
use App\Models\Application;
use App\Services\Perancang\BorangJ\FollowupService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** The PRC-008 amendment form now starts a Borang J follow-up; compliance and committee decisions moved to Borang J. */
class PkmAmendmentController extends Controller
{
    public function __construct(private readonly FollowupService $followups) {}

    public function store(Request $request, Application $application): RedirectResponse
    {
        $this->authorizeFor($request, $application);
        $this->followups->startManual($request->user(), $application, [
            'source_meeting_on' => $request->input('decided_on'),
            'source_meeting_number' => $request->input('meeting_number'),
            'agenda_number' => null,
            'decision_text' => $request->input('amendments'),
        ]);

        return back()->with('success', 'Tindakan susulan Borang J dimulakan.')->withFragment('lulus-pindaan');
    }

    /** Retired with PRC-008; removed together with the old section view. */
    public function comply(Request $request, Application $application): never
    {
        abort(410);
    }

    /** Retired with PRC-008; removed together with the old section view. */
    public function decide(Request $request, Application $application): never
    {
        abort(410);
    }

    private function authorizeFor(Request $request, Application $application): void
    {
        abort_unless($application->application_type_id === 'PKM', 404);
        abort_unless($request->user()->canAccessApplication($application) && $request->user()->canPerformPkm('perancang.km.amendment'), 403);
    }
}

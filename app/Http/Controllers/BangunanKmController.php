<?php

namespace App\Http\Controllers;

use App\Models\Application;
use App\Models\BangunanApplication;
use App\Services\CorePermissionService;
use App\Services\Perancang\KmValidityService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Workshop PRC-003 Part 1: link a building plan to its PKM and record Borang B and the start of work. */
class BangunanKmController extends Controller
{
    public function __construct(private readonly KmValidityService $validity) {}

    public function link(Request $request, Application $application): RedirectResponse
    {
        $this->authorizeFor($request, $application);
        $this->validity->linkPlan($request->user(), $application, $request->only('pkm_reference'));

        return back()->with('success', 'Pelan dipautkan kepada PKM.')->withFragment('km-borang-b');
    }

    public function borangB(Request $request, Application $application): RedirectResponse
    {
        $this->authorizeFor($request, $application);
        $this->validity->recordBorangB($request->user(), $application, $request->only(['borang_b_date', 'work_started_on']));

        return back()->with('success', 'Borang B dan tarikh kerja bermula direkodkan.')->withFragment('km-borang-b');
    }

    private function authorizeFor(Request $request, Application $application): void
    {
        abort_unless(in_array($application->application_type_id, BangunanApplication::TYPES, true) && $application->responsible_department_id === 'JBANG', 404);
        abort_unless($request->user()->canAccessApplication($application)
            && app(CorePermissionService::class)->userCan($request->user(), 'bangunan.borang_b.record', $request->user()->department_id), 403);
    }
}

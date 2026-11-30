<?php

namespace App\Http\Controllers\Perancang;

use App\Http\Controllers\Controller;
use App\Models\Application;
use App\Services\Perancang\KmValidityService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Workshop PRC-003 Part 1: KM issue date, extensions and the KM validity list. */
class KmValidityController extends Controller
{
    public function __construct(private readonly KmValidityService $validity) {}

    public function index(Request $request): View
    {
        $state = array_key_exists($request->string('state')->toString(), KmValidityService::STATES) ? $request->string('state')->toString() : null;

        return view('perancang.km.index', ['applications' => $this->validity->list($request->user(), $state), 'state' => $state, 'validity' => $this->validity]);
    }

    public function issue(Request $request, Application $application): RedirectResponse
    {
        $this->authorizeFor($request, $application, 'perancang.km.validity');
        $this->validity->issue($request->user(), $application, $request->only('km_issued_on'));

        return back()->with('success', 'Tarikh KM dikeluarkan direkodkan.')->withFragment('tempoh-km');
    }

    public function extend(Request $request, Application $application): RedirectResponse
    {
        $this->authorizeFor($request, $application, 'perancang.km.validity');
        $this->validity->extend($request->user(), $application, $request->only(['approved_on', 'letter_reference', 'notes']));

        return back()->with('success', 'Perlanjutan KM direkodkan.')->withFragment('tempoh-km');
    }

    public function destroyExtension(Request $request, Application $application, int $extension): RedirectResponse
    {
        $this->authorizeFor($request, $application, 'perancang.km.extension.remove');
        $this->validity->removeLatest($request->user(), $application, $extension, $request->only('reason'));

        return back()->with('success', 'Perlanjutan terakhir dibuang.')->withFragment('tempoh-km');
    }

    private function authorizeFor(Request $request, Application $application, string $permission): void
    {
        abort_unless($application->application_type_id === 'PKM', 404);
        abort_unless($request->user()->canAccessApplication($application) && $request->user()->canPerformPkm($permission), 403);
    }
}

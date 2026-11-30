<?php

namespace App\Http\Controllers;

use App\Services\Perancang\KmPortalService;
use App\Services\Perancang\KmValidityService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Workshop PRC-003 Part 2, portal side: the developer's linked KMs and online extension requests. */
class PortalKmController extends Controller
{
    public function __construct(private readonly KmPortalService $portal, private readonly KmValidityService $validity) {}

    public function index(Request $request): View
    {
        return view('public.km.index', ['applications' => $this->portal->applicationsFor($request->user())->with('pkm')->orderBy('base_file_reference')->get(),
            'validity' => $this->validity]);
    }

    public function show(Request $request, string $application): View
    {
        $application = $this->portal->findFor($request->user(), $application);

        return view('public.km.show', [
            'application' => $application,
            'validity' => $this->validity,
            'state' => $this->validity->state($application->pkm),
            'extensions' => $this->validity->extensions($application),
            'requests' => $this->portal->requests($application)->where('user_id', $request->user()->id)->values(),
            'blocked' => $this->portal->blockedReason($application),
        ]);
    }

    public function store(Request $request, string $application): RedirectResponse
    {
        $application = $this->portal->findFor($request->user(), $application);
        $this->portal->submit($request->user(), $application, $request->only(['notes', 'letter']));

        return redirect()->route('portal.km.show', $application)->with('success', 'Permohonan perlanjutan dihantar. Bayaran perlanjutan dijelaskan di kaunter MBSP.');
    }

    public function withdraw(Request $request, string $extensionRequest): RedirectResponse
    {
        $this->portal->withdraw($request->user(), $extensionRequest);

        return back()->with('success', 'Permohonan perlanjutan ditarik balik.');
    }

    public function letter(Request $request, string $extensionRequest): BinaryFileResponse
    {
        $record = $this->portal->findRequest($extensionRequest);
        abort_unless((int) $record->user_id === $request->user()->id, 404);
        $this->portal->findFor($request->user(), $record->application_id);

        return response()->download($this->portal->letterPath($record), $record->letter_name,
            ['Content-Type' => 'application/pdf', 'X-Content-Type-Options' => 'nosniff']);
    }
}

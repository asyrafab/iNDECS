<?php

namespace App\Http\Controllers\Perancang;

use App\Http\Controllers\Controller;
use App\Models\Application;
use App\Services\Perancang\KmPortalService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Workshop PRC-003 Part 2, officer side: portal access to a PKM and decisions on online extension requests. */
class KmPortalController extends Controller
{
    public function __construct(private readonly KmPortalService $portal) {}

    public function grant(Request $request, Application $application): RedirectResponse
    {
        $this->authorizeFor($request, $application);
        $this->portal->grant($request->user(), $application, $request->only('email'));

        return back()->with('success', 'Akaun portal dipautkan kepada PKM ini.')->withFragment('tempoh-km');
    }

    public function revoke(Request $request, Application $application, int $access): RedirectResponse
    {
        $this->authorizeFor($request, $application);
        $this->portal->revoke($request->user(), $application, $access);

        return back()->with('success', 'Akses portal ditamatkan.')->withFragment('tempoh-km');
    }

    public function approve(Request $request, string $extensionRequest): RedirectResponse
    {
        $record = $this->portal->findRequest($extensionRequest);
        $this->authorizeFor($request, Application::query()->findOrFail($record->application_id));
        $this->portal->approve($request->user(), $record, $request->only(['approved_on', 'letter_reference']));

        return back()->with('success', 'Perlanjutan diluluskan dan pemohon dimaklumkan.')->withFragment('tempoh-km');
    }

    public function reject(Request $request, string $extensionRequest): RedirectResponse
    {
        $record = $this->portal->findRequest($extensionRequest);
        $this->authorizeFor($request, Application::query()->findOrFail($record->application_id));
        $this->portal->reject($request->user(), $record, $request->only('decision_note'));

        return back()->with('success', 'Permohonan perlanjutan ditolak dan pemohon dimaklumkan.')->withFragment('tempoh-km');
    }

    public function letter(Request $request, string $extensionRequest): BinaryFileResponse
    {
        $record = $this->portal->findRequest($extensionRequest);
        $application = Application::query()->findOrFail($record->application_id);
        abort_unless($application->application_type_id === 'PKM' && $request->user()->canAccessApplication($application), 403);

        return response()->download($this->portal->letterPath($record), $record->letter_name,
            ['Content-Type' => 'application/pdf', 'X-Content-Type-Options' => 'nosniff']);
    }

    private function authorizeFor(Request $request, Application $application): void
    {
        abort_unless($application->application_type_id === 'PKM', 404);
        abort_unless($request->user()->canAccessApplication($application) && $request->user()->canPerformPkm('perancang.km.validity'), 403);
    }
}

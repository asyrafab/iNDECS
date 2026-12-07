<?php

declare(strict_types=1);

namespace App\Http\Controllers\Perancang;

use App\Http\Controllers\Controller;
use App\Models\Application;
use App\Models\PkmCondition;
use App\Services\Perancang\PkmConditionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class PkmConditionController extends Controller
{
    public function __construct(private readonly PkmConditionService $conditions) {}

    public function storeCatalogue(Request $request, Application $application): RedirectResponse
    {
        $this->authorizeFor($request, $application);
        $added = $this->conditions->addFromCatalogue($request->user(), $application, $request->only('codes'));

        $message = $added > 0
            ? "{$added} syarat standard Tunai Syarat telah ditambah."
            : 'Semua syarat yang dipilih sudah sedia ada pada rekod ini.';

        return back()->with('success', $message)->withFragment('perakuan-syarat');
    }

    public function storeCustom(Request $request, Application $application): RedirectResponse
    {
        $this->authorizeFor($request, $application);
        $this->conditions->addCustom($request->user(), $application, $request->only('condition_text'));

        return back()->with('success', 'Syarat kelulusan tambahan direkodkan.')->withFragment('perakuan-syarat');
    }

    public function destroy(Request $request, Application $application, PkmCondition $condition): RedirectResponse
    {
        $this->authorizeFor($request, $application);
        $this->conditions->remove($request->user(), $application, $condition);

        return back()->with('success', 'Syarat kelulusan telah dikeluarkan.')->withFragment('perakuan-syarat');
    }

    private function authorizeFor(Request $request, Application $application): void
    {
        abort_unless($application->application_type_id === 'PKM', 404);
        abort_unless(
            $request->user()->canAccessApplication($application)
            && $request->user()->canPerformPkm('perancang.pkm.review'),
            403,
        );
    }
}

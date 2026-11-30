<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\ApplicantDraft;
use App\Services\Portal\DraftAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** PRC-001: company admins choose who handles a company draft; owners move personal drafts into their company. */
final class PortalDraftHandlerController extends Controller
{
    public function __construct(private readonly DraftAccess $access) {}

    public function store(Request $request, string $draft): RedirectResponse
    {
        $record = ApplicantDraft::query()->accessibleBy($request->user())->findOrFail($draft);
        $this->access->assignHandler($request->user(), $record, (int) $request->input('user_id'));

        return $this->back($record, 'Pengendali draf ditambah.');
    }

    public function destroy(Request $request, string $draft, int $user): RedirectResponse
    {
        $record = ApplicantDraft::query()->accessibleBy($request->user())->findOrFail($draft);
        $this->access->removeHandler($request->user(), $record, $user);

        return $this->back($record, 'Pengendali draf dikeluarkan.');
    }

    public function move(Request $request, string $draft): RedirectResponse
    {
        $record = ApplicantDraft::query()->accessibleBy($request->user())->findOrFail($draft);
        $this->access->moveToCompany($request->user(), $record);

        return $this->back($record, 'Draf dipindahkan ke syarikat anda.');
    }

    private function back(ApplicantDraft $draft, string $status): RedirectResponse
    {
        return redirect()->to(route('portal.drafts.edit', $draft).'#pengendali')->with('status', $status);
    }
}

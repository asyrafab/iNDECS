<?php

declare(strict_types=1);

namespace App\Http\Controllers\Kejuruteraan;

use App\Http\Controllers\Controller;
use App\Models\Application;
use App\Models\IssuedLetter;
use App\Services\Kejuruteraan\LjupLetterService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/** KEJ-001: preview, issue, retry, revoke and download official LJUP letters. */
final class LjupLetterController extends Controller
{
    public function __construct(private readonly LjupLetterService $letters) {}

    public function preview(Request $request, string $application, string $decision): Response
    {
        $bytes = $this->letters->preview($request->user(), $application, $decision);

        return response($bytes, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="draf-surat.pdf"',
            'Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function issue(Request $request, string $application, string $decision): RedirectResponse
    {
        $letter = $this->letters->issue($request->user(), $application, $decision);
        $letter->refresh();

        return $this->back($application, $letter->isIssued()
            ? 'Surat '.$letter->reference_no.' dikeluarkan dan ditandatangani secara digital.'
            : 'Surat '.$letter->reference_no.' sedang disediakan. Muat semula untuk melihat statusnya.');
    }

    public function retry(Request $request, string $application, string $letter): RedirectResponse
    {
        $record = IssuedLetter::query()->where('application_id', $this->record($request, $application)->id)->findOrFail($letter);
        $this->letters->retry($request->user(), $record->id);

        return $this->back($application, 'Surat '.$record->reference_no.' dihantar semula untuk disediakan.');
    }

    public function revoke(Request $request, string $application, string $letter): RedirectResponse
    {
        $this->letters->revoke($request->user(), $application, $letter, (string) $request->input('reason', ''));

        return $this->back($application, 'Surat dibatalkan. Halaman pengesahan kini memaparkan status Dibatalkan.');
    }

    public function download(Request $request, string $application, string $letter): Response
    {
        $record = IssuedLetter::query()->where('application_id', $this->record($request, $application)->id)
            ->where('state', 'issued')->findOrFail($letter);
        $disk = Storage::disk((string) config('signing.storage_disk'));
        abort_unless($disk->exists((string) $record->storage_path), 404);
        $bytes = (string) $disk->get((string) $record->storage_path);
        abort_unless(hash_equals((string) $record->signed_sha256, hash('sha256', $bytes)), 409, 'Integriti dokumen tidak sepadan.');

        return response($bytes, 200, ['Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.str_replace('/', '-', $record->reference_no).'.pdf"',
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    private function record(Request $request, string $application): Application
    {
        abort_unless($request->user()->canPerformLjup('access'), 403);

        return Application::query()->visibleToLjupOfficer($request->user())->findOrFail($application);
    }

    private function back(string $application, string $status): RedirectResponse
    {
        return redirect()->to(route('kejuruteraan.show', $application).'#keputusan-surat')->with('status', $status);
    }
}

<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\ApplicantDraft;
use App\Models\IssuedLetter;
use App\Models\PaidCheckJourney;
use App\Models\SignedDocument;
use App\Services\Portal\DraftAccess;
use App\Services\Portal\OutputReleaseService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/**
 * KEJ-001: the applicant downloads their issued letter and signed plans; everything else 404s.
 * PRC-001 Part 2: the holding party (the PSP) downloads and releases; the other party downloads after release.
 */
final class PortalLetterController extends Controller
{
    public function download(Request $request, string $draft, string $letter, ?string $document = null): Response
    {
        $owned = ApplicantDraft::query()->accessibleBy($request->user())->findOrFail($draft);
        $applicationId = PaidCheckJourney::query()->where('draft_id', $owned->id)->value('application_id');
        abort_if($applicationId === null, 404);
        $record = IssuedLetter::query()->where('application_id', $applicationId)->where('state', 'issued')->findOrFail($letter);
        abort_unless(app(DraftAccess::class)->canDownloadOutput($request->user(), $owned, $record), 404);
        $file = SignedDocument::query()->where('issued_letter_id', $record->id)
            ->when($document === null, fn ($q) => $q->where('kind', 'letter'), fn ($q) => $q->whereKey((int) $document)->where('kind', 'approved_plan'))
            ->whereNotNull('signed_sha256')->whereNotNull('storage_path')->firstOrFail();

        $disk = Storage::disk((string) config('signing.storage_disk'));
        abort_unless($disk->exists((string) $file->storage_path), 404);
        $bytes = (string) $disk->get((string) $file->storage_path);
        abort_unless(hash_equals((string) $file->signed_sha256, hash('sha256', $bytes)), 409, 'Integriti dokumen tidak sepadan.');
        $name = $file->kind === 'letter' ? str_replace('/', '-', $record->reference_no).'.pdf' : $file->file_name;

        return response($bytes, 200, ['Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.addcslashes($name, '"\\').'"',
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function release(Request $request, OutputReleaseService $releases, string $draft, string $letter): RedirectResponse
    {
        $owned = ApplicantDraft::query()->accessibleBy($request->user())->findOrFail($draft);
        $releases->release($request->user(), $owned, $letter);

        return redirect()->to(route('portal.drafts.edit', $owned).'#surat-keputusan')->with('status', 'Kelulusan dilepaskan kepada pihak lain.');
    }
}

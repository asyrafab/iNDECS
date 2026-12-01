<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\ApplicantDraft;
use App\Models\ApplicantDraftDocument;
use App\Models\ApplicationType;
use App\Models\AuditLog;
use App\Services\Intake\IntakeAnswers;
use App\Services\PaidCheck\PaidCheckJourneyService;
use App\Services\Portal\DocumentSharing;
use App\Services\Portal\DraftAccess;
use App\Services\Precheck\DraftChecklist;
use App\Services\Precheck\DraftDocumentService;
use App\Services\Precheck\DraftDropService;
use App\Services\Precheck\DraftTypeService;
use App\Services\Precheck\DropResult;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** ADR-363: the owner's draft uploads and free pre-check. Foreign drafts and documents are 404. */
final class PortalDraftDocumentController extends Controller
{
    public function __construct(private readonly DraftDocumentService $documents, private readonly DraftChecklist $checklist) {}

    public function store(Request $request, string $draft, string $code): RedirectResponse
    {
        $owned = $this->draft($request, $draft);
        $file = $request->file('file');
        if (! $file instanceof UploadedFile) {
            throw ValidationException::withMessages(['file' => 'Pilih fail dokumen untuk dimuat naik.']);
        }
        $this->documents->upload($request->user(), $owned, $code, $file);

        return redirect()->to(route('portal.drafts.edit', $owned).'#dokumen')->with('status', 'Dokumen diterima dan sedang disemak.');
    }

    /** Upload-first: a new draft from dropped files (the first batch); later batches go to add(). */
    public function drop(Request $request, DraftDropService $drops): JsonResponse|RedirectResponse
    {
        $data = $request->validate([
            // Only types with a published checklist: an unsorted file must always have a tray to show in.
            // Guided start (ADR-414): the type is optional; without one the system suggests it from the files.
            'application_type_id' => ['nullable', Rule::in(ApplicationType::query()->portal()->pluck('id')->all()),
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if (! DB::table('core.document_catalogues')->where('application_type_id', $value)->exists()) {
                        $fail('Senarai semak dokumen belum tersedia untuk jenis permohonan ini. Isi butiran draf dahulu.');
                    }
                }],
            'files' => ['required', 'array', 'min:1', 'max:10'], 'files.*' => ['file'],
            // Answers already given to AMIRA's questions; unknown keys and values are dropped (IntakeAnswers).
            'answers' => ['nullable', 'array'],
        ], ['files.required' => 'Pilih sekurang-kurangnya satu fail.'],
            ['application_type_id' => 'jenis permohonan', 'files' => 'fail']);
        $answers = IntakeAnswers::clean($data['answers'] ?? []);
        unset($answers['application_type']);
        $draft = $drops->createDraft($request->user(), $data['application_type_id'] ?? null, $answers);

        return $this->dropped($request, $draft, $this->acceptAll($request, $drops, $draft));
    }

    public function add(Request $request, DraftDropService $drops, string $draft): JsonResponse|RedirectResponse
    {
        $owned = $this->draft($request, $draft);
        $request->validate(['files' => ['required', 'array', 'min:1', 'max:10'], 'files.*' => ['file']],
            ['files.required' => 'Pilih sekurang-kurangnya satu fail.'], ['files' => 'fail']);

        return $this->dropped($request, $owned, $this->acceptAll($request, $drops, $owned));
    }

    /** Guided start (ADR-414): the PSP confirms the application type of a draft started without one. */
    public function confirmType(Request $request, DraftTypeService $types, string $draft): RedirectResponse
    {
        $owned = $this->draft($request, $draft);
        app(DraftAccess::class)->authorize($request->user(), $owned, 'edit');
        $data = $request->validate(['application_type_id' => ['required', 'string', 'max:20']], [], ['application_type_id' => 'jenis permohonan']);
        $types->confirm($request->user(), $owned, $data['application_type_id']);

        return redirect()->to(route('portal.drafts.edit', $owned).'#dokumen')->with('status', 'Jenis permohonan ditetapkan. Fail sedang disusun.');
    }

    public function assign(Request $request, string $draft, string $document): RedirectResponse
    {
        $owned = $this->draft($request, $draft);
        $data = $request->validate(['item_code' => ['required', 'string', 'max:40']], [], ['item_code' => 'dokumen senarai semak']);
        $this->documents->assign($request->user(), $this->document($owned, $document), $data['item_code']);

        return redirect()->to(route('portal.drafts.edit', $owned).'#dokumen')->with('status', 'Fail diletakkan dalam senarai semak dan sedang disemak.');
    }

    public function remove(Request $request, string $draft, string $document): RedirectResponse
    {
        $owned = $this->draft($request, $draft);
        $this->documents->remove($request->user(), $this->document($owned, $document));

        return redirect()->to(route('portal.drafts.edit', $owned).'#dokumen')->with('status', 'Fail dibuang daripada draf.');
    }

    private function acceptAll(Request $request, DraftDropService $drops, ApplicantDraft $draft): DropResult
    {
        $result = new DropResult;
        foreach ((array) $request->file('files', []) as $file) {
            if ($file instanceof UploadedFile) {
                $result = $result->merge($drops->accept($request->user(), $draft, $file));
            }
        }

        return $result;
    }

    private function dropped(Request $request, ApplicantDraft $draft, DropResult $result): JsonResponse|RedirectResponse
    {
        if ($request->expectsJson()) {
            return response()->json(['draft_url' => route('portal.drafts.edit', $draft).'#dokumen', 'add_url' => route('portal.drafts.documents.add', $draft),
                'accepted' => array_map(fn (ApplicantDraftDocument $document) => $document->original_name, $result->accepted), 'rejected' => $result->rejected]);
        }

        return redirect()->to(route('portal.drafts.edit', $draft).'#dokumen')
            ->with('status', count($result->accepted).' fail diterima dan sedang dipadankan secara automatik.')
            ->with('drop_rejected', $result->rejected);
    }

    public function confirm(Request $request, string $draft, string $document): RedirectResponse
    {
        $owned = $this->draft($request, $draft);
        $this->documents->confirm($request->user(), $this->document($owned, $document));

        return redirect()->to(route('portal.drafts.edit', $owned).'#dokumen')->with('status', 'Pengesahan anda direkodkan.');
    }

    public function download(Request $request, string $draft, string $document): StreamedResponse
    {
        $owned = $this->draft($request, $draft);
        $record = $this->document($owned, $document);
        // An unscanned or refused drop is never served back.
        abort_if($record->scan_pending || $record->rejected_reason !== null, 404);
        // PRC-001 Part 2: a private file of the registering company does not exist for the assigned company.
        $access = app(DraftAccess::class);
        abort_unless($access->canSeeDocument($request->user(), $record), 404);
        abort_unless(Storage::disk('local')->exists($record->path), 404);
        if ($access->side($request->user(), $owned) === 'assigned' && $record->company_id !== $access->actingCompanyId($request->user(), $owned)) {
            AuditLog::query()->create(['auditable_type' => ApplicantDraftDocument::class, 'auditable_id' => $record->id, 'actor_id' => $request->user()->id,
                'event' => 'draft_document_downloaded_by_party', 'after_values' => ['draft_id' => $owned->id], 'ip_address' => $request->ip()]);
        }

        return Storage::disk('local')->download($record->path, $record->original_name, [
            'Content-Type' => $record->mime, 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** Rendered checklist fragment for polling while checks run. */
    public function checklist(Request $request, string $draft): View
    {
        $owned = $this->draft($request, $draft);

        return view('public.drafts.partials.checklist', ['draft' => $owned, 'checklist' => $this->checklist->forViewer($owned, $request->user()),
            'editable' => PaidCheckJourneyService::draftEditable($owned),
            'checkResult' => $owned->journey()->exists() ? true : null]);
    }

    /** PRC-001 Part 2: the registering company shares one of its own files with the other party, or makes it private. */
    public function sharing(Request $request, DocumentSharing $sharing, string $draft, string $document): RedirectResponse
    {
        $owned = $this->draft($request, $draft);
        $record = $this->document($owned, $document);
        $shared = $request->boolean('shared');
        $sharing->set($request->user(), $record, $shared);

        return redirect()->to(route('portal.drafts.edit', $owned).'#dokumen')
            ->with('status', $shared ? 'Fail dikongsi dengan pihak lain.' : 'Fail dijadikan peribadi. Salinan yang telah dimuat turun tidak ditarik balik.');
    }

    private function draft(Request $request, string $id): ApplicantDraft
    {
        return ApplicantDraft::query()->accessibleBy($request->user())->findOrFail($id);
    }

    private function document(ApplicantDraft $draft, string $id): ApplicantDraftDocument
    {
        return ApplicantDraftDocument::query()->where('draft_id', $draft->id)->findOrFail($id);
    }
}

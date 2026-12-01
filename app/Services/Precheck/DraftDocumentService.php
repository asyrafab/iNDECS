<?php

declare(strict_types=1);

namespace App\Services\Precheck;

use App\Contracts\DocumentScanner;
use App\Enums\PrecheckLabel;
use App\Jobs\PrecheckDraftDocument;
use App\Models\ApplicantDraft;
use App\Models\ApplicantDraftDocument;
use App\Models\User;
use App\Services\PaidCheck\PaidCheckJourneyService;
use App\Services\Portal\DraftAccess;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Applicant uploads for the free pre-check (ADR-363): owner-only, validated against the
 * item's document type, virus-scanned before storage (fail closed), de-duplicated by
 * SHA-256, then queued for a local text check. Nothing here creates an application.
 */
final class DraftDocumentService
{
    public function __construct(private readonly DraftChecklist $checklist, private readonly DocumentScanner $scanner) {}

    public function upload(User $owner, ApplicantDraft $draft, string $itemCode, UploadedFile $file): ApplicantDraftDocument
    {
        $this->authorize($owner, $draft);
        $item = collect($this->checklist->for($draft)['items'])->firstWhere('code', $itemCode);
        if ($item === null) {
            throw ValidationException::withMessages(['file' => 'Dokumen ini tidak diperlukan untuk projek anda.']);
        }
        $rules = DraftFileRules::forItem($draft, $itemCode);
        $type = $rules['document_type'];
        $extensions = $rules['extensions'];
        $sniffed = DraftFileRules::assertFits($file, $rules);

        $sha = hash_file('sha256', $file->getRealPath());
        // PRC-001: identical bytes are matched only against files the uploader's company can see (M-9).
        $uploader = app(DraftAccess::class)->actingCompanyId($owner, $draft);
        if ($item['max_files'] > 1) {
            // A multi-file item gains a file; the same bytes twice, or a full item, are refused.
            if (DraftDocumentPlacer::hasVisibleCopy($draft, $uploader, $item['documents'], $sha)) {
                throw ValidationException::withMessages(['file' => 'Fail yang sama telah dimuat naik.']);
            }
            self::assertRoom($item);
        } elseif ($item['document'] !== null && DraftDocumentPlacer::hasVisibleCopy($draft, $uploader, [$item['document']], $sha)) {
            return $item['document'];
        }
        if (ApplicantDraftDocument::query()->where('draft_id', $draft->id)->count() >= (int) config('kaunter.precheck.max_documents_per_draft', 60)) {
            throw ValidationException::withMessages(['file' => 'Had muat naik bagi draf ini telah dicapai.']);
        }
        try {
            $this->scanner->assertClean($file->getRealPath());
        } catch (ValidationException $e) {
            throw ValidationException::withMessages(['file' => array_merge(...array_values($e->errors()))]);
        }

        $extension = in_array(strtolower((string) $file->guessExtension()), $extensions, true) ? strtolower((string) $file->guessExtension()) : $extensions[0];
        $multi = $item['max_files'] > 1;
        // PRC-001: the uploader's company (null on a personal draft); new uploads are shared with the other party.
        $companyId = app(DraftAccess::class)->actingCompanyId($owner, $draft);
        $document = DB::transaction(function () use ($owner, $draft, $itemCode, $file, $type, $sha, $extension, $sniffed, $multi, $item, $companyId): ApplicantDraftDocument {
            ApplicantDraft::query()->whereKey($draft->id)->lockForUpdate()->firstOrFail();
            // Re-checked under the draft lock: two tabs or a background sort may have added a file meanwhile.
            $placer = app(DraftDocumentPlacer::class);
            $current = $placer->currentFiles($draft, $itemCode);
            if ($multi) {
                if (DraftDocumentPlacer::hasVisibleCopy($draft, $companyId, $current, $sha)) {
                    throw ValidationException::withMessages(['file' => 'Fail yang sama telah dimuat naik.']);
                }
                self::assertRoom(['max_files' => $item['max_files'], 'documents' => $current]);
            } else {
                if (! DraftDocumentPlacer::mayReplace($draft, $companyId, $current)) {
                    throw ValidationException::withMessages(['file' => DraftDocumentPlacer::filledMessage($draft)]);
                }
                DraftDocumentPlacer::supersede($current);
            }
            $sequence = (int) ApplicantDraftDocument::query()->where('draft_id', $draft->id)->where('item_code', $itemCode)->max('sequence') + 1;
            // A unique name: a file that left this item for the tray keeps its old path, so a sequence-based name could overwrite it.
            $path = "drafts/{$draft->id}/{$itemCode}/{$sequence}-".Str::ulid().".{$extension}";
            if (! Storage::disk('local')->putFileAs(dirname($path), $file, basename($path))) {
                throw ValidationException::withMessages(['file' => 'Fail tidak dapat disimpan. Cuba lagi.']);
            }
            try {
                $document = new ApplicantDraftDocument;
                $document->forceFill(['draft_id' => $draft->id, 'item_code' => $itemCode, 'document_type_id' => $type->id,
                    'sequence' => $sequence, 'original_name' => mb_substr($file->getClientOriginalName(), 0, 255), 'path' => $path,
                    'mime' => $sniffed, 'size_bytes' => $file->getSize(), 'sha256' => $sha,
                    'uploaded_by' => $owner->id, 'company_id' => $companyId, 'shared' => true, 'precheck_status' => 'pending', 'sort_source' => 'manual'])->save();

                return $document;
            } catch (Throwable $e) {
                Storage::disk('local')->delete($path);
                throw $e;
            }
        });
        PrecheckDraftDocument::dispatch($document->id)->afterCommit();

        return $document;
    }

    /** @param array{max_files: int, documents: list<ApplicantDraftDocument>} $item */
    private static function assertRoom(array $item): void
    {
        if (count($item['documents']) >= $item['max_files']) {
            throw ValidationException::withMessages(['file' => "Dokumen ini sudah mempunyai {$item['max_files']} fail. Buang satu fail sebelum menambah."]);
        }
    }

    public function confirm(User $owner, ApplicantDraftDocument $document): void
    {
        $draft = $document->draft;
        $this->authorize($owner, $draft);
        $this->assertOwnFile($owner, $document, 'Anda hanya boleh mengesahkan fail syarikat anda.');
        $item = collect($this->checklist->for($draft)['items'])->firstWhere('code', $document->item_code);
        if ($item === null || ! collect($item['documents'])->contains(fn (ApplicantDraftDocument $current) => $current->id === $document->id)) {
            throw ValidationException::withMessages(['file' => 'Dokumen ini bukan versi semasa.']);
        }
        $label = DraftChecklist::label($document, $item['keywords']);
        if ($label === PrecheckLabel::Unreadable) {
            throw ValidationException::withMessages(['file' => 'Fail tidak dapat dibaca. Sila muat naik semula.']);
        }
        if ($label !== PrecheckLabel::NeedsConfirmation) {
            throw ValidationException::withMessages(['file' => 'Dokumen ini tidak memerlukan pengesahan.']);
        }
        $document->forceFill(['confirmed_at' => now()])->save();
    }

    /** The applicant places a tray file into an applicable checklist item; the item's file rules apply. */
    public function assign(User $owner, ApplicantDraftDocument $document, string $itemCode): void
    {
        $draft = $document->draft;
        $this->authorize($owner, $draft);
        $this->assertOwnFile($owner, $document, 'Anda hanya boleh meletakkan fail syarikat anda.');
        $checklist = $this->checklist->for($draft);
        if (! collect($checklist['unsorted'])->contains(fn (ApplicantDraftDocument $tray) => $tray->id === $document->id)) {
            throw ValidationException::withMessages(['file' => 'Fail ini sudah berada dalam senarai semak.']);
        }
        if ($document->scan_pending) {
            throw ValidationException::withMessages(['file' => 'Tunggu imbasan keselamatan fail ini selesai.']);
        }
        if ($document->rejected_reason !== null) {
            throw ValidationException::withMessages(['file' => 'Fail ini ditolak oleh imbasan keselamatan dan perlu dibuang.']);
        }
        $item = collect($checklist['items'])->firstWhere('code', $itemCode);
        if ($item === null) {
            throw ValidationException::withMessages(['file' => 'Dokumen ini tidak diperlukan untuk projek anda.']);
        }
        if ($item['max_files'] > 1) {
            self::assertRoom($item);
        }
        DraftFileRules::assertFits(Storage::disk('local')->path($document->path), DraftFileRules::forItem($draft, $itemCode));
        $staleItem = $document->item_code;
        app(DraftDocumentPlacer::class)->place($document, $itemCode, 'manual');
        $document->forceFill(['confirmed_at' => null])->save();
        $this->clearStaleHistory($draft, $staleItem, $checklist, $document->company_id);
    }

    /** Removes a tray file, or one file of a multi-file item (a single-file item's file is replaced by re-uploading). */
    public function remove(User $owner, ApplicantDraftDocument $document): void
    {
        $draft = $document->draft;
        $this->authorize($owner, $draft);
        $this->assertOwnFile($owner, $document, 'Anda hanya boleh membuang fail syarikat anda.');
        $checklist = $this->checklist->for($draft);
        $inTray = collect($checklist['unsorted'])->contains(fn (ApplicantDraftDocument $tray) => $tray->id === $document->id);
        // One file of an item holding several (a multi-file item, or one whose limit was lowered) may be removed.
        $inMultiItem = collect($checklist['items'])->contains(fn (array $item) => ($item['max_files'] > 1 || count($item['documents']) > 1)
            && collect($item['documents'])->contains(fn (ApplicantDraftDocument $current) => $current->id === $document->id));
        if (! $inTray && ! $inMultiItem) {
            throw ValidationException::withMessages(['file' => 'Hanya fail yang belum dipadankan boleh dibuang. Gantikan dokumen senarai semak dengan muat naik semula.']);
        }
        $path = $document->path;
        $staleItem = $document->item_code;
        $companyId = $document->company_id;
        $document->delete();
        Storage::disk('local')->delete($path);
        $this->clearStaleHistory($draft, $staleItem, $this->checklist->for($draft), $companyId);
    }

    /**
     * Replaced versions of an item that no longer applies are history of a dropped item and are removed together
     * once the applicant deals with its files. Its other current files stay in the tray until dealt with one by one.
     * PRC-001: only the history of the company whose file was dealt with; the other company's stays with it.
     */
    private function clearStaleHistory(ApplicantDraft $draft, ?string $itemCode, array $checklist, ?string $companyId): void
    {
        if ($itemCode === null || collect($checklist['items'])->contains(fn (array $item) => $item['code'] === $itemCode)) {
            return;
        }
        ApplicantDraftDocument::query()->where('draft_id', $draft->id)->where('item_code', $itemCode)->whereNotNull('superseded_at')
            ->where('company_id', $companyId)->get()
            ->each(function (ApplicantDraftDocument $old): void {
                $path = $old->path;
                $old->delete();
                Storage::disk('local')->delete($path);
            });
    }

    /** PRC-001: the assigned company acts only on its own files; the registering side owns the submission and acts on any. */
    private function assertOwnFile(User $user, ApplicantDraftDocument $document, string $message): void
    {
        $access = app(DraftAccess::class);
        if ($access->side($user, $document->draft) === 'assigned' && $document->company_id !== $access->actingCompanyId($user, $document->draft)) {
            abort(403, $message);
        }
    }

    private function authorize(User $owner, ApplicantDraft $draft): void
    {
        abort_unless(app(DraftAccess::class)->can($owner, $draft, 'upload'), 404);
        abort_unless($owner->email_verified_at !== null, 403, 'Sahkan emel anda melalui halaman Akaun saya sebelum menyediakan draf.');
        // After payment, documents change only inside the single amendment window.
        abort_unless(PaidCheckJourneyService::draftEditable($draft), 403, 'Draf dikunci semasa semakan AIRS.');
    }
}

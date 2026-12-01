<?php

declare(strict_types=1);

namespace App\Services\Portal;

use App\Models\ApplicantDraft;
use App\Models\ApplicantDraftDocument;
use App\Models\ApplicationDocument;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * PRC-001 Part 2: the registering company marks its own draft documents shared with the other party or private.
 * The assigned company's uploads are always shared. The flag follows the file onto the application documents.
 */
final class DocumentSharing
{
    public function __construct(private readonly DraftAccess $access) {}

    public function set(User $actor, ApplicantDraftDocument $document, bool $shared): void
    {
        $draft = $document->draft;
        abort_unless($this->access->can($actor, $draft, 'view'), 404);
        abort_unless($this->access->side($actor, $draft) === 'registering' && $document->company_id === $draft->company_id, 403,
            'Hanya syarikat pendaftar boleh menukar perkongsian dokumennya sendiri.');
        DB::transaction(function () use ($actor, $document, $shared): void {
            // Draft first, then the file (the order paid() and submitAmendment() use): a toggle made while the payment
            // copies the files waits for that copy, so its update below reaches the new application documents.
            ApplicantDraft::query()->whereKey($document->draft_id)->lockForUpdate()->firstOrFail();
            $locked = ApplicantDraftDocument::query()->lockForUpdate()->findOrFail($document->id);
            $before = (bool) $locked->shared;
            $locked->forceFill(['shared' => $shared])->save();
            ApplicationDocument::query()->where('draft_document_id', $locked->id)->update(['portal_shared' => $shared]);
            AuditLog::query()->create(['auditable_type' => ApplicantDraftDocument::class, 'auditable_id' => $locked->id, 'actor_id' => $actor->id,
                'event' => 'draft_document_sharing_changed', 'before_values' => ['shared' => $before], 'after_values' => ['shared' => $shared],
                'ip_address' => request()?->ip()]);
        });
        $document->shared = $shared;
    }

    /**
     * What the documents section shows this viewer: company names, the other party's name, whether they may toggle.
     *
     * @return array{names: array<string, string>, other: ?string, can_toggle: bool, registering_id: ?string}
     */
    public function viewFor(User $viewer, ApplicantDraft $draft): array
    {
        if ($draft->company_id === null) {
            return ['names' => [], 'other' => null, 'can_toggle' => false, 'registering_id' => null, 'side' => 'owner', 'acting' => null];
        }
        $assigned = $this->access->assignedCompanyId($draft);
        // Every company with a file on the draft is named, including one whose assignment was withdrawn.
        $uploaders = $draft->documents()->whereNotNull('company_id')->distinct()->pluck('company_id')->all();
        $names = Company::query()->whereIn('id', array_unique(array_filter([$draft->company_id, $assigned, ...$uploaders])))->pluck('name', 'id')->all();

        return ['names' => $names, 'other' => $assigned !== null ? ($names[$assigned] ?? null) : null,
            'can_toggle' => $this->access->side($viewer, $draft) === 'registering', 'registering_id' => $draft->company_id,
            'side' => $this->access->side($viewer, $draft), 'acting' => $this->access->actingCompanyId($viewer, $draft)];
    }
}

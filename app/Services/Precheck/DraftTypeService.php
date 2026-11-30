<?php

declare(strict_types=1);

namespace App\Services\Precheck;

use App\Models\ApplicantDraft;
use App\Models\ApplicantDraftDocument;
use App\Models\User;
use App\Services\Portal\DraftAccess;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Guided start (ADR-414): the PSP confirms the application type of an untyped draft. Files already read are
 * placed from their stored candidates by the usual cautious rules; files still being read place themselves
 * when their check finishes.
 */
final class DraftTypeService
{
    public function __construct(private readonly DraftTypeSuggester $suggester, private readonly DraftDocumentPlacer $placer) {}

    public function confirm(User $owner, ApplicantDraft $draft, string $type): void
    {
        if (! app(DraftAccess::class)->can($owner, $draft, 'edit')) {
            throw (new ModelNotFoundException)->setModel(ApplicantDraft::class, [$draft->id]);
        }
        if (! in_array($type, $this->suggester->candidateTypes(), true)) {
            throw ValidationException::withMessages(['application_type_id' => 'Senarai semak belum tersedia untuk jenis permohonan ini.']);
        }
        DB::transaction(function () use ($owner, $draft, $type): void {
            $locked = ApplicantDraft::query()->lockForUpdate()->findOrFail($draft->id);
            if ($locked->application_type_id !== null) {
                throw ValidationException::withMessages(['application_type_id' => 'Jenis permohonan draf ini telah ditetapkan.']);
            }
            $locked->application_type_id = $type;
            // Answers given to AMIRA before the type was known become the draft's details now.
            $waiting = (array) ($locked->intake_answers ?? []);
            $locked->forceFill(array_intersect_key($waiting, array_flip([...ApplicantDraft::PARTICULARS, ...($type === 'LJUP' ? ['lighting_types'] : [])])));
            $locked->intake_answers = null;
            $locked->version++;
            $locked->save();
            DB::table('core.applicant_draft_revisions')->insert([
                'draft_id' => $locked->id, 'actor_id' => $owner->id, 'version' => $locked->version,
                'snapshot' => json_encode($locked->only(['application_type_id', 'title', 'site_address', 'notes', ...ApplicantDraft::PARTICULARS, 'lighting_types']), JSON_THROW_ON_ERROR),
                'created_at' => now(),
            ]);
        });
        $draft->refresh();
        ApplicantDraftDocument::query()->where('draft_id', $draft->id)->whereNull('item_code')->whereNull('rejected_reason')
            ->where('precheck_status', 'done')->whereNotNull('type_candidates')->get()
            ->each(function (ApplicantDraftDocument $document) use ($type): void {
                $candidate = $document->type_candidates[$type] ?? null;
                if (! is_array($candidate) || ($candidate['code'] ?? '') === '') {
                    return;
                }
                $ranked = [['code' => (string) $candidate['code'], 'score' => (int) $candidate['score'], 'name_score' => (int) $candidate['name_score']],
                    ['code' => '', 'score' => (int) ($candidate['runner'] ?? 0), 'name_score' => 0]];
                if ($this->placer->autoPlace($document, $ranked)) {
                    $document->refresh()->forceFill(['matched_keywords' => array_values((array) ($candidate['matched'] ?? []))])->save();
                }
            });
    }
}

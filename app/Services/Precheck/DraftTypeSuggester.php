<?php

declare(strict_types=1);

namespace App\Services\Precheck;

use App\Models\ApplicantDraft;
use App\Models\ApplicantDraftDocument;
use App\Models\ApplicationType;
use Illuminate\Support\Facades\DB;

/**
 * Guided start (ADR-414): suggests an application type for an untyped draft from its files' stored candidates.
 * It only suggests; the PSP confirms. Local keyword scoring only, never AI.
 */
final class DraftTypeSuggester
{
    /** @return list<string> Portal types with a published checklist catalogue. */
    public function candidateTypes(): array
    {
        $published = DB::table('core.document_catalogues')->pluck('application_type_id')->all();

        return array_values(array_filter(ApplicationType::PORTAL_TYPES, fn (string $type) => in_array($type, $published, true)));
    }

    /** @return array{type: string, name: string, score: int}|null */
    public function suggest(ApplicantDraft $draft): ?array
    {
        $totals = [];
        ApplicantDraftDocument::query()->where('draft_id', $draft->id)->whereNull('rejected_reason')->whereNotNull('type_candidates')
            ->get(['type_candidates'])->each(function (ApplicantDraftDocument $document) use (&$totals): void {
                foreach ((array) $document->type_candidates as $type => $candidate) {
                    $totals[$type] = ($totals[$type] ?? 0) + (int) ($candidate['score'] ?? 0);
                }
            });
        if ($totals === []) {
            return null;
        }
        arsort($totals);
        $types = array_keys($totals);
        $best = (int) $totals[$types[0]];
        $next = isset($types[1]) ? (int) $totals[$types[1]] : 0;
        if ($best < (int) config('kaunter.intake.suggest_min', 3) || $best - $next < (int) config('kaunter.intake.suggest_margin', 2)) {
            return null;
        }
        $type = ApplicationType::query()->portal()->find($types[0]);

        return $type === null ? null : ['type' => $type->id, 'name' => $type->name, 'score' => $best];
    }
}

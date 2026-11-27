<?php

declare(strict_types=1);

namespace App\Services\Checklist;

use App\Models\ApplicationType;
use App\Models\DocumentRequirement;
use App\Services\DocumentCatalogueService;
use App\Services\Precheck\DraftTypeSuggester;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * Guided start (ADR-414): the required-document checklist a PSP can read, download and print.
 * Without answers it is the general list with every conditional item marked "maybe". With answers, a conditional
 * item that depends on an unanswered value stays as "maybe": a skipped answer never silently drops a document.
 */
final class ChecklistSheet
{
    /** Catalogue condition key → the answer it reads. */
    private const CONDITION_ANSWERS = ['work_types' => 'work_type', 'building_categories' => 'building_category',
        'site_conditions' => 'site_conditions', 'storeys_min' => 'storeys', 'floor_area_min' => 'floor_area'];

    public function __construct(private readonly DraftTypeSuggester $types) {}

    /**
     * @return array{type: array{id: string, name: string}, catalogue: array{version: int, source: string, confirmed_at: ?string}, items: list<array{code: string, name: string, guidance: ?string, is_required: bool, status: string, condition: string}>}
     */
    public function for(string $type, ?array $answers): array
    {
        if (! in_array($type, $this->types->candidateTypes(), true)) {
            throw (new ModelNotFoundException)->setModel(ApplicationType::class, [$type]);
        }
        $applicationType = ApplicationType::query()->findOrFail($type);
        $catalogue = DB::table('core.document_catalogues')->where('application_type_id', $type)->first();
        $items = DocumentRequirement::query()->with('documentType')->where('application_type_id', $type)->where('is_active', true)
            ->whereNull('permission_category')->whereNull('permission_type')->orderBy('sort_order')->get()
            ->map(function (DocumentRequirement $item) use ($type, $answers): ?array {
                $conditions = $item->conditions ?? [];
                $status = $conditions === [] ? 'always' : $this->status($conditions, $answers);

                return $status === null ? null : [
                    'code' => DocumentCatalogueService::itemCode($type, $item->documentType->code),
                    'name' => $item->documentType->name, 'guidance' => $item->guidance, 'is_required' => (bool) $item->is_required,
                    'status' => $status, 'condition' => $conditions === [] ? '' : ChecklistRuleEvaluator::describe($conditions),
                ];
            })->filter()->values()->all();

        return [
            'type' => ['id' => $applicationType->id, 'name' => $applicationType->name],
            'catalogue' => ['version' => (int) $catalogue->version, 'source' => (string) $catalogue->source_reference,
                'confirmed_at' => $catalogue->confirmed_at],
            'items' => $items,
        ];
    }

    /** 'applies', 'maybe' or null (answered and not applicable). */
    private function status(array $conditions, ?array $answers): ?string
    {
        if ($answers === null) {
            return 'maybe';
        }
        foreach (array_keys($conditions) as $key) {
            $answer = $answers[self::CONDITION_ANSWERS[$key] ?? ''] ?? null;
            // An empty site-condition list is an answer ("tiada"); a missing key is a skipped question.
            if ($answer === null || ($answer === [] && $key !== 'site_conditions')) {
                return 'maybe';
            }
        }

        return ChecklistRuleEvaluator::matches($conditions, $answers) ? 'applies' : null;
    }
}

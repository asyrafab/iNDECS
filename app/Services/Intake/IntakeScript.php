<?php

declare(strict_types=1);

namespace App\Services\Intake;

use App\Models\ApplicationType;
use App\Models\BangunanApplication;
use App\Services\Precheck\DraftTypeSuggester;

/**
 * Guided start (ADR-414): AMIRA's scripted questions from config/kaunter.php `intake`, with every answer list
 * resolved, ready for amira-intake.js. The application-type step lists only types with a published checklist,
 * per branch.
 */
final class IntakeScript
{
    public function __construct(private readonly DraftTypeSuggester $types) {}

    /** @return array{steps: list<array<string, mixed>>, urls: array<string, string>} */
    public function forView(): array
    {
        $steps = [];
        foreach ((array) config('kaunter.intake.steps', []) as $step) {
            $resolved = ['key' => $step['key'], 'question' => $step['question'], 'multiple' => (bool) ($step['multiple'] ?? false),
                'when' => $step['when'] ?? null, 'none' => $step['none'] ?? null, 'options' => []];
            match ($step['source']) {
                'branches' => $resolved['options'] = self::options((array) config('kaunter.intake.branches')),
                'storeys' => $resolved = array_merge($resolved, ['options' => self::options(['1' => '1', '2' => '2', '3' => '3', '4' => '4', '5' => '5']), 'input' => 'number', 'min' => 1, 'max' => 100]),
                'number' => $resolved = array_merge($resolved, ['input' => 'number', 'min' => 1, 'max' => 1000000]),
                'application_types' => $resolved['options_by_branch'] = $this->typesByBranch(),
                'airs.lighting_types' => $resolved['options'] = self::options(array_map(fn (array $type) => $type['label'], (array) config('airs.lighting_types'))),
                default => $resolved['options'] = self::options((array) config($step['source'])),
            };
            $steps[] = $resolved;
        }

        return ['steps' => $steps, 'urls' => [
            'checklist' => route('portal.intake.checklist', '__TYPE__'),
            'drop' => route('portal.drafts.drop'),
            'create' => route('portal.drafts.create'),
        ]];
    }

    /** @return array{building: list<array{value: string, label: string}>, lighting: list<array{value: string, label: string}>, other: list<array{value: string, label: string}>} */
    private function typesByBranch(): array
    {
        $published = $this->types->candidateTypes();
        $types = ApplicationType::query()->portal()->get()->filter(fn (ApplicationType $type) => in_array($type->id, $published, true));
        $option = fn (ApplicationType $type) => ['value' => $type->id, 'label' => $type->id.' · '.$type->name];

        return [
            'building' => $types->filter(fn ($type) => in_array($type->id, BangunanApplication::TYPES, true))->map($option)->values()->all(),
            'lighting' => $types->where('id', 'LJUP')->map($option)->values()->all(),
            'other' => $types->filter(fn ($type) => ! in_array($type->id, [...BangunanApplication::TYPES, 'LJUP'], true))->map($option)->values()->all(),
        ];
    }

    /** @return list<array{value: string, label: string}> */
    private static function options(array $list): array
    {
        return array_map(fn ($value, $label) => ['value' => (string) $value, 'label' => (string) $label], array_keys($list), $list);
    }
}

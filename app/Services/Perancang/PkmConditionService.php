<?php

declare(strict_types=1);

namespace App\Services\Perancang;

use App\Models\Application;
use App\Models\AuditLog;
use App\Models\PkmApplication;
use App\Models\PkmCondition;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Manages PKM approval conditions (`perancang.app_pkm_conditions`) backed by JPBD's
 * Bengkel URS `Tunai Syarat` catalogue (`config/perancang_tunai_syarat.php`).
 *
 * History invariant: legacy brief-extracted conditions (`source = 'brief'`) are
 * preserved read-only; officers may add standard `tunai_syarat` or custom `pegawai`
 * conditions and remove only officer-added rows.
 */
final class PkmConditionService
{
    public const REMOVABLE_SOURCES = ['tunai_syarat', 'pegawai'];

    /**
     * @return array<string, string>
     */
    public function classifications(): array
    {
        /** @var array<string, string> $map */
        $map = config('perancang_tunai_syarat.classifications', []);

        return $map;
    }

    /**
     * @return list<array{code: string, topic: string, classifications: list<string>, text: string}>
     */
    public function clauses(?string $classification = null): array
    {
        /** @var list<array{code: string, topic: string, classifications: list<string>, text: string}> $all */
        $all = config('perancang_tunai_syarat.clauses', []);
        if ($classification === null || $classification === '' || ! array_key_exists($classification, $this->classifications())) {
            return $all;
        }

        return array_values(array_filter(
            $all,
            static fn (array $clause): bool => in_array($classification, $clause['classifications'], true),
        ));
    }

    public function defaultClassificationFor(Application $application): string
    {
        $pkm = $application->pkm;
        $haystack = mb_strtolower(implode(' ', array_filter([
            $application->title,
            $pkm?->proposed_land_use,
            $pkm?->permission_type,
        ])));

        if (str_contains($haystack, 'hotel')) {
            return 'tukarguna_hotel';
        }
        if (str_contains($haystack, 'tadika') || str_contains($haystack, 'taska') || str_contains($haystack, 'pusat jagaan')) {
            return 'tadika_taska_pusat_jagaan';
        }

        $isStrataOrHighrise = str_contains($haystack, 'strata')
            || str_contains($haystack, 'pangsapuri')
            || str_contains($haystack, 'kondominium')
            || str_contains($haystack, 'soho')
            || ((int) ($pkm?->number_of_storeys ?? 0) >= 4);

        if (str_contains($haystack, 'industri') || str_contains($haystack, 'kilang') || str_contains($haystack, 'gudang')) {
            return $isStrataOrHighrise ? 'industri_berstrata' : 'industri_tidak_berstrata';
        }

        if (str_contains($haystack, 'perniagaan') || str_contains($haystack, 'komersil') || str_contains($haystack, 'kedai') || str_contains($haystack, 'pejabat')) {
            return $isStrataOrHighrise ? 'perniagaan_berstrata' : 'perniagaan_tidak_berstrata';
        }

        return $isStrataOrHighrise ? 'kediaman_berstrata' : 'kediaman_tidak_berstrata';
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function addFromCatalogue(User $actor, Application $application, array $input): int
    {
        $byCode = [];
        foreach ($this->clauses() as $clause) {
            $byCode[$clause['code']] = $clause;
        }

        $data = Validator::make($input, [
            'codes' => ['required', 'array', 'min:1', 'max:80'],
            'codes.*' => ['required', 'string', 'distinct', Rule::in(array_keys($byCode))],
        ], [], [
            'codes' => 'pilihan tunai syarat',
            'codes.*' => 'kod tunai syarat',
        ])->validateWithBag('pkmConditions');

        return DB::transaction(function () use ($actor, $application, $data, $byCode): int {
            PkmApplication::query()->whereKey($application->id)->lockForUpdate()->firstOrFail();

            $existingTexts = PkmCondition::query()
                ->where('application_id', $application->id)
                ->pluck('condition_text')
                ->map(static fn (string $t): string => trim($t))
                ->flip()
                ->all();

            $nextNumber = (int) PkmCondition::query()
                ->where('application_id', $application->id)
                ->max('condition_number');

            $addedCodes = [];
            foreach ($data['codes'] as $code) {
                $clause = $byCode[$code];
                $formatted = "[{$clause['topic']}] {$clause['text']}";
                if (isset($existingTexts[trim($formatted)])) {
                    continue;
                }
                $nextNumber++;
                PkmCondition::query()->create([
                    'application_id' => $application->id,
                    'source' => 'tunai_syarat',
                    'condition_number' => $nextNumber,
                    'condition_text' => $formatted,
                ]);
                $existingTexts[trim($formatted)] = true;
                $addedCodes[] = $code;
            }

            if ($addedCodes !== []) {
                AuditLog::query()->create([
                    'auditable_type' => Application::class,
                    'auditable_id' => $application->id,
                    'event' => 'pkm_conditions_added_from_catalogue',
                    'actor_id' => $actor->id,
                    'before_values' => null,
                    'after_values' => [
                        'codes' => $addedCodes,
                        'added_count' => count($addedCodes),
                    ],
                    'ip_address' => request()?->ip(),
                ]);
            }

            return count($addedCodes);
        });
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function addCustom(User $actor, Application $application, array $input): PkmCondition
    {
        $data = Validator::make($input, [
            'condition_text' => ['required', 'string', 'max:10000'],
        ], [], [
            'condition_text' => 'teks syarat kelulusan',
        ])->validateWithBag('pkmConditions');

        return DB::transaction(function () use ($actor, $application, $data): PkmCondition {
            PkmApplication::query()->whereKey($application->id)->lockForUpdate()->firstOrFail();

            $nextNumber = ((int) PkmCondition::query()
                ->where('application_id', $application->id)
                ->max('condition_number')) + 1;

            $condition = PkmCondition::query()->create([
                'application_id' => $application->id,
                'source' => 'pegawai',
                'condition_number' => $nextNumber,
                'condition_text' => trim($data['condition_text']),
            ]);

            AuditLog::query()->create([
                'auditable_type' => Application::class,
                'auditable_id' => $application->id,
                'event' => 'pkm_condition_added',
                'actor_id' => $actor->id,
                'before_values' => null,
                'after_values' => [
                    'condition_id' => $condition->id,
                    'condition_number' => $condition->condition_number,
                    'source' => 'pegawai',
                ],
                'ip_address' => request()?->ip(),
            ]);

            return $condition;
        });
    }

    public function remove(User $actor, Application $application, PkmCondition $condition): void
    {
        if ($condition->application_id !== $application->id) {
            abort(404);
        }

        if (! in_array($condition->source, self::REMOVABLE_SOURCES, true)) {
            throw ValidationException::withMessages([
                'condition' => 'Syarat asal daripada rekod brif bersejarah tidak boleh dipadam.',
            ])->errorBag('pkmConditions');
        }

        DB::transaction(function () use ($actor, $application, $condition): void {
            PkmApplication::query()->whereKey($application->id)->lockForUpdate()->firstOrFail();
            $locked = PkmCondition::query()
                ->where('application_id', $application->id)
                ->whereKey($condition->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! in_array($locked->source, self::REMOVABLE_SOURCES, true)) {
                throw ValidationException::withMessages([
                    'condition' => 'Syarat asal daripada rekod brif bersejarah tidak boleh dipadam.',
                ])->errorBag('pkmConditions');
            }

            $before = $locked->only(['id', 'source', 'condition_number', 'condition_text']);
            $locked->delete();

            $remaining = PkmCondition::query()
                ->where('application_id', $application->id)
                ->orderBy('condition_number')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            foreach ($remaining as $index => $row) {
                $targetNumber = $index + 1;
                if ($row->condition_number !== $targetNumber) {
                    $row->update(['condition_number' => $targetNumber]);
                }
            }

            AuditLog::query()->create([
                'auditable_type' => Application::class,
                'auditable_id' => $application->id,
                'event' => 'pkm_condition_removed',
                'actor_id' => $actor->id,
                'before_values' => $before,
                'after_values' => ['remaining_count' => $remaining->count()],
                'ip_address' => request()?->ip(),
            ]);
        });
    }
}

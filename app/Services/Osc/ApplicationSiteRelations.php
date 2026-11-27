<?php

declare(strict_types=1);

namespace App\Services\Osc;

use App\Models\Application;
use App\Models\Lot;
use Illuminate\Database\Eloquent\Collection;

final class ApplicationSiteRelations
{
    public function lotKey(Lot $lot): ?array
    {
        $values = [];
        foreach (['state', 'district', 'mukim', 'section', 'lot_type', 'lot_number'] as $field) {
            $values[$field] = mb_strtoupper(trim((string) $lot->{$field}));
        }
        foreach (['district', 'mukim', 'lot_number'] as $field) {
            if (preg_match('/TIDAK|UNKNOWN|WARISAN|BELUM/u', $values[$field])) {
                return null;
            }
            if (in_array($values[$field], ['', '-', '0', 'TIADA', 'TIDAK DIREKODKAN', 'TIDAK DIKETAHUI', 'UNKNOWN', 'N/A'], true)) {
                return null;
            }
        }
        if (! preg_match('/\d/', $values['lot_number'])) {
            return null;
        }

        return $values;
    }

    public function signature(Application $application): ?string
    {
        if ($application->lots->isEmpty()) {
            return null;
        }
        $keys = [];
        foreach ($application->lots as $lot) {
            $key = $this->lotKey($lot);
            if ($key === null) {
                return null;
            }
            $keys[] = json_encode($key);
        }
        $keys = array_unique($keys);
        sort($keys);

        return json_encode($keys);
    }

    public function siblings(Application $application): Collection
    {
        $application->loadMissing('lots');
        $signature = $this->signature($application);
        if ($signature === null) {
            return new Collection;
        }
        $key = $this->lotKey($application->lots->first());
        $candidates = Application::query()->withoutTechnicalDuplicates()->whereKeyNot($application->id)
            ->whereHas('lots', function ($query) use ($key): void {
                foreach ($key as $field => $value) {
                    $query->whereRaw('upper(trim(coalesce(core.lots.'.$field.", ''))) = ?", [$value]);
                }
            })->with(['lots', 'sites'])->orderBy('base_file_reference')->orderBy('submission_date')->orderBy('id')->get();

        return $candidates->filter(fn ($other) => $this->signature($other) === $signature)->values();
    }
}

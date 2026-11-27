<?php

namespace App\Services\Perancang;

use App\Models\Application;
use App\Models\AuditLog;
use App\Models\PkmApplication;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Saves the workshop PRC-002 detail sections, add-ons, directors and facilities for one PKM. */
class PkmDetailService
{
    public function __construct(private readonly PkmDetailFields $fields) {}

    /** @param array $data validated input: pkm.additional_applications, details, directors, facilities */
    public function save(PkmApplication $pkm, array $data, ?User $actor = null): void
    {
        DB::transaction(function () use ($pkm, $data, $actor): void {
            $tracked = [...$this->fields->fieldNames(), 'additional_applications', 'developer_director_list'];
            $before = array_map(fn (string $name) => $this->comparable($pkm->getAttribute($name)), array_combine($tracked, $tracked));

            $details = array_intersect_key($data['details'] ?? [], array_flip($this->fields->fieldNames()));
            $pkm->fill(array_map(fn ($value) => is_string($value) ? (trim($value) === '' ? null : $this->lines($value)) : $value, $details));
            $pkm->additional_applications = array_values(array_unique($data['pkm']['additional_applications'] ?? [])) ?: null;
            if (array_key_exists('directors', $data)) {
                $directors = array_values(array_filter(array_map(fn (array $row) => [
                    'name' => trim((string) ($row['name'] ?? '')), 'address' => trim((string) ($row['address'] ?? '')),
                ], $data['directors'] ?? []), fn (array $row) => $row['name'] !== '' || $row['address'] !== ''));
                $pkm->developer_director_list = $directors ?: null;
            }
            $pkm->save();

            $facilitiesChanged = array_key_exists('facilities', $data) ? $this->syncFacilities($pkm, $data['facilities'] ?? []) : false;

            if ($actor === null) {
                return; // registration is audited as a whole by PkmRegistrationService
            }
            $after = array_map(fn (string $name) => $this->comparable($pkm->getAttribute($name)), array_combine($tracked, $tracked));
            $changed = array_values(array_filter($tracked, fn (string $name) => $before[$name] !== $after[$name]));
            if ($changed === [] && ! $facilitiesChanged) {
                return;
            }
            AuditLog::query()->create([
                'auditable_type' => Application::class,
                'auditable_id' => $pkm->application_id,
                'event' => 'pkm_details_updated',
                'actor_id' => $actor->id,
                'before_values' => array_intersect_key($before, array_flip($changed)) + ($facilitiesChanged ? ['facilities' => 'dikemas kini'] : []),
                'after_values' => array_intersect_key($after, array_flip($changed)) + ($facilitiesChanged ? ['facilities' => 'dikemas kini'] : []),
                'ip_address' => request()?->ip(),
            ]);
        });
    }

    /** Update rows by id, add new ones, delete the ones the officer removed. Returns whether anything changed. */
    private function syncFacilities(PkmApplication $pkm, array $rows): bool
    {
        $existing = $pkm->facilities()->get()->keyBy('id');
        $kept = [];
        $changed = false;
        foreach (array_values($rows) as $order => $row) {
            if (trim((string) ($row['name'] ?? '')) === '') {
                continue;
            }
            $values = [
                'name' => trim($row['name']),
                'facility_type' => filled($row['facility_type'] ?? null) ? $row['facility_type'] : 'lain_lain',
                'phase' => $row['phase'] ?? null,
                'units_required' => $row['units_required'] ?? null,
                'units_provided' => $row['units_provided'] ?? null,
                'area_text' => isset($row['area_text']) ? $this->lines($row['area_text']) : null,
                'sort_order' => $order,
            ]; // notes are not on the form and are left as imported
            $id = $row['id'] ?? null;
            if ($id !== null && $existing->has($id)) {
                $facility = $existing[$id];
                $facility->fill($values);
                $changed = $changed || $facility->isDirty(array_diff(array_keys($values), ['sort_order']));
                $facility->save();
                $kept[] = $id;
            } else {
                $pkm->facilities()->create($values);
                $changed = true;
            }
        }
        $removed = $existing->keys()->diff($kept);
        if ($removed->isNotEmpty()) {
            $pkm->facilities()->whereIn('id', $removed)->delete();
            $changed = true;
        }

        return $changed;
    }

    /** Browsers post textarea newlines as CRLF; store LF so an unchanged form changes nothing. */
    private function lines(string $value): string
    {
        return str_replace("\r\n", "\n", $value);
    }

    private function comparable(mixed $value): mixed
    {
        return $value instanceof \BackedEnum ? $value->value : ($value === null || is_array($value) ? $value : (string) $value);
    }
}

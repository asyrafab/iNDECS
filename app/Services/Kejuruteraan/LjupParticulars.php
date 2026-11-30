<?php

declare(strict_types=1);

namespace App\Services\Kejuruteraan;

use App\Models\Application;
use App\Models\ApplicationParty;
use App\Models\AuditLog;
use App\Models\Lot;
use App\Models\Party;
use App\Rules\SeberangPeraiMukim;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** KEJ-001: the LJUP owner and lots (Seberang Perai only) that a decision pins and the verify page shows. */
final class LjupParticulars
{
    /** Validation rules; $condition (e.g. exclude_unless:…) is prepended to each rule list when given. */
    public static function rules(?string $condition = null): array
    {
        $with = fn (array $rules): array => $condition ? [$condition, ...$rules] : $rules;

        return [
            'owner_name' => $with(['required', 'string', 'max:255']),
            'lots' => $with(['required', 'array', 'min:1', 'max:50']),
            'lots.*.lot_number' => $with(['required', 'string', 'max:50']),
            'lots.*.district' => $with(['required', 'string', Rule::in(array_keys(config('seberang_perai.mukims')))]),
            'lots.*.mukim' => $with(['required', 'string', new SeberangPeraiMukim]),
        ];
    }

    public static function attributes(): array
    {
        return ['owner_name' => 'nama pemilik / pemaju', 'lots' => 'lot tanah', 'lots.*.lot_number' => 'nombor lot',
            'lots.*.district' => 'daerah', 'lots.*.mukim' => 'mukim'];
    }

    /** Keeps only lot_number, district and mukim, trimmed. */
    public static function normaliseLots(array $lots): array
    {
        return array_values(array_map(fn (array $lot): array => ['lot_number' => trim((string) ($lot['lot_number'] ?? '')),
            'district' => (string) ($lot['district'] ?? ''), 'mukim' => (string) ($lot['mukim'] ?? '')], $lots));
    }

    /** True when every lot sits in a Seberang Perai district and mukim. */
    public static function withinJurisdiction(array $lots): bool
    {
        $map = config('seberang_perai.mukims');

        return $lots !== [] && collect($lots)->every(fn (array $lot): bool => in_array($lot['mukim'] ?? null, $map[$lot['district'] ?? ''] ?? [], true));
    }

    /** Replaces the application's owner party and lot links. Call inside the caller's transaction. */
    public function link(Application $application, string $ownerName, array $lots, ?int $actorId): void
    {
        DB::transaction(function () use ($application, $ownerName, $lots, $actorId): void {
            $before = $this->current($application);

            $existing = ApplicationParty::query()->where('application_id', $application->id)->where('role', 'owner')->get();
            ApplicationParty::query()->whereKey($existing->modelKeys())->delete();
            $party = Party::query()->create(['party_type' => 'organisation', 'name' => trim($ownerName)]);
            ApplicationParty::query()->create(['application_id' => $application->id, 'party_id' => $party->id, 'role' => 'owner',
                'is_primary' => true, 'submitted_snapshot' => ['name' => trim($ownerName), 'source' => 'ljup_particulars']]);

            $lotIds = [];
            foreach ($lots as $row) {
                $attributes = ['lot_number' => trim((string) $row['lot_number']), 'mukim' => (string) $row['mukim'], 'district' => (string) $row['district']];
                $lot = Lot::query()->where($attributes)->orderBy('id')->first() ?? Lot::query()->create($attributes + ['state' => 'Pulau Pinang']);
                $lotIds[] = $lot->id;
            }
            DB::table('core.application_lots')->where('application_id', $application->id)->delete();
            foreach (array_unique($lotIds) as $lotId) {
                DB::table('core.application_lots')->insert(['application_id' => $application->id, 'lot_id' => $lotId,
                    'created_at' => now(), 'updated_at' => now()]);
            }

            AuditLog::query()->create(['auditable_type' => Application::class, 'auditable_id' => $application->id,
                'actor_id' => $actorId, 'event' => 'ljup_particulars_linked', 'before_values' => $before,
                'after_values' => $this->current($application), 'ip_address' => request()?->ip()]);
        });
    }

    /** @return array{owner: ?string, lots: list<array{lot_number: string, mukim: string, district: string}>} */
    public function current(Application $application): array
    {
        $owner = DB::table('core.application_parties as ap')->join('core.parties as p', 'p.id', '=', 'ap.party_id')
            ->where('ap.application_id', $application->id)->where('ap.role', 'owner')->orderByDesc('ap.is_primary')->orderBy('ap.id')->value('p.name');
        $lots = DB::table('core.application_lots as al')->join('core.lots as l', 'l.id', '=', 'al.lot_id')
            ->where('al.application_id', $application->id)->orderBy('al.id')->get(['l.lot_number', 'l.mukim', 'l.district'])
            ->map(fn (object $lot): array => ['lot_number' => (string) $lot->lot_number, 'mukim' => (string) $lot->mukim, 'district' => (string) $lot->district])
            ->all();

        return ['owner' => $owner, 'lots' => $lots];
    }
}

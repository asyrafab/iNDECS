<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\ApplicationStage;
use App\Enums\ApplicationStatus;
use App\Models\Application;
use App\Models\BangunanApplication;
use App\Models\LegacyPermohonan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/** Additive, repeatable migration from the local mirror. Never updates an existing application. */
final class BangunanLegacyMergeService
{
    public function report(): array
    {
        $base = DB::table('bangunan.legacy_permohonan')->where('is_excluded_test_record', false);
        $categories = (clone $base)->selectRaw('sk_kategori, count(*) as total')->groupBy('sk_kategori')->get();
        $unknown = $categories->filter(fn ($row) => ! in_array(config('bangunan-legacy.categories.'.trim((string) $row->sk_kategori)), BangunanApplication::TYPES, true));

        return [
            'eligible' => (clone $base)->count(),
            'excluded' => DB::table('bangunan.legacy_permohonan')->where('is_excluded_test_record', true)->count(),
            'merged' => DB::table('bangunan.app_pb_legacy_records')->count(),
            'missing_dates' => (clone $base)->whereNull('pmn_tkh_pohon')->count(),
            'unknown_categories' => $unknown->map(fn ($row) => ['category' => $row->sk_kategori, 'count' => $row->total])->values()->all(),
            'ccc_source' => DB::table('bangunan.legacy_ccc')->count(),
            'source_consultants' => DB::table('bangunan.legacy_perunding')->count(),
            'source_buildings' => DB::table('bangunan.legacy_bangunan')->count(),
            'preserved_consultants' => (int) DB::table('bangunan.app_pb_legacy_records')->selectRaw('coalesce(sum(jsonb_array_length(consultants_payload)), 0) as total')->value('total')
                + DB::table('bangunan.app_pb_legacy_unmatched')->where('source_type', 'perunding')->count(),
            'preserved_buildings' => (int) DB::table('bangunan.app_pb_legacy_records')->selectRaw('coalesce(sum(jsonb_array_length(buildings_payload)), 0) as total')->value('total')
                + DB::table('bangunan.app_pb_legacy_unmatched')->where('source_type', 'bangunan')->count(),
            'preserved_ccc' => DB::table('bangunan.app_pb_legacy_ccc')->count(),
            'ccc_links' => DB::table('bangunan.app_pb_legacy_ccc')->selectRaw('link_status, count(*) as total')->groupBy('link_status')->pluck('total', 'link_status')->all(),
            'unmatched_children' => DB::table('bangunan.app_pb_legacy_unmatched')->count(),
        ];
    }

    public function merge(?callable $progress = null): array
    {
        if (! DB::selectOne('SELECT pg_try_advisory_lock(416417) AS acquired')->acquired) {
            throw new RuntimeException('Penggabungan warisan sedang berjalan. Cuba semula selepas selesai.');
        }
        try {
            $report = $this->report();
            if ($report['missing_dates'] || $report['unknown_categories']) {
                throw new RuntimeException('Semakan sumber gagal: tarikh tiada atau kategori belum dipetakan. Jalankan --dry-run.');
            }
            $created = 0;
            $skipped = 0;
            $changed = 0;
            $shared = DB::table('bangunan.legacy_permohonan')->where('is_excluded_test_record', false)
                ->selectRaw('pmn_no_rujukan, count(*) as parents')->groupBy('pmn_no_rujukan')->pluck('parents', 'pmn_no_rujukan');
            LegacyPermohonan::query()->where('is_excluded_test_record', false)->select('pmn_id')
                ->chunkById(200, function ($records) use (&$created, &$skipped, &$changed, $shared, $progress): void {
                    $ids = $records->pluck('pmn_id');
                    DB::transaction(function () use ($ids, &$created, &$skipped, &$changed, $shared): void {
                        if (DB::transactionLevel() === 1) {
                            DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
                        }
                        $records = LegacyPermohonan::query()->whereIn('pmn_id', $ids)->where('is_excluded_test_record', false)
                            ->with(['perunding', 'bangunan'])->orderBy('pmn_id')->get();
                        $existing = DB::table('bangunan.app_pb_legacy_records')->whereIn('legacy_pmn_id', $records->pluck('pmn_id'))->get()->keyBy('legacy_pmn_id');
                        $rows = [];
                        foreach ($records as $record) {
                            $payload = $record->getAttributes();
                            unset($payload['synced_at']);
                            $consultants = $record->perunding->map(fn ($child) => $this->source($child))->all();
                            $blocks = $record->bangunan->map(fn ($child) => $this->source($child))->all();
                            $hash = hash('sha256', $this->json([$payload, $consultants, $blocks]));
                            if ($existing->has($record->pmn_id)) {
                                $skipped++;
                                $changed += (int) ($existing[$record->pmn_id]->source_hash !== $hash);

                                continue;
                            }
                            if ($record->pmn_tkh_pohon === null || ! in_array(config('bangunan-legacy.categories.'.trim((string) $record->sk_kategori)), BangunanApplication::TYPES, true)) {
                                throw new RuntimeException('Sumber berubah selepas semakan awal. Jalankan --dry-run semula.');
                            }
                            $this->prepare($rows, $record, $payload, $consultants, $blocks, $hash, ($shared[$record->pmn_no_rujukan] ?? 0) > 1);
                            $created++;
                        }
                        foreach ($rows as $table => $values) {
                            foreach (array_chunk($values, 200) as $batch) {
                                DB::table($table)->insert($batch);
                            }
                        }
                    });
                    if ($progress) {
                        $progress($created, $skipped);
                    }
                }, 'pmn_id');

            $cccCreated = 0;
            $cccChanged = 0;
            DB::table('bangunan.legacy_ccc')->orderBy('ccc_id')->chunkById(500, function ($records) use ($shared, &$cccCreated, &$cccChanged): void {
                $existing = DB::table('bangunan.app_pb_legacy_ccc')->whereIn('legacy_ccc_id', $records->pluck('ccc_id'))->get()->keyBy('legacy_ccc_id');
                $rows = [];
                foreach ($records as $record) {
                    $source = (array) $record;
                    unset($source['synced_at']);
                    if ($existing->has($record->ccc_id)) {
                        $cccChanged += (int) ($this->canonical(json_decode($existing[$record->ccc_id]->source_payload, true, flags: JSON_THROW_ON_ERROR)) !== $this->canonical($source));

                        continue;
                    }
                    $parents = $shared[$record->ccc_pmn_no_rujukan] ?? 0;
                    $rows[] = ['legacy_ccc_id' => $record->ccc_id, 'file_reference' => $record->ccc_pmn_no_rujukan,
                        'link_status' => $parents === 1 ? 'unique_file' : ($parents > 1 ? 'shared_file_review' : 'unmatched'),
                        'source_payload' => $this->json($source), 'created_at' => now(), 'updated_at' => now()];
                }
                if ($rows) {
                    DB::table('bangunan.app_pb_legacy_ccc')->insert($rows);
                    $cccCreated += count($rows);
                }
            }, 'ccc_id');

            $unmatchedCreated = 0;
            foreach (['perunding' => ['prd_id', 'prd_pmn_no_siri'], 'bangunan' => ['bgn_id', 'bgn_pmn_no_siri']] as $type => [$key, $serial]) {
                DB::table('bangunan.legacy_'.$type.' as child')
                    ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('bangunan.legacy_permohonan as p')
                        ->whereColumn('p.pmn_no_siri', 'child.'.$serial)->where('p.is_excluded_test_record', false))
                    ->orderBy('child.'.$key)->chunkById(500, function ($records) use ($type, $key, $serial, &$unmatchedCreated): void {
                        $existing = DB::table('bangunan.app_pb_legacy_unmatched')->where('source_type', $type)->whereIn('source_id', $records->pluck($key))->pluck('source_id')->all();
                        $rows = [];
                        foreach ($records as $record) {
                            if (in_array($record->{$key}, $existing, true)) {
                                continue;
                            }
                            $source = (array) $record;
                            unset($source['synced_at']);
                            $rows[] = ['source_type' => $type, 'source_id' => $record->{$key}, 'serial' => $record->{$serial},
                                'source_payload' => $this->json($source), 'created_at' => now(), 'updated_at' => now()];
                        }
                        if ($rows) {
                            DB::table('bangunan.app_pb_legacy_unmatched')->insert($rows);
                            $unmatchedCreated += count($rows);
                        }
                    }, 'child.'.$key, $key);
            }

            return $this->report() + ['created' => $created, 'skipped' => $skipped, 'changed_sources' => $changed,
                'ccc_created' => $cccCreated, 'ccc_changed_sources' => $cccChanged, 'unmatched_children_created' => $unmatchedCreated];
        } finally {
            DB::select('SELECT pg_advisory_unlock(416417)');
        }
    }

    private function prepare(array &$rows, LegacyPermohonan $source, array $payload, array $consultants, array $blocks, string $hash, bool $shared): void
    {
        $id = (string) Str::ulid();
        $now = now();
        $type = config('bangunan-legacy.categories.'.trim((string) $source->sk_kategori));
        $reference = app(ApplicationReferenceGenerator::class)->next($type, $source->pmn_tkh_pohon);
        [$stage, $status] = $this->state($source);
        $notes = [];
        if ($shared) {
            $notes[] = 'Rujukan fail dikongsi; pautan CCC memerlukan pengesahan.';
        }
        if (blank($source->district)) {
            $notes[] = 'Daerah tidak direkodkan; tidak diberi akses daerah secara andaian.';
        }
        $notes[] = 'Rekod sejarah digabung; tiada aliran kerja baharu, pembayaran atau surat dikeluarkan.';
        $this->add($rows, 'core.applications', [
            'id' => $id, 'application_type_id' => $type, 'application_reference' => $reference,
            'external_reference' => $source->pmn_no_rujukan, 'title' => $source->pmn_tajuk ?: 'Tajuk tidak direkodkan (warisan)',
            'description' => 'Rekod warisan Bangunan · No. siri '.$source->pmn_no_siri.' · '.$source->effectiveStatusLabel(),
            'submission_date' => $source->pmn_tkh_pohon->toDateString(), 'submission_year' => $source->pmn_tkh_pohon->year,
            'responsible_department_id' => 'JBANG', 'workflow_template_id' => null,
            'current_stage' => $stage->value, 'current_status' => $status->value, 'priority' => 'normal',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->add($rows, 'bangunan.app_pb_applications', [
            'application_id' => $id, 'building_category' => $source->sk_kategori,
            'building_use' => 'Tidak direkodkan (warisan)', 'number_of_storeys' => null, 'number_of_units' => null,
            'gross_floor_area' => null, 'technical_notes' => 'Spesifikasi kumpulan asal dikekalkan dalam butiran warisan; keluasan/unit tidak diagregat secara andaian.',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->add($rows, 'bangunan.app_pb_legacy_records', [
            'application_id' => $id, 'legacy_pmn_id' => $source->pmn_id, 'serial' => $source->pmn_no_siri,
            'file_reference' => $source->pmn_no_rujukan, 'source_payload' => $this->json($payload),
            'consultants_payload' => $this->json($consultants), 'buildings_payload' => $this->json($blocks),
            'review_notes' => $this->json($notes), 'source_hash' => $hash, 'created_at' => $now, 'updated_at' => $now,
        ]);
        foreach (['applicant' => $source->pmn_pemohon, 'owner' => $source->pmn_tuan_tanah] as $role => $name) {
            $this->party($rows, $id, $role, ['name' => $name], $now);
        }
        foreach ($consultants as $consultant) {
            $this->party($rows, $id, 'consultant', ['name' => $consultant['prd_perunding'] ?: $consultant['prd_arkitek'],
                'registration_number' => $consultant['prd_no_daftar'], 'phone' => $consultant['prd_tel'],
                'architect_name' => $consultant['prd_arkitek'], 'plan_type' => $consultant['prd_pelan'], 'legacy_prd_id' => $consultant['prd_id']], $now);
        }
        $siteId = (string) Str::ulid();
        $location = ['district' => $source->district ?: 'Tidak direkodkan', 'mukim' => $source->sd_mukim ?: 'Tidak direkodkan', 'state' => 'Pulau Pinang'];
        $this->add($rows, 'core.sites', ['id' => $siteId, 'development_address' => $source->pmn_tempat ?: 'Tidak direkodkan (warisan)',
            ...$location, 'boundary_status' => 'missing', 'created_at' => $now, 'updated_at' => $now]);
        $this->add($rows, 'core.application_sites', ['application_id' => $id, 'site_id' => $siteId, 'is_primary' => true, 'created_at' => $now, 'updated_at' => $now]);
        // Preserve exact tokens, including PT and ranges. Do not invent cadastral coordinates or expand ranges.
        foreach (preg_split('/\s*(?:,|&|;|\bdan\b)\s*/iu', (string) $source->pmn_no_lot, flags: PREG_SPLIT_NO_EMPTY) ?: [] as $lot) {
            $lotId = (string) Str::ulid();
            $this->add($rows, 'core.lots', ['id' => $lotId, 'lot_number' => mb_substr(trim($lot), 0, 100), 'lot_type' => null,
                ...$location, 'created_at' => $now, 'updated_at' => $now]);
            $this->add($rows, 'core.application_lots', ['application_id' => $id, 'lot_id' => $lotId, 'created_at' => $now, 'updated_at' => $now]);
        }
        $this->add($rows, 'core.stage_histories', ['application_id' => $id, 'new_stage' => $stage->value, 'new_status' => $status->value,
            'action' => 'legacy_bangunan_merged', 'actor_id' => null, 'remarks' => 'Import status berkesan sumber: '.$source->effectiveStatusLabel().'. Tarikh cabang asal dikekalkan dalam rekod sumber.',
            'created_at' => $now, 'updated_at' => $now]);
        $this->add($rows, 'core.audit_logs', ['auditable_type' => Application::class, 'auditable_id' => $id, 'event' => 'legacy_bangunan_merged',
            'actor_id' => null, 'after_values' => $this->json(['source' => 'bangunan.legacy_permohonan', 'legacy_pmn_id' => $source->pmn_id,
                'source_hash' => $hash, 'application_reference' => $reference, 'current_stage' => $stage->value, 'current_status' => $status->value]), 'created_at' => $now]);
    }

    private function party(array &$rows, string $id, string $role, array $details, mixed $now): void
    {
        if (blank($details['name'] ?? null)) {
            return;
        }
        // Names alone never establish a shared identity or ownership of a public account.
        $partyId = (string) Str::ulid();
        $snapshot = ['party_type' => 'unknown', 'name' => $details['name'], 'registration_number' => $details['registration_number'] ?? null,
            'email' => null, 'phone' => $details['phone'] ?? null, 'address' => null] + $details;
        $native = array_intersect_key($snapshot, array_flip(['party_type', 'name', 'registration_number', 'email', 'phone', 'address']));
        $native['phone'] = $native['phone'] === null ? null : mb_substr($native['phone'], 0, 40);
        $this->add($rows, 'core.parties', ['id' => $partyId, ...$native,
            'created_at' => $now, 'updated_at' => $now]);
        $this->add($rows, 'core.application_parties', ['application_id' => $id, 'party_id' => $partyId, 'role' => $role,
            'is_primary' => $role === 'applicant', 'submitted_snapshot' => $this->json($snapshot), 'created_at' => $now, 'updated_at' => $now]);
    }

    private function state(LegacyPermohonan $record): array
    {
        return match ($record->effectiveStatusCode()) {
            'TOLAK' => [ApplicationStage::Decision, ApplicationStatus::Rejected],
            'BATAL' => [ApplicationStage::Closed, ApplicationStatus::Closed],
            'TARIK_BALIK' => [ApplicationStage::Decision, ApplicationStatus::Withdrawn],
            'LULUS', 'T', 'CCC', 'CCC2A', 'CCC3', 'CCC4' => [ApplicationStage::ApprovalIssued, ApplicationStatus::Approved],
            'TANGGUH' => [ApplicationStage::DocumentVerification, ApplicationStatus::ReturnedForAmendment],
            default => [ApplicationStage::DocumentVerification, ApplicationStatus::InReview],
        };
    }

    private function add(array &$rows, string $table, array $row): void
    {
        $rows[$table][] = $row;
    }

    private function source(mixed $model): array
    {
        $source = $model->getAttributes();
        unset($source['synced_at']);

        return $source;
    }

    private function canonical(array $source): string
    {
        ksort($source);

        return $this->json($source);
    }

    private function json(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}

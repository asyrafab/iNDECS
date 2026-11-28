<?php

declare(strict_types=1);

namespace App\Services\Osc;

use App\Models\Application;
use App\Models\AuditLog;
use App\Models\DevelopmentCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class FileDossierGroupingService
{
    public const VARIANTS = [
        'utama' => 'Permohonan Utama', 'pindaan' => 'Pelan Pindaan',
        'pembaharuan' => 'Pembaharuan Kelulusan', 'rayuan' => 'Rayuan',
        'permit_sementara' => 'Permit Sementara', 'fasa' => 'Fasa Pembangunan',
        'pendua_teknikal' => 'Pendua Teknikal',
    ];

    private function normaliseReference(?string $raw): string
    {
        $ref = mb_strtoupper(trim($raw ?? ''));
        $ref = str_replace(["\u{2013}", "\u{2014}", "\u{2212}"], '-', $ref);
        $ref = preg_replace('/\s*-\s*/u', '-', $ref) ?? $ref;
        $ref = preg_replace('/^(?:BIL\.?\s*\([^)]*\)\s*)?DLM\.?\s*/u', '', $ref) ?? $ref;
        $ref = preg_replace('/\s*\/\s*/u', '/', $ref) ?? $ref;
        $ref = preg_replace('~/{2,}~u', '/', $ref) ?? $ref;
        $ref = preg_replace('~^M\s*B\s*S\s*P/~u', 'MBSP/', $ref) ?? $ref;
        $ref = preg_replace('~^M\s*P\s*S\s*P/~u', 'MPSP/', $ref) ?? $ref;
        if (preg_match('~^(?:70|71|40|45|50)/[A-Z0-9]+-[A-Z0-9]+/\d|^15/[A-Z0-9-]+/\d~u', $ref)) {
            $ref = 'MBSP/'.$ref;
        }

        return preg_replace('/^MPSP\//', 'MBSP/', $ref) ?? $ref;
    }

    /** Derived anatomy only; preserve the raw reference even when it cannot be parsed. */
    public function parseMbspReference(?string $raw): array
    {
        $data = array_fill_keys(['base_file_reference', 'file_department_code', 'file_series_code',
            'file_serial_number', 'file_volume_code', 'plan_enclosure_no'], null);
        $ref = $this->normaliseReference($raw);
        if (preg_match('~^MBSP/[^/]+/[1-9]00-[0-9]+(?:/|$)~', $ref)) {
            return $data;
        }
        if (preg_match('~^MBSP/(70|71|40|45|50)/([A-Z0-9]+-[A-Z0-9]+)/(\d+)(?=$|[\s.(\/]|(?:B(?:AH(?:AGIAN)?)?|JLD|JIL(?:ID)?)\.?\s*\d)(.*)$~u', $ref, $m)) {
            $data['file_department_code'] = $m[1];
            $data['file_series_code'] = $m[2];
            $data['file_serial_number'] = $m[3];
            $data['base_file_reference'] = 'MBSP/'.$m[1].'/'.$m[2].'/'.$m[3];
            $tail = $m[4];
        } elseif (preg_match('~^MBSP/15/([A-Z0-9]+/\d{4}/\d{4}|[A-Z0-9-]+/\d{3,5})(?=$|[^0-9])(.*)$~u', $ref, $m)) {
            $parts = explode('/', $m[1]);
            $data['file_department_code'] = '15';
            $data['file_series_code'] = implode('/', array_slice($parts, 0, -1));
            $data['file_serial_number'] = end($parts);
            $data['base_file_reference'] = 'MBSP/15/'.$m[1];
            $tail = $m[2];
        } else {
            return $data;
        }
        preg_match_all('/\b(BAH(?:AGIAN)?|JLD|JIL(?:ID)?|B)\.?\s*(\d+)/u', $tail, $volumes, PREG_SET_ORDER);
        $volume = implode(' ', array_map(fn ($v) => match ($v[1]) {
            'B' => 'B.', 'BAH', 'BAHAGIAN' => 'Bah.', default => 'Jld.',
        }.$v[2], $volumes));
        $data['file_volume_code'] = $volume !== '' && strlen($volume) <= 40 ? $volume : null;
        if (preg_match('/\(\s*([0-9]{1,4}[A-Z]?|[IVX]+)\s*\)/u', $tail, $plan)) {
            $data['plan_enclosure_no'] = $plan[1];
        }

        return $data;
    }

    public function classifyVariant(string $title, string $type, bool $appeal = false, ?string $reference = null): string
    {
        $title = mb_strtoupper($title);

        return match (true) {
            (bool) preg_match('/PEMBAHARUAN\s+(?:KELULUSAN|PELAN|PERMIT)|PERLANJUTAN\s+TEMPOH/u', $title) => 'pembaharuan',
            $type === 'PBS', (bool) preg_match('/PERMIT\s+(?:BINAAN\s+)?SEMENTARA|PAPAN\s+DENDENG|PAPAN\s+TANDA/u', $title) => 'permit_sementara',
            $appeal, (bool) preg_match('/\bRAYUAN\b/u', $title) => 'rayuan',
            (bool) preg_match('/\bPINDAAN\b|UBAH\s*SUAI|KIRAAN\s+SEMULA/u', $title) => 'pindaan',
            (bool) preg_match('/\b(?:FASA|PARCEL)\s+[0-9A-Z]/u', $title.' '.mb_strtoupper($reference ?? '')) => 'fasa',
            default => 'utama',
        };
    }

    public static function routeFor(Application $application): ?string
    {
        return match ($application->application_type_id) {
            'PKM' => 'perancang.show', 'PB', 'PBK', 'PBS', 'PMT', 'TEL' => 'bangunan.show',
            'PKT', 'PKP', 'LJUP' => 'kejuruteraan.show', 'PL' => 'landskap.show', default => null,
        };
    }

    public function group(): array
    {
        return DB::transaction(function (): array {
            DB::select('SELECT pg_advisory_xact_lock(427, 1)');
            $reconciled = array_fill_keys(DB::table('core.audit_logs')->where('auditable_type', Application::class)->where('event', 'esurat_file_reference_reconciled')->pluck('auditable_id')->all(), true);
            $stats = ['metadata_updated' => 0, 'duplicates_linked' => 0, 'case_links_added' => 0];
            Application::query()->with(['legacyBuilding', 'pkm'])->orderBy('id')->chunkById(500, function ($apps) use (&$stats, $reconciled): void {
                foreach ($apps as $app) {
                    if (isset($reconciled[$app->id]) || $app->activated_at !== null) {
                        continue; // eSurat-reconciled and OSC-activated (ADR-433) file numbers are authoritative
                    }
                    $raw = collect([$app->external_reference, $app->legacyBuilding?->file_reference,
                        $app->pkm?->legacy_no_fail, $app->pkm?->osc_reference])->first(fn ($ref) => filled($ref));
                    $data = $this->parseMbspReference($raw);
                    $data['submission_variant_kind'] = $app->canonical_application_id ? 'pendua_teknikal'
                        : $this->classifyVariant($app->title, $app->application_type_id, (bool) $app->pkm?->is_appeal, $raw);
                    $app->forceFill($data);
                    if ($app->isDirty()) {
                        $app->save();
                        $stats['metadata_updated']++;
                    }
                }
            });
            $stats['duplicates_linked'] = $this->linkDuplicates();
            $stats['case_links_added'] = $this->linkCases();

            return $stats;
        });
    }

    /** Remove only documented trailing extraction noise, never an unknown suffix. */
    private function duplicateReference(?string $raw): string
    {
        $ref = $this->normaliseReference($raw);
        do {
            $before = $ref;
            $ref = trim(preg_replace('/(?:\.|\(\s*\)|\bBERTARIKH)\s*$/u', '', $ref) ?? $ref);
        } while ($ref !== $before);

        return preg_replace('/\s+/u', '', $ref) ?? $ref;
    }

    private function linkDuplicates(): int
    {
        $imports = DB::table('core.audit_logs')->where('auditable_type', Application::class)
            ->where('event', 'jkosc_minutes_imported')->get()->keyBy('auditable_id');
        $apps = Application::query()->whereIn('responsible_department_id', ['JKEJ', 'JLAND'])
            ->whereIn('application_type_id', ['PKT', 'PKP', 'PL'])->whereNotNull('base_file_reference')
            ->whereIn('id', $imports->keys())->orderBy('submission_date')->orderBy('id')->get();
        $sourceReference = fn ($a) => (json_decode($imports[$a->id]->after_values ?? '{}', true)['department_file_ref'] ?? null) ?: $a->external_reference;
        $groups = $apps->groupBy(fn ($a) => json_encode([$a->application_type_id, $a->submission_year,
            $this->duplicateReference($a->external_reference), $this->duplicateReference($sourceReference($a)),
            preg_replace('/\s+/u', ' ', mb_strtoupper(trim($a->title)))]));
        $count = 0;
        foreach ($groups as $group) {
            $group = $group->sortBy(fn ($a) => [strlen($this->normaliseReference($sourceReference($a))), $a->submission_date?->toDateString(), $a->id]);
            $canonical = $group->first(fn ($a) => $a->canonical_application_id === null);
            if (! $canonical || blank($canonical->title) || $group->count() < 2) {
                continue;
            }
            foreach ($group as $duplicate) {
                if ($duplicate->id === $canonical->id || $duplicate->canonical_application_id !== null
                    || $this->normaliseReference($sourceReference($duplicate)) === $this->normaliseReference($sourceReference($canonical))) {
                    continue;
                }
                $clean = fn ($a) => preg_replace('/\s+/u', '', $this->normaliseReference($sourceReference($a)));
                if ($clean($canonical) === $this->duplicateReference($sourceReference($canonical))
                    && $clean($duplicate) === $this->duplicateReference($sourceReference($duplicate))) {
                    continue;
                }
                $previousVariant = $duplicate->submission_variant_kind;
                $duplicate->forceFill(['canonical_application_id' => $canonical->id, 'submission_variant_kind' => 'pendua_teknikal'])->save();
                AuditLog::query()->create([
                    'auditable_type' => Application::class, 'auditable_id' => $duplicate->id,
                    'event' => 'duplicate_representation_linked', 'actor_id' => null,
                    'before_values' => ['canonical_application_id' => null, 'submission_variant_kind' => $previousVariant],
                    'after_values' => ['canonical_application_id' => $canonical->id, 'rule' => 'phase0-punctuation-v1',
                        'original_reference' => $duplicate->external_reference, 'canonical_reference' => $canonical->external_reference,
                        'import_audit_id' => $imports[$duplicate->id]->id, 'canonical_import_audit_id' => $imports[$canonical->id]->id,
                        'evidence_policy' => 'retain_original_foreign_keys_read_through'],
                ]);
                $count++;
            }
        }

        return $count;
    }

    private function linkCases(): int
    {
        $apps = Application::query()->whereNull('canonical_application_id')->with(['pkm', 'lots'])->get()->keyBy('id');
        $references = [];
        foreach ($apps as $app) {
            $references[$app->id] = array_filter([$app->external_reference, $app->pkm?->osc_reference]);
            preg_match_all('~(?:MBSP|MPSP)\s*/\s*(?:70|71|40|45|50)\s*/\s*[A-Z0-9]+-[A-Z0-9]+\s*/\s*\d+\b~iu',
                $app->title.' '.$app->description, $mentions);
            array_push($references[$app->id], ...$mentions[0]);
        }
        foreach (DB::table('core.osc_minute_decisions')->whereNotNull('application_id')->get(['application_id', 'osc_file_ref', 'department_file_ref']) as $decision) {
            if (isset($apps[$decision->application_id])) {
                $references[$decision->application_id][] = $decision->osc_file_ref;
                $references[$decision->application_id][] = $decision->department_file_ref;
            }
        }
        $groups = [];
        $byDossier = $apps->whereNotNull('base_file_reference')->groupBy('base_file_reference');
        foreach ($apps as $app) {
            foreach ($references[$app->id] as $ref) {
                $parsed = $this->parseMbspReference($ref);
                if ($parsed['file_department_code'] === '15') {
                    $groups[$parsed['base_file_reference']][$app->id] = $app;
                }
                $dossier = $parsed['base_file_reference'];
                if (! $dossier || $dossier === $app->base_file_reference) {
                    continue;
                }
                foreach ($byDossier->get($dossier, collect()) as $other) {
                    if ($other->responsible_department_id === $app->responsible_department_id) {
                        continue;
                    }
                    $tuples = fn ($a) => $a->lots->toBase()->filter(fn ($l) => filled($l->district) && filled($l->mukim) && filled($l->lot_number))
                        ->map(fn ($l) => json_encode([$l->district, $l->mukim, $l->lot_number]));
                    if ($tuples($app)->intersect($tuples($other))->isNotEmpty()) {
                        $key = 'xref/'.collect([$app->base_file_reference, $dossier])->filter()->sort()->implode('|');
                        $groups[$key][$app->id] = $app;
                        $groups[$key][$other->id] = $other;
                    }
                }
            }
        }
        $count = 0;
        ksort($groups);
        foreach ($groups as $stem => $members) {
            if (count($members) < 2) {
                continue;
            }
            $members = collect($members);
            $current = Application::query()->whereIn('id', $members->keys())->lockForUpdate()->get();
            $existing = $current->pluck('development_case_id')->filter()->unique();
            if ($existing->count() > 1 || $current->whereNull('development_case_id')->isEmpty()) {
                continue;
            }
            $caseId = $existing->first();
            if (! $caseId) {
                $reference = 'CASE/'.$stem;
                if (strlen($reference) > 100) {
                    $reference = 'CASE/xref/'.hash('sha256', $stem);
                }
                $caseId = DevelopmentCase::query()->firstOrCreate(['reference' => $reference], [
                    'title' => Str::limit($members->first()->title, 250),
                    'description' => 'Pengelompokan rujukan fail; bukan penggabungan identiti permohonan.',
                    'overall_status' => 'active',
                ])->id;
            }
            foreach ($current->whereNull('development_case_id') as $app) {
                $app->forceFill(['development_case_id' => $caseId])->save();
                AuditLog::query()->create(['auditable_type' => Application::class, 'auditable_id' => $app->id,
                    'event' => 'file_dossier_case_linked', 'actor_id' => null,
                    'before_values' => ['development_case_id' => null],
                    'after_values' => ['development_case_id' => $caseId, 'reference_evidence' => $stem]]);
                $count++;
            }
        }

        return $count;
    }
}

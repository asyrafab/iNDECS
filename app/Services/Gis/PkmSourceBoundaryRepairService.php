<?php

declare(strict_types=1);

namespace App\Services\Gis;

use App\Models\Application;
use App\Models\ApplicationDocument;
use App\Models\AuditLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

final class PkmSourceBoundaryRepairService
{
    public function __construct(private PkmCadastralBoundaryService $parser) {}

    /** Apply one reviewed original-proposal extraction, without replacing source records. */
    public function repair(array $evidence, bool $dryRun = false): array
    {
        return DB::transaction(function () use ($evidence, $dryRun): array {
            DB::select('SELECT pg_advisory_xact_lock(427, 1)');
            $app = Application::query()->lockForUpdate()->findOrFail($evidence['application_id']);
            $document = ApplicationDocument::query()->lockForUpdate()->findOrFail($evidence['document_id']);
            $legacyFingerprint = ($evidence['checksum_namespace'] ?? null) === 'mjkp_metadata_fingerprint'
                && str_starts_with($document->storage_path, 'mjkp://')
                && str_starts_with($document->verification_remarks ?? '', 'Rujukan terus ke lokasi asal MJKP');
            $recordedChecksum = $legacyFingerprint ? ($evidence['recorded_checksum'] ?? null) : $evidence['sha256'];
            if ($app->application_type_id !== 'PKM' || $document->application_id !== $app->id || ! $document->is_current
                || ApplicationDocument::query()->where('storage_path', $document->storage_path)->where('is_current', true)->count() !== 1
                || $document->checksum_sha256 !== $recordedChecksum
                || (isset($evidence['storage_path']) && $document->storage_path !== $evidence['storage_path'])
                || hash_file('sha256', $document->storageDisk()->path($document->resolvedStoragePath())) !== $evidence['sha256']) {
                throw new RuntimeException('Original application/attachment evidence changed.');
            }
            $previous = AuditLog::query()->where('auditable_type', Application::class)->where('auditable_id', $app->id)
                ->where('event', 'pkm_source_boundary_repaired')->get();
            foreach ($previous as $audit) {
                if (($audit->after_values['source_sha256'] ?? null) === $evidence['sha256']) {
                    return ['changed' => false, 'application_id' => $app->id];
                }
            }
            if ($app->title !== $evidence['expected_title'] || $app->row_version !== $evidence['expected_row_version']) {
                throw new RuntimeException('Application changed since source review.');
            }
            $site = DB::table('core.application_sites as a')->join('core.sites as s', 's.id', '=', 'a.site_id')
                ->where('a.application_id', $app->id)->where('a.is_primary', true)
                ->select('s.*', DB::raw('s.boundary IS NOT NULL AS has_boundary'))->lockForUpdate()->first();
            if (! $site || $site->has_boundary
                || DB::table('core.application_sites')->where('application_id', $app->id)->where('is_primary', true)->count() !== 1
                || DB::table('core.application_sites')->where('site_id', $site->id)->count() !== 1) {
                throw new RuntimeException('Repair requires an exclusive primary site with no existing boundary.');
            }
            if (isset($evidence['expected_site']) && (array) $site !== $evidence['expected_site']) {
                throw new RuntimeException('Site changed since source review.');
            }
            $ctx = $this->parser->parseTitleAndContext($evidence['proposal_title'], [], $site->district);
            $numbers = $ctx['primary_lots'];
            if (! $numbers || $ctx['uses_temporary_lot'] || $ctx['fallback_lots'] || count($ctx['mukims']) !== 1
                || ! $ctx['daerah'] || array_filter($numbers, fn ($n) => ! ctype_digit((string) $n))
                || $numbers !== $evidence['lot_numbers'] || $site->district !== $evidence['district'] || $site->mukim !== $evidence['mukim']) {
                throw new RuntimeException('Proposal lots or site context are incomplete/conflicting.');
            }
            $parcels = DB::table('core.complete_cadastral')->whereIn('norm_lot', $numbers)
                ->where('norm_daerah', $ctx['daerah'])->where('norm_mukim', $ctx['mukims'][0])
                ->when($ctx['seksyens'], fn ($q) => $q->whereIn('norm_seksyen', $ctx['seksyens']))
                ->whereNotNull('geom')->orderBy('fid')->lockForUpdate()->get();
            foreach ($numbers as $number) {
                if ($parcels->where('norm_lot', $number)->count() !== 1) {
                    throw new RuntimeException('Every declared lot must have exactly one cadastral match.');
                }
            }
            $cadastralHash = hash('sha256', json_encode($parcels->map(fn ($p) => [
                $p->fid, $p->norm_lot, $p->norm_daerah, $p->norm_mukim, $p->norm_seksyen, $p->geom,
            ])->all(), JSON_THROW_ON_ERROR));
            if (isset($evidence['expected_cadastral_sha256']) && $evidence['expected_cadastral_sha256'] !== $cadastralHash) {
                throw new RuntimeException('Cadastral geometry changed since source review.');
            }
            $lots = DB::table('core.application_lots as a')->join('core.lots as l', 'l.id', '=', 'a.lot_id')
                ->where('a.application_id', $app->id)->select('l.*')->orderBy('l.id')->lockForUpdate()->get();
            if (json_decode(json_encode($lots), true) !== $evidence['expected_lots']) {
                throw new RuntimeException('Application lots changed since source review.');
            }
            $atomic = [];
            $composite = [];
            $lotUpdates = [];
            foreach ($lots as $lot) {
                if ($lot->district !== $site->district || $lot->mukim !== $site->mukim
                    || mb_strtoupper(trim($lot->lot_type ?? '')) !== 'LOT') {
                    throw new RuntimeException('Stored lot context conflicts with the original proposal.');
                }
                if (preg_match('/^(?:LOT\s+)?(\d+)$/i', trim((string) $lot->lot_number), $single)
                    && in_array($single[1], $numbers, true)) {
                    if (isset($atomic[$single[1]])) {
                        throw new RuntimeException('Duplicate original lot registrations require review.');
                    }
                    $atomic[$single[1]] = $lot->id;
                    if ($lot->lot_number !== $single[1]) {
                        if (DB::table('core.application_lots')->where('lot_id', $lot->id)->count() !== 1) {
                            throw new RuntimeException('Shared lot cannot be normalised without altering other subjects.');
                        }
                        $lotUpdates[$lot->id] = $single[1];
                    }
                } else {
                    $parsed = $this->parser->parseTitleAndContext('DI ATAS '.$lot->lot_number);
                    $existing = $parsed['primary_lots'];
                    sort($existing);
                    $wanted = $numbers;
                    sort($wanted);
                    if ($existing !== $wanted || count($numbers) < 2
                        || DB::table('core.application_lots')->where('lot_id', $lot->id)->count() !== 1) {
                        throw new RuntimeException('Existing lot cannot be safely normalised without altering other subjects.');
                    }
                    $composite[] = $lot;
                }
            }
            if (count($composite) > 1 || ($composite && $atomic)) {
                throw new RuntimeException('Overlapping original lot registrations require review.');
            }
            $fids = $parcels->pluck('fid')->all();
            $placeholders = implode(',', array_fill(0, count($fids), '?'));
            $geometry = DB::selectOne("WITH u AS (SELECT ST_Multi(ST_CollectionExtract(ST_MakeValid(ST_Union(geom)),3)) AS g FROM core.complete_cadastral WHERE fid IN ($placeholders)) SELECT ST_AsHEXEWKB(g) AS hex, ST_IsValid(g) AS valid, ST_IsEmpty(g) AS empty, ST_Area(g::geography) AS area_m2 FROM u", $fids);
            if (! $geometry || ! $geometry->valid || $geometry->empty || $geometry->area_m2 <= 0) {
                throw new RuntimeException('Cadastral union is invalid or empty.');
            }
            if ($site->longitude !== null && $site->latitude !== null) {
                $distance = DB::selectOne('SELECT ST_Distance(?::geometry::geography, ST_SetSRID(ST_MakePoint(?, ?),4326)::geography) AS metres', [$geometry->hex, $site->longitude, $site->latitude]);
                if ($distance->metres > PkmCadastralBoundaryService::MAX_ANCHOR_DISTANCE_M) {
                    throw new RuntimeException('Existing site coordinate conflicts with the source parcels (over 250 metres).');
                }
            }
            if ($dryRun) {
                return ['would_change' => true, 'application_id' => $app->id, 'lots' => $numbers,
                    'area_m2' => round((float) $geometry->area_m2, 2), 'cadastral_sha256' => $cadastralHash, 'cadastral_fids' => $fids];
            }
            $now = now();
            foreach ($lotUpdates as $lotId => $number) {
                DB::table('core.lots')->where('id', $lotId)->update(['lot_number' => $number, 'updated_at' => $now]);
            }
            if ($composite) {
                DB::table('core.lots')->where('id', $composite[0]->id)->update(['lot_number' => $numbers[0], 'updated_at' => $now]);
                $atomic[$numbers[0]] = $composite[0]->id;
            }
            foreach ($numbers as $number) {
                if (isset($atomic[$number])) {
                    continue;
                }
                $id = (string) Str::ulid();
                $parcel = $parcels->firstWhere('norm_lot', $number);
                $section = (int) $parcel->norm_seksyen > 0 ? 'Seksyen '.(int) $parcel->norm_seksyen : null;
                DB::table('core.lots')->insert(['id' => $id, 'lot_number' => $number, 'lot_type' => 'Lot',
                    'district' => $site->district, 'mukim' => $site->mukim, 'state' => $site->state,
                    'section' => $section, 'created_at' => $now, 'updated_at' => $now]);
                DB::table('core.application_lots')->insert(['application_id' => $app->id, 'lot_id' => $id, 'created_at' => $now, 'updated_at' => $now]);
            }
            $checks = ['source_document_id' => $document->id, 'source_sha256' => $evidence['sha256'],
                'parsed_primary_lots' => $numbers, 'matched_lot_count' => count($numbers), 'cadastral_fids' => $fids,
                'geometry_area_m2' => round((float) $geometry->area_m2, 2), 'flags' => ['source_repaired_boundary_requires_officer_review']];
            DB::update("UPDATE core.sites SET boundary = ?::geometry, boundary_status = 'needs_review', boundary_confidence = 65, boundary_match_tier = 'source_exact_cadastral', boundary_checks = ?::jsonb, boundary_verified_at = NULL, boundary_verified_by = NULL, updated_at = ? WHERE id = ?", [$geometry->hex, json_encode($checks), $now, $site->id]);
            $originalTitle = $app->title;
            $app->forceFill(['title' => Str::limit($evidence['proposal_title'], 500, '')])->save();
            AuditLog::query()->create(['auditable_type' => Application::class, 'auditable_id' => $app->id,
                'actor_id' => null, 'event' => 'pkm_source_boundary_repaired',
                'before_values' => ['title' => $originalTitle, 'site' => (array) $site, 'lots' => $lots->all()],
                'after_values' => ['title' => $app->title, 'source_document_id' => $document->id,
                    'recorded_checksum' => $document->checksum_sha256,
                    'checksum_namespace' => $legacyFingerprint ? 'mjkp_metadata_fingerprint' : 'sha256',
                    'source_storage_path' => $document->storage_path, 'cadastral_sha256' => $cadastralHash,
                    'source_sha256' => $evidence['sha256'], 'source_proposal' => $evidence['proposal_title'],
                    'site_id' => $site->id, 'boundary_status' => 'needs_review', 'checks' => $checks,
                    'reason' => 'Owner-requested original-brief lot extraction correction; existing IDs and relationships retained.']]);

            return ['changed' => true, 'application_id' => $app->id, 'lots' => $numbers,
                'area_m2' => round((float) $geometry->area_m2, 2), 'boundary_status' => 'needs_review'];
        });
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature\Osc;

use App\Models\Application;
use App\Models\ApplicationDocument;
use App\Models\AuditLog;
use App\Models\DevelopmentCase;
use App\Models\Lot;
use App\Services\Osc\ApplicationSiteRelations;
use App\Services\Osc\EsuratFileReconciliationService;
use App\Services\Osc\FileDossierGroupingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

final class EsuratFileReconciliationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    private function record(?string $raw, string $type = 'PKP'): Application
    {
        return Application::query()->create(['application_type_id' => $type, 'application_reference' => $type.'/'.Str::ulid(),
            'external_reference' => $raw, 'title' => 'Cadangan pembangunan', 'submission_year' => 2026, 'submission_date' => '2026-01-01',
            'responsible_department_id' => match ($type) {
                'PKM' => 'JPBD', 'PB' => 'JBANG', 'PL' => 'JLAND', default => 'JKEJ'
            },
            'current_stage' => 'registration', 'current_status' => 'submitted'])->refresh();
    }

    private function fact(string $raw, string $kind = 'external'): array
    {
        return ['raw' => $raw, 'kind' => $kind, 'source' => 'fixture'];
    }

    private function plan(array $patches = [], array $groups = []): array
    {
        return ['rule' => 'esurat-file-site-v1', 'source_manifest_sha256' => str_repeat('a', 64),
            'evidence_sha256' => str_repeat('b', 64), 'patches' => $patches, 'case_groups' => $groups];
    }

    public function test_repairs_complete_reference_formats_without_inventing_segments(): void
    {
        $parser = app(FileDossierGroupingService::class);
        foreach (['50/10-7/58 Jil.3 (19)', 'M BSP / 50 / 10-7//58 Jil.3 (19)', 'MPSP/50/10-7/58 JILID 3 (19)'] as $raw) {
            $parsed = $parser->parseMbspReference($raw);
            $this->assertSame('MBSP/50/10-7/58', $parsed['base_file_reference']);
            $this->assertSame('Jld.3', $parsed['file_volume_code']);
            $this->assertSame('19', $parsed['plan_enclosure_no']);
        }
        $this->assertNull($parser->parseMbspReference('MBSP/50/10-7/')['base_file_reference']);
        $this->assertNull($parser->parseMbspReference('45/200-1/4/48')['base_file_reference']);
    }

    public function test_uses_unique_original_department_assertion_instead_of_osc_placeholder(): void
    {
        $app = $this->record('15/T37-1203/0946-PKP');
        $app->forceFill(app(FileDossierGroupingService::class)->parseMbspReference($app->external_reference))->save();
        $service = app(EsuratFileReconciliationService::class);
        $result = $service->resolve($app, [$this->fact($app->external_reference), $this->fact('50/10-7/58 (19)', 'import_department')]);
        $this->assertSame('accepted', $result['disposition']);
        $this->assertSame('MBSP/50/10-7/58', $result['patch']['after']['base_file_reference']);
        $this->assertSame('19', $result['patch']['after']['plan_enclosure_no']);
        $before = $app->getAttributes();
        $service->apply($this->plan([$result['patch']]));
        foreach (['id', 'external_reference', 'application_reference', 'current_stage', 'current_status', 'row_version'] as $key) {
            $this->assertSame($before[$key], $app->fresh()->getAttributes()[$key]);
        }
        $this->assertSame(1, AuditLog::query()->where('event', 'esurat_file_reference_reconciled')->count());
        $this->assertSame(['references_updated' => 0, 'applications_grouped' => 0, 'cases_created' => 0], $service->apply($this->plan([$result['patch']])));
        app(FileDossierGroupingService::class)->group();
        $this->assertSame('MBSP/50/10-7/58', $app->fresh()->base_file_reference);
    }

    public function test_conflicting_native_sources_and_existing_valid_dossiers_are_held(): void
    {
        $app = $this->record('MBSP/50/10-7/58');
        $app->forceFill(app(FileDossierGroupingService::class)->parseMbspReference($app->external_reference))->save();
        $service = app(EsuratFileReconciliationService::class);
        $result = $service->resolve($app, [$this->fact('50/10-7/58'), $this->fact('50/10-7/59', 'import_department')]);
        $this->assertSame('conflicting_source_references', $result['disposition']);
        $this->assertNull($result['patch']);
        $this->assertSame('existing_reference_conflict', $service->resolve($app, [$this->fact('50/10-7/59', 'import_department')])['disposition']);
    }

    public function test_registry_corroboration_is_required_for_council_spelling_aliases(): void
    {
        $app = $this->record('MPBSP/40/20-34/37', 'PB');
        $service = app(EsuratFileReconciliationService::class);
        $this->assertNull($service->resolve($app, [$this->fact($app->external_reference)])['patch']);
        $accepted = $service->resolve($app, [$this->fact($app->external_reference)], ['MBSP/40/20-34/37' => [['table' => 'FILE_INFO', 'id' => 10]]]);
        $this->assertSame('MBSP/40/20-34/37', $accepted['patch']['after']['base_file_reference']);
    }

    public function test_shared_or_uncorroborated_attachment_assertions_do_not_fill_references(): void
    {
        $app = $this->record(null);
        $fact = $this->fact('MBSP/50/10-7/58', 'header');
        $fact += ['document_id' => 'unverified', 'sha256' => str_repeat('a', 64), 'source_container_unique' => false, 'site_corroborated' => true];
        $this->assertNull(app(EsuratFileReconciliationService::class)->resolve($app, [$fact])['patch']);
        $general = $this->record('45/100-6/1/2', 'PL');
        $this->assertSame('general_registry_excluded', app(EsuratFileReconciliationService::class)->resolve($general, [$this->fact($general->external_reference)])['disposition']);
    }

    public function test_stale_record_rejects_all_changes_atomically(): void
    {
        $a = $this->record('50/10-7/58');
        $b = $this->record('50/10-7/59');
        $service = app(EsuratFileReconciliationService::class);
        $patches = [$service->resolve($a, [$this->fact($a->external_reference)])['patch'], $service->resolve($b, [$this->fact($b->external_reference)])['patch']];
        $b->update(['title' => 'Changed independently']);
        try {
            $service->apply($this->plan($patches));
            $this->fail('Stale plan should be rejected.');
        } catch (RuntimeException) {
            $this->assertNull($a->fresh()->base_file_reference);
            $this->assertSame(0, AuditLog::query()->where('event', 'esurat_file_reference_reconciled')->count());
        }
    }

    private function group(Application $a, Application $b): array
    {
        $lot = Lot::query()->create(['district' => 'Seberang Perai Utara', 'mukim' => 'Mukim 1', 'lot_number' => '123']);
        $a->lots()->attach($lot->id);
        $b->lots()->attach($lot->id);
        $sites = app(ApplicationSiteRelations::class);
        $service = app(EsuratFileReconciliationService::class);

        return ['reference' => 'CASE/SITE/'.Str::ulid(), 'existing_case_id' => null, 'site_signature' => $sites->signature($a->fresh()),
            'title' => 'Related site', 'members' => [$a->id => ['protected_hash' => $service->protectedHash($a)], $b->id => ['protected_hash' => $service->protectedHash($b)]]];
    }

    public function test_site_grouping_is_additive_audited_and_idempotent(): void
    {
        $a = $this->record('50/10-7/58');
        $b = $this->record('40/20-34/37', 'PB');
        $group = $this->group($a, $b);
        $service = app(EsuratFileReconciliationService::class);
        DB::table('core.stage_histories')->insert(['application_id' => $a->id, 'new_stage' => 'registration', 'new_status' => 'submitted', 'action' => 'fixture', 'created_at' => now(), 'updated_at' => now()]);
        $before = DB::table('core.stage_histories')->get()->toJson();
        $this->assertSame(['references_updated' => 0, 'applications_grouped' => 2, 'cases_created' => 1], $service->apply($this->plan([], [$group])));
        $this->assertSame($a->fresh()->development_case_id, $b->fresh()->development_case_id);
        $this->assertSame($before, DB::table('core.stage_histories')->get()->toJson());
        $this->assertSame(2, AuditLog::query()->where('event', 'esurat_site_case_linked')->count());
        $this->assertSame(['references_updated' => 0, 'applications_grouped' => 0, 'cases_created' => 0], $service->apply($this->plan([], [$group])));
    }

    public function test_existing_case_conflict_or_changed_lots_cannot_be_overwritten(): void
    {
        $a = $this->record('50/10-7/58');
        $b = $this->record('40/20-34/37', 'PB');
        $group = $this->group($a, $b);
        $case = DevelopmentCase::query()->create(['reference' => 'CASE/existing', 'title' => 'Existing', 'overall_status' => 'active']);
        $a->forceFill(['development_case_id' => $case->id])->save();
        try {
            app(EsuratFileReconciliationService::class)->apply($this->plan([], [$group]));
            $this->fail('Existing assignment must be preserved.');
        } catch (RuntimeException) {
            $this->assertSame($case->id, $a->fresh()->development_case_id);
            $this->assertNull($b->fresh()->development_case_id);
        }
        $lot = new Lot(['district' => 'Seberang Perai Utara', 'mukim' => 'Mukim tidak dinyatakan', 'lot_number' => '123']);
        $this->assertNull(app(ApplicationSiteRelations::class)->lotKey($lot));
    }

    public function test_changed_attachment_bytes_cannot_be_used_as_file_authority(): void
    {
        Storage::fake('local');
        $app = $this->record(null);
        $bytes = 'Original source evidence';
        Storage::disk('local')->put('evidence.pdf', $bytes);
        $document = ApplicationDocument::query()->create([
            'application_id' => $app->id, 'document_type_id' => DB::table('core.document_types')->value('id'),
            'revision_number' => 1, 'original_name' => 'evidence.pdf', 'storage_path' => 'evidence.pdf',
            'mime_type' => 'application/pdf', 'size_bytes' => strlen($bytes), 'checksum_sha256' => hash('sha256', $bytes),
            'uploaded_at' => now(), 'verification_status' => 'accepted', 'is_current' => true, 'scan_status' => 'clean',
        ]);
        $fact = $this->fact('MBSP/50/10-7/58', 'header') + ['document_id' => $document->id,
            'sha256' => $document->checksum_sha256, 'source_container_unique' => true, 'site_corroborated' => true];
        $service = app(EsuratFileReconciliationService::class);
        $patch = $service->resolve($app, [$fact])['patch'];
        Storage::disk('local')->put('evidence.pdf', 'Changed content');
        try {
            $service->apply($this->plan([$patch]));
            $this->fail('Changed evidence must not be applied.');
        } catch (RuntimeException) {
            $this->assertNull($app->fresh()->base_file_reference);
            $this->assertSame($app->id, $document->fresh()->application_id);
        }
    }

    public function test_changed_lot_membership_rejects_case_creation(): void
    {
        $a = $this->record('50/10-7/58');
        $b = $this->record('40/20-34/37', 'PB');
        $group = $this->group($a, $b);
        $before = DevelopmentCase::query()->count();
        $b->lots()->detach();
        try {
            app(EsuratFileReconciliationService::class)->apply($this->plan([], [$group]));
            $this->fail('Changed lots must not be grouped.');
        } catch (RuntimeException) {
            $this->assertSame($before, DevelopmentCase::query()->count());
            $this->assertNull($a->fresh()->development_case_id);
        }
    }

    public function test_prepare_groups_same_file_with_complete_site_evidence_and_holds_lot_only_matches(): void
    {
        $a = $this->record('50/10-7/58');
        $b = $this->record('50/10-7/58');
        $c = $this->record('50/10-7/59');
        $this->group($a, $b);
        $c->lots()->attach($a->lots()->first()->id);
        $directory = sys_get_temp_dir().'/esurat-reconciliation-'.Str::ulid();
        mkdir($directory, 0700, true);
        try {
            file_put_contents($directory.'/file_info.jsonl', json_encode(['ID' => 1, 'NO_FAIL' => '50/10-7/58'])."\n");
            file_put_contents($directory.'/kategori_fail.jsonl', '');
            file_put_contents($directory.'/oracle-manifest.json', json_encode(['tables' => [
                'FILE_INFO' => ['sha256' => hash_file('sha256', $directory.'/file_info.jsonl')],
                'KATEGORI_FAIL' => ['sha256' => hash_file('sha256', $directory.'/kategori_fail.jsonl')],
            ]]));
            $hash = hash_file('sha256', $directory.'/oracle-manifest.json');
            $lines = [];
            foreach ([$a, $b, $c] as $app) {
                $lines[] = json_encode(['application_id' => $app->id, 'oracle_manifest_sha256' => $hash,
                    'source_application' => $app->getAttributes(),
                    'source_lots' => $app->lots()->get()->map(fn ($lot) => $lot->only(['id', 'state', 'district', 'mukim', 'section', 'lot_type', 'lot_number']))->sortBy('id')->values()->all(),
                    'evidence' => [$this->fact($app->external_reference)]]);
            }
            file_put_contents($directory.'/evidence.jsonl', implode("\n", $lines)."\n");
            $service = app(EsuratFileReconciliationService::class);
            $scoped = $service->prepare($directory, [$a->id], true);
            $this->assertCount(1, $scoped['patches']);
            $this->assertSame($a->id, $scoped['patches'][0]['application_id']);
            $this->assertSame([], $scoped['case_groups']);
            $plan = $service->prepare($directory);
            $this->assertCount(1, $plan['case_groups']);
            $this->assertEqualsCanonicalizing([$a->id, $b->id], array_keys($plan['case_groups'][0]['members']));
            $service->apply($plan);
            $this->assertNotNull($a->fresh()->development_case_id);
            $this->assertNull($c->fresh()->development_case_id);
            file_put_contents($directory.'/file_info.jsonl', 'tampered');
            $this->expectException(RuntimeException::class);
            $service->prepare($directory);
        } finally {
            foreach (glob($directory.'/*') as $file) {
                unlink($file);
            }
            rmdir($directory);
        }
    }

    public function test_owned_header_requires_subject_proof_and_preserves_competing_current_assertions(): void
    {
        $app = $this->record(null);
        $service = app(EsuratFileReconciliationService::class);
        $fact = $this->fact('50/10-7/58', 'owned_header') + ['document_id' => 'original',
            'sha256' => str_repeat('a', 64), 'source_container_unique' => true];
        $this->assertSame('no_supported_reference', $service->resolve($app, [$fact])['disposition']);
        $fact['subject_corroborated'] = true;
        $this->assertSame('accepted', $service->resolve($app, [$fact])['disposition']);
        $this->assertSame('conflicting_source_references', $service->resolve($app, [$fact, $this->fact('50/10-7/59', 'native_file')])['disposition']);
    }

    public function test_bounded_format_repairs_need_registry_proof_and_never_restore_missing_digits(): void
    {
        $service = app(EsuratFileReconciliationService::class);
        $app = $this->record(null, 'PB');
        foreach (['NPSP/40/30-43/285', 'MBS/40/30-43/285', 'MBSP/40/30 43/285', 'MPSP/4030-43/285', 'MBSP/40/30-43/285J.1'] as $raw) {
            $this->assertSame('no_supported_reference', $service->resolve($app, [$this->fact($raw)])['disposition']);
            $result = $service->resolve($app, [$this->fact($raw)], ['MBSP/40/30-43/285' => [['id' => 1]]]);
            $this->assertSame('MBSP/40/30-43/285', $result['patch']['after']['base_file_reference']);
        }
        $result = $service->resolve($app, [$this->fact('MBSP/40/30-�3/285')], ['MBSP/40/30-43/285' => [['id' => 1]]]);
        $this->assertSame('no_supported_reference', $result['disposition']);
    }

    public function test_legacy_fingerprint_stays_separate_from_pinned_bytes_and_changed_lots_abort(): void
    {
        Storage::fake('mjkp_legacy');
        $app = $this->record(null, 'PKM');
        $bytes = 'Original MJKP brief';
        Storage::disk('mjkp_legacy')->put('doc/brief.pdf', $bytes);
        $document = ApplicationDocument::query()->create([
            'application_id' => $app->id, 'document_type_id' => DB::table('core.document_types')->value('id'),
            'revision_number' => 1, 'original_name' => 'brief.pdf', 'storage_path' => 'mjkp://doc/brief.pdf',
            'mime_type' => 'application/pdf', 'size_bytes' => strlen($bytes), 'checksum_sha256' => str_repeat('b', 64),
            'verification_remarks' => 'Rujukan terus ke lokasi asal MJKP', 'uploaded_at' => now(),
            'verification_status' => 'pending', 'is_current' => true, 'scan_status' => 'clean',
        ]);
        $fact = $this->fact('70/39-24/61', 'owned_header') + ['document_id' => $document->id,
            'sha256' => hash('sha256', $bytes), 'recorded_checksum' => $document->checksum_sha256,
            'storage_path' => $document->storage_path, 'checksum_namespace' => 'mjkp_metadata_fingerprint',
            'source_container_unique' => true, 'subject_corroborated' => true];
        $service = app(EsuratFileReconciliationService::class);
        $patch = $service->resolve($app, [$fact])['patch'];
        $patch['expected_lots'] = [['id' => 123]];
        try {
            $service->apply($this->plan([$patch]));
            $this->fail('Changed subject lots must abort.');
        } catch (RuntimeException) {
            $this->assertNull($app->fresh()->base_file_reference);
        }
        $patch['expected_lots'] = [];
        $service->apply($this->plan([$patch]));
        $this->assertSame('MBSP/70/39-24/61', $app->fresh()->base_file_reference);
        $this->assertSame(str_repeat('b', 64), $document->fresh()->checksum_sha256);
    }
}

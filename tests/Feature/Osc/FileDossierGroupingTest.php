<?php

declare(strict_types=1);

namespace Tests\Feature\Osc;

use App\Models\Application;
use App\Models\AuditLog;
use App\Models\DevelopmentCase;
use App\Models\Lot;
use App\Models\Site;
use App\Models\User;
use App\Services\Osc\ApplicationSiteRelations;
use App\Services\Osc\FileDossierGroupingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class FileDossierGroupingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    private function record(string $ref, string $type = 'PKM', string $title = 'Cadangan pembangunan'): Application
    {
        $app = Application::query()->create([
            'application_type_id' => $type, 'application_reference' => $type.'/'.Str::ulid(),
            'external_reference' => $ref, 'title' => $title, 'submission_date' => '2026-01-01',
            'submission_year' => 2026, 'responsible_department_id' => match ($type) {
                'PKM' => 'JPBD', 'PL' => 'JLAND', 'PKT', 'PKP' => 'JKEJ', default => 'JBANG',
            }, 'current_stage' => 'registration', 'current_status' => 'submitted',
        ]);
        if ($type === 'PKM') {
            DB::table('perancang.app_pkm_applications')->insert(['application_id' => $app->id, 'permission_category' => 'development', 'permission_type' => 'new', 'existing_land_use' => 'Pertanian', 'proposed_land_use' => 'Perumahan', 'created_at' => now(), 'updated_at' => now()]);
        }

        return $app;
    }

    private function imported(Application $app, ?string $departmentReference = null): void
    {
        AuditLog::query()->create(['auditable_type' => Application::class, 'auditable_id' => $app->id,
            'event' => 'jkosc_minutes_imported', 'after_values' => [
                'canonical_source_key' => $app->application_type_id.':'.($departmentReference ?? $app->external_reference),
                'department_file_ref' => $departmentReference ?? $app->external_reference,
            ]]);
    }

    public function test_parses_anatomy_aliases_prefixes_and_osc_stems(): void
    {
        $service = app(FileDossierGroupingService::class);
        $expected = ['base_file_reference' => 'MBSP/70/39-24/61', 'file_department_code' => '70',
            'file_series_code' => '39-24', 'file_serial_number' => '61', 'file_volume_code' => 'Jld.1', 'plan_enclosure_no' => '61A'];
        $this->assertSame($expected, $service->parseMbspReference('MBSP/70/39-24/61 Jld.1 (61A)'));
        $this->assertSame($expected, $service->parseMbspReference('Bil. (7) dlm. MPSP / 70 / 39-24 / 61 JLD. 1 (61A)'));
        $this->assertSame('MBSP/70/39-40/13', $service->parseMbspReference("MPSP/70/39\u{2013}40/13")['base_file_reference']);
        $this->assertSame('B.2', $service->parseMbspReference('MPSP /70/39 - 44/18B.2')['file_volume_code']);
        $this->assertSame('Bah.1 Jld.3', $service->parseMbspReference('MPSP/50/10-75/111 Bah.1 Jil.3 ( )')['file_volume_code']);
        $this->assertSame('MBSP/15/T57-1503/0976', $service->parseMbspReference('MPSP/15/T57-1503/0976-PKM (PIN).')['base_file_reference']);
        $this->assertSame('MBSP/15/OSC/2026/1234', $service->parseMbspReference('MBSP/15/OSC/2026/1234 (I)')['base_file_reference']);
        foreach ([null, '', 'unrecognised', 'MBSP/70/39-24/61A', 'MPSP/45/100-6/1/2', 'MPSP/45/200-1/4/48', 'MBSP/45/900-1/4'] as $raw) {
            $this->assertNull($service->parseMbspReference($raw)['base_file_reference']);
        }
    }

    public function test_classification_precedence_and_appeal_flag(): void
    {
        $s = app(FileDossierGroupingService::class);
        foreach (['Pembaharuan permit sementara' => 'pembaharuan', 'Papan dendeng' => 'permit_sementara',
            'Rayuan pindaan' => 'rayuan', 'Ubahsuai bangunan' => 'pindaan', 'Parcel A' => 'fasa', 'Cadangan asal' => 'utama'] as $title => $kind) {
            $this->assertSame($kind, $s->classifyVariant($title, 'PB'));
        }
        $this->assertSame('rayuan', $s->classifyVariant('Cadangan', 'PKM', true));
        $this->assertSame('permit_sementara', $s->classifyVariant('Cadangan', 'PBS'));
    }

    public function test_groups_dossiers_without_merging_applications_and_is_idempotent(): void
    {
        $a = $this->record('MPSP/70/39-24/61(16A)');
        $b = $this->record('MBSP/70/39-24/61', 'PKM', 'Rayuan');
        $general = $this->record('MPSP/45/100-6/1/2', 'PL');
        $before = $a->getAttributes();
        $this->artisan('osc:group-file-dossiers')->assertSuccessful();
        $a->refresh();
        $this->assertSame('16A', $a->plan_enclosure_no);
        $this->assertSame([$b->id], $a->dossierSiblings()->modelKeys());
        $this->assertNull($a->development_case_id);
        $this->assertNull($general->fresh()->base_file_reference);
        foreach (['id', 'external_reference', 'application_reference', 'current_stage', 'current_status'] as $key) {
            $this->assertSame($before[$key], $a->getAttributes()[$key]);
        }
        $audits = AuditLog::query()->count();
        $this->assertSame(['metadata_updated' => 0, 'duplicates_linked' => 0, 'case_links_added' => 0], app(FileDossierGroupingService::class)->group());
        $this->assertSame($audits, AuditLog::query()->count());
    }

    public function test_only_phase_zero_punctuation_duplicates_are_disposed_and_history_is_retained(): void
    {
        $canonical = $this->record('MPSP/50/10-7/58 (19)', 'PKP');
        $duplicate = $this->record('MPSP/50/10-7/58 (19).', 'PKP');
        $differentPlan = $this->record('MPSP/50/10-7/58 (20).', 'PKP');
        $unknownTail = $this->record('MPSP/50/10-7/58 (19) UNKNOWN', 'PKP');
        $native = $this->record('MPSP/50/10-7/58 (19).', 'PKP');
        $sameRef = $this->record('MPSP/50/10-7/58 (19)', 'PKP');
        $differentTitle = $this->record('MPSP/50/10-7/58 (19).', 'PKP', 'Cadangan lain');
        foreach ([$canonical, $duplicate, $differentPlan, $unknownTail, $sameRef, $differentTitle] as $app) {
            $this->imported($app);
        }
        DB::table('core.stage_histories')->insert(['application_id' => $duplicate->id, 'new_stage' => 'registration',
            'new_status' => 'submitted', 'action' => 'jkosc_minutes_imported', 'created_at' => now(), 'updated_at' => now()]);
        $history = DB::table('core.stage_histories')->get()->toJson();
        $originalAudit = AuditLog::query()->get()->toJson();
        $originalAuditIds = AuditLog::query()->pluck('id')->all();
        app(FileDossierGroupingService::class)->group();
        $this->assertSame($canonical->id, $duplicate->fresh()->canonical_application_id);
        $this->assertSame('pendua_teknikal', $duplicate->fresh()->submission_variant_kind);
        foreach ([$differentPlan, $unknownTail, $native, $sameRef, $differentTitle] as $app) {
            $this->assertNull($app->fresh()->canonical_application_id);
        }
        $this->assertSame($history, DB::table('core.stage_histories')->get()->toJson());
        $this->assertSame($originalAudit, AuditLog::query()->whereIn('id', $originalAuditIds)->get()->toJson());
        $this->assertSame(1, AuditLog::query()->where('event', 'duplicate_representation_linked')->count());
        $this->assertSame([$duplicate->id], $canonical->duplicateRepresentations()->get()->modelKeys());
        $this->assertSame($canonical->id, $duplicate->fresh()->canonicalApplication->id);
        $this->assertSame(0, app(FileDossierGroupingService::class)->group()['duplicates_linked']);
    }

    public function test_same_osc_reference_can_use_original_department_import_evidence(): void
    {
        $a = $this->record('MPSP/15/T57-1503/0976-PKM (PIN).', 'PL');
        $b = $this->record('MPSP/15/T57-1503/0976-PKM (PIN).', 'PL');
        $this->imported($a, 'MPSP/70/39-57/9 Bertarikh');
        $this->imported($b, 'MPSP/70/39-57/9');
        app(FileDossierGroupingService::class)->group();
        $this->assertSame($b->id, $a->fresh()->canonical_application_id);
    }

    public function test_shared_osc_stem_links_cases_and_preserves_existing_assignments(): void
    {
        $a = $this->record('MBSP/15/T57-1503/0976-PKM', 'PKM');
        $b = $this->record('MPSP/15/T57-1503/0976-PB', 'PB');
        $s = app(FileDossierGroupingService::class);
        $this->assertSame(2, $s->group()['case_links_added']);
        $this->assertNotNull($a->fresh()->development_case_id);
        $this->assertSame($a->fresh()->development_case_id, $b->fresh()->development_case_id);
        $this->assertSame(0, $s->group()['case_links_added']);
    }

    public static function departments(): array
    {
        return [['PKM', 'perancang', 'planning_officer'], ['PB', 'bangunan', 'building_officer'],
            ['PKP', 'kejuruteraan', 'system_admin'], ['PL', 'landskap', 'landscape_officer']];
    }

    #[DataProvider('departments')]
    public function test_department_show_renders_dossier_and_access_checked_links(string $type, string $route, string $role): void
    {
        $app = $this->record('MBSP/70/39-24/61(16A)', $type);
        $sib = $this->record('MPSP/70/39-24/61 Jld.2', $type);
        foreach ([$app, $sib] as $record) {
            $site = Site::query()->create(['development_address' => 'Jalan Ujian', 'district' => 'Seberang Perai Utara', 'mukim' => 'Mukim 1']);
            $record->sites()->attach($site->id);
        }
        app(FileDossierGroupingService::class)->group();
        $actor = User::factory()->create(['role' => $role, 'department_id' => $app->responsible_department_id, 'district' => 'Seberang Perai Utara']);
        $this->actingAs($actor)->get(route($route.'.show', $app))->assertOk()
            ->assertSee('Rekod Fail Induk')->assertSeeInOrder(['MBSP/70/39-24/61', 'iNDECS: '.$app->application_reference])->assertSee('(16A)')
            ->assertSee('href="'.route($route.'.show', $sib).'"', false);
        $this->get(route($route.'.index'))->assertOk()->assertSee('Rujukan Fail Induk / iNDECS')->assertSee('iNDECS: '.$app->application_reference);
        if ($role !== 'system_admin') {
            $sib->sites()->update(['district' => 'Seberang Perai Selatan']);
            $this->get(route($route.'.show', $app))->assertOk()->assertSee($sib->application_reference)
                ->assertDontSee('href="'.route($route.'.show', $sib).'"', false)->assertSee('Butiran terhad');
            $this->get(route($route.'.show', $sib))->assertForbidden();
        }
    }

    public function test_duplicate_routes_resolve_original_context_and_default_lists_exclude_them(): void
    {
        $canonical = $this->record('MPSP/50/10-7/58 (19)', 'PKP');
        $duplicate = $this->record('MPSP/50/10-7/58 (19).', 'PKP');
        $this->imported($canonical);
        $this->imported($duplicate);
        app(FileDossierGroupingService::class)->group();
        $actor = User::factory()->create(['role' => 'system_admin']);
        $this->actingAs($actor)->get(route('kejuruteraan.show', $duplicate))->assertOk()
            ->assertViewHas('application', fn ($a) => $a->id === $duplicate->id)
            ->assertSee('Rekod ini ialah pendua teknikal')->assertSee('href="'.route('kejuruteraan.show', $canonical).'"', false);
        $this->get(route('kejuruteraan.show', $canonical))->assertOk()->assertSee('href="'.route('kejuruteraan.show', $duplicate).'"', false);
        $this->get(route('kejuruteraan.index'))->assertOk()->assertDontSee($duplicate->application_reference);
        $this->get(route('kejuruteraan.dashboard'))->assertOk()->assertDontSee($duplicate->application_reference);
    }

    public function test_fallback_references_and_appeal_classification_preserve_original_fields(): void
    {
        $app = $this->record('', 'PKM');
        DB::table('perancang.app_pkm_applications')->where('application_id', $app->id)->update([
            'legacy_no_fail' => 'MPSP/70/39-24/61 B.2(19)', 'is_appeal' => true,
        ]);
        app(FileDossierGroupingService::class)->group();
        $app->refresh();
        $this->assertSame('', $app->external_reference);
        $this->assertSame('MBSP/70/39-24/61', $app->base_file_reference);
        $this->assertSame('B.2', $app->file_volume_code);
        $this->assertSame('rayuan', $app->submission_variant_kind);
    }

    public function test_cross_department_case_requires_exact_lot_and_explicit_reference(): void
    {
        $a = $this->record('MBSP/70/39-73/47');
        $b = $this->record('MBSP/50/9-42/33', 'PKT', 'Cadangan rujuk MPSP/70/39-73/47');
        $unmentioned = $this->record('MBSP/40/20-24/42', 'PB');
        $noLot = $this->record('MBSP/50/9-42/35', 'PKT', 'Cadangan rujuk MPSP/70/39-73/47');
        $wrongDistrict = $this->record('MBSP/50/9-42/34', 'PKT', 'Cadangan rujuk MPSP/70/39-73/47');
        $lot = Lot::query()->create(['district' => 'Seberang Perai Utara', 'mukim' => 'Mukim 1', 'lot_number' => '123']);
        foreach ([$a, $b, $unmentioned] as $app) {
            $app->lots()->attach($lot->id);
        }
        $otherLot = Lot::query()->create(['district' => 'Seberang Perai Selatan', 'mukim' => 'Mukim 1', 'lot_number' => '123']);
        $wrongDistrict->lots()->attach($otherLot->id);
        app(FileDossierGroupingService::class)->group();
        $this->assertNotNull($a->fresh()->development_case_id);
        $this->assertSame($a->fresh()->development_case_id, $b->fresh()->development_case_id);
        $this->assertNull($unmentioned->fresh()->development_case_id);
        $this->assertNull($noLot->fresh()->development_case_id);
        $this->assertNull($wrongDistrict->fresh()->development_case_id);
    }

    public function test_conflicting_existing_cases_and_existing_duplicate_parents_are_untouched(): void
    {
        $a = $this->record('MBSP/15/T57-1503/0976-PKM');
        $b = $this->record('MBSP/15/T57-1503/0976-PB', 'PB');
        $c = $this->record('MBSP/15/T57-1503/0976-PL', 'PL');
        foreach ([$a, $b] as $app) {
            $case = DevelopmentCase::query()->create(['reference' => 'CASE/'.Str::ulid(), 'title' => 'Existing', 'overall_status' => 'active']);
            $app->forceFill(['development_case_id' => $case->id])->save();
        }
        $before = [$a->development_case_id, $b->development_case_id];
        app(FileDossierGroupingService::class)->group();
        $this->assertSame($before, [$a->fresh()->development_case_id, $b->fresh()->development_case_id]);
        $this->assertNull($c->fresh()->development_case_id);
    }

    public function test_complete_lot_sets_are_related_without_changing_sites_or_attachments(): void
    {
        $app = $this->record('MBSP/70/39-24/61');
        $same = $this->record('MBSP/40/20-24/42', 'PB');
        $partial = $this->record('MBSP/50/9-42/33', 'PKT');
        $lot = Lot::query()->create(['district' => 'Seberang Perai Utara', 'mukim' => 'Mukim 1', 'lot_number' => '123', 'lot_type' => 'LOT']);
        $extra = Lot::query()->create(['district' => 'Seberang Perai Utara', 'mukim' => 'Mukim 1', 'lot_number' => '124', 'lot_type' => 'LOT']);
        foreach ([$app, $same, $partial] as $record) {
            $record->lots()->attach($lot->id);
        }
        $partial->lots()->attach($extra->id);
        $service = app(ApplicationSiteRelations::class);
        $before = DB::table('core.application_lots')->orderBy('application_id')->get()->toJson();
        $this->assertSame([$same->id], $service->siblings($app)->modelKeys());
        $this->assertSame($before, DB::table('core.application_lots')->orderBy('application_id')->get()->toJson());
        $this->assertNull($app->fresh()->development_case_id);
        $actor = User::factory()->create(['role' => 'planning_officer', 'department_id' => 'JPBD', 'district' => 'Seberang Perai Utara']);
        $this->actingAs($actor)->get(route('perancang.show', $app))->assertOk()->assertSee('Permohonan Pada Lot Berkaitan')
            ->assertSee($same->application_reference)->assertDontSee('href="'.route('bangunan.show', $same).'"', false);
    }

    public function test_unknown_lots_do_not_create_site_relationships_or_a_fake_file_number(): void
    {
        $app = $this->record('');
        $other = $this->record('', 'PB');
        $lot = Lot::query()->create(['district' => 'Seberang Perai Utara', 'mukim' => 'Mukim 1', 'lot_number' => '0']);
        $app->lots()->attach($lot->id);
        $other->lots()->attach($lot->id);
        $this->assertTrue(app(ApplicationSiteRelations::class)->siblings($app)->isEmpty());
        $this->assertSame('Fail induk belum direkodkan', $app->fileReferenceLabel());
    }
}

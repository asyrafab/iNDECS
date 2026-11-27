<?php

declare(strict_types=1);

namespace Tests\Feature\Perancang;

use App\Models\Application;
use App\Models\ApplicationDocument;
use App\Models\AuditLog;
use App\Models\Lot;
use App\Models\Site;
use App\Services\Gis\PkmSourceBoundaryRepairService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

final class PkmSourceBoundaryRepairTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        Storage::fake('local');
    }

    private function fixture(): array
    {
        $app = Application::query()->create(['application_type_id' => 'PKM', 'application_reference' => 'PKM/2026/repair',
            'title' => 'PERMOHONAN KEBENARAN MERANCANG | PKM 2 BRIF J/K MENDENGAR BANTAHAN',
            'submission_year' => 2026, 'submission_date' => '2026-11-27', 'responsible_department_id' => 'JPBD',
            'current_stage' => 'planning_assessment', 'current_status' => 'in_review'])->refresh();
        $site = Site::query()->create(['state' => 'Pulau Pinang', 'district' => 'Seberang Perai Tengah', 'mukim' => 'Mukim 17',
            'development_address' => 'Original source address', 'boundary_status' => 'missing']);
        $app->sites()->attach($site->id, ['is_primary' => true]);
        $lot = Lot::query()->create(['lot_number' => 'Lot 10 - 11', 'lot_type' => 'Lot', 'state' => 'Pulau Pinang', 'district' => $site->district, 'mukim' => $site->mukim]);
        $app->lots()->attach($lot->id);
        Storage::disk('local')->put('source.docx', 'Pinned original source');
        $doc = ApplicationDocument::query()->create(['application_id' => $app->id,
            'document_type_id' => DB::table('core.document_types')->value('id'), 'revision_number' => 1,
            'original_name' => 'source.docx', 'storage_path' => 'source.docx', 'mime_type' => 'application/octet-stream',
            'size_bytes' => 22, 'checksum_sha256' => hash('sha256', 'Pinned original source'),
            'uploaded_at' => now(), 'is_current' => true, 'verification_status' => 'accepted', 'scan_status' => 'clean']);
        foreach ([10, 11] as $number) {
            $x = 100.4 + ($number - 10) * 0.001;
            DB::table('core.complete_cadastral')->insert(['norm_lot' => (string) $number, 'norm_daerah' => '01', 'norm_mukim' => '17', 'norm_seksyen' => '000',
                'geom' => DB::raw("ST_Multi(ST_GeomFromText('POLYGON(($x 5.3,".($x + 0.001).' 5.3,'.($x + 0.001)." 5.301,$x 5.301,$x 5.3))',4326))")]);
        }
        $lots = DB::table('core.application_lots as a')->join('core.lots as l', 'l.id', '=', 'a.lot_id')->where('a.application_id', $app->id)->select('l.*')->orderBy('l.id')->get();
        $evidence = ['application_id' => $app->id, 'document_id' => $doc->id, 'sha256' => $doc->checksum_sha256,
            'expected_title' => $app->title, 'expected_row_version' => $app->row_version,
            'expected_lots' => json_decode($lots->toJson(), true),
            'proposal_title' => 'CADANGAN KILANG DI ATAS LOT 10 - 11, MUKIM 17, SEBERANG PERAI TENGAH',
            'lot_numbers' => ['10', '11'], 'district' => $site->district, 'mukim' => $site->mukim];

        return [$app, $site, $lot, $doc, $evidence];
    }

    public function test_repair_preserves_original_lot_id_history_and_separate_application_identity(): void
    {
        [$app, $site, $lot, $doc, $evidence] = $this->fixture();
        $before = $app->getAttributes();
        $history = DB::table('core.stage_histories')->get()->toJson();
        $service = app(PkmSourceBoundaryRepairService::class);
        $this->assertTrue($service->repair($evidence)['changed']);
        $this->assertSame('10', $lot->fresh()->lot_number);
        $this->assertTrue($app->lots()->where('core.lots.id', $lot->id)->exists());
        $this->assertEqualsCanonicalizing(['10', '11'], $app->lots()->pluck('lot_number')->all());
        $this->assertSame('needs_review', $site->fresh()->boundary_status);
        $this->assertTrue((bool) DB::selectOne('SELECT ST_IsValid(boundary) AS valid FROM core.sites WHERE id = ?', [$site->id])->valid);
        foreach (['id', 'application_reference', 'current_stage', 'current_status', 'row_version'] as $field) {
            $this->assertSame($before[$field], $app->fresh()->getAttributes()[$field]);
        }
        $this->assertSame($history, DB::table('core.stage_histories')->get()->toJson());
        $this->assertSame($app->id, $doc->fresh()->application_id);
        $this->assertFalse($service->repair($evidence)['changed']);
        $this->assertSame(1, AuditLog::query()->where('event', 'pkm_source_boundary_repaired')->count());
    }

    public function test_ambiguous_parcel_match_aborts_without_changing_lots_or_boundary(): void
    {
        [$app, $site, $lot, , $evidence] = $this->fixture();
        DB::statement("INSERT INTO core.complete_cadastral (norm_lot,norm_daerah,norm_mukim,norm_seksyen,geom) SELECT norm_lot,norm_daerah,norm_mukim,norm_seksyen,geom FROM core.complete_cadastral WHERE norm_lot='10'");
        try {
            app(PkmSourceBoundaryRepairService::class)->repair($evidence);
            $this->fail('Ambiguous cadastral identity must be held.');
        } catch (RuntimeException) {
            $this->assertSame('Lot 10 - 11', $lot->fresh()->lot_number);
            $this->assertSame($evidence['expected_title'], $app->fresh()->title);
            $this->assertSame('missing', $site->fresh()->boundary_status);
        }
    }

    public function test_changed_original_attachment_cannot_authorise_geometry(): void
    {
        [, $site, $lot, , $evidence] = $this->fixture();
        Storage::disk('local')->put('source.docx', 'Changed source');
        try {
            app(PkmSourceBoundaryRepairService::class)->repair($evidence);
            $this->fail('Changed attachment bytes must abort.');
        } catch (RuntimeException) {
            $this->assertSame('Lot 10 - 11', $lot->fresh()->lot_number);
            $this->assertSame('missing', $site->fresh()->boundary_status);
        }
    }

    private function refreshExpectedLots(Application $app, array $evidence): array
    {
        $evidence['expected_lots'] = json_decode(DB::table('core.application_lots as a')->join('core.lots as l', 'l.id', '=', 'a.lot_id')
            ->where('a.application_id', $app->id)->select('l.*')->orderBy('l.id')->get()->toJson(), true);

        return $evidence;
    }

    public function test_dry_run_and_labelled_subset_repair_preserve_original_rows(): void
    {
        [$app, $site, $lot, , $evidence] = $this->fixture();
        $lot->update(['lot_number' => 'Lot 10']);
        $evidence = $this->refreshExpectedLots($app, $evidence);
        $service = app(PkmSourceBoundaryRepairService::class);
        $preview = $service->repair($evidence, true);
        $this->assertTrue($preview['would_change']);
        $this->assertSame('Lot 10', $lot->fresh()->lot_number);
        $this->assertSame('missing', $site->fresh()->boundary_status);
        $this->assertSame(0, AuditLog::query()->where('event', 'pkm_source_boundary_repaired')->count());
        $evidence['expected_cadastral_sha256'] = $preview['cadastral_sha256'];
        $service->repair($evidence);
        $this->assertSame('10', $lot->fresh()->lot_number);
        $this->assertEqualsCanonicalizing(['10', '11'], $app->lots()->pluck('lot_number')->all());
    }

    public function test_labelled_single_final_lot_is_normalised_without_adding_or_deleting_rows(): void
    {
        [$app, , $lot, , $evidence] = $this->fixture();
        $lot->update(['lot_number' => 'Lot 10']);
        $evidence = $this->refreshExpectedLots($app, $evidence);
        $evidence['proposal_title'] = 'CADANGAN KILANG DI ATAS LOT 10, MUKIM 17, SEBERANG PERAI TENGAH';
        $evidence['lot_numbers'] = ['10'];
        app(PkmSourceBoundaryRepairService::class)->repair($evidence);
        $this->assertSame('10', $lot->fresh()->lot_number);
        $this->assertSame([$lot->id], $app->lots()->pluck('core.lots.id')->all());
    }

    public function test_conflicting_original_lots_and_distant_coordinates_are_held(): void
    {
        [$app, $site, $lot, , $evidence] = $this->fixture();
        $lot->update(['lot_number' => '999']);
        $evidence = $this->refreshExpectedLots($app, $evidence);
        try {
            app(PkmSourceBoundaryRepairService::class)->repair($evidence, true);
            $this->fail('Different original lot subjects must not be replaced.');
        } catch (RuntimeException) {
            $this->assertSame('999', $lot->fresh()->lot_number);
        }
        $lot->update(['lot_number' => 'Lot 10 - 11']);
        $evidence = $this->refreshExpectedLots($app, $evidence);
        $site->update(['longitude' => 100.6, 'latitude' => 5.5]);
        try {
            app(PkmSourceBoundaryRepairService::class)->repair($evidence);
            $this->fail('A distant existing site coordinate requires review.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('coordinate conflicts', $error->getMessage());
            $this->assertSame('missing', $site->fresh()->boundary_status);
            $this->assertSame('Lot 10 - 11', $lot->fresh()->lot_number);
        }
    }

    public function test_legacy_metadata_fingerprint_is_separate_from_current_byte_hash(): void
    {
        [, , , $doc, $evidence] = $this->fixture();
        Storage::fake('mjkp_legacy');
        Storage::disk('mjkp_legacy')->put('doc/source.docx', 'Pinned original source');
        $doc->update(['storage_path' => 'mjkp://doc/source.docx', 'checksum_sha256' => str_repeat('f', 64),
            'verification_remarks' => 'Rujukan terus ke lokasi asal MJKP']);
        $evidence['storage_path'] = $doc->storage_path;
        $evidence['recorded_checksum'] = $doc->checksum_sha256;
        $evidence['checksum_namespace'] = 'mjkp_metadata_fingerprint';
        $this->assertTrue(app(PkmSourceBoundaryRepairService::class)->repair($evidence)['changed']);
        $this->assertSame(str_repeat('f', 64), $doc->fresh()->checksum_sha256);
    }

    public function test_cadastral_change_after_preflight_aborts_the_repair(): void
    {
        [, $site, $lot, , $evidence] = $this->fixture();
        $service = app(PkmSourceBoundaryRepairService::class);
        $preview = $service->repair($evidence, true);
        $evidence['expected_cadastral_sha256'] = $preview['cadastral_sha256'];
        DB::statement("UPDATE core.complete_cadastral SET geom=ST_Translate(geom,0.001,0) WHERE norm_lot='10'");
        try {
            $service->repair($evidence);
            $this->fail('Stale cadastral geometry must not be applied.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('Cadastral geometry changed', $error->getMessage());
            $this->assertSame('missing', $site->fresh()->boundary_status);
            $this->assertSame('Lot 10 - 11', $lot->fresh()->lot_number);
        }
    }
}

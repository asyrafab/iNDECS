<?php

declare(strict_types=1);

namespace Tests\Feature\Gis;

use App\Enums\Osc\TablingPurpose;
use App\Models\Gis\GisLayer;
use App\Models\User;
use App\Services\Gis\DrtspZoningImportService;
use App\Services\Gis\MapConfig;
use App\Services\Osc\AgendaService;
use App\Services\Osc\MeetingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use InvalidArgumentException;
use Tests\Support\TestDocumentCatalogues;
use Tests\TestCase;

final class DrtspZoningLayerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    /** @return array<string, mixed> */
    private function sampleCollection(): array
    {
        return [
            'type' => 'FeatureCollection',
            'features' => [[
                'type' => 'Feature',
                'properties' => [
                    'legend' => 'Perumahan Terancang',
                    'kod_gtn' => 'TRM000',
                    'gtn1' => 'Perumahan',
                    'gtn2' => ' ',
                    'gtn3' => ' ',
                    'status' => 'Sedia Ada',
                    'nama' => 'Taman Contoh',
                    'no_lot' => '1088',
                    'UPI' => ' ',
                    'luas_h' => 1.2345678,
                    'nama_rt' => 'Draf Rancangan Tempatan Seberang Perai 2030',
                    'nama_bp' => 'BP103 - Jalan Baru',
                    'bp_id' => 'BP0103',
                    'nama_bpk' => 'BPK 3.1',
                    'bpk_id' => 0,
                    'kod_densit' => 'R2',
                    'densiti' => 11,
                    'mak_densit' => 30,
                    'nisb_plot' => 0,
                    'mak_nisb_p' => 0,
                    'kwln_khas' => 'KSAS Tahap 2',
                    'daerah_id' => '0701',
                    'mukim_id' => '070106',
                    'seksyen_id' => '070106000',
                    'parlim_id' => '044',
                    'dun_id' => '04410',
                    'created_us' => 'SDE_ADMIN',
                    'last_edite' => 'SDE_EDITOR',
                ],
                'geometry' => [
                    'type' => 'Polygon',
                    'coordinates' => [[[100.41, 5.38, 12.5], [100.42, 5.38, 12.5], [100.42, 5.39, 12.5], [100.41, 5.39, 12.5], [100.41, 5.38, 12.5]]],
                ],
            ]],
        ];
    }

    public function test_drtsp_zoning_snapshot_stores_valid_2d_multipolygons_and_strips_editor_and_blank_fields(): void
    {
        $service = app(DrtspZoningImportService::class);
        $first = $service->importFeatureCollection($this->sampleCollection());

        $this->assertSame(1, $first['features']);
        $row = DB::table('core.gis_features')
            ->where('snapshot_id', $first['snapshot_id'])
            ->selectRaw('ST_SRID(geom) AS srid, ST_SRID(geom_web) AS web_srid, ST_CoordDim(geom) AS dim, GeometryType(geom) AS kind, ST_IsValid(geom) AS valid, attributes')
            ->first();

        $this->assertSame(4326, $row->srid);
        $this->assertSame(3857, $row->web_srid);
        $this->assertSame(2, $row->dim);
        $this->assertSame('MULTIPOLYGON', $row->kind);
        $this->assertTrue($row->valid);

        $attrs = json_decode((string) $row->attributes, true);
        $this->assertSame('Perumahan Terancang', $attrs['legend']);
        $this->assertSame('TRM000', $attrs['kod_gtn']);
        $this->assertSame('1088', $attrs['no_lot']);
        $this->assertSame('R2', $attrs['kod_densit']);
        $this->assertSame(11, $attrs['densiti']);
        $this->assertSame(30, $attrs['mak_densit']);
        $this->assertSame(1.234568, $attrs['luas_h']);
        $this->assertArrayNotHasKey('gtn2', $attrs);
        $this->assertArrayNotHasKey('upi', $attrs);
        $this->assertArrayNotHasKey('bpk_id', $attrs);
        $this->assertArrayNotHasKey('nisb_plot', $attrs);
        $this->assertArrayNotHasKey('created_us', $attrs);
        $this->assertArrayNotHasKey('last_edite', $attrs);

        $second = $service->importFeatureCollection($this->sampleCollection());
        $this->assertNotSame($first['snapshot_id'], $second['snapshot_id']);
        $this->assertDatabaseHas('core.gis_layer_snapshots', ['id' => $first['snapshot_id'], 'status' => 'superseded']);
        $this->assertDatabaseHas('core.gis_layers', ['id' => 'drtsp2030', 'active_snapshot_id' => $second['snapshot_id']]);
        $this->assertDatabaseCount('core.audit_logs', 2);
    }

    public function test_out_of_region_zoning_feature_preserves_existing_snapshot(): void
    {
        $service = app(DrtspZoningImportService::class);
        $first = $service->importFeatureCollection($this->sampleCollection());

        $bad = $this->sampleCollection();
        $bad['features'][0]['geometry']['coordinates'] = [[[101.8, 3.1], [101.9, 3.1], [101.9, 3.2], [101.8, 3.2], [101.8, 3.1]]];

        try {
            $service->importFeatureCollection($bad);
            $this->fail('Out-of-region DRTSP 2030 polygon must be rejected.');
        } catch (InvalidArgumentException) {
            $this->assertSame($first['snapshot_id'], GisLayer::findOrFail('drtsp2030')->active_snapshot_id);
        }
    }

    public function test_drtsp_layer_is_exposed_across_all_maps_and_serves_whitelisted_mvt_tiles(): void
    {
        Notification::fake();
        app(DrtspZoningImportService::class)->importFeatureCollection($this->sampleCollection());

        $this->assertContains('drtsp2030', array_column(MapConfig::layers('Lot kadaster'), 'id'));
        $this->assertContains('drtsp2030', array_column(MapConfig::forBoundaryField()['layers'], 'id'));

        $planner = User::factory()->create(['department_id' => 'JPBD', 'role' => 'planning_officer']);
        $buildingOfficer = User::factory()->create(['department_id' => 'JBANG', 'role' => 'building_officer']);
        TestDocumentCatalogues::seed($buildingOfficer);

        $this->actingAs($buildingOfficer)->get(route('bangunan.create'))
            ->assertOk()
            ->assertSee('data-layer-drtsp-toggle', false)
            ->assertSee('data-boundary-popup', false)
            ->assertSee('Zon DRTSP 2030');

        $secretary = User::factory()->create(['role' => 'osc_secretary', 'department_id' => 'JPBD']);
        $chair = User::factory()->create(['role' => 'senior_building_officer', 'department_id' => 'JBANG']);
        $meeting = app(MeetingService::class)->create([
            'number' => 'Bil. 25/2026', 'scheduled_at' => now()->addWeek(), 'venue' => 'Bilik OSC',
            'proposal_cutoff_at' => now()->addDays(2), 'paper_cutoff_at' => now()->addDays(4),
            'chair_id' => $chair->id, 'secretary_id' => $secretary->id,
        ], $secretary);
        $item = app(AgendaService::class)->proposeStandalone($meeting, [
            'standalone_type' => 'Penamaan Jalan & Taman', 'title' => 'Ujian Peta', 'reference' => null,
            'purpose' => TablingPurpose::Permohonan, 'presenter_id' => $planner->id, 'department_id' => 'JPBD',
        ], $secretary);

        $this->actingAs($secretary)->get(route('osc.meetings.map', $meeting))
            ->assertOk()
            ->assertSee('/gis/tiles/drtsp2030/', false);

        $this->actingAs($planner)->get(route('osc.layout.edit', $item))
            ->assertOk()
            ->assertSee('/gis/tiles/drtsp2030/', false)
            ->assertSee('data-layout-popup', false)
            ->assertSee('data-map-layers', false);

        $z = 16;
        $x = (int) floor((100.415 + 180) / 360 * 2 ** $z);
        $y = (int) floor((1 - asinh(tan(deg2rad(5.385))) / M_PI) / 2 * 2 ** $z);

        $body = $this->actingAs($planner)->get("/gis/tiles/drtsp2030/{$z}/{$x}/{$y}.pbf")
            ->assertOk()
            ->baseResponse->getContent();

        foreach (['drtsp2030', 'Perumahan Terancang', 'TRM000', 'BP103 - Jalan Baru', 'R2', 'KSAS Tahap 2', '1088'] as $expected) {
            $this->assertStringContainsString($expected, $body);
        }
        $this->assertStringNotContainsString('SDE_ADMIN', $body);
        $this->assertStringNotContainsString('SDE_EDITOR', $body);

        $this->actingAs($planner)->get('/gis/tiles/drtsp2030/11/1/1.pbf')->assertNotFound();
    }

    public function test_map_javascript_uses_tokens_without_hex_literals(): void
    {
        foreach (['public/js/gis-map.js', 'public/js/osc-map.js', 'public/js/gis-draw.js'] as $file) {
            $contents = (string) file_get_contents(base_path($file));
            $this->assertDoesNotMatchRegularExpression('/#[0-9a-fA-F]{3,8}\b/', $contents, "{$file} must not contain hex colour literals.");
        }
    }
}

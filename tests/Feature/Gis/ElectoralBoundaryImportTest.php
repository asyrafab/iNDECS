<?php

declare(strict_types=1);

namespace Tests\Feature\Gis;

use App\Models\Gis\GisLayer;
use App\Models\User;
use App\Services\Gis\ElectoralBoundaryImportService;
use App\Services\Gis\MapConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

final class ElectoralBoundaryImportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    private function collection(string $name): array
    {
        return ['type' => 'FeatureCollection', 'features' => [['type' => 'Feature',
            'properties' => ['Name' => $name, 'Area_Measure_SQKM' => 1.25, 'GlobalID' => 'source-id', 'created_user' => 'not-exported', 'Election_Candidate' => 'not-exported'],
            'geometry' => ['type' => 'Polygon', 'coordinates' => [[[100.40, 5.30], [100.41, 5.30], [100.41, 5.31], [100.40, 5.31], [100.40, 5.30]]]],
        ]]];
    }

    public function test_both_layers_are_valid_snapshot_backed_local_reference_data(): void
    {
        $service = app(ElectoralBoundaryImportService::class);
        $collections = ['dun' => $this->collection('DUN Ujian'), 'parlimen' => $this->collection('Parlimen Ujian')];
        $first = $service->import($collections, 'MYSA_NEW.gdb');
        foreach ($first as $id => $result) {
            $this->assertSame(1, $result['features']);
            $row = DB::table('core.gis_features')->where('snapshot_id', $result['snapshot_id'])
                ->selectRaw('ST_SRID(geom) as srid, ST_SRID(geom_web) as web_srid, GeometryType(geom) as kind, ST_IsValid(geom) as valid, attributes')->first();
            $this->assertSame(4326, $row->srid);
            $this->assertSame(3857, $row->web_srid);
            $this->assertSame('MULTIPOLYGON', $row->kind);
            $this->assertTrue($row->valid);
            $this->assertSame(['name', 'globalid', 'area_sqkm'], array_keys(json_decode($row->attributes, true)));
        }
        $this->assertSame(['dun', 'parlimen'], array_column(MapConfig::forBoundaryField()['layers'], 'id'));
        $this->assertDatabaseCount('core.audit_logs', 2);
        $second = $service->import($collections, 'MYSA_NEW.gdb');
        foreach ($second as $id => $result) {
            $this->assertNotSame($first[$id]['snapshot_id'], $result['snapshot_id']);
            $this->assertDatabaseHas('core.gis_layer_snapshots', ['id' => $first[$id]['snapshot_id'], 'status' => 'superseded']);
            $this->assertDatabaseHas('core.gis_layers', ['id' => $id, 'active_snapshot_id' => $result['snapshot_id']]);
        }
    }

    public function test_invalid_second_layer_does_not_replace_either_active_snapshot(): void
    {
        $service = app(ElectoralBoundaryImportService::class);
        $collections = ['dun' => $this->collection('DUN'), 'parlimen' => $this->collection('Parlimen')];
        $first = $service->import($collections, 'MYSA_NEW.gdb');
        $collections['parlimen']['features'][0]['geometry']['coordinates'] = [[[0, 0], [1, 0], [1, 1], [0, 0]]];
        try {
            $service->import($collections, 'MYSA_NEW.gdb');
            $this->fail('Out-of-region geometry must be rejected.');
        } catch (InvalidArgumentException) {
            foreach ($first as $id => $result) {
                $this->assertSame($result['snapshot_id'], GisLayer::findOrFail($id)->active_snapshot_id);
            }
            $this->assertDatabaseCount('core.gis_layer_snapshots', 2);
            $this->assertDatabaseCount('core.audit_logs', 2);
        }
    }

    public function test_local_boundaries_appear_as_authenticated_overview_tiles_with_only_boundary_attributes(): void
    {
        app(ElectoralBoundaryImportService::class)->import(['dun' => $this->collection('DUN Ujian'), 'parlimen' => $this->collection('Parlimen Ujian')], 'MYSA_NEW.gdb');
        $user = User::factory()->create(['department_id' => 'JPBD', 'role' => 'planning_officer']);
        $z = 9;
        $x = (int) floor((100.40 + 180) / 360 * 2 ** $z);
        $y = (int) floor((1 - asinh(tan(deg2rad(5.30))) / M_PI) / 2 * 2 ** $z);
        foreach (['dun', 'parlimen'] as $id) {
            $this->get("/gis/tiles/{$id}/{$z}/{$x}/{$y}.pbf")->assertRedirect();
            $body = $this->actingAs($user)->get("/gis/tiles/{$id}/{$z}/{$x}/{$y}.pbf")->assertOk()->baseResponse->getContent();
            $this->assertStringContainsString('Ujian', $body);
            $this->assertStringContainsString('name', $body);
            $this->assertStringNotContainsString('not-exported', $body);
            $this->get("/gis/tiles/{$id}/8/1/1.pbf")->assertNotFound();
            $this->app['auth']->forgetGuards();
        }
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature\Gis;

use App\Models\Application;
use App\Models\Gis\GisLayer;
use App\Models\Site;
use App\Models\User;
use App\Services\ApplicationExportColumns;
use App\Services\Gis\ElectoralBoundaryImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Kejuruteraan\BuildsHandedOverLjup;
use Tests\TestCase;
use ZipArchive;

final class ApplicationElectoralAreasTest extends TestCase
{
    use BuildsHandedOverLjup;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->boundaries();
    }

    private function polygon(string $name, float $left, float $right): array
    {
        return ['type' => 'Feature', 'properties' => ['Name' => $name], 'geometry' => [
            'type' => 'Polygon', 'coordinates' => [[[$left, 5.30], [$right, 5.30], [$right, 5.32], [$left, 5.32], [$left, 5.30]]],
        ]];
    }

    private function boundaries(string $suffix = ''): void
    {
        app(ElectoralBoundaryImportService::class)->import([
            'dun' => ['type' => 'FeatureCollection', 'features' => [$this->polygon('DUN A'.$suffix, 100.40, 100.41), $this->polygon('DUN B'.$suffix, 100.41, 100.42)]],
            'parlimen' => ['type' => 'FeatureCollection', 'features' => [$this->polygon('Parlimen Utara'.$suffix, 100.39, 100.43)]],
        ], 'test.gdb');
    }

    private function site(?float $longitude = 100.405, ?float $latitude = 5.31, string $address = 'Jalan Ujian'): Site
    {
        return Site::create(['development_address' => $address, 'district' => 'Seberang Perai Tengah', 'mukim' => 'Mukim 6',
            'longitude' => $longitude, 'latitude' => $latitude]);
    }

    private function application(string $type = 'PKM', string $department = 'JPBD'): Application
    {
        $application = Application::create(['application_reference' => $type.'/2026/00001', 'application_type_id' => $type,
            'responsible_department_id' => $department, 'title' => 'Cadangan Ujian', 'submission_date' => '2026-11-20', 'submission_year' => 2026,
            'current_stage' => 'registration', 'current_status' => 'submitted', 'priority' => 'normal']);
        if ($type === 'PKM') {
            $application->pkm()->create(['permission_category' => 'Pembangunan Baharu', 'permission_type' => 'Penuh', 'existing_land_use' => 'Pertanian', 'proposed_land_use' => 'Perumahan']);
        }

        return $application;
    }

    public function test_matches_current_coordinates_and_refreshes_after_coordinate_or_snapshot_changes_without_writes(): void
    {
        $application = $this->application();
        $site = $this->site();
        $application->sites()->attach($site);
        $audit = DB::table('core.audit_logs')->count();
        $matched = $application->electoralSites->sole();
        $this->assertSame('DUN A', $matched->electoralAreaLabel('dun'));
        $this->assertSame('Parlimen Utara', $matched->electoralAreaLabel('parlimen'));
        $this->assertSame('matched', $matched->electoralArea('dun')['status']);
        $this->assertNotNull($matched->electoralArea('dun')['snapshot_id']);
        $this->assertSame($audit, DB::table('core.audit_logs')->count());
        $this->assertDatabaseCount('core.stage_histories', 0);
        $site->update(['longitude' => 100.415]);
        $this->assertSame('DUN B', $application->fresh()->electoralSites->sole()->electoralAreaLabel('dun'));
        $this->boundaries(' baharu');
        $this->assertSame('DUN B baharu', $application->fresh()->electoralSites->sole()->electoralAreaLabel('dun'));
        $this->assertSame(1, $application->fresh()->row_version);
    }

    public function test_shared_edge_is_ambiguous_and_missing_invalid_unmatched_or_unavailable_inputs_are_explicit(): void
    {
        $edge = Site::withElectoralAreas()->findOrFail($this->site(100.41)->id);
        $this->assertSame('ambiguous', $edge->electoralArea('dun')['status']);
        $this->assertNull($edge->electoralArea('dun')['name']);
        $this->assertCount(2, $edge->electoralArea('dun')['candidates']);
        $this->assertStringContainsString('Perlu semakan sempadan', $edge->electoralAreaLabel('dun'));
        $this->assertSame('Parlimen Utara', $edge->electoralAreaLabel('parlimen'));
        foreach ([[null, 5.31, 'missing_coordinates'], [100.405, null, 'missing_coordinates'], [100.405, 95, 'invalid_coordinates'], [100.35, 5.31, 'no_match']] as [$lon, $lat, $status]) {
            $record = Site::withElectoralAreas()->findOrFail($this->site($lon, $lat)->id);
            $this->assertSame($status, $record->electoralArea('dun')['status']);
            $this->assertNull($record->electoralArea('dun')['name']);
        }
        GisLayer::whereKey('dun')->update(['is_active' => false]);
        $record = Site::withElectoralAreas()->findOrFail($this->site()->id);
        $this->assertSame('layer_unavailable', $record->electoralArea('dun')['status']);
        $this->assertSame('matched', $record->electoralArea('parlimen')['status']);
    }

    public static function departments(): array
    {
        return [['perancang', 'PKM', 'JPBD', 'planning_officer'], ['bangunan', 'PB', 'JBANG', 'building_officer'],
            ['landskap', 'PL', 'JLAND', 'landscape_officer'], ['kejuruteraan', 'PKT', 'JKEJ', 'engineering_officer']];
    }

    #[DataProvider('departments')]
    public function test_record_details_and_selected_excel_columns_use_identical_matches_with_existing_access_controls(string $department, string $type, string $id, string $role): void
    {
        $application = $this->application($type, $id);
        $application->sites()->attach($this->site());
        $officer = User::factory()->create(['department_id' => $id, 'role' => $role, 'district' => 'Seberang Perai Tengah']);
        $this->actingAs($officer)->get(route($department.'.show', $application))->assertOk()->assertSee('DUN dan Parlimen')->assertSee('DUN A')->assertSee('Parlimen Utara');
        $response = $this->get(route($department.'.export', ['columns' => ['dun', 'parlimen']]))->assertOk()->baseResponse;
        $path = $response->getFile()->getPathname();
        try {
            $zip = new ZipArchive;
            $this->assertTrue($zip->open($path));
            $xml = simplexml_load_string($zip->getFromName('xl/worksheets/sheet1.xml'));
            $zip->close();
            $this->assertCount(4, $xml->xpath('//*[local-name()="c"]'));
            $this->assertStringContainsString('DUN A', $xml->asXML());
            $this->assertStringContainsString('Parlimen Utara', $xml->asXML());
        } finally {
            unlink($path);
        }
        $foreign = User::factory()->create(['department_id' => $id, 'role' => $role, 'district' => 'Seberang Perai Utara']);
        $result = $this->actingAs($foreign)->get(route($department.'.show', $application));
        $this->assertContains($result->status(), [403, 404]);
        $this->assertStringNotContainsString('DUN A', $result->getContent());
    }

    public function test_export_keeps_all_site_matches_and_missing_sites_without_n_plus_one_queries(): void
    {
        $application = $this->application();
        $application->sites()->attach([$this->site(address: 'Tapak A')->id, $this->site(100.415, address: 'Tapak B')->id]);
        $columns = app(ApplicationExportColumns::class)->selected('perancang', ['dun', 'parlimen'], true);
        $queryCount = 0;
        DB::listen(function () use (&$queryCount): void {
            $queryCount++;
        });
        $records = Application::with(app(ApplicationExportColumns::class)->relations('perancang', $columns))->get();
        $before = $queryCount;
        $values = app(ApplicationExportColumns::class)->values($records->sole(), $columns);
        $this->assertSame($before, $queryCount);
        $this->assertStringContainsString('Tapak A: DUN A', $values[0]);
        $this->assertStringContainsString('Tapak B: DUN B', $values[0]);
        $application->sites()->detach();
        $values = app(ApplicationExportColumns::class)->values($application->fresh(), $columns);
        $this->assertSame(['Tiada tapak direkodkan', 'Tiada tapak direkodkan'], $values);
    }

    public function test_ljup_detail_uses_the_same_site_coordinate_matches(): void
    {
        $this->setUpLjupOfficerWorld();
        [$application] = $this->paidLjup();
        $application->sites()->attach($this->site());
        $this->actingAs($this->engineer())->get(route('kejuruteraan.show', $application))->assertOk()
            ->assertSee('DUN dan Parlimen')->assertSee('DUN A')->assertSee('Parlimen Utara');
    }
}

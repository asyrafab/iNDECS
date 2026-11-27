<?php

declare(strict_types=1);

namespace Tests\Feature\Perancang;

use App\Models\Application;
use App\Models\Site;
use App\Models\User;
use App\Services\Gis\PkmCadastralBoundaryService;
use App\Services\PkmMjkpImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class PkmCadastralBoundaryTest extends TestCase
{
    use RefreshDatabase;

    private User $officer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed();
        $this->officer = User::query()->firstOrFail();
        $this->actingAs($this->officer);
    }

    public function test_it_parses_final_lots_and_strictly_flags_pt_plot_and_lot_sementara_titles(): void
    {
        $service = app(PkmCadastralBoundaryService::class);

        $rangeCtx = $service->parseTitleAndContext(
            'PERMOHONAN KEBENARAN MERANCANG (PLOT 01 - 07) DI ATAS LOT 2565 - LOT 2569, MUKIM 11, SEBERANG PERAI SELATAN DI BAWAH SEKSYEN 204D (KTN)',
        );
        $this->assertSame('03', $rangeCtx['daerah']);
        $this->assertSame(['11'], $rangeCtx['mukims']);
        $this->assertSame([], $rangeCtx['seksyens']);
        $this->assertSame(['2565', '2566', '2567', '2568', '2569'], $rangeCtx['primary_lots']);
        $this->assertFalse($rangeCtx['uses_temporary_lot']);
        $this->assertFalse($rangeCtx['temporary_lot_only']);

        $sekCtx = $service->parseTitleAndContext(
            'Permohonan Pindaan Di Atas Lot 3773, 3774 dan 1711 (Lot Lama 47) Seksyen 1, Seberang Perai Utara',
        );
        $this->assertSame('02', $sekCtx['daerah']);
        $this->assertSame(['40'], $sekCtx['mukims']);
        $this->assertSame(['001'], $sekCtx['seksyens']);
        $this->assertSame(['3773', '3774', '1711'], $sekCtx['primary_lots']);
        $this->assertSame(['47'], $sekCtx['fallback_lots']);
        $this->assertFalse($sekCtx['uses_temporary_lot']);

        // MPSP/70-39-36/56 style title using PT numbers must NEVER parse PT numbers as final LOT numbers
        $ptCtx = $service->parseTitleAndContext(
            'CADANGAN SKIM PEMBANGUNAN BERCAMPUR DI ATAS LOT PT 1463- PT 1483, PT 1502- PT 1593, PT 1609, MUKIM 6, SEBERANG PERAI TENGAH',
        );
        $this->assertSame('01', $ptCtx['daerah']);
        $this->assertSame(['06'], $ptCtx['mukims']);
        $this->assertSame([], $ptCtx['primary_lots']);
        $this->assertSame([], $ptCtx['fallback_lots']);
        $this->assertTrue($ptCtx['uses_temporary_lot']);
        $this->assertTrue($ptCtx['temporary_lot_only']);

        // Di Atas Plot / Lot Sementara must also be flagged as temporary
        $plotCtx = $service->parseTitleAndContext(
            'CADANGAN KEDAI DI ATAS PLOT 1393, MUKIM 9, SEBERANG PERAI SELATAN',
        );
        $this->assertSame([], $plotCtx['primary_lots']);
        $this->assertTrue($plotCtx['uses_temporary_lot']);
        $this->assertTrue($plotCtx['temporary_lot_only']);
    }

    public function test_it_generates_verified_boundaries_rejects_pt_and_distant_matches_and_supports_filtering(): void
    {
        // Seed Complete_Cadastral test polygons in EPSG:4326
        DB::statement("
            INSERT INTO core.complete_cadastral (geom, negeri, daerah, mukim, seksyen, lot, upi, area, source_year)
            VALUES
            (ST_Multi(ST_GeomFromText('POLYGON((100.4700 5.2050, 100.4710 5.2050, 100.4710 5.2060, 100.4700 5.2060, 100.4700 5.2050))', 4326)), '07', '03', '11', '000', '2565', '0703110002565', 12260.00, 2023),
            (ST_Multi(ST_GeomFromText('POLYGON((100.4710 5.2050, 100.4720 5.2050, 100.4720 5.2060, 100.4710 5.2060, 100.4710 5.2050))', 4326)), '07', '03', '11', '000', '2566', '0703110002566', 12260.00, 2023),
            (ST_Multi(ST_GeomFromText('POLYGON((100.4720 5.2050, 100.4730 5.2050, 100.4730 5.2060, 100.4720 5.2060, 100.4720 5.2050))', 4326)), '07', '03', '11', '000', '2567', '0703110002567', 12260.00, 2023),
            (ST_Multi(ST_GeomFromText('POLYGON((100.4150 5.3700, 100.4160 5.3700, 100.4160 5.3710, 100.4150 5.3710, 100.4150 5.3700))', 4326)), '07', '01', '06', '000', '1463', '0701060001463', 12000.00, 2023),
            (ST_Multi(ST_GeomFromText('POLYGON((100.5100 5.3000, 100.5110 5.3000, 100.5110 5.3010, 100.5100 5.3010, 100.5100 5.3000))', 4326)), '07', '01', '14', '000', '7777', '0701140007777', 12000.00, 2023),
            (ST_Multi(ST_GeomFromText('POLYGON((100.4600 5.1700, 100.4620 5.1700, 100.4620 5.1720, 100.4600 5.1720, 100.4600 5.1700))', 4326)), '07', '03', '07', '000', '9001', '0703070009001', 48000.00, 2023)
        ");

        $importService = app(PkmMjkpImportService::class);
        $importService->importRows([
            [
                // 1. Clean multi-lot range match with point inside + matching area -> auto_verified
                'ID' => 8394,
                'XID' => 0.0,
                'YID' => 0.0,
                'daerah' => '03',
                'mukim' => '11',
                'seksyen' => '000',
                'tahun' => '2026',
                'bulan' => '06',
                'keluasan' => '3.68 hektar',
                'tajuk' => 'CADANGAN KILANG DI ATAS LOT 2565 - LOT 2567, MUKIM 11, SEBERANG PERAI SELATAN',
                'status' => '2',
                'kategori' => 'OSC',
                'rujukan' => 'MBSP/70/30-71/28',
            ],
            [
                // 2. PT-only title (like MPSP/70-39-36/56): must NOT match Lot 1463, boundary cleared & needs_review
                'ID' => 2584,
                'XID' => 0.0,
                'YID' => 0.0,
                'daerah' => '01',
                'mukim' => '06',
                'seksyen' => '000',
                'tahun' => '2014',
                'bulan' => '10',
                'keluasan' => '21.3 E',
                'tajuk' => 'CADANGAN PEMBANGUNAN DI ATAS LOT PT 1463- PT 1483, MUKIM 6, SEBERANG PERAI TENGAH',
                'status' => '2',
                'kategori' => 'OSC',
                'rujukan' => 'MPSP/70-39-36/56',
            ],
            [
                // 3. Distant final lot (> 250 m from point): must be rejected & needs_review
                'ID' => 3001,
                'XID' => 0.0,
                'YID' => 0.0,
                'daerah' => '01',
                'mukim' => '14',
                'seksyen' => '000',
                'tahun' => '2015',
                'bulan' => '05',
                'tajuk' => 'CADANGAN RUMAH DI ATAS LOT 7777, MUKIM 14, SEBERANG PERAI TENGAH',
                'status' => '2',
                'kategori' => 'OSC',
                'rujukan' => 'MPSP/70/39-44/99',
            ],
            [
                // 4. Spatial point-in-polygon fallback (no lot in title) -> boundary saved but marked needs_review
                'ID' => 121,
                'XID' => 0.0,
                'YID' => 0.0,
                'daerah' => '03',
                'mukim' => '-',
                'seksyen' => '-',
                'tahun' => '2006',
                'bulan' => '08',
                'tajuk' => 'SPS_GEMILANG_BUDAYA',
                'status' => '2',
                'kategori' => 'OSC',
                'rujukan' => 'SPS_GEMILANG_BUDAYA',
            ],
        ], sys_get_temp_dir());

        // Set exact WGS84 points on the 4 sites
        $setPoint = function (string $ref, float $lon, float $lat): Application {
            $app = Application::query()->where('application_reference', $ref)->firstOrFail();
            $siteId = $app->sites()->firstOrFail()->id;
            DB::statement(
                'UPDATE core.sites SET longitude = ?, latitude = ?, location = ST_SetSRID(ST_MakePoint(?, ?), 4326) WHERE id = ?',
                [$lon, $lat, $lon, $lat, $siteId],
            );

            return $app;
        };

        $app8394 = $setPoint('PKM/2026/08394', 100.4715, 5.2055); // Inside Lot 2566
        $app2584 = $setPoint('PKM/2014/02584', 100.4155, 5.3705); // At site point for PT-only app
        $app3001 = $setPoint('PKM/2015/03001', 100.4800, 5.3005); // ~3.3 km away from Lot 7777!
        $app121 = $setPoint('PKM/2006/00121', 100.4610, 5.1710); // Inside Lot 9001

        $boundaryService = app(PkmCadastralBoundaryService::class);
        $stats = $boundaryService->generateForAllPkm(overwriteExisting: true);

        $this->assertSame(4, $stats['total_applications']);
        $this->assertSame(2, $stats['boundaries_generated']); // 8394 + 121
        $this->assertSame(2, $stats['boundaries_cleared']); // 2584 (PT) + 3001 (too far)
        $this->assertSame(1, $stats['auto_verified']); // 8394
        $this->assertSame(3, $stats['needs_review']); // 2584 + 3001 + 121
        $this->assertSame(1, $stats['temporary_lot_flagged']); // 2584
        $this->assertSame(1, $stats['rejected_too_far']); // 3001

        // 1. Verify 8394 is auto_verified with 3 dissolved lots
        $site8394 = $app8394->sites()->firstOrFail()->refresh();
        $this->assertSame(Site::BOUNDARY_STATUS_AUTO_VERIFIED, $site8394->boundary_status);
        $this->assertGreaterThanOrEqual(85, $site8394->boundary_confidence);
        $this->assertEqualsCanonicalizing(['2565', '2566', '2567'], $app8394->lots()->pluck('lot_number')->all());

        // 2. Verify 2584 (PT-only) has NO bogus boundary and is flagged needs_review + temporary_lot_reference
        $site2584 = $app2584->sites()->firstOrFail()->refresh();
        $this->assertSame(Site::BOUNDARY_STATUS_NEEDS_REVIEW, $site2584->boundary_status);
        $this->assertTrue((bool) ($site2584->boundary_checks['uses_temporary_lot'] ?? false));
        $this->assertContains('temporary_lot_reference', $site2584->boundary_checks['flags'] ?? []);
        $this->assertNull(DB::selectOne('SELECT boundary FROM core.sites WHERE id = ?', [$site2584->id])->boundary);

        // 3. Verify 3001 (distant lot) was rejected and cleared
        $site3001 = $app3001->sites()->firstOrFail()->refresh();
        $this->assertSame(Site::BOUNDARY_STATUS_NEEDS_REVIEW, $site3001->boundary_status);
        $this->assertContains('title_lot_far_from_point', $site3001->boundary_checks['flags'] ?? []);
        $this->assertNull(DB::selectOne('SELECT boundary FROM core.sites WHERE id = ?', [$site3001->id])->boundary);

        // 4. Verify 121 (spatial fallback) has candidate boundary but is marked needs_review
        $site121 = $app121->sites()->firstOrFail()->refresh();
        $this->assertSame(Site::BOUNDARY_STATUS_NEEDS_REVIEW, $site121->boundary_status);
        $this->assertContains('point_fallback_no_title_lot', $site121->boundary_checks['flags'] ?? []);

        // 5. Verify UI badges, flag notes, and boundary_status filters on /perancang
        $this->get(route('perancang.show', $app2584))
            ->assertOk()
            ->assertSee('Perlu semakan')
            ->assertSee('Lot PT / Plot / Lot Sementara');

        $this->get(route('perancang.index', ['boundary_status' => 'temporary_lot']))
            ->assertOk()
            ->assertSee('PKM/2014/02584')
            ->assertDontSee('PKM/2026/08394');

        $this->get(route('perancang.index', ['boundary_status' => 'auto_verified']))
            ->assertOk()
            ->assertSee('PKM/2026/08394')
            ->assertDontSee('PKM/2014/02584');

        // 6. Verify other-application boundaries GeoJSON endpoint excludes self and returns verified nearby boundary
        $response = $this->getJson(route('gis.applications.boundaries', [
            'bbox' => '100.4500,5.1600,100.4800,5.2200',
            'exclude' => $app121->id,
        ]))->assertOk();

        $response->assertJsonPath('type', 'FeatureCollection');
        $refs = collect($response->json('features'))->pluck('properties.reference')->all();
        $this->assertContains('PKM/2026/08394', $refs);
        $this->assertNotContains('PKM/2006/00121', $refs);

        // 7. Test Fasa 3: Click-to-pick cadastral lot, union, save with picked_lot_fids, and one-click confirm + next review navigation
        $pick1 = $this->getJson(route('gis.cadastral.pick', ['lon' => 100.4705, 'lat' => 5.2055]))
            ->assertOk()
            ->assertJsonPath('lot.lot_number', '2565');
        $pick2 = $this->getJson(route('gis.cadastral.pick', ['lon' => 100.4715, 'lat' => 5.2055]))
            ->assertOk()
            ->assertJsonPath('lot.lot_number', '2566');

        $fid1 = (int) $pick1->json('lot.fid');
        $fid2 = (int) $pick2->json('lot.fid');

        $unionResp = $this->postJson(route('gis.cadastral.union'), ['fids' => [$fid1, $fid2]])
            ->assertOk()
            ->assertJsonPath('geometry.type', 'MultiPolygon');
        $this->assertGreaterThan(20000.0, (float) $unionResp->json('area_m2'));

        // Test Carian Lot hierarchy + cascading search endpoints
        $hierarchyResp = $this->getJson(route('gis.cadastral.hierarchy'))->assertOk();
        $districts = collect($hierarchyResp->json('districts'));
        $sps = $districts->firstWhere('code', '03');
        $this->assertNotNull($sps);
        $this->assertSame('Seberang Perai Selatan', $sps['label']);
        $this->assertTrue(collect($sps['mukims'])->contains(fn (array $m): bool => $m['code'] === '07' && $m['label'] === 'Mukim 7'));

        $this->getJson(route('gis.cadastral.search', ['daerah' => '03', 'mukim' => '11', 'seksyen' => '000', 'lot' => 'Lot 2565']))
            ->assertOk()
            ->assertJsonCount(1, 'lots')
            ->assertJsonPath('lots.0.lot_number', '2565')
            ->assertJsonPath('lots.0.mukim', 'Mukim 11')
            ->assertJsonPath('lots.0.district', 'Seberang Perai Selatan')
            ->assertJsonPath('lots.0.geometry.type', 'MultiPolygon');

        $this->getJson(route('gis.cadastral.search', ['daerah' => '01', 'mukim' => '07', 'lot' => '2565']))
            ->assertOk()
            ->assertJsonCount(0, 'lots');

        $this->getJson(route('gis.cadastral.search', ['daerah' => '03', 'lot' => '']))
            ->assertStatus(422);

        // Show page for needs_review with boundary (app121) renders Pilih lot, Sahkan sempadan, Semakan seterusnya, and map controls
        $this->get(route('perancang.show', $app121))
            ->assertOk()
            ->assertSee('Pilih lot')
            ->assertSee('Sahkan sempadan')
            ->assertSee('Semakan seterusnya')
            ->assertDontSee('Zum ke pelan')
            ->assertSee('Permohonan Kebenaran Merancang')
            ->assertSee('data-label-pkm-toggle', false)
            ->assertSee('Cadastral Lot')
            ->assertSee('data-label-lots-toggle', false)
            ->assertSee('Jalan')
            ->assertSee('data-layer-roads-toggle', false)
            ->assertSee('data-label-roads-toggle', false)
            ->assertDontSee('Label: No PKM / Rujukan')
            ->assertDontSee('Label: No. Lot')
            ->assertSee('Pelan Susun Atur')
            ->assertSee('Peta asas (Basemap)')
            ->assertSee('Imej satelit')
            ->assertSee('Google Maps')
            ->assertSee('Google Satelit')
            ->assertSee('Peta jalan')
            ->assertSee('Zoom ke lokasi')
            ->assertSee('data-boundary-zoom-location', false)
            ->assertSee('data-boundary-streetview', false)
            ->assertSee('data-streetview-ghost', false)
            ->assertSee('data-boundary-fullscreen', false)
            ->assertSee('data-boundary-draw-toggle', false)
            ->assertSee('Select')
            ->assertSee('data-boundary-select', false)
            ->assertSee('data-draw-select', false)
            ->assertSee('data-boundary-overlap-next', false)
            ->assertSee('Carian Lot')
            ->assertSee('data-boundary-lot-search-toggle', false)
            ->assertSee('data-lot-search-daerah', false)
            ->assertSee('data-lot-search-mukim', false)
            ->assertSee('data-lot-search-seksyen', false)
            ->assertSee('data-lot-search-number', false)
            ->assertSee('Tambah Poligon')
            ->assertSee('Buang')
            ->assertSee('Undo')
            ->assertSee('data-draw-undo', false)
            ->assertSee('data-boundary-undo', false)
            ->assertSee('Snap')
            ->assertSee('data-draw-add-polygon', false)
            ->assertSee('data-draw-delete-polygon', false)
            ->assertSee('data-draw-snap-toggle', false);

        // One-click confirm + jump to next needs_review application
        $app121->refresh();
        $confirmResp = $this->post(route('gis.applications.boundary.confirm', $app121), [
            'expected_version' => $app121->row_version,
            'next_review' => '1',
        ]);
        $confirmResp->assertRedirect();
        $this->assertStringContainsString('/perancang/', (string) $confirmResp->headers->get('Location'));

        $site121->refresh();
        $this->assertSame(Site::BOUNDARY_STATUS_OFFICER_VERIFIED, $site121->boundary_status);
        $this->assertSame(100, $site121->boundary_confidence);
        $this->assertSame([], $site121->boundary_checks['flags'] ?? []);

        // Save picked cadastral lots onto PT-only application (app2584) with next_review=1
        $app2584->refresh();
        $savePickedResp = $this->post(route('gis.applications.boundary', $app2584), [
            'expected_version' => $app2584->row_version,
            'boundary' => json_encode($unionResp->json('geometry')),
            'picked_lot_fids' => $fid1.','.$fid2,
            'next_review' => '1',
        ]);
        $savePickedResp->assertRedirect(route('perancang.show', $app3001));

        $site2584->refresh();
        $this->assertSame(Site::BOUNDARY_STATUS_OFFICER_VERIFIED, $site2584->boundary_status);
        $this->assertSame('officer_picked_lots', $site2584->boundary_match_tier);
        $this->assertEqualsCanonicalizing(['2565', '2566'], $app2584->lots()->pluck('lot_number')->all());
    }
}

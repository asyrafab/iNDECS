<?php

declare(strict_types=1);

namespace Tests\Feature\Bangunan;

use App\Models\Application;
use App\Models\Site;
use App\Models\User;
use App\Services\BangunanLegacyMergeService;
use App\Services\BangunanLegacySyncService;
use App\Services\Gis\BangunanCadastralBoundaryService;
use App\Services\PkmMjkpImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class BangunanCadastralBoundaryTest extends TestCase
{
    use RefreshDatabase;

    private User $officer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed();
        $this->officer = User::factory()->create([
            'department_id' => 'JBANG',
            'role' => 'building_officer',
            'district' => null,
        ]);
        $this->actingAs($this->officer);
    }

    public function test_it_parses_bangunan_context_including_industrial_mukims_seksyen_lots_and_planning_refs(): void
    {
        $service = app(BangunanCadastralBoundaryService::class);

        // 1. Industrial mukim '13i' + Plot PF 3D in pmn_no_lot + final (LOT 20566) in title
        $indCtx = $service->parseBangunanContext(
            title: 'CADANGAN KILANG DI ATAS PLOT PF 3D (LOT 20566), LORONG PSPN 4, MUKIM 13, SEBERANG PERAI TENGAH',
            payload: [
                'sd_daerah_kod' => 'T',
                'sd_mukim' => '13i',
                'pmn_no_lot' => 'PLOT PF 3D',
                'pmn_no_rjk_perancang' => 'MBSP/70/39-43/120 B.1(12)',
            ],
            siteDistrict: 'Seberang Perai Tengah',
            siteMukim: '13i',
        );
        $this->assertSame('01', $indCtx['daerah']);
        $this->assertSame(['13'], $indCtx['mukims']);
        $this->assertSame(['20566'], $indCtx['primary_lots']);
        $this->assertTrue($indCtx['uses_temporary_lot']);
        $this->assertFalse($indCtx['temporary_lot_only']);
        $this->assertSame(['70/39-43/120'], $indCtx['planning_ref_stems']);

        // 2. Town section 'sek4' in SPU + multi-lot & range in pmn_no_lot
        $sekCtx = $service->parseBangunanContext(
            title: 'CADANGAN RUMAH KEDAI DI ATAS LOT 1138 & 1140-1142, SEKSYEN 4, BANDAR BUTTERWORTH, SEBERANG PERAI UTARA',
            payload: [
                'sd_daerah_kod' => 'U',
                'sd_mukim' => 'sek4',
                'pmn_no_lot' => '1138&1140-1142',
            ],
            siteDistrict: 'Seberang Perai Utara',
        );
        $this->assertSame('02', $sekCtx['daerah']);
        $this->assertSame(['40'], $sekCtx['mukims']);
        $this->assertSame(['004'], $sekCtx['seksyens']);
        $this->assertSame(['1138', '1140', '1141', '1142'], $sekCtx['primary_lots']);
        $this->assertFalse($sekCtx['uses_temporary_lot']);

        // 3. PT-only lot without final lot number
        $ptCtx = $service->parseBangunanContext(
            title: 'PERMIT PINDAAN KECIL DI ATAS LOT PT 4243, MUKIM 1, SEBERANG PERAI TENGAH (MELALUI KELULUSAN KM: MPSP/70/39-31/88)',
            payload: [
                'sd_daerah_kod' => 'T',
                'sd_mukim' => '1i',
                'pmn_no_lot' => 'PT4243',
                'pmn_no_rjk_perancang' => '-',
            ],
            siteDistrict: 'Seberang Perai Tengah',
        );
        $this->assertSame('01', $ptCtx['daerah']);
        $this->assertSame(['01'], $ptCtx['mukims']);
        $this->assertSame([], $ptCtx['primary_lots']);
        $this->assertTrue($ptCtx['uses_temporary_lot']);
        $this->assertTrue($ptCtx['temporary_lot_only']);
        $this->assertSame(['70/39-31/88'], $ptCtx['planning_ref_stems']);
    }

    public function test_it_geolocates_bangunan_applications_via_cadastral_matching_and_pkm_linking_and_supports_review_queue(): void
    {
        // 1. Seed Complete_Cadastral polygons
        DB::statement("
            INSERT INTO core.complete_cadastral (geom, negeri, daerah, mukim, seksyen, lot, upi, area, source_year)
            VALUES
            (ST_Multi(ST_GeomFromText('POLYGON((100.4500 5.3600, 100.4510 5.3600, 100.4510 5.3610, 100.4500 5.3610, 100.4500 5.3600))', 4326)), '07', '01', '20', '000', '1269', '0701200001269', 12200.00, 2023),
            (ST_Multi(ST_GeomFromText('POLYGON((100.4510 5.3600, 100.4520 5.3600, 100.4520 5.3610, 100.4510 5.3610, 100.4510 5.3600))', 4326)), '07', '01', '20', '000', '1241', '0701200001241', 12200.00, 2023),
            (ST_Multi(ST_GeomFromText('POLYGON((100.4200 5.3200, 100.4210 5.3200, 100.4210 5.3210, 100.4200 5.3210, 100.4200 5.3200))', 4326)), '07', '01', '13', '000', '20004', '0701130020004', 12200.00, 2023),
            (ST_Multi(ST_GeomFromText('POLYGON((100.3800 5.4100, 100.3810 5.4100, 100.3810 5.4110, 100.3800 5.4110, 100.3800 5.4100))', 4326)), '07', '02', '40', '004', '539', '0702400040539', 12200.00, 2023)
        ");

        // 2. Seed a verified PKM application with reference MPSP/70/39-6/117(1A) and a verified boundary
        app(PkmMjkpImportService::class)->importRows([
            [
                'ID' => 4218,
                'XID' => 0.0,
                'YID' => 0.0,
                'daerah' => '02',
                'mukim' => '06',
                'seksyen' => '000',
                'tahun' => '2020',
                'bulan' => '05',
                'tajuk' => 'CADANGAN SKIM PERUMAHAN SETIA FONTAINES MUKIM 6 SPU',
                'status' => '2',
                'kategori' => 'OSC',
                'rujukan' => 'MPSP/70/39-6/117(1A)',
            ],
        ], sys_get_temp_dir());

        $pkmApp = Application::query()->where('application_type_id', 'PKM')->firstOrFail();
        $pkmSite = $pkmApp->sites()->firstOrFail();
        DB::statement(
            "UPDATE core.sites
             SET boundary = ST_Multi(ST_GeomFromText('POLYGON((100.4900 5.5100, 100.4920 5.5100, 100.4920 5.5120, 100.4900 5.5120, 100.4900 5.5100))', 4326)),
                 boundary_status = 'officer_verified',
                 boundary_confidence = 100,
                 longitude = 100.4910,
                 latitude = 5.5110
             WHERE id = ?",
            [$pkmSite->id],
        );

        // 3. Seed and merge Bangunan legacy records:
        // - Standard synthetic records from BangunanLegacySyncService (including Lot 1269, 1270 & PT 44 in Mukim 20 SPT)
        // - Plus a record linked to PKM via pmn_no_rjk_perancang ("MBSP/70/39-6/117") with a temporary PT lot
        // - Plus a clean single-lot record in Mukim 13i ("20004") -> auto_verified
        app(BangunanLegacySyncService::class)->sync();

        DB::table('bangunan.legacy_permohonan')->insert([
            [
                'pmn_id' => 90001,
                'pmn_no_siri' => '20259001',
                'pmn_no_rujukan' => 'MBSP/40/20-06/901',
                'pmn_tajuk' => 'CADANGAN RUMAH TERES DI ATAS PT 9991, MUKIM 6, SEBERANG PERAI UTARA',
                'pmn_pemohon' => 'Setia Fontaines Sdn. Bhd.',
                'pmn_tuan_tanah' => 'Setia Fontaines Sdn. Bhd.',
                'pmn_no_lot' => 'PT9991',
                'pmn_tempat' => 'BERTAM',
                'sd_mukim' => '6',
                'sd_daerah_kod' => 'U',
                'district' => 'Seberang Perai Utara',
                'sk_kategori' => 'SEKIM PERUMAHAN/SEKIM KILANG',
                'pmn_status' => 'LULUS',
                'pmn_tkh_pohon' => '2025-02-10',
                'pmn_no_rjk_perancang' => 'MBSP/70/39-6/117',
                'is_excluded_test_record' => false,
                'synced_at' => now(),
            ],
            [
                'pmn_id' => 90002,
                'pmn_no_siri' => '20259002',
                'pmn_no_rujukan' => 'MBSP/40/30-43/902',
                'pmn_tajuk' => 'CADANGAN KILANG DI ATAS LOT 20004, KAWASAN PERINDUSTRIAN BUKIT MINYAK, MUKIM 13, SEBERANG PERAI TENGAH',
                'pmn_pemohon' => 'Kilang Bestari Sdn. Bhd.',
                'pmn_tuan_tanah' => 'Kilang Bestari Sdn. Bhd.',
                'pmn_no_lot' => '20004',
                'pmn_tempat' => 'BUKIT MINYAK',
                'sd_mukim' => '13i',
                'sd_daerah_kod' => 'T',
                'district' => 'Seberang Perai Tengah',
                'sk_kategori' => 'KILANG SESEBUAH',
                'pmn_status' => 'LULUS',
                'pmn_tkh_pohon' => '2025-03-15',
                'pmn_no_rjk_perancang' => '-',
                'is_excluded_test_record' => false,
                'synced_at' => now(),
            ],
        ]);

        app(BangunanLegacyMergeService::class)->merge();

        // 4. Run batch geolocation via Artisan command
        $this->artisan('bangunan:generate-cadastral-boundaries', ['--overwrite' => true])
            ->assertSuccessful();

        // 5. Verify clean single-lot industrial record (90002) is auto_verified on Lot 20004 with centroid & normalized mukim
        $app90002 = Application::whereHas('legacyBuilding', fn ($q) => $q->where('legacy_pmn_id', 90002))->firstOrFail();
        $site90002 = $app90002->sites()->firstOrFail()->refresh();
        $this->assertSame(Site::BOUNDARY_STATUS_AUTO_VERIFIED, $site90002->boundary_status);
        $this->assertSame('tier1_exact_dms', $site90002->boundary_match_tier);
        $this->assertSame('Mukim 13', $site90002->mukim);
        $this->assertNotNull($site90002->longitude);
        $this->assertNotNull($site90002->latitude);
        $this->assertSame(['20004'], $app90002->lots()->pluck('lot_number')->all());

        // 6. Verify PKM-linked record (90001) inherited the boundary from PKM (tier0_linked_pkm) and is flagged needs_review due to PT lot
        $app90001 = Application::whereHas('legacyBuilding', fn ($q) => $q->where('legacy_pmn_id', 90001))->firstOrFail();
        $site90001 = $app90001->sites()->firstOrFail()->refresh();
        $this->assertSame('tier0_linked_pkm', $site90001->boundary_match_tier);
        $this->assertSame($pkmApp->application_reference, $site90001->boundary_checks['linked_pkm_reference'] ?? null);
        $this->assertNotNull(DB::selectOne('SELECT boundary FROM core.sites WHERE id = ?', [$site90001->id])->boundary);

        // 7. Verify record 36298 (Lot 1241, 345 & 1269 in Mukim 20 SPT) dissolved Lots 1241 & 1269 and flagged partial_lot_match
        $app36298 = Application::whereHas('legacyBuilding', fn ($q) => $q->where('legacy_pmn_id', 36298))->firstOrFail();
        $site36298 = $app36298->sites()->firstOrFail()->refresh();
        $this->assertNotNull(DB::selectOne('SELECT boundary FROM core.sites WHERE id = ?', [$site36298->id])->boundary);
        $this->assertEqualsCanonicalizing(['1241', '1269'], $app36298->lots()->pluck('lot_number')->all());
        $this->assertSame(Site::BOUNDARY_STATUS_NEEDS_REVIEW, $site36298->boundary_status);
        $this->assertContains('partial_lot_match', $site36298->boundary_checks['flags'] ?? []);

        // 7b. Verify boundaryless record (36312 — Lot 4012 not in Complete_Cadastral) still gets a fallback Point coordinate and appears as a Point on the map!
        $app36312 = Application::whereHas('legacyBuilding', fn ($q) => $q->where('legacy_pmn_id', 36312))->firstOrFail();
        $site36312 = $app36312->sites()->firstOrFail()->refresh();
        $this->assertNull(DB::selectOne('SELECT boundary FROM core.sites WHERE id = ?', [$site36312->id])->boundary);
        $this->assertNotNull($site36312->longitude);
        $this->assertNotNull($site36312->latitude);
        $this->assertNotNull(DB::selectOne('SELECT location FROM core.sites WHERE id = ?', [$site36312->id])->location);
        $this->assertNotEmpty($site36312->boundary_checks['point_fallback_source'] ?? null);

        $this->get(route('bangunan.show', $app36312))
            ->assertOk()
            ->assertSee('Titik lokasi')
            ->assertSee('data-site-point=', false);

        // 8. Verify index boundary_status filters on /bangunan
        $this->get(route('bangunan.index', ['boundary_status' => 'auto_verified']))
            ->assertOk()
            ->assertSee($app90002->application_reference);

        $this->get(route('bangunan.index', ['boundary_status' => 'linked_pkm']))
            ->assertOk()
            ->assertSee($app90001->application_reference)
            ->assertDontSee($app90002->application_reference);

        // 9. Verify nearby boundaries GeoJSON endpoint carries department, application_type_id, AND Point features for boundaryless apps
        $boundariesResp = $this->getJson(route('gis.applications.boundaries', [
            'bbox' => '100.4000,5.3000,100.4800,5.5200',
        ]))->assertOk();
        $feature90002 = collect($boundariesResp->json('features'))->firstWhere('id', $app90002->id);
        $this->assertNotNull($feature90002);
        $this->assertSame('bangunan', $feature90002['properties']['department'] ?? null);
        $this->assertSame('PB', $feature90002['properties']['application_type_id'] ?? null);
        $this->assertSame('MultiPolygon', $feature90002['geometry']['type'] ?? null);

        $feature36312 = collect($boundariesResp->json('features'))->firstWhere('id', $app36312->id);
        $this->assertNotNull($feature36312);
        $this->assertSame('bangunan', $feature36312['properties']['department'] ?? null);
        $this->assertSame('Point', $feature36312['geometry']['type'] ?? null);

        // 10. Verify officer boundary confirm + "Sahkan & Seterusnya" redirects to the next Bangunan application needing review
        $confirmResp = $this->post(route('gis.applications.boundary.confirm', $app90001), [
            'expected_version' => $app90001->row_version,
            'next_review' => '1',
        ]);
        $confirmResp->assertRedirect();
        $this->assertStringContainsString('/bangunan/applications/', (string) $confirmResp->headers->get('Location'));
        $this->assertSame(Site::BOUNDARY_STATUS_OFFICER_VERIFIED, $site90001->fresh()->boundary_status);
    }
}

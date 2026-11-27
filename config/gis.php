<?php

return [
    // MBSP bounding box, EPSG:4326: [min lon, min lat, max lon, max lat].
    'region_bbox' => [100.33, 5.10, 100.60, 5.62],

    'ogr2ogr' => env('GIS_OGR2OGR', 'ogr2ogr'),

    // Credentials stay in .env only. Anonymous queries work; a token is optional.
    'arcgis' => [
        'portal_url' => env('ARCGIS_PORTAL_URL', 'https://spgis.mbsp.gov.my/portal'),
        'username' => env('ARCGIS_USERNAME'),
        'password' => env('ARCGIS_PASSWORD'),
    ],

    'imagery' => [
        'imagery' => [
            'label' => 'Imej satelit',
            'url' => 'https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}',
            'attribution' => 'Esri, Maxar, Earthstar Geographics',
        ],
        'street' => [
            'label' => 'Peta jalan',
            'url' => 'https://server.arcgisonline.com/ArcGIS/rest/services/World_Street_Map/MapServer/tile/{z}/{y}/{x}',
            'attribution' => 'Esri, HERE, Garmin, OpenStreetMap contributors',
        ],
        'orthophoto' => [
            'label' => 'Ortofoto MBSP',
            'url' => env('ORTHOPHOTO_TILE_URL', ''),
            'attribution' => 'MBSP',
        ],
    ],

    // Initial layer definitions, keyed by layer id, seeded into core.gis_layers by GisLayerSeeder.
    // 'properties' whitelists the feature attributes (lower-case GDAL keys) encoded into vector tiles; no personal data.
    'layers' => [
        'lots' => [
            'id' => 'lots',
            'label' => 'Lot kadaster',
            'kind' => 'reference',
            'source_url' => 'https://spgis.mbsp.gov.my/geoportal/rest/services/Kadaster/KADASTER/FeatureServer/3',
            'where_clause' => '1=1',
            'is_active' => true,
            'sort_order' => 10,
            // Application lots column => lots layer attribute. Values are normalised on both sides (see MeetingMapService).
            'match_attributes' => ['lot_number' => 'lot', 'mukim' => 'mukim', 'district' => 'daerah'],
            'properties' => ['lot', 'mukim', 'seksyen_id'],
        ],
        'roads' => [
            'id' => 'roads',
            'label' => 'Jalan',
            'kind' => 'reference',
            'source_url' => 'local://MYSA_NEW.gdb/JALAN',
            'where_clause' => '1=1',
            'is_active' => true,
            'sort_order' => 15,
            'match_attributes' => null,
            'properties' => ['nama', 'rdc'],
        ],
        'dun' => [
            'id' => 'dun',
            'label' => 'Sempadan DUN',
            'kind' => 'reference',
            'source_url' => 'local://MYSA_NEW.gdb/DUN',
            'where_clause' => '1=1',
            'is_active' => true,
            'sort_order' => 16,
            'match_attributes' => null,
            'properties' => ['name', 'area_sqkm', 'globalid'],
        ],
        'parlimen' => [
            'id' => 'parlimen',
            'label' => 'Sempadan Parlimen',
            'kind' => 'reference',
            'source_url' => 'local://MYSA_NEW.gdb/PARLIMEN',
            'where_clause' => '1=1',
            'is_active' => true,
            'sort_order' => 17,
            'match_attributes' => null,
            'properties' => ['name', 'area_sqkm', 'globalid'],
        ],
        'zoning' => [
            'id' => 'zoning',
            'label' => 'Zon guna tanah',
            'kind' => 'reference',
            'source_url' => 'https://spgis.mbsp.gov.my/geoportal/rest/services/Gunatanah/Gunatanah/FeatureServer/3',
            'where_clause' => '1=1',
            'is_active' => true,
            'sort_order' => 20,
            'match_attributes' => null,
            // Zone class: gunatanah1 is the main class (12 values, e.g. Perumahan, Komersial), gunatanah3 the detailed
            // class (about 250 values, e.g. Kampung Tradisi) and kod_gtn its code (e.g. TRM304). Checked 2026-10-29.
            'properties' => ['gunatanah1', 'gunatanah3', 'kod_gtn'],
        ],
        'drtsp2030' => [
            'id' => 'drtsp2030',
            'label' => 'Zon DRTSP 2030',
            'kind' => 'reference',
            'source_url' => 'local://DRTSP2030.gdb/DD3210_Zoning_Local_Plan_Draft_Jun2026EDITED_ExportFeatures',
            'where_clause' => '1=1',
            'is_active' => true,
            'sort_order' => 22,
            'match_attributes' => null,
            // Whitelisted planning/zoning attributes for DRTSP2030.lyrx symbology (legend), [no_lot] labels and TwoColumnTable popup; SDE editor fields excluded.
            'properties' => [
                'legend', 'kod_gtn', 'gtn1', 'gtn2', 'gtn3', 'status', 'nama', 'no_lot', 'upi', 'luas_h',
                'nama_rt', 'nama_bp', 'bp_id', 'nama_bpk', 'bpk_id',
                'kod_densit', 'densiti', 'mak_densit', 'nisb_plot', 'mak_nisb_p',
                'kaw_plinth', 'had_tinggi', 'kwln_khas',
                'daerah_id', 'mukim_id', 'seksyen_id', 'parlim_id', 'dun_id',
            ],
        ],
        'utilities' => [
            'id' => 'utilities',
            'label' => 'Utiliti',
            'kind' => 'reference',
            'source_url' => 'https://spgis.mbsp.gov.my/geoportal/rest/services/Utiliti/Utiliti/FeatureServer/0',
            'where_clause' => '1=1',
            'is_active' => true,
            'sort_order' => 30,
            'match_attributes' => null,
        ],
        'legacy_mjkp' => [
            'id' => 'legacy_mjkp',
            'label' => 'Keputusan terdahulu',
            'kind' => 'legacy_papers',
            'source_url' => 'https://spgis.mbsp.gov.my/geoportal/rest/services/DEMARCATION/MJKP_eOSC/FeatureServer/1204',
            'where_clause' => '1=1',
            'is_active' => true,
            'sort_order' => 90,
            'match_attributes' => null,
        ],
    ],
];

# ADR-423: Local DRTSP 2030 zoning layer and `.lyrx` symbology

Date: 2026-11-25
Status: Accepted at the owner's request.

## Decision

Import the owner-supplied `DD3210_Zoning_Local_Plan_Draft_Jun2026EDITED_ExportFeatures`
feature class from `DRTSP2030.gdb` into the shared `core.gis_layers`,
`core.gis_layer_snapshots` and `core.gis_features` store as reference layer
`drtsp2030` (**Zon DRTSP 2030**). Apply the cartographic symbology, `[no_lot]`
scale-gated label class, initial hidden visibility and two-column popup
presentation defined in `DRTSP2030.lyrx` across every OpenLayers map in iNDECS
(the eOSC meeting map, departmental/proposal boundary maps, and the layout-plan
positioning map).

1. **Snapshot-backed local import.** `gis:import-drtsp-zoning <FileGDB>` and
   `DrtspZoningImportService` export 2D multipolygons reprojected from
   `My_G_Cassini_Pulau_Pinang_&_Seberang_Perai` (GDM2000) to EPSG:4326 via
   `ogr2ogr` (`PGDUMP`) and `psql`, repair polygons with `ST_MakeValid`, keep
   4326 and 3857 geometry inside `config('gis.region_bbox')`, strip blank/zero
   attribute placeholders, promote the snapshot atomically under row lock, prune
   older superseded snapshots, and write an audit event. Internal SDE editor
   account fields (`created_us`, `created_da`, `last_edite`, `last_edi_1`) are
   never imported or encoded into vector tiles. `local://` sources are skipped
   by `gis:replicate --all` and `ReplicateLayers`.
2. **Owner-approved `.lyrx` cartographic exception.** The 24 `CIMUniqueValueClass`
   land-use fills and strokes in `DRTSP2030.lyrx` (`sRGB IEC61966-2.1` keyed on
   `legend`, plus the `<all other values>` fallback) are planning-standard
   cartographic colours stored in `public/css/tokens.css` as `--color-drtsp-*`
   tokens and resolved at runtime in `public/js/gis-map.js` without hex literals
   in JavaScript or component CSS. General UI chrome retains Calm Intelligence
   tokens.
3. **All maps and two-column popups.** `MapConfig::layers()` and
   `MapConfig::forBoundaryField()` expose `drtsp2030` once an active snapshot
   exists. The layer starts off (`visibility: false` in `.lyrx`), sits above
   basemaps and below cadastral lots/roads/electoral boundaries, supports
   opacity adjustment and optional italic `[no_lot]` labels at scale 1:10,000
   (`resolution <= 2.8`), and renders a colour-swatched two-column attribute
   table (`CIMHtmlPopupFormat` `TwoColumnTable`) when clicked on any map while
   not actively drawing, picking cadastral lots, or placing control points.
   Existing `canUseGisTiles` and zoom-12 tile guards remain unchanged.

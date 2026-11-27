# ADR-419: Local DUN and Parliament boundary layers

Date: 2026-11-20
Status: Accepted at the owner's request.

## Decision

Import the owner-supplied `DUN` and `PARLIMEN` feature classes from the local
`MYSA_NEW.gdb` into the existing `core.gis_layers`, `core.gis_layer_snapshots`
and `core.gis_features` store. Layer identifiers are `dun` and `parlimen`, with
Bahasa Melayu labels `Sempadan DUN` and `Sempadan Parlimen`. No new spatial schema
or live external service is introduced.

`gis:import-electoral-boundaries <FileGDB directory>` uses the configured GDAL binary
to export both collections to EPSG:4326, with XY MultiPolygon geometry. The shared
`ElectoralBoundaryImportService` repairs polygon geometry, rejects empty/non-polygon
or out-of-region geometry, and stores valid multipolygons in 4326 plus projected
3857 geometry. Attributes and tile properties are limited to the supplied name,
area in square kilometres and GlobalID. Candidate/party representation and editing
account fields are outside the boundary-layer scope.

Both snapshots promote in one transaction with per-layer locks and import audit
events. An invalid second layer cannot replace either last-good snapshot. A repeat
import creates a new dated snapshot and supersedes the previous ready snapshot.
`local://` sources remain excluded from the existing ArcGIS replication job.

The existing map layer selector and the boundary editor expose both overlays,
initially off. DUN uses the existing darker teal token and short dashes; Parliament
uses navy and longer/heavier dashes. Neither layer adds polygon fills or changes
record boundaries. Tiles encode `ST_Boundary` linework to avoid artificial polygon
outlines at tile clipping edges. These small reference layers support overview zoom
9; other reference layers retain their zoom-12 server guard and all tile permission
checks remain unchanged.

## Verification

The local source contained 21 DUN polygons and 7 Parliament polygons, both WGS84.
All 28 were imported on 20 November 2026; PostGIS checks confirmed valid, nonempty
geometry in 4326 and projected 3857 copies. Tests cover atomic promotion, preservation
of old snapshots, invalid geometry, attribute allowlists, map configuration and
authenticated overview tiles. This records the supplied file snapshot, without
claiming a live electoral-data refresh or changing application workflow/authority.

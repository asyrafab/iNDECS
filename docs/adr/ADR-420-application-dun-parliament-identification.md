# ADR-420: Automatic application DUN and Parliament identification

Date: 2026-11-20
Status: Accepted at the owner's request. Extends ADR-419 and ADR-417.

## Decision

Derive DUN and Parliament from each application's actual site coordinates using
the active, ready local boundary snapshots. `Application::electoralSites()` is an
explicit read-only site projection using `HasElectoralAreas::withElectoralAreas`.
It leaves ordinary site queries unchanged and supports eager loading for Excel
batches. No application/site columns, backfill writes or automatic state changes
are required.

Construct the point from longitude/latitude in EPSG:4326 and use PostGIS
`ST_Covers`, with the snapshot and geometry bounding-box indexes. A unique feature
match supplies the recorded area name. A point covered by multiple features,
including a shared edge, has no assigned name and displays all candidates with
**Perlu semakan sempadan**. Missing coordinates, invalid coordinate ranges, no
matching polygon, unavailable/inactive snapshots and missing names are explicit
outcomes. Do not use nearest-area guesses, swap axes, geocode an address or replace
the submitted point with a site/lot centroid.

Results are recomputed when details or exports are requested, reflecting corrected
coordinates and newly promoted snapshots. They are geographic descriptions, not
changes to officer assignment, district access, workflow, audit or approval state.
No external service or AI call is made.

## Presentation and exports

`partials/application-electoral-areas.blade.php` uses existing card/detail classes
on Planning, Building, Landscape, native Engineering and LJUP record detail pages.
It shows each site separately with coordinates and the same DUN/Parliament labels
used by Excel. No site is silently preferred where an application has several.

The explicit export catalogue offers selectable **DUN** and **Parlimen** columns
for all four departments. Multiple sites use address-prefixed lines, preserving
their association; unmatched outcomes are exported as the same explanatory text
shown in details. The normal authorised application query still controls record
selection. An eager-loaded electoral-site query handles each export batch without
per-row matching queries. Existing snapshot data and histories remain untouched.

## Validation

Tests cover unique matches, correct longitude/latitude order, shared edges,
missing/invalid/outside coordinates, unavailable layers, changed coordinates,
new active snapshots, multiple/no sites, read-only behaviour, all five detail
paths, selected Excel cells and existing department/district access controls.

The local data check on 20 November 2026 found 5,436 sites with both coordinates:
5,433 uniquely matched DUN and 5,432 uniquely matched Parliament. The other 3/4
sites had no matching source polygon and were not guessed. Another 33,253 sites
had missing coordinates, including the merged historical Building register.

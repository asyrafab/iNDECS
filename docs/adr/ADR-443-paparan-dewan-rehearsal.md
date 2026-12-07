# ADR-443 — Paparan Dewan and staff following

Date 2026-12-01. Extends [ADR-442](ADR-442-nadi-published-agenda-reads.md) for the same-origin rehearsal.

Keep one revisioned hall record per meeting. It identifies an explicitly adopted published agenda, the active item, its evidence view and either a PDF page or map camera. The assigned Setiausaha OSC with agenda management permission updates it with the revision they last read. Store each change atomically. Publish another iNDECS agenda without affecting the live selection. Before the first item is presented, the secretary may select another publication. Mid-meeting agenda replacement is planned separately.

The projector uses a read-only screen in an authenticated staff session. Attendees poll the current authorised hall state, browse locally and rejoin the latest state on demand. Filter the active item using the same permissions as the published evidence API. The projector has no independent browsing or write controls. Direct file and tile requests keep their existing permission checks.

Render a single pinned PDF page with local Poppler rather than relying on a browser PDF viewer's navigation. The same page endpoint works across devices. Use OpenLayers and the pinned GIS layers for the map. Synchronise its centre and zoom and keep the map camera independent of the device viewport.

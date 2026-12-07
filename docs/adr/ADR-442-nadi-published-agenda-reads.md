# ADR-442 — Authorised reads of published OSC agendas for NADI

Date 2026-12-01. Implements the iNDECS read side of [ADR-441](ADR-441-osc-agenda-evidence-manifest.md) for the first NADI staff rehearsal.

Use versioned, same-origin GET routes under `/api/v1/nadi`. Authenticate the current iNDECS staff session. Current OSC managers can discover published versions. Managers and current meeting members can read the selected publication. An assigned presenter without broader access can read their own items where the published and current assignments agree. Check these grants on every request, including direct file and tile requests. An explicitly selected earlier agenda uses its own item list and pins. Later publication or a draft withdrawal does not select a new version on the reader's behalf.

The API resolves files and tiles only from the selected publication and item. Paper and layout bytes must match their pinned SHA-256. Map geometry, GIS snapshot and allowed attributes come from the publication. Verify the GIS retention link and that the snapshot still holds its features. Older publications without a supported manifest require republication. Mark responses private and non-cacheable. Record document views with the publication reference.

This decision covers same-origin staff rehearsal access. Independent deployment, delegated staff identity, projector and external attendee access require a separate authentication decision.

# ADR-441 — Pin evidence when eOSC publishes an agenda

Date 2026-12-01. Implements the iNDECS publication step of the [first live item plan](../eosc/plans/2026-12-01-first-live-item.md) under [ADR-378](ADR-378-nadi-meeting-application-boundary.md).

New publications store a schema-versioned evidence manifest in the same transaction as the existing agenda snapshot. Each item pins the selected scanned PDF revision and checksum, positioned plan revision, content hash and corners, and resolved site geometry and source. The meeting also pins the active replicated reference-layer snapshots. Missing evidence is explicit. The manager's publication form previews these selections and detects a stale preview before committing.

Papers already have retained revision rows. Positioned plans retain content-addressed bytes, while the manifest preserves the placement as it was published. Use a relational reference from the agenda version to each GIS snapshot so scheduled pruning preserves pinned features. Operational cleanup must also exclude those snapshots. Older agenda versions keep their original content and require a fresh publication to obtain an evidence manifest.

This change establishes the publication record. A separate publication-aware evidence read path will enforce NADI authorisation and serve those exact versions. Existing OSC paper and map routes retain their live behaviour. Remote basemap imagery and legacy overlays are outside this evidence manifest.

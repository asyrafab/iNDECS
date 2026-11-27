# ADR-429: Evidence-pinned E-Surat file and site reconciliation

Date: 2026-11-27. Status: accepted for the owner's reconciliation request.

Use a read-only Oracle snapshot and E-Surat attachment/source links to reconcile derived
master-file metadata in iNDECS PostgreSQL. Preserve raw/generated references, ULIDs,
source rows, document/site/lot FKs, geometry, workflow, decisions and MIDR mappings.
Normalize known council spelling/spacing, missing council prefixes on complete local
file stems, duplicate separators and volume notation. Do not invent missing segments.
General DDMS folders remain excluded. No fuzzy title/site/coordinate identity matching.

MEETING_FAIL.NO_FAIL and MEETING_OLD.NFAIL may be book/category labels. ID_FAIL may be
an opaque value, not FILE_INFO.ID; no undocumented FK is inferred. Pin explicit source
rows, manifest hashes, native import evidence and attachment IDs in each accepted change.
A shared attachment container or quoted planning reference alone is insufficient.

Accept unambiguous native file anatomy and original application-bound department-file
assertions. Prefer a department-file assertion over a placeholder OSC stem only when
its department matches the application and evidence has no peer conflict. Other valid
existing dossiers are not silently replaced. Attachment-only proposals require unique
source association and corroborating site evidence; uncertain assertions stay on hold.
Every accepted metadata/case change and before/after evidence is audited atomically under
row locks with expected values. Replay is idempotent; grouping cannot erase a reconciled
reference by re-parsing an older raw string. No new duplicate-identity disposition occurs.

Group applications through development cases only with exact complete valid lot sets
and explicit corroborating source/file cross-references, or an exact shared OSC project
stem. Assign only previously unassigned records. Existing conflicting case assignments
remain held for review, not merged or overwritten. Same-file navigation remains the
base-file key; same-lot navigation remains separately permission checked.

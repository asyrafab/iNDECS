# ADR-428: Department file references first and evidence based site reconciliation

Date: 2026-11-27. Status: accepted for the owner's local implementation request.

Departmental lists, dashboards, application headings and document pages show Rujukan
Fail Induk first, with the generated iNDECS reference labelled second. Missing dossier
references are explicit; no new identifier is fabricated. Existing ULIDs, URLs and
issued letter snapshots remain unchanged. Searches accept the derived dossier key.

Review every application and attachment registration using a private reproducible
manifest. Verify document bytes/checksums and extract readable content locally; index raster plans
for visual confirmation without claiming their content has been read. Record
missing, encrypted, unsupported, scanned and bounded/extraction failures explicitly.
A document shared by multiple applications is a container, not proof of site identity.

Same lot candidates require exact nonempty state/district/mukim/section/lot-type/lot
identities, excluding unknown placeholders. Display related lot records with independent
authorization. Shared lots or proximity do not merge applications, move attachments,
replace geometry or establish application identity. Attachment references are evidence
assertions with source IDs/checksums; conflicts and ambiguous containers stay review
candidates. Only explicit cross references with corroborating lot evidence can extend
unassigned development-case links under ADR-427; conflicting existing cases are retained.

All findings and coverage limits are reported. Original files, document FKs, history,
raw references, decisions and MIDR mappings remain intact. No remote AI is required.

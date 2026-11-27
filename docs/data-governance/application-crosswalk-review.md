# Application crosswalk review: preparation and acceptance

Prepared 24 November 2026. Status: **specification prepared and first read-only review executed; see separate results**. Governed by the [UID ownership contract](../integration/midr-uid-ownership-contract.md). Keep PostgreSQL. No migration, UID creation, source-link write, merge or importer execution is part of this review.

**Execution update:** the first read-only review completed on 24 November 2026. See [results and proposed fixes](application-crosswalk-results-2026-11-24.md). The procedure below is the preparation baseline; no candidate was confirmed or database record changed.

## Purpose and boundaries

Establish which existing iNDECS applications correspond to existing MIDR PMH identities before implementing a bridge. A proposed crosswalk is evidence for review, not a confirmed relationship or official application outcome. Prepare a bounded, read-only reconciliation on the current development connection or a restored approved snapshot; retain minimal private identifiers and aggregate findings separately.

The first cohort should include migrated Building, migrated PKM and native PKT/PKP records. Add representative negative/conflict cases. Exclude unrelated applicants, files, sensitive payload bodies and national identity numbers from identity matching. Other departmental types remain explicitly reported as outside the first cohort, not silently marked reconciled.

## Current source-key paths established from code

| Cohort | iNDECS evidence | MIDR evidence | Review rule |
|---|---|---|---|
| Building legacy | `bangunan.app_pb_legacy_records.application_id,legacy_pmn_id` | Source system `MPSP_BANGUNAN`, dataset `PB_2024_parcel_associations`, native key from `PmnID`; confirmed `core.source_link` to PMH | Exact namespaced physical key is strongest candidate after verifying same source instance/extract lineage. MIDR's 2024 extract is narrower than iNDECS's broader legacy merge; missing coverage is expected. |
| PKM MJKP import | `perancang.app_pkm_applications.application_id,legacy_mjkp_id` | `PKM_MJKP` / `MJKP` / original paper `ID`; MIDR groups papers by normalised application reference | Exact paper identity can establish shared source evidence but cannot alone establish that every iNDECS row is a separate application or that all should share one PMH. Review grouping/cardinality first. |
| Historical PKT workbook | Only if an explicit original workbook source key is retained on the iNDECS record | `KT_WORKBOOK` / `KT_main_with_original_table`; stored native key is `OBJECTID=<value>` | Verify snapshot/key stability and iNDECS lineage. Bare OBJECTID or matching file reference is insufficient across exports. |
| Native PKT/PKP | iNDECS application ULID/type/reference and registration evidence | No connector/native-key coverage proven in this review | Classify as native awaiting registration when source lineage proves native creation; do not match a legacy PMH by similar title/location. Issue no IDs in this pass. |
| Other native applications | Existing iNDECS key and type-specific provenance | Any independently established iNDECS native source link, if present | Verify exact namespace and entity type; otherwise pending/no verified link. Never assume all records lacking a legacy key are native. |

Code references: MIDR `scripts/applications/load_legacy.py` and `sources.py`; iNDECS `app/Services/BangunanLegacyMergeService.php` and `PkmMjkpImportService.php`. Source-map constants describe loader intent, not verified live source coverage.

## Critical PKM cardinality check

MIDR `sources.pkm_documents` groups source papers by normalised `rujukan`, retaining individual paper IDs as source records. The current iNDECS import tracks `legacy_mjkp_id` per imported row. Therefore several iNDECS records can potentially point through different paper IDs to the same MIDR PMH.

Report each such component as a cardinality conflict for Perancang review. Determine whether papers represent one application, amendments/appeals, separate applications sharing a file, or an incorrect historic grouping. Do not auto-merge applications, rewrite meeting papers or assign one confirmed PMH to all rows. An exact source paper match and a correct application identity are separate conclusions.

## Read-only review procedure

1. Record run ID, schema/reference contract version, environment, source snapshot dates/hashes and cohort filters. Confirm actual columns/types and source-key namespaces before finalising any SELECTs.
2. Use an explicit read-only transaction with bounded query timeout. Query only needed application/native keys, types, source-dataset/batch/link metadata, verification state and migration provenance. No ID allocator, stored loader, status recomputation, sequence advance, temporary/staging table, reset or seeding.
3. Produce one candidate row per iNDECS application/MIDR PMH/evidence path, including repeated source records across batches. Keep separate rows for conflicting candidates. Collapse repeated evidence only after checking it resolves to the same PMH.
4. Build both cardinality directions: applications per PMH and PMHs per application. Evaluate type mismatch, inactive/superseded links, source coverage and unverified groupings before proposing confirmation.
5. Classify every application into exactly one aggregate outcome below; candidate rows can be multiple. Record no automatic accepted link in either database.
6. Store detailed identifiers in a restricted, ignored output location; tracked documents contain counts and synthetic examples. Check ignore rules before writing any populated worksheet. No raw payload/party names/credentials in git or shared reports.
7. Review exceptions with the owning department and registry steward. A later attributed review decision must pin this run's evidence; it is not executed by this specification.

## Outcome vocabulary and reconciliation

| Outcome | Meaning |
|---|---|
| `EXACT_CANDIDATE` | Same verified source identity/type; one candidate PMH and no reverse cardinality conflict; still subject to review |
| `CARDINALITY_CONFLICT` | One application has several candidate PMHs or one PMH represents several current iNDECS applications |
| `TYPE_OR_LINEAGE_CONFLICT` | Identity path has inconsistent type/source instance or contradictory evidence |
| `NATIVE_AWAITING_REGISTRATION` | Explicit native registration provenance; no existing source identity proven |
| `SOURCE_COVERAGE_GAP` | Confirmed migrated source record lies outside current MIDR source coverage |
| `INSUFFICIENT_EVIDENCE` | Stable source lineage or identity missing/ambiguous |

Outcome precedence: type/lineage conflict, then cardinality conflict, then exact candidate, then proven native, proven coverage gap, otherwise insufficient evidence. Do not mark unchecked MIDR data formally verified because its source key matches. Count excluded/superseded/rejected link evidence separately.

Reconciliation equation: scoped distinct iNDECS applications = sum of six exclusive application outcomes. Separately report candidate-row count, distinct PMHs, unmatched MIDR source records, source/batch coverage and out-of-cohort counts. Zero candidate rows for an application must still produce an outcome row. Exclude a header-only worksheet from result counts.

## Worksheet and report

[crosswalk-review-template.csv](crosswalk-review-template.csv) is an empty tracked header template. A populated copy must remain private/ignored. All source/native IDs can be sensitive when joined to business records. Blank reviewer fields remain blank until a real review; do not populate invented people or decisions.

The result report should contain: cohort/run lineage, counts by type/outcome, cardinality components, namespace/format discrepancies, examples using synthetic tokens, proposed remedies and a declaration that no links/IDs/business records were changed.

## Acceptance before bridge design is finalised

- Two-way cardinality and total-count reconciliation pass; rerunning the same source/snapshot/contract yields identical candidates.
- Repeated batches, reused file numbers, PKM paper groups, missing references, source-coverage gaps and native registrations are explicitly represented.
- Type/environment confusion and disputed retired/merged identities remain conflicts; no production UID is inferred from a development register.
- Perancang/JBang/JKEJ and MIDR steward accept the disposition rules and any prerequisite source-data correction design.
- The reviewed crosswalk remains a proposal until a separately reviewed implementation records the accepted mappings with history.

Execution results are recorded separately. This specification alone does not establish that all departmental application identities are reconciled.

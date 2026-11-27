# Schema review and data dictionary

Review date: **24 November 2026**. Status: **review baseline and proposed fixes; no schema changes approved or applied**.

Keep the existing PostgreSQL/PostGIS development setup. This package reconciles current database metadata with repository source and selected Malaysian government references. It is not a compliance certificate or an Oracle migration design.

Start with [findings and proposed fixes](review.md), then [the proposed logical data contract](proposed-data-contract.md).

Follow-up: [MIDR UID and relationship proposal](midr-uid-proposal.md) identifies the additional master-register structures and recommends reusing MIDR's PMH/LOT/BLD/UNT framework with retained iNDECS keys. It refines DG-17 and the proposed sequence; it approves no schema or integration change.

Next-stage preparation: [UID ownership contract v0.1](../integration/midr-uid-ownership-contract.md) and [application crosswalk review specification](application-crosswalk-review.md), with an empty [review worksheet](crosswalk-review-template.csv). The owner agreed the architectural direction; database/API details remain review work. Matching results from the subsequent read-only run are linked below; no database change is claimed.

**Executed 24 November:** [read-only application crosswalk results](application-crosswalk-results-2026-11-24.md), including 71 PKM grouping conflicts affecting 144 iNDECS records. This is a later execution update to the preparation baseline above; candidate confirmation and database changes remain unperformed.

**PKM separation design:** [application and meeting-paper separation](pkm-application-paper-separation-design.md), with [71 proposed group dispositions](pkm-group-proposed-dispositions-perancang.csv). The design preserves all original IDs, history and evidence. Group decisions and database changes remain unapproved/unperformed.

**Original papers reviewed 25 November:** [G035/G057 source-paper findings](pkm-g035-g057-original-paper-review.md) support separate underlying applications in both groups and identify original-paper/imported-reference disagreements. G057's housing-development paper is a condition-variation request related to its own parent. No database or UID correction was applied.

**Parent trace and correction plan, 25 November:** [G035/G057 reference and UID plan](pkm-g035-g057-reference-uid-correction-plan.md) identifies G057's documentary housing lineage, excludes misleading land/naming candidates and leaves the operational parent UID unresolved. All corrections remain proposals; existing IDs and histories are preserved.

| File | Purpose |
|---|---|
| [data-dictionary.csv](data-dictionary.csv) | Every in-scope physical column: type, length, precision, nullability, default, constraints, proposed meaning/owner and mapping status |
| [standards-mapping.csv](standards-mapping.csv) | 183 priority field mappings to DDSA candidate concepts, GIS references or explicit MBSP extensions |
| [gap-register.csv](gap-register.csv) | 17 evidenced gaps, proposed fixes, owners and acceptance conditions |
| [ddsa-observations.json](ddsa-observations.json) | Seven authenticated catalogue observations; record IDs, formats and applicability caveats; no credentials |
| [schema-snapshot.json](schema-snapshot.json) | Read-only physical metadata baseline, including constraints, indexes, geometries and migration identifiers |
| [constraints.csv](constraints.csv), [indexes.csv](indexes.csv) | Searchable physical relationships and database enforcement |
| [coverage.json](coverage.json) | Exact counts, review coverage and snapshot hash |
| [validation.md](validation.md) | Verification performed and its limits |
| [excluded-tables.csv](excluded-tables.csv) | Historical archive tables inventoried by name only |

## Coverage and interpretation

The current connection exposed **179 tables / 1,672 columns across nine schemas**. All those columns are inventoried; **183 have proposed semantic/reference mappings**, and **11 carry references to observed DDSA specifications**. Seven DDSA catalogue entries were inspected; this does not establish compliance for eleven fields. Remaining columns have explicit technical/local, externally managed or unreviewed labels. Business definitions and owner acceptance remain incomplete. No business rows were read or profiled.

The two historical archive schemas contain 105 additional tables. Their names are listed, but their columns and source values are outside this pass. PostgreSQL/PostGIS-owned extension tables are excluded. No `ai` or `integration` base tables were exposed in this snapshot. Results reflect the configured development connection and its metadata privileges, not a production deployment.

`candidate_ddsa` means a plausible conceptual correspondence, not a verified format match. `candidate_gis` means an applicable spatial reference needs a confirmed profile/code. `technical_alignment` means a limited technical correspondence (for example SRID/axis order), not whole-standard compliance. `local_extension` means MBSP semantics need definition/approval. `technical_local` is an automatically identified technical field, still subject to review. `unreviewed_external` identifies the additional master/catalogue structures, not an assertion of external ownership.

`official_element_id` in the CSV records **DDSA portal record IDs**, not official Kod DDSA values. No official Kod DDSA was verified. `official_format` reports the displayed specification verbatim where short; conditional applicability and conflicts are retained. Do not use it to generate destructive length changes.

## Reproduce the metadata package

From the repository root, using the existing configured PostgreSQL connection:

```powershell
php scripts/schema-review.php > tmp/schema-review-2026-11-24.json
python scripts/build-data-dictionary.py tmp/schema-review-2026-11-24.json
```

The collector starts a read-only database transaction, reads metadata and migration identifiers, and rolls back. It does not execute migrations, seeds or business queries. Keep credentials in the existing environment; do not put them into commands or review files. The output is a dated baseline: review its date and file changes before replacing this package after later development. The generator rebuilds the inventories from metadata and its documented mapping rules; catalogue observations are manually verified evidence, not fetched by the script. Preserve reviewed findings when refreshing.

Related baseline: [ADR-393](../adr/ADR-393-standard-department-database-structure.md), [storage runbook](../runbooks/department-database-standardisation.md), [department record blueprint](../department-management/complete-record-blueprint.md).

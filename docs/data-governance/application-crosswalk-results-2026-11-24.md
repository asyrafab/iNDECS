# Read-only application crosswalk: findings and proposed fixes

Reviewed **24 November 2026** against the current configured PostgreSQL development database. Contract/rules version **0.1.0**. Status: **read-only evidence review completed; all mappings and remediation remain proposals**.

## Result

The PKM meeting-paper grouping issue is real: **71 MIDR PMHs correspond through original paper IDs to 144 current iNDECS records**. Do not confirm those UID mappings or merge either side automatically. The main correction is to agree the identity of an application separately from its meeting papers, amendments and other events.

MIDR's loader groups PKM papers by normalised `rujukan` and records their source links as `CONFIRMED`; all MIDR applications remain `BELUM_DISEMAK`. That link state describes the loader's recorded association, not a reviewed cross-system identity decision. Source-key confidence and departmental verification are distinct.

The review also exposes 715 Building-type conflicts and substantial source-coverage gaps. A gap is not a lost record or an instruction to create a new UID.

## Scope and reconciliation

Reviewed all current PKM, PB/PBK/PBS/PMT/TEL and PKT/PKP applications exposed by the configured connection. No current PKT/PKP application rows were present; their live native-registration crosswalk therefore cannot be demonstrated from this snapshot. One LJUP record was outside the agreed cohort. No PL records were present. No source system or MIDR repository was modified.

| Type | iNDECS records | Exact-key candidates | Cardinality conflicts | Type/lineage conflicts | Insufficient evidence | Source coverage gaps |
|---|---:|---:|---:|---:|---:|---:|
| PKM | 5,436 | 3,614 | 144 | 0 | 1,615 | 63 |
| PB | 23,500 | 643 | 0 | 0 | 0 | 22,857 |
| PBK | 2,046 | 0 | 0 | 75 | 0 | 1,971 |
| PBS | 6,464 | 0 | 0 | 602 | 0 | 5,862 |
| TEL | 1,230 | 0 | 0 | 38 | 0 | 1,192 |
| PMT | 13 | 0 | 0 | 0 | 0 | 13 |
| **Total** | **38,689** | **4,257** | **144** | **715** | **1,615** | **31,958** |

No record qualified as `NATIVE_AWAITING_REGISTRATION`. The six exclusive outcomes sum exactly to the scoped total. The 4,257 candidates are proposed identity matches based on namespaced physical source keys, consistent source-reference text and compatible entity/application types; they are not confirmed mappings. Source-instance ownership and departmental acceptance still require sign-off. Wider approval, geometry, payment and workflow facts were not assessed.

Evidence paths: 6,731 application/source paths, of which 5,116 have a loader-confirmed PMH; those paths involve 5,043 distinct PMHs. Repeated evidence and distinct entities are counted separately. All 5,137 MIDR applications in the current register have verification state `BELUM_DISEMAK`.

## PKM findings

### 1. Seventy-one existing MIDR groups conflict with iNDECS row granularity

| Observation | Count |
|---|---:|
| MIDR PMHs with more than one corresponding iNDECS record | 71 |
| Two-record groups | 69 |
| Three-record groups | 2 |
| Current iNDECS records affected | 144 |
| Groups containing differing normalised source-title hashes | 69 |
| Groups containing differing source categories | 14 |
| Groups with papers sharing a source year/month | 15 |

These categories overlap. A repeated year/month is not proof of the same meeting or application. Differing titles/categories are review signals, not proof that MIDR must split the entity. The two groups with identical title hashes also remain conflicts until evidence establishes their meaning.

**Cause supported by code and data:** MIDR `pkm_documents` groups by normalised reference while retaining paper IDs as source records; iNDECS's importer retains separate `legacy_mjkp_id` application rows. All 5,436 current PKM records have distinct legacy paper IDs and import history. Identity disagreement is about the object represented by a row, not duplicate use of the same paper ID.

Synthetic example only:

```text
Paper A -> iNDECS application A --+
                               +--> one MIDR PMH
Paper B -> iNDECS application B --+
Same file-reference text; the relationship between A and B still needs review.
```

**Proposed fix:** place all 71 groups in a Perancang/MIDR stewardship queue. Decide each group's real application identity using original file lineage, purpose, submission/amendment/appeal identity, meeting evidence and department records. Choose an attributed disposition:

- **One application, several papers:** design a canonical application with paper/event children and preserved aliases/history for existing imported ULIDs. Plan relationships for documents, tasks, recommendations, parties, sites and audits before any consolidation. Do not delete source application rows or reparent accepted evidence in this review.
- **Several applications sharing a reference:** retain separate application identities; propose correcting the MIDR grouping and allocating/reassigning identities only through its reviewed lifecycle process. Keep original paper/source links traceable.
- **Related amendment/appeal/phase applications:** retain independent identities where departmental rules require them and add typed relationships. Shared file text is insufficient to select this outcome.
- **Unresolved:** keep the mappings pending. No many-to-one confirmed bridge is created as a shortcut.

### 2. Source papers without reference were imported as iNDECS records

**1,615 original paper IDs match on both sides, but MIDR holds them as source records without any PMH link.** Their source `rujukan` is blank. They are classified `INSUFFICIENT_EVIDENCE`, not a source-coverage gap: the source exists, but an application identity has not been established.

The current iNDECS PKM cohort contains **1,617** papers with blank original `rujukan`; the other two are outside the MIDR source snapshot. iNDECS's generated application reference and fallback external reference identify imported records; they do not establish an underlying historical application's identity.

**Proposed fix:** preserve each paper's source identity and evidence. Resolve it through alternative documented file identifiers and departmental records. Attach it as a paper/event to a verified application where justified; otherwise retain an explicitly unresolved source-paper record. Do not mint 1,615 new application UIDs merely because papers have no reference, and do not group them under a common blank value.

### 3. Source coverage and reference-only candidates need separate handling

- iNDECS contains 5,436 distinct original paper IDs; MIDR contains 5,374. Their intersection is **5,373**.
- **63** iNDECS papers have no same-key MIDR source record. **Three** share a nonblank reference with an already linked MIDR paper, but that is a reference-only lead, not an eligible exact match.
- **One** MIDR paper source record has no corresponding current iNDECS legacy paper ID. Its absence/exclusion reason requires reconciliation; do not copy or delete it automatically.
- Across all current iNDECS PKM papers, **82 repeated nonblank reference groups contain 168 records**. This broader queue is not identical to the 71 observed MIDR cardinality conflicts; source coverage differs.

**Proposed fix:** reconcile source snapshot/exclusion rules, then review all repeated-reference groups before designing future ingestion. Review the three reference-only leads without promoting them to identity matches. Add a source-paper versus application identity rule to both import designs before further crosswalk activation.

### 4. Same-paper source assertions differ in some snapshots

**14** exact paper-key paths have different normalised source-title hashes; all compared source references agree after the loader's whitespace/case normalisation. Twelve of these are already in the cardinality-conflict queue; two are otherwise singleton exact-key candidates.

**Proposed fix:** compare source versions and transformation lineage; preserve both assertions. A title edit does not alone prove a new identity. Do not overwrite current titles from the older MIDR snapshot or silently declare the historical text identical.

## Building findings

All **1,358** MIDR Building-source physical `PmnID` keys have current iNDECS legacy matches. Original source-reference text agrees after normalisation on every matched path. However, MIDR classifies all as `PB`, while iNDECS classifies them as:

| Current iNDECS type | Source-key matches | Assessment |
|---|---:|---|
| PB | 643 | Exact-key candidates |
| PBS | 602 | Type conflict with MIDR PB |
| PBK | 75 | Type conflict with MIDR PB |
| TEL | 38 | Type conflict with MIDR PB |

The **715 type conflicts** originate from differing type classification. Do not weaken the bridge's type check to force a match, and do not allocate duplicate PMHs solely to correct an attribute classification. Review the authority and effective mapping, then propose an attributed correction of MIDR's application-type projection under the **same physical application identity**, where the source evidence confirms it. Any identity-level exception remains a separate review.

There are **297** source-title hash differences across Building paths: 170 PB, 100 PBS, 15 PBK and 12 TEL. These are source-assertion differences, not automatic identity failures. The 170 PB singleton candidates retain a variance flag and need snapshot/transformation reconciliation before confirmation.

MIDR's loaded source is the narrower Building 2024 extract. The other **31,895** migrated Building records have no key in that loaded dataset. Plan incremental source coverage with native-key resolution/idempotency. Do not infer 31,895 new physical applications from absence in a limited extract, nor rerun the existing loader as a backfill: its current incremental-reload refusal and snapshot semantics need a separate design.

## Engineering and reverse coverage

MIDR contains **93** historical PKT workbook source records/PMHs, while the current iNDECS database has no PKT/PKP applications. Their absence is a coverage observation, not proof that registration functionality is missing. Verify a reviewed source-to-iNDECS migration path before matching these records; retain dataset/version qualification around `OBJECTID=<value>`.

This review therefore cannot complete the live native PKT/PKP registration acceptance case. Synthetic classifier tests cover native/pending behaviour, but they do not substitute for future authorised test records on an isolated test database. No records were created for this review.

## Recommended fix order and gates

| Order | Proposed work | Gate before writes |
|---|---|---|
| 1 | Hold 71 PKM grouping conflicts and 1,615 unresolved papers from bridge confirmation; prepare the 82-group broader reference review | Perancang agrees application versus paper/amendment/appeal definitions and attributed dispositions |
| 2 | Resolve 715 Building classification conflicts and source-title variations | JBANG validates type mapping/source lineage; correct projection through a reviewed MIDR design while preserving PMH where identity is unchanged |
| 3 | Validate 4,257 singleton exact-key candidates | Confirm source namespaces/instance lineage, variance flags and departmental acceptance; all remain proposed until then |
| 4 | Reconcile 63 PKM/31,895 Building coverage gaps and reverse-only source records | Approved source scope, exclusion list and idempotent incremental ingestion design; no blind allocator calls |
| 5 | Finalise application bridge and test outage/replay/conflict handling | Existing UID contract, separate migration/API review, isolated PostgreSQL tests and owner acceptance |

The first concrete remediation design should be **PKM paper/application separation and group disposition**, before mass UID linking. This review approves no consolidation, type update, importer change or database migration.

## Evidence, privacy and verification

Private, Git-ignored review files are under `output/crosswalk-review-2026-11-24/`:

- `evidence.json` and `evidence-repeat.json`: whitelisted keys, original reference text, source metadata and title hashes; no raw payload bodies, party names or national identifiers were exported.
- `application-outcomes.csv`: one row per scoped application, including unmatched records.
- `candidate-evidence.csv`: each source/link evidence path and a row for no-source records; review decision fields remain blank.
- `conflict-groups.json`: exact PMHs and member iNDECS IDs for the restricted review queue.
- `summary.json` and `manifest.json`: aggregates, source/code hashes and repeat-verification result.

Those files contain joinable business identifiers and must remain private. The tracked [aggregate summary](application-crosswalk-summary-2026-11-24.json) contains counts only and the evidence hash. No real application/file references or Master IDs appear in this report; the example above is synthetic.

Both extraction runs explicitly used **READ ONLY + REPEATABLE READ**, a 60-second statement timeout and rollback. Their application, source/link, master and dataset/batch evidence arrays were identical. Each source namespace had one completed (`SIAP`) import batch. Code/source hashes are recorded privately. No UID allocator, loader, status derivation, migration, seed or update statement was executed. Equality checks cover the selected evidence, not an all-table/full-database checksum.

Validation: 10 synthetic classifier tests passed (many-to-one and one-to-many conflicts, repeated batches, unlinked sources, type/reference/lifecycle conflict, title variance, coverage and native provenance); PHP syntax and Pint passed; outcome totals and unique application coverage reconciled. Application regression tests were not run because no application code or database behaviour was changed.

Reproduce extraction into a verified ignored/private output directory, then analyse without connecting to the database:

```powershell
php scripts/review-application-crosswalk.php > output/crosswalk-review-2026-11-24/evidence.json
python scripts/analyse-application-crosswalk.py output/crosswalk-review-2026-11-24/evidence.json
python tests/Python/test_application_crosswalk_review.py
```

Do not overwrite an accepted evidence snapshot when re-running after further development: choose a new run directory and compare lineage/results. The live connection used here is the configured development PostgreSQL setup; no production conclusion is claimed.

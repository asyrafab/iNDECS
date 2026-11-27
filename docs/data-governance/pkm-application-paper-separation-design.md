# PKM application and meeting-paper separation

Prepared **24 November 2026**. Status: **design proposal and 71-group evidence review completed; no disposition approved or database record changed**. Retain the current PostgreSQL setup. This document implements no schema, importer, route, UID or status change and supersedes no accepted ADR.

## 1. Recommended model

An **application** is the independently registered business request. A **meeting paper** is an identifiable presentation/request/evidence record that can concern that application, its conditions, an objection, a phase or another related request. One application can have several papers; sharing a file reference does not establish application identity.

Keep all existing application ULIDs, generated references, original MJKP paper IDs, MIDR PMHs and evidence rows. Introduce reviewed identity and paper relationships through additive structures. A UID bridge is confirmed only for a verified operational application identity. Existing imported paper-container rows remain resolvable in their original context; they are not silently merged, deleted or assigned another application's history.

Use this distinction for future ingestion: importing a meeting-paper row creates/versions a **source paper**, then proposes its application association. It does not automatically register a new operational application, choose the latest paper as the master application or infer a formal decision from a source status.

## 2. What the 71-group review found

The fixed cohort comprises **71 MIDR PMHs / 144 current iNDECS PKM records / 144 original paper IDs**. The per-group review examined original source titles, category, year/month and alternate locator fields, current extracted paper/meeting flags, stored lot relationships and dependency metadata. All original paper IDs and record keys remain in a private worksheet.

| Proposed review route | Groups | Existing records | Recommended treatment after verification |
|---|---:|---:|---|
| Service-scope classification | 16 | 33 | Resolve naming versus planning service and phase/extent boundaries before selecting an application identity |
| Objection/main papers | 13 | 26 | Candidate separate objection/hearing and main paper roles under the verified application |
| Appeal papers | 16 | 32 | Candidate appeal/condition-variation paper relationships, with the original decision explicitly identified |
| Possible separate application identities | 12 | 24 | Prioritise reference collision, different premises/extent or revised-submission identity review |
| Related administrative/phase/condition actions | 9 | 19 | Keep distinct action subjects and decision versions; determine if an independent application is required |
| Repeat/compliance paper history | 5 | 10 | Candidate paper/re-presentation/compliance history; identical titles are insufficient to merge |
| **Total** | **71** | **144** | **Every route is a proposal; zero approvals** |

These are reviewer-authored design recommendations, not automatic identity classifications. They can change after original file/decision review. [Per-group proposed dispositions](pkm-group-proposed-dispositions-perancang.csv) covers **G001–G071**, with rationale, proposed fix and required confirmation. Group labels are local worksheet labels, not new Master IDs; their map to real IDs is private and pinned to this run.

### Important findings

- **Naming/service scope:** several titles explicitly concern naming gardens, roads or buildings; others mix a planning-development description with a naming request. Do not treat the legacy category `Taman` as proof of either an approved service code or one shared PKM identity. In particular G002, G007, G039 and G041 need service/context clarification. No new application-type code is invented here.
- **Objections:** 13 groups pair `Bantahan` and `OSC` categories. Their paper roles should be distinct; objection/hearing evidence does not itself create a second planning application or determine an outcome. Some pairs change phase labels, temporary/permanent wording or component counts; keep both assertions.
- **Appeals/conditions:** titles identify appeals or requests affecting earlier approval conditions. Verify the actual target decision. A condition appeal, a new planning submission and a paper repeating development context are different possibilities; departmental rules determine independent application identity.
- **Strong separation candidates:** G035 describes different development uses with disjoint stored lot sets; G057 describes substantially different development scales/premises with disjoint stored lots. They deserve early reference-collision review. G015, G018, G025, G037, G045, G046, G059, G063, G068 and G071 also require separate-identity/extent investigation. Do not split a PMH solely from title or parcel differences.
- **Stored lots:** 49 groups have equal stored sets, 19 have no common stored lot tuple, and 3 have overlapping sets. These tuples compare lot/section/mukim/district text. They are imported/derived assertions, not verified UPI or independently surveyed parcel identities. An intersection of all member sets is the comparison used; it must not be interpreted as certified cadastral overlap.
- **Missing brief evidence:** G019, G055, G056 and G063 each contain a record with missing, failed or unreadable brief extraction. Across the cohort, 140 are marked extracted, one error, one unreadable/empty and two have no extraction status. `extracted` is a processing flag, not validation of the paper's content or identity.
- **Appeal flag limits:** only three current extension rows have `is_appeal=true`, while source titles support more appeal review routes. A default false flag is not evidence that a paper is an original submission. Preserve source purpose assertions and verify them rather than using this flag to settle identity.
- **Locator semantics:** `fail_m` is treated as an attachment/source locator until its meaning is verified. Its differing values do not establish different application file identities. Blank `no_fail` values do not erase the existing original `rujukan` evidence.

The review read selected source text/metadata. It did **not** open the underlying DOC/PDF/image bytes, verify signed decisions, validate land identities or decide departmental policy. The distinction between a paper child and an independent appeal application remains a required Perancang confirmation in the relevant groups.

## 3. Logical entities and relationships

Physical table/column names below remain a later ADR/migration decision. Build shared paper/identity primitives in core when implemented; keep PKM-specific assertions in the department extension. Reuse existing eOSC registration, document revisions, source registries and MIDR relationships rather than introduce another meeting engine.

```mermaid
flowchart LR
    SRC["MJKP source key + snapshot"] --> PAPER["Paper identity"]
    PAPER --> REV["Paper revisions / source assertions"]
    REV --> DOC["Existing document revision + checksum + page anchor"]
    PAPER --> SUBJECT["Reviewed paper-subject link"]
    SUBJECT --> APP["Verified operational application · original ULID"]
    SUBJECT --> DEC["Referenced decision / condition / related application"]
    LEG["Original imported application row · original ULID"] -->|origin of source paper| PAPER
    LEG --> IDR["Reviewed identity disposition"]
    IDR --> APP
    APP -->|verified application mapping| PMH["MIDR PMH"]
    PAPER --> AGENDA["Existing eOSC agenda registration when verified"]
```

### Paper identity and versions

| Logical field | Proposed definition |
|---|---|
| Paper key | New local technical key for the paper concept; original MJKP ID retained as a namespaced source alias, not repurposed as an application key |
| Source identity | Source system + dataset/key namespace + original paper ID; source instance/version verified before lifetime uniqueness is enforced |
| Origin application record | Existing imported iNDECS ULID retained as immutable provenance; no rekey or destruction of that row |
| Paper revision | Source snapshot/hash, original reference/title/category/status, source date components and precision, extraction/schema version; append when source content changes |
| Paper purpose | Proposed local vocabulary such as main submission, objection/hearing, appeal, conditions, phase request, compliance, naming or unresolved; approve vocabulary before implementation |
| Subject link | Verified operational application/related request/decision, relationship role, evidence, method, review state, reviewer and time; no inferred FK to a guessed canonical application |
| Meeting reference | Verified existing meeting/agenda identity when established; otherwise preserve original text/year/month without inventing an exact meeting date |
| Document anchors | Existing versioned document IDs, checksum and optional verified page ranges; document container can hold several papers, and a paper can have several documents |

Paper versions and independent presentations must be distinguished: a corrected source row with the same source identity may create a revision; a new paper ID remains a distinct paper even if its title or bytes match. Re-presentation can reference the earlier paper. Do not deduplicate paper identity on content hash alone.

A paper can mention more than one application. Model typed subject links with one optional reviewed main subject and additional related subjects, rather than copying a single application's UID onto every mentioned record. An unassigned paper remains representable without creating a new application/PMH.

### Identity disposition and existing ULIDs

An additive, revisioned disposition records the original imported record, verified operational application (if known), role, reason/evidence and attributed approval. Proposed roles: canonical operational application; legacy paper-container representation; distinct related application; unresolved. These are **identity metadata**, not replacements for workflow states such as approved/refused/withdrawn.

Rules:

1. Prefer a verified existing operational ULID when it genuinely represents the application. Choose it through evidence and a recorded decision, never simply the oldest, newest, lowest ID or richest extracted row.
2. If none of the existing rows can serve as an authoritative operational application, proposing a new parent requires a separate reviewed migration decision with full lineage. No parent is created in this review.
3. A legacy paper-container ULID retains its original route, particulars, source paper, documents and history. A request for that ULID returns its own context and an authorised link to any reviewed operational parent. No silent redirect that substitutes another record's history.
4. A paper-container representation is not an additional current operational application in the **curated identity projection** after approval. Raw legacy register counts and IDs remain reproducible. Report definitions must explicitly state which projection/version they use.
5. Only the verified operational application receives the confirmed application-to-PMH bridge. Legacy paper-container records reach the PMH through their attributed parent relationship; do not create several confirmed active application mappings to the same PMH to bypass a conflict.
6. Separate applications retain their own ULIDs. Where an existing MIDR PMH over-groups them, use MIDR's reviewed correction/lifecycle process later. Preserve the earlier grouped association as superseded evidence; no silent PMH reassignment, deletion or reuse.
7. Enforce acyclic identity resolution, one current approved parent per legacy representation, type/namespace validation and revision checks. Historical mappings remain queryable and reversible by new attributed decisions.

## 4. Preservation contract and dependency impact

The selected records have the following **direct FK-linked rows**:

| Existing relationship | Rows to retain in place |
|---|---:|
| Documents | 389 |
| Application–party links | 389 |
| Application–lot links | 369 |
| Application–site links | 144 |
| Stage history | 144 |
| PKM extension rows | 144 |
| Components | 96 |
| Conditions | 1,278 |
| Facilities | 88 |
| Issues | 29 |
| Neighbour notices | 279 |
| Technical reviews | 653 |

All 389 document rows are currently marked current with no `supersedes_id`; those are flags, not verified file-integrity claims. Zero application-keyed polymorphic audit rows were returned by the targeted query. That does not establish an absence of audit elsewhere. Future review/promotion decisions must have attributed audit.

No direct FK-linked tasks, accepted submissions, AIRS review cases or eOSC agenda records were returned for this cohort. This is not an exhaustive dependency proof: indirect document/task references, JSON manifests, polymorphic references, external links and attachment bytes need a separately rehearsed pre-migration inventory.

**Default future handling is read-through, not reparenting:** retain each FK and original row ID, and attach paper/source/assertion context to those existing records. A canonical screen can show authorised evidence from a linked representation, labelled with its origin. It must not overwrite its own confirmed particulars with the latest extracted source values.

If an officer later promotes a condition or technical finding, create a separately attributed assertion/action referencing the original row, paper revision and decision authority. A historical imported condition is not automatically an operative condition of the selected parent. Existing source facts that may already have been overwritten by older imports cannot be reconstructed from this design; recover only from surviving versioned evidence/backups through a separate review.

## 5. Responsibilities and integration

- iNDECS owns source-paper representation, operational application identity resolution, evidence and official workflow. Perancang confirms service type and application/appeal boundaries.
- MIDR owns PMH issuance, source-to-master correction and cross-system relationships. Its steward reviews changes needed when a grouped PMH contains several verified applications.
- eOSC registers papers for assigned meetings. A historical source-paper row does not become an accepted eOSC agenda item automatically; verified registration must reuse its document/paper lineage. NADI remains the in-meeting application with separately designed integration.
- The existing MIDR source links to imported papers remain evidence. After review, a versioned application identity key/resolver must distinguish the **application source identity** from the **paper source identity**; it cannot continue treating every grouped reference as an approved identity key.
- Known UID or parent relationship never expands access. Original-record and parent/linked-evidence permissions are rechecked separately. Public users see only released content; no new public exposure is proposed.

## 6. Future import behaviour

For each MJKP source row: resolve/record the paper source identity; preserve source revision; store or link documents through existing version contracts; propose the correct subject/purpose. Exact previously approved paper-to-application association can be reused subject to revision checks. New or conflicting associations go to review. No title/reference fuzzy match or AI result changes application identity/state.

Do not re-run the present paper-to-application importer or the MIDR reference-grouping loader as a remediation method. First design idempotent incremental paper ingestion and a reviewed correction process. Retries reuse paper identity without allocating another application or PMH. Blank reference, disputed service, unknown parent and extraction failure are explicit supported states.

Year/month-only history stays month precision; a stored day-one placeholder is never presented as a verified exact event date. Preserve original source status; no source status alone creates an official decision, approval, withdrawal or payment confirmation.

## 7. Proposed implementation stages and acceptance

1. **Approve definitions and vocabulary.** Confirm naming-service scope, objection/appeal boundaries, application versus paper identity and ownership. Record a design ADR before code/migration.
2. **Review the 71 dispositions.** Start with G035/G057 reference collisions, service-mixed G002/G007/G039/G041, then the four evidence-hold groups. Review objection and appeal groups using original decisions. All current dispositions are pending.
3. **Build paper registry/provenance additively on isolated PostgreSQL.** Rehearse deterministic backfill of source identities for the fixed cohort; no destructive migration or FK movement. Retain all 144 original ULIDs and paper IDs.
4. **Add reviewed identity and subject links.** Populate only accepted dispositions; unresolved groups remain visible. Show canonical and original contexts distinctly. Confirm UID mappings only after the identity-resolution gate.
5. **Replace future import projection and reporting.** Shadow-compare paper, raw-register and curated-application counts; stop new paper rows being treated as independent applications by default. Correct existing MIDR over-grouping through its authority and audited lifecycle, not direct SQL.

Acceptance examples: one application with two meetings; objection/main pair; condition appeal with pinned original decision; independent new appeal/application where required; two unrelated applications sharing a reference; naming request quoting planning context; phased/extents changing over time; identical-title repeated paper; document container containing several papers; unknown parent; no exact meeting date; denied access; source revision/retry; concurrent review correction.

Before migration activation: compare all preserved IDs, row counts, source/document hashes, linkage and original routes on a restored snapshot; inventory indirect dependencies; prove no history/decision/permissions change; test stale review revisions and mapping reversals. Shadow reports must explain every count difference. No normal database migration, replay, import or disposition write is authorised by this design alone.

## 8. Artefacts, verification and limits

- [Per-group proposed dispositions](pkm-group-proposed-dispositions-perancang.csv): 71 de-identified rows with proposed fix and confirmation evidence; no real ULID/PMH/file reference/source title is copied into the tracked worksheet.
- [Aggregate review summary](pkm-paper-review-summary.json): counts, dependency scope and evidence SHA-256.
- Private `output/pkm-paper-separation-2026-11-24/`: selected read-only evidence, source text, original identity map and `private-group-dispositions.json`. Keep these files ignored/restricted. The private sheet contains real identifiers and source titles; do not publish it.
- `scripts/review-pkm-paper-groups.php`: 71/144 cohort guard; READ ONLY + REPEATABLE READ; bounded SELECTs and rollback. Direct FK metadata and targeted audit counts are included; no application service/loader/allocator is called.
- `scripts/build-pkm-paper-review.py`: deterministic assembly of the manually authored 71-group recommendations and supporting features. It makes no database connection and approves no decision.

This is a desk review of surviving source text/metadata and current links. It does not verify original signed decisions, classify all 5,436 PKM records, certify actual property overlap or supply missing departmental policy. Service-scope ambiguity also warrants a later review of singleton and unlinked papers; these 71 groups do not define the entire legacy migration scope.

Verification completed: two final read-only snapshots returned identical scoped application, source-link, lot, dependency, document and audit-count evidence; all 144 live source links corroborated the baseline group memberships. All 71 disposition labels are unique, member counts reconcile to 144, approval/canonical fields remain blank, and changed/reordered cohorts are rejected. Repeated report assembly was deterministic. Public report/worksheet checks found no real application ULIDs, PMHs, complete source titles or long source references. Local links, Python compilation, PHP syntax and Pint passed. A private validation manifest records source/output hashes. Application tests and migrations were not run because application behaviour and schema were not changed.

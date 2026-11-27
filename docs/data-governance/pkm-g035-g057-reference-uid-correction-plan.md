# G035/G057 reference and UID correction plan

Prepared **25 November 2026**. Status: **proposed correction design, not approved or executed**. PostgreSQL remains unchanged. Perancang confirms application identity and source references; MIDR's steward decides registry associations and lifecycle. No migration, correction service, UID allocation or database write was run.

## G057 housing parent trace

The housing paper is a condition-variation request concerning its own 356-unit housing development, not the unrelated house alteration currently grouped with it. Its documentary parent is identified by the **housing file's B.9 SERENTAK branch and approved plan (11A)**. Its cited earlier lineage is **B.6 J.1, plan (3A)**. Exact references, source IDs and existing ULIDs are in the private correction matrix.

The trace has established this documentary lineage, **not a verified operational parent ULID or PMH**. Do not assign a parent identifier from a similar reference. The brief cites an approval date in 2019, while the attached developer letter identifies a Borang C1 issued in September 2020; its validity narrative also contains an inconsistent date interval. These are distinct source assertions requiring the actual approval/C1 and decision record. They must not be silently reconciled into one date.

| Evidence | Finding | Treatment |
|---|---|---|
| Housing paper pp. 1–2 | Housing branch, site, 356-unit development and earlier/current approved-plan references | Documentary parent locator; not proof of an existing database match |
| Housing paper pp. 4–7 | Requested change to condition 6 and applicant letter identifying the C1/plan | Condition-variation relationship; no automatic change to the approval |
| Housing paper p. 9 | Marked layout highlights the two multipurpose units discussed | Supports subject scope; cropped plan does not supply a complete approval certificate |
| 2024 land-surrender paper pp. 1–2 | B.9 **(SP)**, plan (10A), land-surrender/re-alienation and a later decision; overlaps the housing parcels | Exclude as the housing planning parent. Any related-land-case relationship needs separate verification |
| 2018 mixed-development paper p. 1 | B.7, plan (4A), different plot and development components | Exclude as parent |
| First November 2019 naming attachment pp. 1–2 | Naming service, B.4 plan (10A), 133-unit component schedule; imported title instead describes the 356-unit housing scheme | Attachment/title scope conflict. Quarantine this candidate from identity matching pending reconciliation |
| Second November 2019 naming attachment pp. 1–2 | Naming service for other plots and a different development scale | Exclude as parent |

Neither a shared developer/parcel/root nor the locally scoped label (11A) establishes application identity. In particular, do not drop **(SP)**, **SERENTAK**, branch, service or plan context during matching.

The read-only search returned **33 candidate iNDECS rows and 32 MIDR source-link paths**, across the two groups' reference families and additional housing/developer clues. These are search hits, not 33 related applications. Four additional original PDFs were copied and hashed; relevant identity pages were rendered and inspected. An entity-name filename inventory covered 63 PDF/DOCX files in the original source folder, including focused approval-month checks. This bounded search does not establish that the original parent is absent from the archive or database under other metadata.

## Proposed reference corrections

| Paper | Keep | Proposed current-reference treatment | Identity relationship |
|---|---|---|---|
| G035 hotel | Existing ULID, source key and paper/OSC identifiers | Record the original hotel-file spelling as a reviewed assertion; preserve imported spelling | Separate hotel application |
| G035 factory | Existing ULID, source key and paper/OSC identifiers | Replace the wrong hotel reference in the approved current projection with its own industrial B.1 file reference | Separate factory application; search existing MIDR identity before allocation |
| G057 housing | Existing ULID and 2021 paper identity | Replace the wrong house reference in the approved current projection with the housing B.9 SERENTAK reference | Paper concerns its own housing parent; parent identifier remains pending |
| G057 house | Existing ULID and 2019 paper identity | Store the house-file reference separately from plan label (11A); retain the original composite imported value | Separate house-alteration application |

These proposals concern authoritative current projections after acceptance, not rewriting source payloads or renumbering iNDECS applications. Keep original `external_reference`, legacy payload and extracted assertions in provenance/history. A source-backed assertion records document hash, physical page, reference role, raw spelling, parsed components, reviewer, decision and effective time. Do not invent an implemented table or endpoint: additive storage and service changes need a separate design review.

## Proposed UID resolution

1. Freeze automatic matching for these conflicted source keys in the future correction workflow. The review itself applies no freeze or state change. Capture a before-image of both existing PMHs, every source association and downstream reference before execution.
2. Resolve each underlying subject against the registry using its namespaced native key and corroborated original reference, site, scope and decision evidence. An imported `CONFIRMED` source link is not departmental verification.
3. For G035, consider retaining the existing group PMH for the verified hotel subject only after the steward checks the PMH's complete lineage and consumers. Resolve the factory to a different verified existing PMH; allocate one only if the reviewed search establishes that none exists. Do not select a survivor merely by row age, paper date or matching reference.
4. For G057, consider retaining the existing group PMH for the verified house subject under the same lineage check. Keep the housing variation's target unresolved until the housing parent is verified. Do not reuse the land-surrender PMH, either naming candidate or the house PMH. Do not issue a new application PMH solely for the variation paper.
5. Preserve the housing paper's current iNDECS ULID as an addressable imported record. A later additive design must distinguish its provenance/paper identity from the canonical application subject. It must not immediately map both an imported paper-row ULID and an existing parent ULID as two current operational applications to one PMH: resolve the application-versus-paper role explicitly under contract invariant 4 first.
6. MIDR performs accepted association corrections through its owned lifecycle operation, with attributed reason, prior/new target and evidence. Retain prior source-link versions; never recycle an ID or delete the original grouping history. If no safe survivor can be established, propose retirement of the ambiguous grouping and explicit split lineage. A one-to-many split must not redirect an old PMH to one arbitrary subject.
7. iNDECS records the accepted mapping response and relationship history through its own boundary. Replayed/stale requests must be idempotent and version checked. Registry availability or a corrected UID must not change workflow, fees, conditions or official decisions.

The PMH retention choices above are recommendations for review, **not selected survivors**. Exact current PMHs and source-link IDs are recorded privately. No target PMH is invented in this plan.

## Outstanding evidence and acceptance

For the housing parent, obtain the actual B.9 SERENTAK approved plan (11A), Borang C1 identified by the applicant letter, its originating registration/decision/minutes and the cited B.6 J.1 plan (3A). Reconcile dates and scope with Perancang, then locate or explicitly document the missing operational parent and search MIDR's full registry before choosing a target. Correct the naming attachment/title discrepancy independently; it cannot stand in for the parent.

Before any execution, require named Perancang acceptance of the four reference assertions and housing lineage, MIDR steward acceptance of each target/lifecycle action, and a reviewed additive service/schema design. Rehearse correction and compensating rollback against a disposable copy. Record expected old values, source/document hashes and mapping versions; abort on any changed precondition. Verify no unrelated source memberships move, no child/document/history rows are reparented, no PMH is reused and no workflow/outcome changes occur. Compensation appends a reversing event; it does not erase the correction audit.

No decision is inferred from a brief's recommendation. References, proposed relationships, registry identity and approval history are separate concerns.

## Evidence and verification

Private dossier: `output/pkm-parent-trace-2026-11-25/`. `correction-matrix.json` records exact old/proposed references, four preserved ULIDs/source keys, current PMH/source-link paths, parent locators, rejected candidates and pending decisions. `evidence-expanded.json` is the bounded read-only snapshot; `evidence-repeat.json` repeats it. `parent-source-files.json` records original paths and byte hashes. Original four-paper evidence remains in `output/pkm-original-papers-2026-11-25/`. Sensitive identifiers and source documents remain ignored/private.

The collector enforces PostgreSQL `READ ONLY`, `REPEATABLE READ`, a 45-second statement timeout and rollback. Repeated selected application, source-link, document and lot arrays matched; all four additional PDF copies matched their recorded byte hashes. PHP syntax and Pint passed. These checks validate selected evidence, not the whole database or a future correction implementation.

Related: [original-paper findings](pkm-g035-g057-original-paper-review.md), [71-group design](pkm-application-paper-separation-design.md), [UID ownership contract](../integration/midr-uid-ownership-contract.md). This plan changes no other group's disposition.

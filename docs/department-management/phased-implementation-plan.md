# Phased implementation plan — all four departments

Prepared: 2026-11-18. Status: **Recommended delivery plan for departmental validation**.

Inputs: [record blueprint](complete-record-blueprint.md), [47-entry gap register](capability-gap-register.csv) and [legacy Building comparison](legacy-building-comparison.md). This plan sequences those gaps; it does not approve departmental policies or implement features. Existing accepted ADRs remain binding.

## 1. Recommendation

**Build the shared officer work queue first**, with permission checks, immutable action history and links to the existing application record. Complete the evidence/version contract alongside it, then extend the queue into SLA tracking and technical assessment. Prove the shared service with Perancang and Landskap and add Bangunan and LJUP adapters without changing their current workflows.

This provides immediate value across departments: every item of work has an owner, due date, next action and attributable completion. It also supplies the foundation for correspondence, technical circulation, site visits and post-approval monitoring.

Reuse the existing application ULIDs, department extensions, assignment fields, document services, permissions, audit/history and working-calendar utilities. Do not rebuild the shared database or create four separate task engines. A task's completion must not by itself change an application's stage or issue a decision.

Finance and official issuance are essential to operational completion. Confirm their policies during Phase 0 and implement them after the necessary record and assessment foundations. The current LJUP staging gateway must not become the production payment solution.

## 2. Delivery rules and milestones

- Departments progress concurrently under ADR-212. A shared capability is built once and adopted through confirmed department configuration/adapters. Bangunan completion does not gate the other departments.
- Each increment is a working journey with explicit exception and denied-access cases, not a collection of inactive tabs. Preserve existing registrations, completeness cycles, LJUP checks and internal drafts.
- Phase numbers express dependency order. Independent discovery, configuration and migration rehearsal may overlap. Within a phase, honour each gap's dependencies before enabling the dependent behaviour.
- New architecture and workflow decisions are recorded in ADRs before code. Confirm business rules with the nominated department owner; do not infer tariffs, statutory powers or required fields from legacy screens.
- Every code increment uses a reviewed PR, PostgreSQL tests appropriate to the change and green required CI. A shared-core change includes regression checks for all four departments.
- No calendar commitment is made here. After Phase 0, estimate the first release from actual services, cases, staffing and integration availability. With one developer, implement bounded increments sequentially while departmental discovery/acceptance proceeds concurrently; additional developers can own separate adapters with one shared-core maintainer.

| Milestone | Operational outcome | Completion gate |
|---|---|---|
| R1: Officer work management | All four departments can assign, find and complete authorised work against existing records | Phase 1 plus applicable Phase 2 work accepted; no official decision/issuance claim |
| R2: First complete decision journey | One confirmed application type completes assessment, finance where required, authorised decision and official delivery | Phase 3; recommend LJUP as the first proof if JKEJ policy and payment prerequisites are ready |
| R3: Four-department application coverage | Agreed initial types in each department have complete intake-to-outcome journeys | Phase 3 adapters accepted per type; PKT parallel review proven; no blanket claim for all Building families |
| R4: Departmental operational completion | Applicable post-approval, independent operations, historical records and reports are accepted | Phases 4–5; completion recorded separately for each service/type and department |

LJUP is the recommended first official-outcome proof because it already has review evidence and internal recommendation/draft preparation. It must not become a gate for other departments. If its policies or production payment are unavailable, use another confirmed type with documented financial treatment and delegated authority; do not fabricate a waiver or bypass required payment.

## 3. Shared-core priority order

This is engineering build order, distinct from the gap register's P0/P1/P2 urgency. Prerequisites and already-implemented foundations are verified rather than rebuilt.

| Order | Shared capability | Why now / first usable result |
|---|---|---|
| Prerequisite | CORE-01, CORE-15: schema/access verification | Preserve existing boundaries; establish role/type/district/record rules for new work |
| 1 | CORE-06: assignments, tasks and delegation | Shared officer queue; accountable next action and assignment history |
| 2 | CORE-05, CORE-03, CORE-04: evidence, party and site history | Pin facts/documents used by work; protect historical evidence before more assessments and outcomes are added |
| 3 | CORE-02: reviewed case relationships and aliases | Connect authorised applications without false legacy-reference or same-lot matches; tasks can initially use existing application IDs |
| 4 | CORE-07: SLA and escalation | Apply confirmed working-day clocks, pauses and extension history to the shared queue |
| 5 | CORE-08: technical circulation and parallel assessment | Route review work with independent responses and exact evidence sets; prove PKT's two-department process |
| 6 | CORE-09, CORE-10: fees and production finance | Finish the existing fee-stage boundary with approved rules, settlement and reconciliation |
| 7 | CORE-11, CORE-12, CORE-13: recommendations, decisions and issuance | Convert assessments into authorised, immutable official outcomes; preserve internal-draft separation |
| 8 | CORE-17, CORE-18: released tracking and meeting outcomes | Publish only authorised information and consume confirmed meeting outcomes; required meeting evidence must be ready before the affected outcome is enabled |
| 9 | CORE-14, CORE-20: obligations and completed units/infrastructure | Track conditions, validity, completion and asset identity without inventing individual units from aggregate counts |
| 10 | CORE-16, CORE-19: archival workflow and external integration expansion | Complete records retention and wider integrations after their boundaries and release needs are confirmed |

Begin retention policy and external-interface discovery in Phase 0, not at order 10. Preserve records throughout. Production payment and any meeting outcome required for a decision are dependencies of that release, not optional deferred integrations.

## 4. Phase 0 — confirm scope and release prerequisites

**Purpose:** establish the business rules and examples needed to implement the first release without redesigning the platform.

Primary gap packages: **CORE-01, CORE-15, OPS-08, BGN-07**.

Deliverables:

1. Name one product owner/acceptance officer for each department and accountable contacts for Kewangan, BTM, records and OSC/NADI.
2. Confirm the service catalogue and initial release types: PKM; the five existing Building families with subtype boundaries; PKT/PKP/LJUP; PL. Record additional services separately.
3. Validate the existing schema and scoped workflows against representative anonymised cases. Check deployed configuration separately from source implementation.
4. Approve a first-release role/action matrix and task-routing rules. Identify the records and evidence officers must see to complete each task.
5. Obtain fee schedules/effective dates, delegation matrices, approved letter examples, deadline policies, correction rules and post-approval obligations. Unresolved rules block only their dependent feature.
6. Inventory legacy screens/reports and choose retain/replace/retire, resolving special tracks and unknown meanings before mapping them. Start BGN-06 source/table/media inventory and ambiguous-link review now; cutover stays in Phase 5.
7. Decide the system of record for HR, assets, procurement and budgets before proposing replacement modules. Agree retention/hold requirements before adding any disposal feature.

**Exit gate:** first-release scope, owners, task rules, access matrix and valid/exception acceptance cases are recorded. Open policy items have an owner and a dependent release gate. Discovery for later services can continue.

## 5. Phase 1 — shared record and officer queue

**Purpose:** deliver the first useful shared-core release and establish historical correctness.

Primary gap packages: **CORE-02, CORE-03, CORE-04, CORE-05, CORE-06, OPS-06**.

Build the queue as the first vertical increment; sequence the record enhancements below behind their confirmed rules. The queue may use existing application/document identifiers while the wider relationship and manifest work is completed.

| Increment | Deliverable | Acceptance |
|---|---|---|
| 1A | Task service and authorised application work queue: title/type, owner/unit, priority, due date, status, remarks and completion evidence | Staff can create/assign/start/complete/reassign work within scope; every change records actor/time; stale saves and cross-scope requests fail |
| 1B | Evidence links and pinned record/document versions; preserve submitted party/site facts | Task or assessment references remain valid after a newer upload or master-data correction; old facts are not rewritten |
| 1C | Reviewed development-case relationships and aliases; provenance and correction history | Authorised officers can connect separate departmental applications; duplicate legacy file references are not treated as unique identities |
| 1D | Catalogue/library stewardship and department adapters | Confirmed forms/reference versions are available to the correct audience; initial queue adoption works in all four departments |

Initial queue views: **Tugasan saya**, **Belum diagihkan**, **Lewat** and **Selesai**, using the existing shell and class layer. Supervisors receive only authorised team visibility. Use manual due dates first where SLA policy is unconfirmed; label them as assigned dates rather than claiming a statutory SLA.

**Exit gate / R1 foundation:** every department demonstrates a task against an existing authorised record, a reassignment, stale-edit rejection, evidence retrieval and denied access. Completing a task does not bypass workflow guards or create a decision. New public intake or production payments are not enabled by this release.

## 6. Phase 2 — assessment and department operations

**Purpose:** make work progress through common technical and administrative services.

Primary gap packages: **CORE-07, CORE-08, OPS-01, OPS-02, PKM-01, BGN-01, LAND-01, KEJ-01**.

Shared deliverables:

- Versioned SLA rules, working calendars, pause/resume/extension reasons, overdue queue and durable escalation records. Reuse calendar utilities without changing LJUP's accepted amendment policy.
- Technical-review requests, assigned reviewers, document-set references, response revisions, disposition and separate departmental assessment states.
- Incoming/outgoing correspondence register with routing, attachments, dispatch evidence and optional authorised case links.
- Site-visit requests, scheduling, team, observations/photos, report verification and follow-up tasks. This is a field-visit feature, distinct from extracted-profile field review.

Department adoption:

| Department | Deliver in this phase |
|---|---|
| Perancang | Preserve/migrate PKM completeness cycles onto shared workflow as confirmed; configure assessment requests and queue ownership |
| Bangunan | Validate all five families' current document workflow; configure technical routing and visit work without implying SKP approval is available |
| Kejuruteraan | Add native PKT/PKP forms/catalogues with confirmed units and assessment entry; keep LJUP's existing journey running; prototype independent PKT assessment states |
| Landskap | Validate PL registration/document workflow; configure technical and field work with current particulars |

Within KEJ-01, forms and scoped registration can precede general circulation; enable its assessment stages only after CORE-08 is ready. The authoritative consolidated PKT outcome belongs to Phase 3.

**Exit gate / R1 completion:** departments can receive work, assign/reassign it, seek and retain review responses, request an amendment and record applicable visits. Clock examples match confirmed policy. Parallel assessments do not overwrite one another. Phase 1 acceptance remains green.

## 7. Phase 3 — finance and complete application outcomes

**Purpose:** turn assessed records into financially valid, authorised and delivered outcomes.

Primary gap packages: **CORE-09, CORE-10, CORE-11, CORE-12, CORE-13, CORE-17, CORE-18, PKM-02, PKM-03, BGN-02, BGN-03, KEJ-02, KEJ-03, KEJ-04, LAND-02, LAND-03**.

This phase is several releases, not one large PR:

1. **3A — assessment depth:** repeatable departmental particulars and confirmed technical rules; multi-block/floor Building detail, planning assessments, engineering calculations and landscape/tree schedules as required.
2. **3B — finance:** effective-dated fee rules, frozen calculation inputs, assessment items and amounts; production gateway adapter, idempotent settlement, authorised waivers, receipts and reconciliation. Include deposits/refunds when the selected service requires them; otherwise retain a confirmed later boundary. Where no fee applies, record approved non-applicability rather than zeroing an unknown tariff.
3. **3C — recommendations and decisions:** reuse the recommendation service with department source adapters; pin accepted evidence; enforce delegation, separation of duties and required meeting outcome. Keep application state and append-only history atomic.
4. **3D — official issuance and release:** approved templates, reference allocation, confirmed signature method, immutable final artefact, durable delivery/retry, released applicant tracking and supersession rules. A QR/hash alone must not be represented as a digital signature.
5. **3E — meeting-dependent paths:** implement the confirmed NADI outcome contract and reconciliation before enabling any outcome that requires that meeting authority. Delegated outcomes can progress independently when policy permits. Never fabricate meeting approval as a fallback.

| Department | Initial complete outcome and follow-on coverage |
|---|---|
| Perancang | PKM assessment/circulation, amendment, recommendation, authorised outcome/letter and recorded conditions/validity; extend to agreed variants |
| Bangunan | Approved PB/PBK technical pathways and SKP templates with family-appropriate authority; PBS/PMT/TEL official permit outcomes follow their confirmed forms, finance and rules |
| Kejuruteraan | First prove LJUP official issuance after its existing internal recommendation; complete post-handover correction contract. Then complete PKT/PKP assessment and JKEJ outcome, with independent Perancang input for PKT |
| Landskap | Complete PL technical/planting assessment, confirmed financial treatment, recommendation, authorised outcome and approved conditions |

PKM-03 and other compound register rows span later monitoring work too: official outcome can be accepted here, but the row is not fully closed until its applicable monitoring criteria pass in Phase 4. KEJ-03's existing functionality is preserved; its release gate includes real payment readiness rather than another implementation of the review engine.

**Exit gates / R2 then R3:** each enabled type completes valid, amendment, refusal/deferral where applicable and denied-approval cases. Finance reconciles; duplicate callbacks and issuance retries do not duplicate money or references. Applicant access exposes only released records. Low AI scores and missing-document flags never auto-reject or auto-close. Confirmed outcome-specific document gates remain explicit officer/workflow rules. Accept each department/type separately.

## 8. Phase 4 — post-approval and wider departmental completion

**Purpose:** cover the operational work that continues after an approval letter.

Primary gap packages: **CORE-14, CORE-20, OPS-03, OPS-04, OPS-05, KEJ-05, BGN-04, BGN-05, LAND-04**. Finish the monitoring portions of Phase 3 compound rows.

Shared deliverables: condition/obligation register with evidence and verification; confirmed reminders and expiry; complaints/referrals and enforcement handover; physical file custody where required; meeting-action follow-up; completed unit/infrastructure identity and handover provenance.

Department deliverables:

- **Perancang:** condition compliance, approval expiry and confirmed extension/amendment/closure paths.
- **Bangunan:** construction/start-work stages; Borang B/G/F and confirmed F1/CCC rules; permit/telco inventories, validity, renewal/expiry, relevant deposits and notice handling.
- **Kejuruteraan:** field inspection, defects, conditions and infrastructure completion/handover for applicable types.
- **Landskap:** maintenance-period start/end, inspection, tree replacement/defects, final acceptance and closure.

Do not create an individual asset per aggregate legacy count. Introduce unit/infrastructure identity only where the responsible department can validate the identifiers and relationship to approved evidence.

**Exit gate:** a granted application can be monitored to the correct completion, renewal, expiry or closure state. An overdue condition, defect or unreturned physical file remains visible. Applicable enforcement handover has authority, evidence and acknowledgement.

## 9. Phase 5 — migration, reporting and controlled rollout

**Purpose:** remove the remaining operational dependence on legacy tools for accepted services.

Primary gap packages: **CORE-16, CORE-19, OPS-07, BGN-06**.

Start inventory, report-definition and migration work in Phase 0; run prototypes/rehearsals alongside Phases 1–4. This phase owns final acceptance and cutover, not the first investigation. Existing read-only legacy lookup stays available until replacement/retention arrangements are accepted.

Deliverables:

1. Finish the application/source crosswalk, attachment extraction, branch-date status mapping and manually reviewed ambiguous/orphan links. Preserve unresolved records with an accountable owner rather than forcing a false match.
2. Reconcile counts, amounts, documents/checksums, aliases, histories and exceptions. Repeat imports create no duplicates. Do not present scrubbed snapshot loading as live migration.
3. Deliver agreed operational reports/statutory returns from attributable events. Test distinct development-case versus application counts, clock exclusions and legacy/imported-record treatment.
4. Implement confirmed archive/hold/access workflows; no historical disposal without records authority.
5. Complete wider external integrations required by the agreed release. E-Submission's direct link remains a link until a verified contract is implemented; external outages must not corrupt core records.
6. Pilot per department/type, train staff, verify support ownership, rehearse restore/recovery and perform approved write-freeze/final-delta cutover. Recovery must reconcile post-cutover writes.

**Exit gate / R4:** the department owner accepts each service and its historical records/reports, migration exceptions and support/recovery evidence. Retire a legacy writer only for the accepted scope. No all-departments or all-Building-family cutover follows automatically from one successful pilot.

## 10. First implementation backlog

Start with a bounded **shared tasks and application work queue** release. The following are proposed reviewable increments, not implementation already performed.

| Item | Concrete output | Depends on | Done when |
|---|---|---|---|
| FIRST-01 | Existing assignment/history inventory, task/action vocabulary, permission matrix and proposed task-service ADR | Phase 0 first-release rules | Product owners can explain owner/unit visibility, allowed actions and completion evidence; existing assignment semantics are mapped |
| FIRST-02 | Shared persistence/service for task lifecycle and append-only assignment/action history, with optimistic concurrency | FIRST-01 and reviewed ADR | Create/assign/reassign/start/complete follow confirmed permissions; history/audit failure rolls back the mutation |
| FIRST-03 | Application-linked queue and supervisor filters in the existing workspace | FIRST-02 | Authorised staff see own/team work; forbidden department/district/application records and documents remain inaccessible |
| FIRST-04 | Record/document evidence links and version pins, including clear historical-file handling | FIRST-02; confirmed CORE-05 evidence contract | Completion can cite the exact permitted evidence; later file replacement does not rewrite that citation |
| FIRST-05 | PKM and PL adapters, followed by Bangunan and LJUP adapters | FIRST-03; FIRST-04 | Each department demonstrates tasks without rewriting existing completeness/check states or granting extra authority |
| FIRST-06 | Manual due-date/overdue view, then confirmed working-calendar clock rules | FIRST-03; CORE-07 policy for automated SLA | Assigned due dates remain distinguishable from SLA deadlines; policy examples and pause/extension history agree |
| FIRST-07 | Four-department regression, officer acceptance examples and operating instructions | FIRST-05; applicable FIRST-06 | Required PostgreSQL/CI checks pass; each owner accepts the bounded release and its limitations |

Data contracts should identify task subject, department/unit, assignee, due-date basis, status, action revision and evidence reference. Exact tables, status vocabulary, role grants and event names belong in the reviewed ADR/implementation design; this plan does not invent binding identifiers.

Avoid automatically creating historical tasks from old stages until a migration rule is approved. Do not mirror the application status into task status or mark an application approved when its last task is completed. Create domain events/outbox work only where a confirmed side effect or notification needs durable delivery.

## 11. Gap coverage and tracking

Every gap has one primary phase below. A primary phase owns closure tracking, but preparatory work can begin earlier and compound acceptance can continue later. Dependencies in the source register still apply. The CSV remains the capability inventory; this plan does not relabel implementation status merely by assigning a phase.

| Primary phase | Gap IDs |
|---|---|
| 0 | CORE-01, CORE-15, OPS-08, BGN-07 |
| 1 | CORE-02, CORE-03, CORE-04, CORE-05, CORE-06, OPS-06 |
| 2 | CORE-07, CORE-08, OPS-01, OPS-02, PKM-01, BGN-01, LAND-01, KEJ-01 |
| 3 | CORE-09, CORE-10, CORE-11, CORE-12, CORE-13, CORE-17, CORE-18, PKM-02, PKM-03, BGN-02, BGN-03, KEJ-02, KEJ-03, KEJ-04, LAND-02, LAND-03 |
| 4 | CORE-14, CORE-20, OPS-03, OPS-04, OPS-05, KEJ-05, BGN-04, BGN-05, LAND-04 |
| 5 | CORE-16, CORE-19, OPS-07, BGN-06 |

For each release, record the package/gap ID, confirmed scope, nominated owner, linked ADR/PR, acceptance cases, required checks, operational dependencies and accepted outcome. A completed PR does not close a compound gap until its remaining criteria have been accepted. Split compound rows into child work items without losing the original ID.

Re-plan at each phase exit using actual throughput and policy readiness. Keep one shared-core backlog and four departmental acceptance lists. Escalate unresolved business decisions to their named owner while continuing independent authorised work.

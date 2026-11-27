# Complete departmental record blueprint

Date: 2026-11-18. Status: **Draft for departmental validation**. Scope: Perancang, Bangunan, Kejuruteraan and Landskap, including related internal operations.

Reviewed source baseline: Git HEAD `c92f664`. The working tree was clean at the start of this review. This documentation increment changes no application code or database records.

## 1. Outcome and evidence boundary

Each department uses one iNDECS workspace to register, assess, decide, monitor and retrieve its work. Related departments reuse verified common information through a shared record architecture, while keeping separate assessments, responsibilities and decisions. Staff should be able to reconstruct who did what, when, under which authority, using which document version.

The owner identified the old Building Department system as the benchmark for operational depth. Its functional inventory and database-verification reports were located in `C:/Users/Asyra/Documents/eBangunan`. They were compared with iNDECS routes, models, services, migrations, seeders, feature-test source and current runbooks. See the [legacy comparison and evidence catalogue](legacy-building-comparison.md).

This review did **not** execute the legacy client, query a live legacy database, inspect production configuration or rerun application tests. Legacy counts are historical report findings; test files are evidence of intended coverage, not a fresh pass. No percentage-complete or production-readiness score is inferred.

Evidence rules:

| Label | Meaning |
|---|---|
| Implemented slice | A bounded capability has identifiable code and supporting test source; deployment and departmental acceptance still need verification |
| Partial | Some required behaviour exists, but the complete operational capability does not |
| Storage only | A model/table/column exists; this does not establish a usable form, workflow or approved business rule |
| Not evidenced | No implementation identified in the reviewed routes, services, models, migrations and tests; confirm during detailed discovery |
| Needs confirmation | Meaning, policy, applicability or source evidence remains unresolved |

The [gap register](capability-gap-register.csv) is the authoritative index of this review's work packages. A single row can contain implemented foundations and an outstanding gap. Priorities are proposed delivery priorities, not statutory urgency ratings.

## 2. Boundaries already decided

- **ADR-393:** one PostgreSQL database, shared operational records in `core`; typed departmental extensions in their own schemas. Identity and Laravel infrastructure remain in `public`. An application's ULID joins its departmental extension. Historical/imported schemas remain separate.
- **ADR-212:** departments progress concurrently. Build each shared capability once when a department first needs it; regression-check the other departments.
- **ADR-383:** AIRS is an in-process review subsystem in `app/Airs`, schema `airs`, accessed through `App\Airs\CheckService`. It does not approve applications. LJUP's paid check precedes final handover; do not generalise older submission/payment descriptions over this implemented journey.
- **ADR-392 increment 1:** LJUP recommendations and letter previews are internal, append-only drafts. Official decisions, signature, issuance and applicant delivery remain separate work.
- **ADR-378:** iNDECS/eOSC registers papers for assigned meetings. NADI is the in-meeting application direction; deployment and outcome integration still need design.
- **ADR-375:** E-Plan Submission currently has a direct external chooser link. This is not SSO, status synchronisation or spatial API integration.
- **ADR-391:** MyDigital ID linking/OTP is a default-off local sandbox. It does not prove production identity-provider or downstream SSO readiness.

General rules: no AI-driven state changes; no history overwrite; no department-specific fields on `core.applications`; cross-module effects through domain events. Prospective shared services below do not imply that those services already exist.

## 3. Record hierarchy

```mermaid
flowchart TD
    D[Development case] --> A[Departmental application]
    D --> B[Related departmental applications]
    A --> C[Shared record: parties, site, lots, documents, history]
    A --> E[Department form and assessment]
    A --> F[Submission and assessment cycles]
    A --> G[Decisions, issued artefacts and conditions]
    A --> H[Linked correspondence, tasks and visits]
    O[Standalone department operation] --> H
```

The diagram is the target information structure, not a claim that every relationship is implemented.

1. **Development case:** groups related applications for a development. `DevelopmentCase` and `Application.development_case_id` already exist. Officer-controlled linking, relationship types, provenance and a complete cross-department view remain gaps. Do not auto-link by title, applicant email, lot or legacy file reference.
2. **Application:** an independently referenced departmental process. It owns its workflow, submissions, assessments and outcomes. Several applications can share a development case or historical file.
3. **Cycle/revision:** preserves what was received, checked, returned, amended and accepted. A new document revision must not rewrite the evidence behind an earlier decision. Detailed amendment-versus-new-application rules require each department's approval.
4. **Department operation:** correspondence, task, visit or follow-up that may exist independently and later link to one or more authorised cases. Do not invent a development application to store an unrelated departmental letter.
5. **Completed asset/unit:** a later registry of individual buildings, premises or infrastructure, distinct from an application and from an aggregate unit count. Detailed identifiers, ownership and lifecycle events require design.

## 4. Shared record dictionary

This is the minimum business dictionary. Listed future entities are logical concepts, not approved table names. Fields must have a defined source, editor, validation, unit where applicable, visibility and history policy before coding.

| Record group | Minimum information and relationships | Current foundation / outstanding work |
|---|---|---|
| Application identity | ULID, type, year, reference, title, source channel, external references, related case, phase and amendment relationships | Common identity and one external-reference field exist; alias registry, source provenance and explicit relationships need completion |
| Parties and representation | Applicant, owner, developer, PSP, consultants and authorised representative; organisation identity; role and effective dates; submitted snapshot | Shared parties and submitted snapshots exist; professional verification, representation mandates, replacements and company memberships need confirmation/design |
| Site and land | Address, district, mukim, lots, titles, site area with units, boundary, coordinate system and source | Sites/lots and GIS foundation exist; title detail, authoritative reuse, geometry versioning and applicant-to-formal site completion need work |
| Department particulars | Typed department extension, units, applicable form/rule version, assessor and verified values | Existing extensions vary by type; nullable engineering fields alone are not validated assessments |
| Documents | Checklist version, requirement, file version, original name, checksum, scan status, access, uploader, date, supersession and purpose | Private/versioned documents and checklists exist in bounded workflows; unify release-specific manifests and record coverage |
| Intake/submission | Draft owner, declarations, precheck, payment/waiver evidence, submitted set, acceptance/handover time and missing-document flags | Drafts/precheck shared; paid journey and immutable acceptance proof implemented for LJUP, not all types |
| Assignment and time | Responsible unit/officer, reviewer/approver, assignment history, due dates, working calendar, pauses, extension reason and escalation | Assignee/due-date fields and calendar utilities exist; generic task, delegation and SLA operations remain gaps |
| Technical review | Reviewing department/agency, request, document set, due date, comments, evidence, response revision and disposition | Completeness reviews and LJUP AIRS feedback exist; general technical circulation and parallel departmental assessments need implementation |
| Recommendation | Proposed outcome, reasons, conditions, evidence, preparer and revision | Generic service with LJUP source adapter exists; other departmental sources and approval-stage use remain gaps |
| Meeting | Assigned meeting, paper/version, registration state, outcome provenance, decision authority and return acknowledgement | eOSC registration/papers exist; authoritative NADI outcome contract and application reconciliation remain gaps |
| Financial ledger | Rule/effective date, calculation inputs, assessed items, invoice, paid transaction, receipt, deposit, refund, waiver and reconciliation | LJUP check payment/waiver slice exists with staging gateway; departmental fee engine and finance operations remain gaps |
| Decision and issuance | Delegated power, decision maker, outcome, reasons, conditions, pinned evidence, official reference, signed/approved artefact, issue/delivery time | Internal LJUP draft only; official immutable issuance and authorised transitions remain gaps |
| Conditions and monitoring | Condition owner, due date, evidence, verification, breach, renewal, inspection, completion or closure reason | Department-specific condition text/expiry fields do not establish an operational compliance register |
| Correspondence and file custody | Incoming/outgoing reference, sender/recipient, received/sent dates, subject, attachments, routing; physical file location and acknowledged movement | Document storage can be reused; correspondence register and physical custody workflow not evidenced |
| Audit and retention | Actor, action, before/after values, effective/recorded time, source, correlation, retention rule, legal hold, archive/disposal authority | Append-only stage/audit and selected immutable snapshots exist; full retention/archive/legal-hold workflow needs design |

Shared master data must not overwrite submitted facts. For example, correcting a consultant's present address must not change an already-issued letter's recipient snapshot. A reusable site record also needs a historical representation when it forms decision evidence.

## 5. Department coverage and required depth

| Department | Types in reviewed architecture | Evidenced working slice | Main remaining operational depth |
|---|---|---|---|
| Perancang / JPBD | PKM | Registration, particulars/components, parties/site/lots, versioned uploads, completeness return/resubmission, history | Confirm full PKM variants; fees, planning/agency assessment, recommendations, decisions/letters, approval validity/conditions and monitoring; shared-engine migration |
| Bangunan / JBANG | PB, PBK, PBS, PMT, TEL | Five-family registration; common building particulars; configured document verification/correction; separate historical lookup | Block/floor breakdown, structure/sanitary assessment, SKP issuance, fees/deposits, conditions, CCC, permits/renewals, notices, physical custody, reports and migration |
| Kejuruteraan / JKEJ | PKT, PKP, LJUP | LJUP paid-check/handover, officer findings/profile review, internal recommendation/draft; PKT/PKP typed storage | Full PKT/PKP intake and assessment; parallel PKT assessments with Perancang; LJUP official decisions and post-handover corrections; field inspections and completion/handover |
| Landskap / JLAND | PL | Registration with typed landscape fields; document catalogue, verification and correction transitions | Technical/tree/planting assessment, fees if applicable, recommendations/decisions, condition monitoring, maintenance/defect periods and final acceptance |

These types are the existing baseline, not a claim that the complete service catalogue is known. Departments must identify additional direct services, permits, appeals, extensions and internal processes. Existing active-type configuration and portal allowlists must be checked separately; model/table presence does not activate public intake.

Department-specific information to validate:

- **Perancang:** permission category/type, existing/proposed use, components, density, plot ratio, units/storeys/height, standards and approval validity. Confirm local-policy applicability, amendment/extension rules and any affordable-housing, worker-accommodation, transport or parking particulars against actual forms; do not make them mandatory by inference.
- **Bangunan:** family/subtype, OSC/KM/PS references and Serentak dates; blocks/floors/areas, approved plan types, setbacks, parking, accessibility, OTTV/SPAH, structure/sanitary briefs; conditions, Borang B/G/F and any confirmed F1; permit validity, deposits and telco structures.
- **Kejuruteraan:** PKT levels/cut/fill/slopes/retaining structures/erosion control; PKP catchments/design flow/drain dimensions/reserves/detention/outfall; LJUP lighting declarations, equipment/layout and evidence-backed review. Confirm calculation units and formulas before validation. Keep one PKT application with separate parallel departmental assessments and consolidated JKEJ recommendation/approval.
- **Landskap:** areas by type, existing/retained/proposed trees and species, buffers, recreation, replacement conditions; proposed child inventories for tree locations, planting schedules, inspections and maintenance obligations.

## 6. Department operations

| Operation | Target behaviour | Applicability / evidence |
|---|---|---|
| Correspondence | Register receipt, classify, route, assign, respond, dispatch and retain proof; allow authorised case links | All four; generic register not evidenced |
| Tasks and instructions | Named owner, due date, priority, supporting records, delegation, completion evidence and supervisor acceptance where required | All four; application assignment is a foundation, not a general task service |
| Meetings and actions | Prepare papers, record confirmed outcome provenance, assign actions and track completion | All four; eOSC exists for OSC papers; wider meetings and NADI reconciliation require design |
| Site visits | Request/schedule visit, assign team, capture observations/photos/location, approve report and track follow-up | All four as confirmed; LJUP profile-field review is not a physical site-visit workflow |
| Complaints/referrals/notices | Independent receipt, assessment, linked case, response deadlines and authorised enforcement handover | Legacy Building evidence exists; generic scope and each department's authority need confirmation |
| Physical files | File identity, cabinet/location, borrower, issue/receipt/return events and overdue custody | Legacy Building benchmark; confirm need in each department |
| Reference library | Current forms, guidelines, effective versions, publication scope and retired references | Shared library exists; maintain department-confirmed content |
| Oversight | Open work, overdue actions, case ageing, workload and defined statutory/management returns | Existing list metrics are partial; agree definitions and exclusions before KPI comparisons |
| Assets, attendance, leave, procurement and budgets | Identify existing MBSP system of record; link or integrate where needed | Discovery scope only; no replacement module is assumed |

Internal operations need the same department/district/record permissions as casework. A linked record must never expand access implicitly. Public applicants see only explicitly released information; internal advice, drafts and officer discussions remain protected.

## 7. Record workspace

Preserve the established tab order in `docs/DESIGN-DIRECTION.md`:

`Ringkasan · Butiran · Pemohon & Perunding · Tapak & Lot · Peta · Borang Jabatan · Dokumen · Fi & Bayaran · Pergerakan Fail · Ulasan Teknikal · Tugasan · Mesyuarat · Keputusan · Kelulusan · Permohonan Berkaitan · Garis Masa · Sejarah Audit`

This is the intended record inventory, not evidence that every tab currently works. Place linked correspondence/visits/actions within the applicable record sections and provide department-level registers for independent work. Confirm navigation in a later UI ADR; do not add parallel shells or placeholder controls claiming unavailable services. UI copy remains Bahasa Melayu with existing tokens/classes and accessibility rules.

The summary should answer: what is the application, who owns the next action, what is outstanding, which submission is current, what has been decided, and which related records the officer may see. Distinguish draft, submitted, accepted, under review, decided and issued rather than collapsing them into a single progress indicator.

## 8. Legacy migration and information quality

The legacy system is a functional benchmark, not the target relational design. Its Building rows can represent groups of units; they do not prove individual property identities. Its physical primary key is `PmnID`; `PmnNoSiri` was unique in the observed data, while `PmnNorujukan` repeats. Branch dates affect displayed status before raw `PmnStatus` is considered.

The 22 September 2026 link report records 29.33% of CCC rows matching multiple application rows by file reference; all examined `ULASAN` rows failed exact reference matching; most `NOTIS` rows did too. These findings prohibit assuming a clean parent join. File suffix meanings and parent/amendment lineage must remain unresolved until verified, including where earlier summaries assert more certainty.

Migration work must:

1. Inventory all source tables, attachment stores and approved output templates; document source snapshot/version and extraction time. Resolve the reported 61 database tables versus approximately 33 application-referenced tables by scope.
2. Retain raw source identifiers/reference values, source-system key and transformation version. Use a separate reviewed crosswalk into application ULIDs. Normalised aliases support search; they are not proof of identity.
3. Classify each source child as resolved, ambiguous, orphaned or intentionally retained at file level. Assign an officer to exceptions; never guess a CCC parent or discard unmatched notices/comments.
4. Preserve known event times separately from inferred history. Do not fabricate exact events from null dates, printed-date fields or raw status codes. Keep provenance and confidence for reconstructed events.
5. Extract attachment bytes with checksum/count reconciliation; confirm whether print dates have surviving issued artefacts. A legacy print timestamp alone cannot reconstruct an official signed document.
6. Reconcile source rows, children, money, files, aliases and exception counts. Repeated imports must be idempotent. Test permissions and reconciliation on a restored/anonymised copy.
7. Cut over by approved family/process with a write freeze, final delta, named acceptance and recovery plan covering post-cutover writes. Read-only lookup and scrubbed snapshot loading do not prove live nightly sync or migration completion.

No operational migration is included in preparing this blueprint. Follow retention/records authority before deleting historical tables or media.

## 9. Delivery packages

The [phased implementation plan](phased-implementation-plan.md) expands these packages into build order, release gates, department workstreams and the first implementation backlog. Its phase numbers are delivery stages, distinct from the D0–D5 package identifiers below.

P0 = discovery or correctness prerequisite; P1 = required to finish the initial operational case journey; P2 = subsequent operational depth. Priority is independent of current implementation status.

| Package | Scope and dependency | Exit evidence |
|---|---|---|
| D0: service and evidence inventory | Validate register rows with all four departments; confirm source forms, existing systems, delegation and data owners | Named acceptance officers; agreed service/type catalogue; anonymised valid and exception cases; decisions log |
| D1: shared record completion | D0; relationships/aliases, party/site history, record visibility, document/submission provenance | An authorised officer can reconstruct a case and its evidence across related applications without changing earlier facts |
| D2: work and assessment | D0/D1 as needed; assignments/SLA, technical circulation, parallel assessment, correspondence and visits | Assigned work is attributable; corrections and deadlines are traceable; department assessments cannot overwrite one another |
| D3: financial and official outcomes | Confirmed tariffs/delegation/templates; reuse foundations from D1/D2 | Assessment reconciles to approved examples; authorised decision pins evidence; issuance/delivery retry without duplicate references |
| D4: post-approval and migration | Relevant D3 capabilities; notices, conditions, permits, CCC, maintenance and unit lifecycle | Complete and exception cases reach valid closure; legacy rows/files and unresolved links accounted for; recovery rehearsed |
| D5: oversight and rollout | Confirm report definitions; acceptance of applicable packages | Reports reconcile to records; four departmental owners accept applicable journeys; operational support and restore evidence recorded |

Run workstreams concurrently; one department's full completion does not gate another's start. Build reusable services under one shared backlog, then add department configuration/adapters. Estimates follow D0; no calendar commitment can be supported by this review.

## 10. Acceptance cases and definition of complete

| Case | Minimum demonstration |
|---|---|
| Shared development | Link PKM, PB, an engineering application and PL with evidence/permissions; unrelated same-lot application is not auto-linked |
| Historical integrity | Consultant/site/document change leaves the previous accepted set, recommendation and issued artefact unchanged |
| Perancang | Registration through technical review, amendment, authorised outcome and applicable approval conditions/expiry |
| Bangunan PB | Multi-block/floor application through fees, reviews, decision, SKP issuance, start-work record and applicable CCC/closure |
| Bangunan permit | PBS/PMT/TEL as applicable through approval, validity, renewal/expiry and deposit/refund handling |
| Engineering PKT | One application, separate JKEJ/Perancang assessments, amendments, consolidated recommendation and authorised JKEJ outcome |
| Engineering LJUP | Paid/waived check, one amendment/two-check limits, missing-document handling, handover, internal recommendation and separately authorised official outcome |
| Landscape | PL assessment through approved planting/conditions, relevant site inspections, maintenance completion and closure |
| Department operation | Independent incoming letter generates a task/visit, then links to a case; response and completion evidence remain retrievable |
| Denied access | Public/other department/district/role cannot view or mutate restricted records, linked files, internal drafts or audit history |
| Failure/concurrency | Stale saves and duplicate payments/issuance are safe; interrupted rendering/delivery can recover; audit failure rolls back state change |
| Migration/reporting | Ambiguous legacy parent stays unresolved; import rerun creates no duplicates; money/files/counts and reports reconcile |

A department is complete for an agreed release when every in-scope service has a verified end-to-end path, exceptions and authorised decisions, searchable records and documents, applicable post-approval handling, accepted reports, a migration/recovery plan and officer acceptance. Operational spreadsheets required to bridge missing workflow must be listed and retired or explicitly retained with a reason. Shared storage or a passing test suite alone does not meet this definition.

## 11. Decisions and officer confirmations to obtain

| Decision | Proposed accountable party | Required before |
|---|---|---|
| Full service catalogue, variants and release boundary | Each department head / nominated product owner | D0 exit |
| Application versus amendment/phase/renewal and case-linking rules | Four product owners and records lead | D1 design |
| Party/site authority, correction history and visibility | Department owners, records lead and BTM | D1 implementation |
| Task routing, delegation, SLA durations, pauses and working calendars | Department supervisors | D2 configuration |
| Tariffs, effective dates, receipts, deposits/refunds, waivers and gateway | Department owners and Kewangan | D3 finance |
| Approval powers, separation of duties, outcomes, letter templates/references/signatures | Department heads / delegated approving officers | D3 official issuance |
| NADI outcome authority, versioning and acknowledgement | OSC/NADI owners | Meeting integration |
| CCC/F1, SKP6, Buku Panduan and legacy payment-status meanings | Bangunan owner with Kewangan where relevant | Relevant migration/issuance |
| Inspection, maintenance, renewal and closure obligations | Respective department owners | D4 |
| Existing operations systems, retention, legal hold and historical disposal | BTM, records lead and department owners | Relevant scope/cutover |

The blueprint is ready for structured review now; these confirmations refine the implementation scope without preventing independent documentation or reusable foundation work.

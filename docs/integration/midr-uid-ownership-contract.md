# iNDECS–MIDR UID ownership contract

Version: **0.1.0**. Prepared: **24 November 2026**.

Status: **Owner has agreed the architectural direction; detailed exchange contract prepared for joint technical review.** This document authorises no database migration, UID issuance, cross-system data write or production activation. PostgreSQL development remains unchanged. MIDR Q-101 and proposed DEC-036 require a corresponding decision in MIDR before implementation; this iNDECS document does not amend that repository's decision log.

## 1. Service boundary

MIDR is a logically independent register backend with UID issuance/resolution, source crosswalks, entity relationships, matching review and authorised publication. Its intended PHP/Laravel application, workers and API are recorded in MIDR DEC-001 and Phase 6 tasks. Existing SQL migrations and Python pipelines provide a development foundation; this review does not establish an implemented production API or officer review application.

iNDECS owns development-control intake, application records, evidence, workflow, assignments, payments/clearance under its finance contracts, official decisions and letters. MIDR receives authorised identity/reference projections and links to those records. MIDR has no authority to change an iNDECS application's workflow or outcome.

MIDR should have a steward-facing interface for identity conflicts, source lineage and relationship review. Routine applicant/officer processing remains in iNDECS. Separate backend ownership does not require a separate physical server during development. Existing shared database hosting is retained while migration ownership and least-privilege access are designed.

## 2. Authority matrix

| Concern | Authority | Consumer responsibility |
|---|---|---|
| Council Master ID issuance, retirement and resolution | MIDR | iNDECS stores the returned reference and mapping history; never duplicates the generator |
| Application ULID, departmental reference and version | iNDECS | MIDR retains them as namespaced native identifiers |
| Application facts, workflow and authorised outcomes | iNDECS | MIDR maps released source state for its read model; never independently derives current iNDECS outcomes |
| Legacy source facts before accepted cutover | Existing authoritative source | Both retain physical source keys and provenance; cutover has an explicit authority/effective date |
| Identity-match review | MIDR steward with relevant departmental/source evidence | iNDECS protects existing local identities and snapshots; conflicts stay unresolved |
| LOT/BLD/UNT council identities | Recommended MIDR authority, subject to recording Q-101/DEC-036 decision | iNDECS retains local keys and typed subject associations |
| Application-site declaration and case grouping | iNDECS | Distinct from cadastral parcel identity and a council-wide project definition |
| Official parcel identifiers/codes | Confirmed land-data custodian | MIDR references the authoritative identifier/version; UPI remains distinct from LOT Master ID |
| Finance settlement | Authoritative finance system via agreed iNDECS contract | UID association or an extracted amount never proves payment |
| Approved code-list definitions | Named domain custodian; MIDR distributes agreed shared domains | Retain aliases/raw values and source/version; no duplicate locally invented official codes |

Each API/projected dataset must document authority at field level. Neither hosting nor a matching UID transfers data ownership. MIDR departmental verification, source-link confirmation, application status and geometry quality remain separate states.

## 3. Identity invariants

1. Every operational application retains its existing iNDECS primary key/reference. Its MIDR identity is entity type `PMH` using the accepted `MBSP-<TYPE>-<8 digits>` format.
2. Different applications have different PMHs. A shared parcel, address, developer or file number alone is insufficient evidence of the same application.
3. An application migrated from a legacy source reuses its confirmed PMH after a reviewed native-key crosswalk. It does not receive another identity solely because its source system changed.
4. Current confirmed application mapping is unique per iNDECS application and registry environment. A PMH mapped to multiple current iNDECS applications is a review conflict until duplicate/amendment identity is resolved.
5. Source identity includes registry environment, source system, dataset/key namespace and stable native key. Batch record IDs and import-file row positions are provenance, not lifetime identity. ArcGIS OBJECTID stability must be verified per dataset/version.
6. Reference entities receive their own IDs. Documents, revisions, findings, payments and other events keep native identities and link to their subjects. Sites can concern several LOT/BLD entities; no single site UID is assumed.
7. Production Master IDs are immutable and never recycled. Retirements, duplicate merges, splits/rebuilds and mapping corrections preserve prior references, evidence and attributed history. Development IDs are never promoted to production by copying database state without an approved cutover.

## 4. Proposed exchange envelope

No URLs or request examples here describe implemented endpoints. OpenAPI design follows the review gate.

| Contract datum | Requirement |
|---|---|
| Contract version and registry namespace | Explicit on requests/responses; development/test/production isolated |
| Entity type | `PMH` for application bridge |
| Source system and key namespace | Registered stable codes; avoid environment-specific names embedded in entity identity |
| Native application key | iNDECS ULID; source issuer is iNDECS |
| Legacy aliases | Namespaced original physical keys, evidence and source version; no identity by bare reference text |
| Source revision | Monotonic within a declared source/key stream; historical backfills preserve provenance |
| Idempotency/correlation | Stable operation key and trace ID; repeated/concurrent requests resolve consistently |
| Outcome | Resolved, candidate, conflict, pending, rejected or unavailable; explicit distinction between a new identity and an existing match |
| Master identity | Returned MIDR namespace, Master ID, entity type and lifecycle state; requested historical ID and successor remain distinguishable |
| Review provenance | Method/rule version, source evidence, reviewer/time/reason where applicable |
| Minimal projection | Approved reference/type/department/state and required relationship evidence only; personal/financial fields excluded unless explicitly required and authorised |

MIDR must return a conflict for an idempotency key reused with incompatible identity content. Stale revisions cannot overwrite newer accepted projections. Verify actual resolver/source-key uniqueness; current MIDR batch-scoped source records alone do not satisfy this requirement.

## 5. Delivery and outage rules

iNDECS commits local registration/history with a durable outbound item in one local transaction. A worker resolves/registers the entity through the MIDR service boundary and records the reply in iNDECS. This outbox/bridge remains proposed implementation. No distributed transaction or direct write into another system's owned tables is assumed, even on the shared development database.

Use at-least-once delivery with idempotent processing, bounded retry/backoff, visible pending/conflict states and reconciliation. MIDR outage leaves authorised local application work available; no fake UID, forced submission failure or automatic workflow change. A MIDR response alone cannot confirm approval, payment or a speculative parcel association.

API/service authorisation is scoped by operation and data subject. A known UID is not proof of access. Source reads, exports and cross-system traversal must enforce departmental/district/record/field permissions. Protect credentials and logs; retain no unnecessary personal identifiers in reconciliation outputs.

## 6. Review and activation gates

Before application bridge implementation:

- Reconcile MIDR/iNDECS authority decisions and catalogue/schema migration ownership; name the responsible service/data custodians.
- Complete the [read-only application crosswalk review](../data-governance/application-crosswalk-review.md), including PKM grouping conflicts, legacy migration aliases and unmatched cases.
- Agree stable source-key/idempotency semantics, lifecycle corrections, minimum payload, access rules and environment isolation.
- Review additive schema/API design and failure behaviour; retain PostgreSQL and existing records/history.

Before any activation: verify supported MIDR operations; test concurrent/replayed/stale requests and outage recovery; prove denied access; rehearse migration/rollback/reconciliation; obtain named departmental and BTM acceptance. Contract agreement alone does not satisfy those gates.

Sources: [UID proposal](../data-governance/midr-uid-proposal.md), MIDR DEC-032–043/Q-101, core/source-link DDL and Phase 6 API plan referenced there. This contract remains database-engine independent.

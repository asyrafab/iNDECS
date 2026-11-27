# MIDR and iNDECS: proposed UID and relationship contract

Prepared 24 November 2026. Status: **recommendation for design review; not an approved integration ADR or implemented API**. Keep the existing PostgreSQL development setup. MIDR source files were read only; this proposal changes neither database nor MIDR decisions.

## Recommendation

**MIDR issues the council-wide identity of reference entities. iNDECS retains its own operational keys and records verified links to those identities. Typed, evidenced and dated relationships connect distinct entities.**

This implements the intent already accepted in MIDR DEC-032/033/034, rather than introducing another UID scheme. Retain iNDECS application ULIDs, native references and histories. Extend the accepted application bridge to parcel/building/unit identities through a reviewed contract addressing MIDR Q-101 and proposed DEC-036. Do not treat DEC-036 as already accepted or the relevant API as already built.

One development can involve several applications, parcels, buildings and units. They must be related, not assigned one shared identity. Every business record remains addressable using its existing local key; an event, finding or payment generally references the entity it concerns instead of receiving a new MIDR Master ID. A MIDR identifier neither proves a record's accuracy nor grants access.

## What MIDR already establishes

Read on 24 November 2026 from `C:/Users/Asyra/Documents/MIDR`:

| Evidence | Established direction | Implication for this review |
|---|---|---|
| `README.md`, registry design, DEC-006/008 | Universal entity register; reference entities receive IDs; events retain native identity and reference entities | Use MIDR beyond buildings, but do not create a master entity for every database row |
| DEC-024/033 | Every application is a `PMH`; native iNDECS ULID/reference maps to a permanent Master ID | Same application has one PMH across legacy and iNDECS records; different applications retain distinct PMHs |
| DEC-032 | iNDECS owns development-control registration, workflow and decisions; MIDR reads through a versioned API | MIDR application tables are a cross-reference/read model, not a competing officer workflow |
| DEC-034 | iNDECS development cases own workflow/path planning; MIDR stores evidenced relationships | Preserve development-case grouping; do not reconstruct workflow from a GIS adjacency graph |
| DEC-035/042 | Shared type/department aliases; official department codes and parent-scoped UPI locality domains retained | Reuse and verify `catalogue.*`; do not introduce duplicate codelists |
| DEC-036, Q-101 | MIDR ownership of LOT/BLD/UNT IDs and exchange method remain proposed/open | This document recommends resolving that boundary, not silently changing an accepted decision |
| DEC-039/043 | Unchecked records and approximate PKM points remain distinct from verified formal evidence | Identifier issuance, link verification, departmental data approval and geometry confidence are separate states |
| `db/migrations/0002_core_registry.sql` | Master ID generator, immutable master identity, source links/review, retirement and audit | Reuse MIDR's authority; do not duplicate its counter in iNDECS |
| `db/migrations/0004_core_geometry_relationship.sql` | Typed relationship constraints and role-based geometry versions | Reuse the logical model after defining ownership/review state for new relationship types |
| `STATUS.md`, `MASTER_PLAN.md` | Legacy PMH loading is evidenced; LOT register and exchange/API work remain unfinished | Existing SQL is a foundation, not proof of a production-ready registry service |
| README/status test log | Local MIDR shares the development `iNDECS` database; core/catalogue/application objects explain the prior review's additional structures | Shared local storage does not authorise cross-system writes or prove deployment boundaries are settled |

The current status block is dated 20 October; the test log has a later 27 October entry. Treat those as dated evidence, not a fresh execution report. No MIDR tests, pipeline, source extract, reset or migration was run in this review. No raw data or credentials were opened.

MIDR's original Oracle decision was superseded by DEC-037; the recent Oracle discussion in this chat is an evaluation, not a replacement decision. UID semantics and exchange contracts should survive a future database-engine change.

## Identity layers

| Layer | Example (illustrative only) | Purpose | Issuer |
|---|---|---|---|
| Local operational key | iNDECS application ULID | Fast, reliable internal relations and workflow | iNDECS |
| Business reference | `PKM/2026/00001` | Officer-facing reference; separate namespace per source/type | Authoritative application system |
| Council Master ID | `MBSP-PMH-00000001` | Same application recognised across systems | MIDR |
| Other reference entity | `MBSP-LOT-00000001`, `MBSP-BLD-00000001`, `MBSP-UNT-00000001` | Distinct parcel, physical building and unit identities | MIDR, after applicable registry/rules are ready |
| Source identifier | Legacy physical primary key, cadastral UPI, Harta AUID | Resolve original source evidence through a namespaced crosswalk | Source system/custodian |
| Event/revision key | Document revision ID, payment transaction ID, inspection ID | Identify the event/revision and link it to applications/entities | Owning system |

No IDs above have been issued by this proposal. UPI, AUID, building Master ID, property unit ID, application ULID and PMH ID are different concepts. An AUID's exact entity meaning needs the source owner's mapping; do not assume it is always a unit. An address match or identical owner is not identity proof.

## Target relationship model

```mermaid
flowchart LR
    CASE["iNDECS development case"] -->|groups| PMH1["PKM application · own PMH"]
    CASE -->|groups| PMH2["Building application · own PMH"]
    CASE -->|groups| PMH3["Engineering / PL application · own PMH"]
    PMH1 -->|concerns| LOT["Parcel · LOT Master ID"]
    PMH2 -->|concerns| LOT
    PMH3 -->|concerns| LOT
    BLD["Physical building · BLD Master ID"] -->|situated on| LOT
    UNT["Unit · UNT Master ID"] -->|within| BLD
    PRM["Operating premise · later PRM entity"] -->|occupies| UNT
    LIC["Licensing record · native ID"] -.->|verified subject link| PRM
    FIN["Finance record · native transaction ID"] -.->|typed account / charge / payment link| PMH2
```

This is a proposed conceptual graph; labels are not invented official relationship codes. Multiple parcels/buildings/units are allowed. One footprint does not establish individual strata units. Premises are a later MIDR type; licensing and finance connectors are not implemented by this drawing. Finance can concern other subjects besides applications, but each link must specify its meaning and authority.

Prefer questions such as: "show applications concerning this parcel", "show the approved evidence concerning this building", and "show the finance-confirmed payments for this application". These queries traverse authorised relationships and pinned source evidence; they do not infer approval or settlement from proximity.

## First integration slice: application identity bridge

Propose an iNDECS-owned **application-to-MIDR mapping**, with a real FK to `core.applications.id`. Physical table/field names require an integration ADR. A blanket polymorphic table with unchecked table-name/row-ID pairs should not replace referential integrity.

| Proposed field/concept | Meaning |
|---|---|
| Application ID | Existing iNDECS ULID; not replaced |
| MIDR namespace/environment and Master ID | Registry identity, explicitly isolated between development/test/production |
| Entity type | Must be `PMH` for an application mapping |
| Link state | Pending/candidate/confirmed/rejected/superseded; separate from application and departmental verification status |
| Source keys / migration crosswalk | Original legacy system, dataset and stable row key, plus iNDECS native key |
| Evidence and resolution method | Why both records represent the same application; source/version and rule version |
| Reviewer / decision time / reason | Attributed review where required; machine-confirmed identity must have approved deterministic rules |
| Revision / effective history | Prior mappings retained; stale updates rejected; conflicting mappings sent to review |
| Sync metadata | Last successful receipt/source revision, correlation/idempotency key, last failure and retry status |

Constraint intent: at most one current confirmed PMH per iNDECS application per registry environment, and no two distinct current iNDECS applications share a confirmed PMH without an explicit duplicate/merge resolution. A PMH may retain several legacy source keys and their revisions. Do not apply a blanket one-to-one constraint to lot/building/site associations: their cardinalities differ.

The link can be displayed alongside the existing officer reference. It must never be used as an access credential or exposed together with sensitive cross-system data without record/field permissions. Dictionary sensitivity classification remains part of DG-01/03/13.

## Exchange and failure behaviour

1. iNDECS saves its authorised registration and history atomically with a local durable integration event/outbox item. The outbox is proposed; reuse an existing suitable event facility only after verifying it.
2. A worker asks MIDR to resolve the stable namespaced source key. If new, MIDR issues a PMH through its own concurrency-safe authority. Use a stable request idempotency key; a retry must return the same entity.
3. For a migrated record, resolve its reviewed legacy crosswalk first. Add the iNDECS native key to the existing PMH rather than minting a second identity. References shared by several legacy rows are candidates, not a unique join key.
4. iNDECS records the confirmed response/history in its own mapping; MIDR receives only the approved application projection and source revision. MIDR never directly updates operational application tables.
5. Offline MIDR leaves registration available with `pending` identity-link status. Retry later; no fabricated Master ID and no workflow advancement caused by sync completion. No unreviewed synchronous hard dependency for routine registration.
6. Delivery is at least once, with idempotent consumers, deduplication and reconciliation. Reject stale source revisions, record conflicts and preserve history. API authentication, field minimisation and cross-department scope apply even on a shared development database.

These are proposed capabilities, not existing endpoints. MIDR's planned resolve/master API tasks provide a starting point, but actual supported operations and source-key uniqueness must be verified before implementation. The current `source_record` identity is batch-scoped: it alone is insufficient as a lifetime integration idempotency key. Add/reuse a stable source-key resolver contract without discarding immutable batch provenance.

## Parcels, buildings, sites and later entities

- **Parcels next:** retain local lot keys and original lot declarations. Link to verified MIDR LOT identities through variant-aware UPI/source crosswalks. Missing LOT register coverage produces a pending/candidate association, not a guessed entity.
- **Buildings/units:** use MIDR-issued BLD/UNT identities when registries are ready; retain local operational child keys. Avoid another council-wide `UB-...` scheme. No assignment of separate physical-unit IDs from an aggregate count alone.
- **Sites:** an application site can span parcels and proposed/existing buildings. Do not populate a single site Master ID with a LOT or BLD ID just because that field is convenient. Use typed associations. Introduce an independent site entity only if there is an approved durable cross-system identity need; it is not an established pilot entity type.
- **Development cases/projects:** retain iNDECS case identity and ownership. A future MIDR project identity needs an explicit semantic/crosswalk decision; a case is not automatically the same thing as a capital project.
- **People/organisations:** the current MIDR pilot stores parties as written and has not established a council-wide person/organisation entity type in the reviewed catalogue design. First resolve identifier schemes, privacy and stewardship; do not invent a production party Master ID prefix or use a raw identity number as a universal key.
- **Premises/licensing/finance:** join through the correct verified subject identities and source contracts after pilot entities are proven. A licence, account, assessment unit, operating premise and physical building must not be conflated.

## Permanent IDs and lifecycle

MIDR's accepted format is `MBSP-<TYPE>-<8 digits>`; retain it pending any separately justified capacity/version decision. IDs must never encode mutable department, address, owner, approval status or database location. Production IDs cannot be recycled or reissued after resets. MIDR's status log records development ID reissuance during rebuilds: isolate environments and never promote those development IDs as permanent production identities.

Keep retired IDs resolvable. A duplicate merge, mistaken match correction, physical split, amalgamation, demolition and rebuild are different events. MIDR already provides retirement/merge/predecessor concepts; confirm specific lifecycle rules and review authority for each entity type. Preserve original source mappings and transaction subjects when a current successor is returned. Changing a mapping appends attributed history rather than silently rewriting accepted evidence.

## Relationship safeguards still needed

The reviewed `core.source_link` has candidate/confirmed/rejected/superseded states; `core.relationship` has type constraints, evidence and confidence, but no equivalent explicit review-state/reviewer fields. Propose either extending relationship review provenance or publishing only relationships backed by an attributed confirmed decision. Do not treat a numeric confidence as departmental approval.

Geometry must retain role and source: approximate point, lot proxy, submitted boundary and approved boundary are not interchangeable. The earlier review's `geometry_columns` snapshot reports POINT for `core.geometry_version.geom`, while MIDR migration 0004 declares generic Geometry and migration 0013 adds only a role-specific POINT check. Inspect actual PostgreSQL typmod/constraints and view inference before concluding that storage only accepts points or proposing any geometry alteration. Treat this as a reconciliation item, not an automatic migration.

Even though local schemas share a database, maintain logical service ownership and separate migration tooling. No distributed transaction or direct cross-system FK is assumed for deployment. Coordinate schema ownership and grants before production; a future hosting/database choice should not change UID meanings.

## Recommended sequence and completion gates

| Slice | Deliverable | Acceptance evidence |
|---|---|---|
| 0 | Joint identity/authority ADR resolving Q-101 scope; iNDECS versus MIDR object ownership; source namespaces and environment boundary | Application PMH remains accepted; proposed LOT/BLD/UNT boundary explicitly decided; no duplicate registry/codelist |
| 1 | Read-only application crosswalk rehearsal for a bounded sample of existing PKM, Building and PKT/PKP records | Stable reviewed legacy keys resolve to existing PMHs; ambiguity remains unresolved; no new production IDs or business writes |
| 2 | Application bridge plus idempotent MIDR resolve/register and durable retry/reconciliation | Repeated and concurrent requests yield one PMH; outage permits local registration; replay/out-of-order events cannot overwrite newer data; denied access tested |
| 3 | LOT registry/crosswalk and explicit application-site-parcel relationships | Multi-lot/multi-site and old/temporary/split parcel cases correct; no lot-number-only merge |
| 4 | BLD/UNT links and spatial/evidence lifecycle | Same-building alteration versus rebuild/split handled with history; count-only groups do not become invented units |
| Later | Agreed person/organisation, premise, licensing, finance and asset relationships | Entity-specific owners, privacy and source authority confirmed; authorised traversal demonstrated |

**Next concrete action recommended:** write the joint UID/authority ADR and a read-only crosswalk rehearsal specification before implementing new UID columns or API calls. In the schema programme, settle this authority boundary before the area-unit correction; then verify/reuse MIDR's existing `catalogue.area_unit` and locality domains. Dictionary mappings and DDSA/GIS validation continue alongside that work.

## Effect on the previous review

DG-17's previously unknown extra registry structures are now attributable to the MIDR project through matching DDL and its consolidation notes. Custodian sign-off and actual integration readiness remain open; ownership discovery is progressed, not fully accepted. DG-02/05/06/12 should reuse MIDR's existing reference/identity framework where agreed, rather than introduce parallel tables. DG-03 still needs a typed party-identifier design. DG-07/09 still need geometry/metadata reconciliation. No gap is closed solely because a design file exists.

## Source files

All MIDR paths below are read-only source references outside the iNDECS workspace; this proposal deliberately does not edit MIDR's decision/status/task files.

- [MIDR decisions](C:/Users/Asyra/Documents/MIDR/DECISION_LOG.md), especially DEC-008 and DEC-032–043.
- [Open questions](C:/Users/Asyra/Documents/MIDR/docs/OPEN_QUESTIONS.md), especially Q-101.
- [Registry design](C:/Users/Asyra/Documents/MIDR/docs/specs/2026-10-09-midr-registry-design.md).
- [Application design](C:/Users/Asyra/Documents/MIDR/docs/specs/2026-10-19-midr-application-domain-design.md); read its update notes and later decisions before historical intent sections.
- [Reference domains](C:/Users/Asyra/Documents/MIDR/docs/specs/2026-10-19-system-reference-domains.md).
- [Core identity DDL](C:/Users/Asyra/Documents/MIDR/db/migrations/0002_core_registry.sql), [geometry/relationship DDL](C:/Users/Asyra/Documents/MIDR/db/migrations/0004_core_geometry_relationship.sql), [point-role DDL](C:/Users/Asyra/Documents/MIDR/db/migrations/0013_point_geometry.sql).
- [MIDR status](C:/Users/Asyra/Documents/MIDR/STATUS.md), [plan](C:/Users/Asyra/Documents/MIDR/MASTER_PLAN.md), [local setup/consolidation notes](C:/Users/Asyra/Documents/MIDR/README.md).

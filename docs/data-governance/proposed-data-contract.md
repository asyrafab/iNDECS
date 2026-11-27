# Proposed common data contract

Status: **discussion proposal, 24 November 2026**. This is a logical model and dictionary extension, not a migration or instruction to create tables. Reuse/reconcile existing `catalogue`, `application` and master/source structures before choosing physical names (DG-17). Keep PostgreSQL.

## Existing operational relationships to retain

```mermaid
erDiagram
    DEVELOPMENT_CASE ||--o{ APPLICATION : groups
    APPLICATION ||--o{ APPLICATION_PARTY : records
    PARTY ||--o{ APPLICATION_PARTY : identifies
    APPLICATION ||--o{ APPLICATION_SITE : locates
    SITE ||--o{ APPLICATION_SITE : links
    APPLICATION ||--o{ APPLICATION_LOT : references
    LOT ||--o{ APPLICATION_LOT : links
    APPLICATION ||--o| PKM_EXTENSION : has
    APPLICATION ||--o| BUILDING_EXTENSION : has
    APPLICATION ||--o| PKT_EXTENSION : has
    APPLICATION ||--o| PKP_EXTENSION : has
    APPLICATION ||--o| LJUP_EXTENSION : has
    APPLICATION ||--o| PL_EXTENSION : has
    APPLICATION ||--o{ DOCUMENT_REVISION : retains
    APPLICATION ||--o{ STAGE_HISTORY : records
```

This is a simplified representation, not full FK documentation. Extension type guards restrict which extension applies. Application sites/lots are separate application associations; no direct site-lot edge is asserted. The additional master-linked register is deliberately not drawn as an established link: its connection to operational application ULIDs is not verified. See `constraints.csv` for physical FK definitions.

## Shared concepts and candidate additions

| Concept | Current physical representation | Proposed logical contract / additions | Authority and acceptance |
|---|---|---|---|
| Application | `core.applications` ULID, type, department, reference, stage/status, row version | Retain stable ULID; separate source-system key/reference, case grouping and service type. Local reference namespaces remain explicit. | MBSP core owner; no new national application-ID format assumed |
| Person / organisation | `core.parties.party_type,name,registration_number` | Name semantics depend on party type; typed identifier list with scheme, issuer, original, normalised value, verification source/time and effective history. Support SSM old/new aliases. | BTM/JPN/SSM reference definitions; verify current formats; deduplicate only on reviewed qualified identifiers |
| Submitted party facts | `core.application_parties.submitted_snapshot` | Preserve exact role, name, contact and identifier assertion at submission/version; corrections append a new assertion instead of rewriting earlier acceptance evidence. | Department/records custodian |
| Address / contact | Party address/phone/e-mail; site development address | Optional structured address lines, locality, domestic postcode, country, purpose/type and source; original full text retained. Telephone subtype, original value, normalised number and extension. | DDSA verified context-specific entry and MBSP contact policy; no mandatory personal-data expansion by default |
| Administrative locality | Site/lot state, district, mukim, section text; `catalogue.upi_*` | Parent-scoped code + official label + source/version/validity; distinguish land administration, PBT, access district and electoral boundaries. | Confirm land-code custodian; preserve user district grants |
| Parcel | `core.lots`; cadastral source identifiers; `application.application_lot` | Parcel identity separated from application declaration; UPI scheme/variant, code components, temporal identity and source crosswalk. PT/temporary/old lot keeps original text and unresolved status. | PGN/land custodian; reviewed crosswalk; no lot-only auto-merges |
| Site versus parcel | Application-site and application-lot pivots | Define optional reviewed site-to-parcel membership with evidence and effective history; allow one site across several parcels and multiple sites per application. | Department/GIS custodians; validate multi-site examples before schema choice |
| Measurement | Decimal values plus some unit fields/suffixes | Measure kind, original value/unit, canonical value/unit, basis, source, conversion/version and rounding. Distinguish declared/survey/calculated/approved values and per-unit/aggregate quantities. | Department-specific sign-off; shared unit catalogue |
| Geometry | Site point/boundary; layer features; master geometry versions | Explicit role, source CRS and native geometry, transformed geometry, transformation/version, quality and verification. Never substitute centroid for submitted point without a new assertion. | GIS custodian; exact CRS/datum/epoch where relevant |
| GIS feature classification | Layer ID and JSON attributes | Reviewed per-layer feature/attribute schema and versioned MS 1759 crosswalk; unknown/unmapped values explicit. No feature code is assigned by this proposal. | PGN references + MBSP GIS custodian |
| GIS dataset metadata | GIS snapshots, source/import metadata | Reuse snapshot identity; attach custodian, source date/version, extent, CRS, quality/accuracy, lineage, access/use terms and metadata-profile version. | Confirm current MGMS profile and source licensing |
| Calendar date / instant | `date`, `timestamp`, `timestamptz`; master event precision | Exact dates separate from instants; UTC instants with Malaysian display; source timezone and date precision retained for historical imports. | BTM/records owner; no guessed timestamp conversion |
| Financial fact | Check amount in sen, extracted decimals, source payment register | Explicit currency and scale; fee/deposit/charge type; declared/assessed/settled/refunded state; authoritative finance transaction/reference and idempotency. | Kewangan confirms source of settlement, tariffs and reconciliation contract |
| Evidence / derived assertion | Versioned documents, hashes, AIRS findings, brief payloads | Schema-versioned assertion with subject/field/value/unit, source document revision/hash/page, extraction method, reviewer/disposition and supersession. Promote through reviewed service with history. | Officer decides; AI/extraction is not official confirmation |
| Controlled vocabulary | Operational enums/catalogues plus additional `catalogue.*` | Namespaced list, code, BM label, definition, custodian, authoritative source/version, validity and replacement mapping. Preserve raw unknown code. | Owner acceptance before reuse; do not create duplicate catalogues |

## Department measure decisions before validation

| Department/type | Current fields needing decisions | Proposed starting position, subject to confirmation |
|---|---|---|
| Perancang PKM | `density`, `building_height`, `floor_area`, sqft/sqm pairs, zoning and planning category | Confirm density denominator (units/hectare versus units/acre), building-height reference, net/gross and component/total semantics. Preserve original text and source units. Plot ratio is dimensionless but its numerator/denominator basis needs definition. |
| Bangunan PB/PBK/PBS/PMT/TEL | `gross_floor_area`, category/use, units/storeys and draft `floor_area` | Confirm m² as candidate canonical area; define basement/mezzanine and aggregate conventions. Repeatable blocks/floors are a separate scope decision; legacy group counts do not establish individual units. |
| Engineering PKT | `existing_level`, `platform_level`, `cut_volume`, `fill_volume`, `slope_gradient` | Candidate length metres and volume m³; confirm vertical datum, measurement/design basis, and whether slope is percent, ratio or angle. These are not approved assumptions. |
| Engineering PKP | `catchment_area`, `design_flow_rate`, drain dimensions/reserve, detention and outfall | Confirm area unit, m³/s versus L/s, metres and m³, design assumptions and repeatable drain/outfall structure. No automatic conversion until confirmed. |
| Engineering LJUP | `lighting_types` on draft/application/paid journey | Keep three contexts distinct; define vocabulary/version and immutable paid-check declaration. Equipment/layout details remain confirmed-scope work. |
| Landskap PL | area totals, tree counts, species text and maintenance conditions | Confirm area units, count categories and temporal basis; agree per-tree IDs/species catalogue/locations only where the accepted service needs them. |

## Proposed correction mechanics

1. Inventory values and unresolved exceptions on a controlled copy; keep row identifiers and sensitive values out of public review artefacts.
2. Approve the element definition, reference version, conversion and authority. A DDSA entry with an apparent older format goes into an exception register and is referred to the custodian; do not silently claim compliance.
3. Add fields/crosswalks or shared adapters in bounded PRs. Backfill only deterministic conversions with source retention; queue ambiguous identity/parcel matches for review.
4. Compare old/new outputs and preserve accepted submissions, document hashes, party/site snapshots, audit and workflow state. Add constraints after reconciliation, not before existing exceptions are understood.
5. Reconcile migration replay against the metadata fingerprint on isolated PostgreSQL; test all four departments and record owner acceptance.

The next proposed implementation is a shared area-unit contract because the inconsistency is directly evidenced and crosses intake/import/export paths. Its physical design still depends on confirming whether the existing `catalogue.area_unit` is owned and maintained by iNDECS or another register.

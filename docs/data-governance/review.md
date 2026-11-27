# Malaysian government data alignment: schema review

Prepared 24 November 2026. **Proposal for review, not implementation authorisation.** PostgreSQL/PostGIS remains the development platform.

## Finding

The operational architecture is a useful foundation: shared `core.applications`, parties, sites, lots, documents and history, with typed department extensions keyed by the core application ULID. Preserve it. The immediate need is to standardise meanings, identifiers, units, controlled codes and source authority, then make the physical schema and application writers enforce that contract consistently.

There is no demonstrated DDSA/MS 1759 compliance baseline. This review supplies an inventory and initial mappings, with uncertainty stated per field. It does not recommend renaming every table, replacing ULIDs or adopting another database engine.

**MIDR follow-up, 24 November:** the additional master/catalogue structures are attributable to the MIDR project through its DDL and local-consolidation notes. [The UID proposal](midr-uid-proposal.md) explains accepted application identity decisions, unresolved Q-101 scope and a revised build order. The original metadata findings below remain the capture baseline, with that follow-up refining ownership discovery.

## Evidence and scope

Read-only metadata was collected from the existing configured development connection using [the collector](../../scripts/schema-review.php). The transaction used `SET TRANSACTION READ ONLY` and was rolled back. No application rows, documents, catalogue values, personal data or finance data were read. Business-record incidence, duplicates and malformed values therefore remain unknown; schema weaknesses below are not claims that every record is wrong.

| Schema | Tables | Columns | Interpretation |
|---|---:|---:|---|
| core | 76 | 733 | Operational core plus additional master/import structures |
| perancang | 8 | 180 | PKM particulars, components and newly extracted brief records |
| bangunan | 9 | 96 | Typed Building particulars plus legacy mirrors/provenance |
| kejuruteraan | 7 | 55 | PKT, PKP and LJUP application/draft/check particulars |
| landskap | 2 | 22 | PL application/draft particulars |
| public | 10 | 62 | Identity and framework infrastructure |
| airs | 26 | 296 | Review module and infrastructure |
| application | 11 | 127 | Additional master-linked application register; owner/integration to confirm |
| catalogue | 30 | 101 | Existing local reference structures, including UPI hierarchy and area units |
| **Total** | **179** | **1,672** | All columns inventoried; semantic mapping is prioritised, not complete |

The metadata exposes 105 historical archive tables outside column-level scope. All repository migration filenames were present in the configured migration ledger at capture time. This is not a migration replay test or proof of schema equivalence: the cadastral discrepancy below demonstrates why.

Repository evidence: `database/migrations/2026_07_14_000100_create_skpb_core_tables.php`, `2026_11_17_000300_standardise_department_database_structure.php`, `2026_11_17_000400_move_department_particulars_to_extensions.php`, `2026_11_19_000100_create_complete_cadastral_table.php`, `2026_11_23_000100_add_brief_extraction_schema_to_perancang.php`; `app/Models/{Party,Site,Lot}.php`; registration requests/services; `app/Services/Gis/{BoundaryService,LayerReplicationService,ElectoralBoundaryImportService}.php`; `app/Models/Concerns/HasElectoralAreas.php`; `app/Services/Perancang/PkmBriefExtractionService.php`; and `config/app.php`. These are current shared-checkout files, including pending/uncommitted work; this review does not imply they are released.

## Standards reviewed

1. **DDSA:** minimum descriptions and data-format/code alignment; generic and application-specific domains. Public guidance allows application-specific additions. Exact official-code lists and effective versions still require verification. [JDN introduction](https://sddsa.jdn.gov.my/introduction.php).
2. **Authenticated DDSA catalogue:** seven observed entries, recorded in [catalogue observations](ddsa-observations.json). The portal supplied element record IDs but no visible effective versions in those details. Its Tanah dan GIS category linked to the [UPI reference](https://mygos.mygeoportal.gov.my/upi/) instead of a local element list; the target code catalogue was not reviewed.
3. **MS 1759:** feature and attribute classification for GIS exchange. PGN's public application page identifies the 2015 edition. No complete standard or feature-by-feature official code list was inspected; no MS 1759 code is invented or certified here. [PGN reference](https://www.mygeoportal.gov.my/en/ms-1759).
4. **UPI and MGMS:** parcel hierarchy and geospatial metadata are relevant alongside MS 1759. PGN describes multiple parcel variants and a metadata tool referencing an ISO 19115 template. Obtain the current accepted profile rather than assume the public FAQ establishes every mandatory field. [PGN guidance](https://mygeotranslator.mygeoportal.gov.my/geotranslator/site/default/faq), [policy/standard overview](https://www.mygeoportal.gov.my/en/node/80).
5. **GeoJSON RFC 7946:** WGS84 decimal-degree exchange with longitude/latitude position order. This concerns exchange; it does not prescribe a Malaysian survey datum or validate cadastral boundaries. [RFC 7946](https://www.rfc-editor.org/rfc/rfc7946).
6. **SSM:** the authority introduced 12-digit registration numbers from 11 October 2019 and described old/new numbers together. This conflicts with the older company-number component in the DDSA entry observed here. [SSM announcement](https://www.ssm.com.my/Lists/Announcement/AnnouncementDetails.aspx?ID=134).

Standards applicability and MBSP acceptance should be confirmed with BTM and the relevant custodians. Neither PostgreSQL nor Oracle establishes compliance on its own.

## Verified catalogue references and current-field differences

| Observed DDSA element / portal ID | Displayed size | Current correspondence | Assessment / proposed treatment |
|---|---|---|---|
| Nama / 22 | 150 varchar | `core.parties.name`, user names, `application.party.name` are varchar(255) | Personal-name reference only. Split semantic person/company definitions; retain wider source values and define exchange validation. Do not truncate. |
| Nama Syarikat / 4210 | 100 | Party names and `perancang.app_pkm_applications.developer_company_name` allow 255 | Company subset; confirm current authoritative limit and preserve historical names. |
| Nombor Kad Pengenalan Baru / 1 | 12 alphanumeric characters | Generic `registration_number` allows 255; registration requests allow 100 | Identifier scheme absent. Add typed identifiers and keep original value. Portal wording alone does not prove every 12-character value is a valid JPN identity. |
| Nombor Syarikat / 4208 | 7 | Generic party number and developer SSM number | Catalogue describes a component plus separate check character; differs from SSM's newer format. Support explicit old/new schemes; seek updated DDSA guidance. |
| No Tel Bimbit / 43 | 15 characters | `core.parties.phone` allows 40 | Shared phone lacks subtype; mobile mapping is conditional. Preserve extensions/foreign/source values separately. |
| Poskod / 7 | 5 alphanumeric characters | No dedicated postal-code column in shared party/site address | Propose structured domestic postal code alongside source address; foreign postal formats need country-aware handling. |
| Negeri / 4541 | 40 alphanumeric characters | Shared site/lot `state` allows 100 | Display-name mapping only; state code is a separate concept. Catalogued owner was unspecified. |

The observed catalogue reference is verified; **the current field's semantic/format compliance is not**. Wider storage alone need not corrupt data, but an exchange contract must explicitly define admissible values and exceptions.

## Gaps and proposed fixes

Priority indicates correction/design order, not permission to alter data. Full owners and acceptance conditions are in [gap-register.csv](gap-register.csv).

| ID | Priority | Evidence / gap | Proposed fix |
|---|---|---|---|
| DG-01 | P1 | No field-level standards crosswalk in the reviewed repository; only 10/1,672 database column comments. 810 fields still lack reviewed business definitions. | Maintain the dictionary with business definitions, owner, source, code/version, sensitivity, unit and exceptions. Comments are useful but not mandatory DDSA proof. |
| DG-02 | P1 | Shared site/lot state/district/mukim fields are text. `catalogue.upi_*` exists separately. District also controls record access. | Verify/reuse existing authoritative hierarchy, then add scoped/versioned code references alongside labels. Keep access scope independent and regression-tested. |
| DG-03 | P1 | One registration-number field serves different entities. Registration services deduplicate using that number alone; no scheme/issuer-qualified unique key exists. | Design typed party identifiers with issuer/scheme, original and normalised values and verification. Review duplicates before adding any uniqueness. Preserve submitted party snapshots. |
| DG-04 | P1 | Free-text address; no structured shared postal code, country or address purpose; generic telephone. | Add optional structured components/contact types with source retention; use verified DDSA formats only for matching contexts. |
| DG-05 | P1 | `core.lots` has no UPI; cadastral data and `application.application_lot` do. Application-to-site and application-to-lot pivots do not specify which lot belongs to which site. | Reconcile existing parcel registry, define variant-aware parcel identity and reviewed site-lot association. Retain temporary and old-lot references; never auto-link from number alone. |
| DG-06 | P1 | Request rules accept `hectare`/`square_metre`; GIS/import writers write `m²`. Several technical fields lack explicit units/datum/basis; PKM stores both sqft/sqm and unqualified floor area. | Agree one unit catalogue and per-field measure definitions. Reuse/verify `catalogue.area_unit`; preserve source units and convert explicitly with rounding policy. Never assume engineering units. |
| DG-07 | P1 | Geometry SRIDs/types are declared, but site metadata has no lat/lon range/pair/equality checks. Boundaries have local confidence/status; current points and source declarations can differ. | Propose checked coordinate pairs and explicit authoritative point/derived geometry contract. Record source CRS, transformations, quality and revisions; assess existing rows before validating constraints. |
| DG-08 | P2 | `gis_features.attributes` is unconstrained JSONB; no explicit MS 1759 crosswalk for each layer/attribute. Land-use text and PL species/PKP outfall are not standard feature classifications. | Create reviewed per-layer exchange schemas with verified MS 1759 codes/version. Keep business statuses distinct from GIS feature types. |
| DG-09 | P2 | Snapshot source/status/time/count exists, but no complete MGMS profile: custodian, spatial resolution/accuracy, survey basis, usage terms and lineage are not explicit together. | Define a current PGN-approved metadata profile, extend existing snapshots or attach a versioned metadata record; retain original/repaired geometry lineage. |
| DG-10 | P2 | Mixed timestamp-with/without-time-zone; application config is UTC with Malaysian display zone. Source calendar dates and migration/master event precision differ. | Define event instants versus dates, source timezone and partial-date precision. Do not bulk reinterpret historical timestamps or invent day 1 as a known exact date. |
| DG-11 | P1 | Live `complete_cadastral.upi` is varchar(16); repository create-if-not-exists migration declares varchar(30). Several other imported column widths differ. | Reconcile upstream import ownership and documented schema fingerprint, then propose an additive forward migration/replay check. Do not rebuild/drop the table. |
| DG-12 | P1 | Local department/type/role/status catalogues coexist in operational and additional master schemas; new PKM meeting/party/site fields overlap shared concepts. No reviewed common namespace/authority crosswalk. | Define business fact versus source assertion and local-code namespaces; confirm existing catalogue owners and build explicit crosswalks. Keep eOSC registration and NADI meeting authority separate. |
| DG-13 | P2 | Document integrity/version fields are strong; generic snapshots, AIRS profiles and extracted JSON payloads lack a dictionary of nested properties in this review. | Catalogue JSON schemas/versions, evidence page/source anchors and null/unknown/conflict meanings. Preserve immutable accepted sets and officer/AI separation. |
| DG-14 | P1 | Check payments use integer sen; extracted/legacy finance amounts use decimals without explicit per-field currency/settlement meaning. `application.payment` already has currency/source fields. | Define currency/scale, declared-versus-settled and fee/deposit/charge semantics with Kewangan; reuse proven contracts and reconciliation IDs. No tariff or gateway change. |
| DG-15 | P2 | Engineering and PL fields are largely nullable aggregate storage. PL species is text; no per-tree inventory is represented in its two tables. | Agree department definitions, requiredness and repeatable component/inventory needs. Do not treat storage parity as a completed assessment process. |
| DG-16 | P1 | PKM brief extraction infers party type, uses developer SSM number for applicant, deletes/recreates selected role associations, and enriches core site/lot facts. | Propose a reviewed assertion/promotion contract with document/page provenance and revision history; verify applicant/developer identity independently. Protect existing submitted associations before further enrichment runs. This review does not run the importer. |
| DG-17 | P1 | Additional `application`, `catalogue` and `core.master_*`/`source_*` objects plus `public.midr_schema_migration` exist, beyond the Laravel department design. Metadata comments mention MIDR; source ownership is unconfirmed here. | Identify custodian, migration source and authority; reconcile with the operational core and reuse appropriate registries. Do not create another master/codelist system or merge records by guessed identity. |

Other structural observations: pivots enforce unique `(application_id, party_id, role)` / `(application_id, site_id)`, but no observed partial index limits primary sites/parties per application. Decide allowed primary cardinality before proposing constraints. `geometry_columns` reports POINT(4326) for `core.geometry_version.geom`, while subsequently reviewed MIDR DDL declares generic Geometry with a point-role check. Verify actual typmod/constraints and view inference before inferring a storage limitation. These are part of DG-05/12/17 design, not automatic defects to patch.

## Proposed implementation order

1. **Agree authority and definitions (DG-01/12/17).** BTM and department custodians confirm operational core versus master/import registers and approve identifier/code/unit ownership. Resolve the DDSA/SSM conflict as an explicit versioned exception, not silent noncompliance.
2. **First correction slice: area units (DG-06).** Inventory observed unit values through a separate controlled profiling pass; propose one shared enum/catalogue adapter for requests, imports and exports. Store source unit/value and converted measure separately where needed. Show equivalent conversions and unchanged historical assertions before approval.
3. **Identity and location contracts (DG-02/03/04/05/07/11).** Design additive fields/crosswalks; profile exceptions; review migration rehearsal, not a destructive rename/rebuild. No national-identifier or person matching based on length alone.
4. **Evidence promotion and finance (DG-13/14/16).** Protect accepted facts, pin source revisions and distinguish extracted assertions from confirmed operational values/settlement.
5. **Department detail and GIS exchange (DG-08/09/10/15).** Obtain authoritative code/profile versions and departmental measure definitions, then complete field-level mappings and validation.

For each future slice: approved definition/crosswalk; anonymous valid/exception examples; reversible/additive migration design where possible; source/normalised reconciliation; denied-access and four-department regression; audit/history preservation; named acceptance. PostgreSQL tests and actual migration rehearsal are required when implementation begins.

## Limits and remaining evidence

- 1,672 physical columns are covered; only 183 have proposed semantic mappings. Broad technical/unreviewed rows must not be mistaken for an approved business dictionary. Nested JSON, archive columns and reference-list values remain separate work.
- Seven DDSA element details were observed. Official Kod DDSA, current element versions, field-specific mandatory status and complete code values were not verified. Wider/conditional fields are not declared compliant.
- MS 1759 feature/attribute mappings, full UPI FT/QT/strata formats and current MGMS obligations remain to be validated with PGN/BTM GIS custodians. No hard-coded guessed code or length is proposed.
- No production schema, business rows, backups or data-quality frequencies were inspected. No data correction, migration, seed, import, permission or workflow change was executed. Existing unrelated checkout changes remain outside this package.
- All fix designs remain proposals. This package records the user's current direction and supersedes no accepted ADR by itself.

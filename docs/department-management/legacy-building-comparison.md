# Legacy Building comparison and source catalogue

Prepared: 2026-11-18. Baseline: [complete record blueprint](complete-record-blueprint.md).

## Sources and confidence

Legacy references were read locally from `C:/Users/Asyra/Documents/eBangunan`. The files are not copied into this repository. They contain internal material; this comparison retains functional findings rather than credentials, server details or personal records.

| ID | Source | Use / limit |
|---|---|---|
| L1 | `docs/dokumentasi/03-sistem-semasa-fungsian.md`, v1.0, 2026-10-22 | Screens, process, data groups, letters, CCC, fees, telco, notices, custody and reports. Distinguishes static analysis from database findings and unknowns |
| L2 | `docs/dokumentasi/04-sistem-semasa-pangkalan-data.md`, v1.0, 2026-10-22 | Physical/logical keys, table scope and data-quality caveats; references historical read-only verification |
| L3 | `PB_EVIDENCE_VERIFICATION_REPORT.md`, summary matrix | Reported serial uniqueness, repeated file references, grouped building counts and status behaviour; not a fresh database verification |
| L4 | `PB_NEXT_LINK_VALIDATION_FINDINGS.md`, 2026-09-22, sections 1 and 5 | More conservative evidence for child-parent ambiguity and assessment-system linking; unknown suffix/lineage semantics remain unknown |
| I1 | [`Application`](../../app/Models/Application.php), [`DevelopmentCase`](../../app/Models/DevelopmentCase.php), [ADR-393](../adr/ADR-393-standard-department-database-structure.md), [storage runbook](../runbooks/department-database-standardisation.md) | Current shared record and extension architecture; storage parity does not establish workflow parity |
| I2 | [Routes](../../routes/web.php), [`PkmWorkflowService`](../../app/Services/PkmWorkflowService.php), [`PkmCompletenessTest`](../../tests/Feature/PkmCompletenessTest.php) | PKM registration/completeness/correction slice; service still acts as process adapter |
| I3 | [Bangunan registration](../runbooks/bangunan-registration.md), [document verification](../runbooks/bangunan-document-verification.md), [`BangunanApplication`](../../app/Models/BangunanApplication.php) | Operational registration and document slice; explicit limits at fee assessment |
| I4 | [`BangunanLegacySyncService`](../../app/Services/BangunanLegacySyncService.php), [lookup test](../../tests/Feature/BangunanLegacyLookupTest.php), [ADR-308](../adr/ADR-308-bangunan-legacy-readonly-lookup.md) | Four mirrored tables, scrubbed snapshot loader and read-only lookup; no proof of deployed live nightly extraction |
| I5 | [AIRS runbook](../runbooks/airs-integration.md), [`KejuruteraanApplicationController`](../../app/Http/Controllers/KejuruteraanApplicationController.php), [recommendation runbook](../runbooks/ljup-internal-recommendations.md) | LJUP review/handover/feedback/internal drafts; official issuance remains outside implemented increment |
| I6 | [`LandskapApplicationController`](../../app/Http/Controllers/LandskapApplicationController.php), [`LandskapRegistrationService`](../../app/Services/LandskapRegistrationService.php), [workflow seeder](../../database/seeders/LandskapWorkflowSeeder.php), [workspace test](../../tests/Feature/LandskapWorkspaceTest.php) | PL registration, particulars, scoped access and document correction/verification; not full landscape lifecycle |
| I7 | [Department extension migration](../../database/migrations/2026_11_17_000300_standardise_department_database_structure.php), [database structure test](../../tests/Feature/DepartmentDatabaseStructureTest.php) | Typed PKT/PKP/PL/LJUP storage, shared keys and constraints; no inference of complete intake or calculations |
| I8 | [eOSC direction](../eosc/nadi-direction.md), [eOSC runbook](../runbooks/eosc-agenda.md), [routes](../../routes/web.php) | Paper registration/agenda/map baseline; NADI outcome integration not settled |
| I9 | [`PortalBoard`](../../app/Services/Portal/PortalBoard.php), [public routes](../../routes/public.php), [payment test](../../tests/Feature/PaidCheck/CheckPaymentTest.php), [AIRS runbook](../runbooks/airs-integration.md) | Draft preparation and LJUP paid journey; staging gateway explicitly refused in production; broad formal tracking remains incomplete |
| I10 | [Module specification](../bangunan/13-indecs-bangunan-module-spec.md), [core roadmap](../bangunan/11-indecs-core-roadmap.md), [design direction](../DESIGN-DIRECTION.md) | Target scope only where code is absent; older AIRS topology and Bangunan-first sequencing are superseded |

Source references in the CSV use these IDs. All implementation labels describe the reviewed source checkout, not a deployed environment. No legacy application, production database or report template was executed for this review.

## Functional comparison

| Legacy function / source entities | iNDECS evidence | Gap and reuse across four departments |
|---|---|---|
| Registration/search: `frmMain`, `frmAddPemohon`, `PERMOHONAN1` | I1-I3, I5-I7 | Shared identity exists; deepen fields, relationships and lifecycle per type. Do not copy a single wide legacy table |
| Applicant/owner/consultants: `PERUNDING` | I1-I3 | Shared parties/snapshots; add verified professional/representation roles and effective history as confirmed |
| Blocks/grouped units/floors: `BANGUNAN1` | I3 basic aggregate fields; I4 mirror | Native repeatable building detail and later individual-unit identity remain gaps; other departments need their own component inventories |
| Structural/sanitary review, briefs: `BERIF`, plan types | I3 notes/documents only | Building technical assessments and briefs; reusable review/evidence framework for others |
| SPAH/OTTV/OKU flags and report families | I4 historical fields; I3 basic native form | Confirm calculators and applicable standards; flags do not prove compliance or a native calculator |
| Technical circulation: `ULASAN`, `ULASANJABATAN` | I5 LJUP finding feedback; document completeness elsewhere | General review requests, response versions, agency deadlines and disposition; keep AI findings distinct |
| Committee slot/outcome: `BentangMesyuarat`, OSC/YDP fields | I8 papers/agenda/map | Confirmed meeting outcome exchange and authorised decision use; support other meeting types without folding NADI into iNDECS |
| Letters: SKP/CCC/permit families; print dates | I5 internal LJUP draft only | Versioned templates, delegated approval, immutable issued file, reference, signature method, delivery and supersession |
| Fees/deposits/penalties: `PELANBAYARAN`, `BAYARANDETAIL`, `KadarBayaran` | I9 LJUP check payment/waiver | General fee assessment/effective tariffs, receipts, reconciliation, deposits/refunds. Legacy manual receipt entry is not gateway integration |
| Construction and CCC: `frmCCC`, `CCC`, `SENARAICCC` | I4 read-only mirror | Native Borang B/G/F and confirmed F1, stage checks, evidence, inspections and closure; not required unchanged for every department |
| Telco: `frmTelcoListMain`, `Telco` | I3 TEL registration | Structure/operator inventory, permit validity, reminders, renewal and billing; reuse scheduling for other expiry processes |
| Notices/complaints: `NOTIS`, `frmNotis*` | No native workflow identified | Receipt, investigation, statutory authority, service proof, deadlines and enforcement handover; validate applicability by department |
| Physical file: `KABINET`, `KabinetSetting` | Standard tab specified, no custody workflow identified | Shared file registry/movement and acknowledgements; QR is a target improvement, not legacy behaviour |
| Photos/sketches: `Media`, `MediaH` | Private document foundations | Import bytes/checksums and contextual attachment links; native visit/report/photo workflows |
| Productivity: `PRODUKTIVITI`, `frmProduktiviti` | Audit/history, basic list metrics | Derive defined KPIs from attributable events; confirm clock/exclusion rules rather than copying repeated date columns |
| Reports: 165 installed `.rpt` templates reported by L1 | No equivalent complete operational report catalogue identified | Officer-approved output inventory with retain/replace/retire decisions; approximately 40 is an old estimate, not an accepted template count |
| Reference lists and access rights: `SENARAI*`, `USERACCESS` | Core RBAC, catalogues/library, scoped routes | Controlled master data/effective dates and role mapping; never copy legacy passwords or infer approval powers |
| Buku Panduan approval track | Target specification only | Confirm current use and either implement, replace or explicitly retire it |

## What must not be inherited as assumptions

- `PmnID` is the reported physical primary key; the observed uniqueness of `PmnNoSiri` was not a database unique constraint. A file reference is not an application primary key.
- L4 reports **97,010 CCC** rows: **68,558** matched one parent, **28,452** matched multiple. **12,650 ULASAN** rows matched no parent by exact reference. Of **4,031 NOTIS** rows, **3,779** matched none, **231** matched one and **21** matched multiple. These are historical exact-match results, not current production totals or a diagnosis of why each row failed.
- Earlier sources differ on suffix meaning and amendment lineage. Keep these unresolved until supported by approved mapping evidence; do not generalise a single worked example.
- L1 identifies unresolved SKP6 semantics, withdrawal-column naming, `BPStatus` values 0-4, F1 usage, complete tariff rules and Buku Panduan applicability. Record them as decisions to obtain.
- The legacy had no online applicant journey, SLA working-calendar engine, QR/signature verification, individual-unit registry or proven automatic downstream linkage according to L1. These are target improvements, not parity functions already supplied by the old system.
- The current legacy sync service upserts four snapshot groups and defaults to scrubbed records. Do not describe this as migration of all legacy tables or evidence that a live SQL Server sync is running.

## Verification workshop

For each legacy screen/report, record: purpose, current use, owning officer, inputs, repeated sections, required validation, permission, decision authority, output, history, source entities, anonymised example and retain/replace/retire decision. Validate corresponding needs with Perancang, Kejuruteraan and Landskap; Building forms and statutes are not defaults for those departments.

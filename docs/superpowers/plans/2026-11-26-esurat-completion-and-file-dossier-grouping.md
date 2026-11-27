# Handoff & Implementation Plan: E-Surat Intelligence State + MBSP File Dossier Grouping

**Prepared:** 26 November 2026  
**Status:** Phases 0–6 of E-Surat Intelligence **100% Completed & Green**; Next Task (**MBSP File Dossier Grouping & Non-Destructive Duplicate Disposition**) **Tasks 1–5 completed locally; verification recorded in section 6**  
**Target Environment:** Local PostgreSQL 16 + PostGIS (`127.0.0.1:5434`, database `indecs`, test database `indecs_test`)

---

## 1. Quick Resume Prompt for Any Coding Agent

If starting a fresh session with another LLM or agent, paste:

> Read `AGENTS.md`, `docs/DESIGN-DIRECTION.md`, `docs/integration/midr-uid-ownership-contract.md`, `docs/data-governance/pkm-application-paper-separation-design.md`, and `docs/superpowers/plans/2026-11-26-esurat-completion-and-file-dossier-grouping.md`, then execute **Tasks 1 through 5** of the File Dossier Grouping & Non-Destructive Duplicate Disposition plan.

---

## 2. Current Completed State (Baseline as of 26 November 2026)

All **7 stages (Phases 0, 1A, 1B, 2, 3, 4, 5, and 6)** of the E-Surat (`SYSSURAT`) Meeting, Policy & Agency Intelligence ingestion are **completed, idempotent, and verified** (`280/280` feature tests passing across `Osc`, `Kejuruteraan`, `Library`, and `Amira`; `31.52 GB` free on `C:`):

| Phase | Scope | Key Scripts & Services | Current PostgreSQL State |
|---|---|---|---|
| **Phase 0** | JKOSC `Minit Mesyuarat` + `JKEJ` / `JLAND` parity | `scripts/osc/extract_osc_corpus.py`, `scripts/osc/parse_osc_minutes.py`, `App\Services\Osc\OscMinutesImportService`, `App\Services\Osc\OscApplicationEnrichmentService` | `441` meetings in `core.osc_minute_meetings`, `16,448` decisions in `core.osc_minute_decisions`, `+1,689` `PKT`/`PKP`/`PL` apps |
| **Phase 1A & 1B** | JKOSC `Kertas Mesyuarat` (`2007–2026`, `14,181` papers) | `scripts/osc/extract_phase1_papers.py`, `App\Services\Osc\OscPhase1WorkingPapersService` (`php artisan osc:import-working-papers`), `osc_papers` disk (`osc-papers://`) | `33,385` `JBANG` apps (`31,376` `building_use`, `29,169` storeys, `16,174` GFA), `+283` new `PB`/`PKM`/`PTJ`, `9,670` linked decisions, `440` `DevelopmentCase` rows |
| **Phase 2** | `JKPPP` Tree-Felling, Open Space & Landscape | `scripts/osc/extract_phase2_jkppp.py`, `App\Services\Osc\OscPhase2JkpppLandskapService` (`php artisan osc:import-jkppp-landskap`), `jkppp_landskap` disk (`jkppp://`) | `662` `JLAND` (`PL`) apps (`100%` geolocated in PostGIS; `240` tree-felling, `155` parks/7P, `260` species, `220` docs) |
| **Phase 3** | `JK Mendengar Bantahan` Sec. 21(6) Hearings | `scripts/osc/extract_phase3_bantahan.py`, `App\Services\Osc\OscPhase3BantahanService` (`php artisan osc:import-bantahan-hearings`), `bantahan_hearings` disk (`bantahan://`) | `5,601` `JPBD` (`PKM`) apps; `1,502` hearing updates (`1,338` distinct `PKM`), `23,576` `app_pkm_neighbour_notices` (`7,018` objections), `206` docs |
| **Phase 4** | `JK Lalu Lintas dan Infrastruktur` (`JKLLI`) | `scripts/osc/extract_phase4_jklli.py`, `database/migrations/2026_11_26_000100_create_jklli_traffic_decisions_table.php`, `App\Services\Osc\OscPhase4JklliService` (`php artisan osc:import-jklli-decisions`) | `1,848` `JKLLI` decisions in `kejuruteraan.traffic_infrastructure_decisions` (`1,845` / `99.8%` geolocated; `1,340` snapped to `core.gis_features` `roads`), surfaced on `PKT`/`PKP` |
| **Phase 5** | `MMK / MMKN` & Council Policy Library | `scripts/osc/extract_phase5_policies.py`, `App\Services\Osc\OscPhase5PolicyLibraryService` (`php artisan osc:import-policy-library`) | `129` `internal` (`Dalaman`) `core.library_documents` (`77` `JPBD`, `26` `JLAND`, `16` `JKEJ`, `10` `JBANG`) + `1,094` GIN-indexed `core.library_chunks` |
| **Phase 6** | External Technical Agency Clearances (`SURAT`) | `scripts/osc/extract_phase6_agency_surat.py`, `App\Services\Osc\OscPhase6AgencyClearancesService` (`php artisan osc:import-agency-clearances`), `surat_agensi` disk (`surat-agensi://`) | `1,200` verified external agency PDFs (`15` agencies: `JKR`, `JPS`, `SKMM`, `PTD`, `MAINPP`, `PLANMalaysia`, `LPNPP`, `PDC`, `JAS`, `PBAPP`, `TNB`, `JBPM`, `IWK`, `JMG`, `LLM`) across `489` `JKEJ`, `485` `JPBD`, `212` `JBANG`, `14` `JLAND` + `480` `app_pkm_technical_reviews` |

**Current `core.applications` Totals (`41,071` rows):**
- `JBANG` (`PB`, `PBK`, `PBS`, `PMT`, `TEL`): `33,385`
- `JPBD` (`PKM`): `5,601`
- `JKEJ` (`PKT`, `PKP`, `LJUP`): `1,423`
- `JLAND` (`PL`): `662`

---

## 3. Problem Statement: Applications Sharing the Same MBSP File Dossier

### 3.1 Authoritative MBSP File-Reference Anatomy

Per owner specification, MBSP departmental file references follow this canonical structure:

```text
MBSP / 70          / 39-24                / 61            Jld.1 / B.2      (61A)
       ^^            ^^^^^                  ^^            ^^^^^^^^^^^      ^^^^^
   Department    App Type - Sub         File Number     Volume / Part    Plan / Encl.
  (70=Perancang,  (Series / Mukim /    (Master File    (Jld.1, Jil.3,   Number ((61A),
   40=Bangunan,    Category code)       Dossier No.)    Bah.1, B.2)      (19), (i), P.1)
   50=Kejuruteraan,
   45=Landskap,
   15=Unit OSC)
```

> **Note:** Pre-city-status files use `MPSP/...` instead of `MBSP/...` for the exact same physical file folder (`MPSP/70/39-24/34` == `MBSP/70/39-24/34`). Normalisation for dossier grouping must canonicalise `MPSP` -> `MBSP` while **preserving the raw `external_reference` text verbatim**.

### 3.2 Empirical Audit Findings in PostgreSQL (`38,686` Rows with `MBSP`/`MPSP` Codes)

| Department | Base File Stems (`MBSP/<dept>/<sub-type>/<file_no>`) with `2+` Rows | Application Rows Affected | Version / `Jld.` / `B.` / `(Plan)` Stems | Identical Base Ref String Stems | Currently Linked (`DevelopmentCase`) |
|---|---:|---:|---:|---:|---:|
| **`JPBD` (`70`/`71`)** | **644** | **1,643** | 546 | 98 | 35 |
| **`JBANG` (`40`)** | **4,578** | **13,463** | 1,962 | 2,616 | **0** |
| **`JKEJ` (`50`)** | **7** | **15** | 6 | 1 | 1 |
| **`JLAND` (`45` / `15`)** | **7** *(3 project + 4 general CSR folders)* | **47** | 6 | 1 | 3 |
| **Total** | **5,236** | **15,168** | **2,520** | **2,716** | **39** |

Concrete examples verified in `core.applications`:
1. **Owner's exact example `MBSP/70/39-24/61` (`2` unlinked `PKM` rows):**
   - `PKM/2024/06685` (`external_reference = 'MBSP/70/39-24/61(16A)'`, `2023`, `approved`, `development_case_id = NULL`)
   - `PKM/2026/08010` (`external_reference = 'MBSP/70/39-24/61'`, `2026`, `rejected`, `development_case_id = NULL`)
2. **Multi-volume / phased / appeal `PKM` dossiers:**
   - `MBSP/70/39-24/32` (`4` rows: `B.1(32A)`, `B.2(66A)`, `B.3(51A)` × 2)
   - `MBSP/70/39-24/34` (`3` rows: base, `(127A)`, `B.3(9A)`)
   - `MBSP/70/39-74/44` (`10` rows: `(56A)` through `B.5(15A)`)
3. **`Bangunan` (`JBANG`) renewals, amendments & temporary permits under one file (`13,463` unlinked rows):**
   - `MBSP/40/20-45/118` (`18` rows: *Pelan Asal*, *Pembaharuan Pertama*, *Papan Dendeng*, *Pelan Pindaan*, *Pembaharuan Kedua*)
   - `MBSP/40/20-24/42` (`18` rows mixing `PB` and `PBS` on the same `MBSP/40/20-24/42` dossier)
4. **Punctuation / trailing-text duplicates from JKOSC minutes (`Pattern B`):**
   - `JKEJ`: `PKP/2016/00003` (`MPSP/50/10-7/58 (19).`) vs `PKP/2016/00005` (`MPSP/50/10-7/58 (19)`)
   - `JKEJ`: `PKP/2018/00005` (`MPSP/50/10-75/111 Bah.1 Jil.3 ( )`) vs `PKP/2018/00007` (`MPSP/50/10-75/111 Bah.1 Jil.3`)
   - `JKEJ`: `PKP/2020/00002` (`MPSP/70/39-31/47 Bertarikh`) vs `PKP/2020/00003` (`MPSP/70/39-31/47`)
   - `JLAND`: `PL/2015/00001` vs `PL/2015/00002` (`MPSP/15/T57-1503/0976-PKM (PIN).`)
5. **General Departmental Registry Folders in `JLAND` (`Pattern C` — MUST EXCLUDE FROM PROJECT GROUPING):**
   - `MPSP/45/100-6/1/2` (`19` rows) and `MPSP/45/200-1/4/<n>` (`18` rows) are 4-segment general administrative CSR / public-tree files spanning unrelated locations (`Bukit Minyak`, `Taman Bayu Mutiara`, `Tol Jawi`, `Butterworth`). Never group general administrative registry codes (`100-*`, `200-*`, `300-*`, `400-*` Malaysian DDMS housekeeping/activity codes) as a single development application!

---

## 4. Non-Negotiable Architecture & Database Guardrails

Any agent executing this plan **MUST** obey all six rules below:

1. **Preserve Every Existing Application ULID & Raw Reference (`docs/data-governance/pkm-application-paper-separation-design.md` & `docs/integration/midr-uid-ownership-contract.md`):**
   - **NEVER** `DELETE` rows from `core.applications`, rekey ULIDs, or overwrite `external_reference` / `application_reference` / `current_status`.
   - Sharing a `base_file_reference` (`MBSP/70/39-24/61`) means records sit in the **same departmental file dossier**; it does **not** automatically merge them into one `MIDR PMH` operational identity.
2. **PostgreSQL Append-Only Triggers (`database/migrations/2026_09_21_000700_enforce_append_only_audit_and_history.php`):**
   - `stage_histories` and `audit_logs` have `BEFORE UPDATE OR DELETE` triggers raising `SQLSTATE 42501`, and `stage_histories.application_id` has `ON DELETE RESTRICT`. Attempting `DELETE FROM core.applications` will fail immediately with `42501` / FK violation.
   - `bangunan.app_pb_legacy_records` (`App\Models\ImportedBuildingRecord`) throws a `DomainException` on Eloquent `saving`/`deleting` — never mutate it.
3. **Calm Intelligence Design System (`AGENTS.md` & `docs/DESIGN-DIRECTION.md`):**
   - Style strictly with existing classes in `public/css/indecs.css` and CSS custom properties in `public/css/tokens.css`.
   - **No** Tailwind utilities, hard-coded hex values, gradients, `[data-theme="dark"]` component overrides, or emoji. Icons via `<x-icon name="..." />` (Lucide) only.
   - Watch Blade syntax: never write `@endif@if` without separating whitespace/newline.
4. **Department Trigger on `core.applications` (`database/migrations/2026_11_17_000300_standardise_department_database_structure.php`):**
   - In tests creating sample applications, `core.initialise_department_extension()` auto-inserts into `app_pl_applications`, `app_pkt_applications`, `app_pkp_applications`, `app_ljup_applications` on `INSERT INTO core.applications` (`PKM` and `PB` are inserted explicitly or via `updateOrInsert`).
5. **Respect Access Control (`User::canAccessApplication()`):**
   - When rendering related applications in the same file dossier on `show` views, always check `auth()->user()->canAccessApplication($related)` before rendering a clickable `<a href="...">` link (render plain text reference if outside the officer's district/type scope, matching `resources/views/partials/osc-minute-record.blade.php` lines 84–99).
6. **Zero Credentials in Repo & Run Tests on `indecs_test`:**
   - `phpunit.xml` automatically points `php artisan test` to `indecs_test` on port `5434`. Run `php scripts/verify-database.php` and targeted `php vendor/bin/pint` on modified files only.

---

## 5. Step-by-Step Implementation Tasks

### Task 1 — Additive Migration for Structured File Dossier Metadata & Identity Disposition

Create `database/migrations/2026_11_26_000200_add_file_dossier_columns_to_applications.php`:

1. Add nullable, indexed additive columns on `core.applications` (leaving all existing columns untouched):
   - `base_file_reference` (`string`, `120`, nullable, indexed) — canonicalised project dossier stem, e.g. `MBSP/70/39-24/61`, `MBSP/40/20-45/118`, `MBSP/50/9-42/33`, or `null` when absent / general DDMS administrative code (`100-*`..`900-*`).
   - `file_department_code` (`string`, `10`, nullable) — e.g. `70`, `71`, `40`, `50`, `45`, `15`.
   - `file_series_code` (`string`, `40`, nullable) — Application Type–Sub / series, e.g. `39-24`, `20-45`.
   - `file_serial_number` (`string`, `30`, nullable) — File Number within series, e.g. `61`, `118`.
   - `file_volume_code` (`string`, `40`, nullable) — normalised volume/part if present, e.g. `Jld.1`, `B.2`, `Bah.1 Jil.3`.
   - `plan_enclosure_no` (`string`, `40`, nullable) — plan/enclosure identifier inside parentheses if present, e.g. `61A`, `16A`, `32A`, `19`.
   - `submission_variant_kind` (`string`, `40`, nullable) — inferred submission role within the dossier (`utama`, `pindaan`, `pembaharuan`, `rayuan`, `permit_sementara`, `fasa`, `pendua_teknikal`).
   - `canonical_application_id` (`ulid`, nullable, self-FK to `core.applications.id` `nullOnDelete`, indexed) — populated **only** for verified exact punctuation duplicates (`Pattern B`, where `submission_variant_kind = 'pendua_teknikal'`), pointing to the retained primary ULID without deleting or mutating history!
2. Implement safe `down()` (guarding if data exists or dropping the added columns/FK cleanly per repo migration conventions; ensure `php scripts/verify-database.php` passes round-trip `migrate:fresh --seed` on `indecs_test`).
3. Update `App\Models\Application` relationships:
   - `canonicalApplication(): BelongsTo` (`canonical_application_id`)
   - `duplicateRepresentations(): HasMany` (`canonical_application_id`)
   - Helper method `dossierSiblings()` (or query via `FileDossierGroupingService`) returning active non-duplicate applications sharing `base_file_reference` ordered chronologically (`submission_date`, `id`).

---

### Task 2 — Reference Parser & Dossier Grouping Service (`App\Services\Osc\FileDossierGroupingService`)

Create `app/Services/Osc/FileDossierGroupingService.php` and `app/Console/Commands/OscGroupFileDossiers.php` (`php artisan osc:group-file-dossiers`):

1. **Deterministic Reference Anatomy Parser (`parseMbspReference(?string $raw)`):**
   - Inspect `$application->external_reference`, falling back to `bangunan.app_pb_legacy_records.file_reference`, `perancang.app_pkm_applications.legacy_no_fail`, or `perancang.app_pkm_applications.osc_reference`.
   - Strip leading `Bil. (...) dlm.` / `dlm.` prefixes, normalise `MPSP` -> `MBSP`, collapse whitespace around `/`.
   - **Exclude DDMS Housekeeping / General Subject Codes (`Pattern C`):**
     - If segment 2 matches `^[1-9]00-[0-9]+` (e.g. `MBSP/45/100-6/1/2`, `MBSP/45/200-1/4/48`), treat it as a general administrative registry file: do **not** set `base_file_reference` as a shared single-project dossier!
   - **Departmental Development File (`70`, `71`, `40`, `45`, `50`):**
     - Match `^MBSP/(70|71|40|45|50)/([A-Z0-9]+-[A-Z0-9]+)/([0-9]+)(.*)$`:
       - `file_department_code` = `$m[1]`
       - `file_series_code` = `$m[2]` (e.g. `39-24`)
       - `file_serial_number` = `$m[3]` (e.g. `61`)
       - `base_file_reference` = `"MBSP/{$m[1]}/{$m[2]}/{$m[3]}"` (e.g. `MBSP/70/39-24/61`)
     - From tail `$m[4]`:
       - Extract `file_volume_code`: `B\.\s*\d+`, `BAH(?:AGIAN)?\.?\s*\d+`, `JLD\.?\s*\d+`, `JIL(?:ID)?\.?\s*\d+` (normalised e.g. `B.1`, `Jld.4`, `Bah.1 Jld.3`).
       - Extract `plan_enclosure_no`: parenthesised alphanumeric token `\(([0-9]{1,4}[A-Z]?|[IVX]+)\)` (ignoring empty `( )`), e.g. `61A`, `16A`, `19`, `I`.
   - **OSC Modern Stem (`15`):**
     - Match `^MBSP/15/([A-Z0-9\-]+/[0-9]{3,5})(.*)$` (or `MBSP/15/([A-Z0-9]+/[0-9]{4}/[0-9]{4})(.*)$`) when no `70/40/45/50` departmental stem is present.
2. **Classify `submission_variant_kind` from `title` + `application_type_id`:**
   - `pembaharuan` if title matches `PEMBAHARUAN\s+(?:KELULUSAN|PELAN|PERMIT)` or `PERLANJUTAN\s+TEMPOH`
   - `permit_sementara` if `application_type_id === 'PBS'` or title matches `PERMIT\s+(?:BINAAN\s+)?SEMENTARA|PAPAN\s+DENDENG|PAPAN\s+TANDA`
   - `rayuan` if title matches `\bRAYUAN\b` or `pkm.is_appeal === true`
   - `pindaan` if title matches `\bPINDAAN\b|UBAH\s*SUAI|KIRAAN\s+SEMULA`
   - `fasa` if title/tail matches `\bFASA\s+[0-9A-Z]` or `\bPARCEL\s+[0-9A-Z]`
   - `utama` otherwise.
3. **Link Cross-Department & Multi-Submission `core.development_cases` Safely:**
   - Where 2+ applications share an OSC stem (`MBSP/15/...`) OR share the same `(district, mukim, lot_number)` AND cross-reference each other's `base_file_reference` (e.g. `JKR` / `OSC/BGN` mentioning `MBSP/70/39-73/47`), link them to a shared `core.development_cases` row (`CASE/<stem>`) if `development_case_id` is currently `NULL`.
   - Keep `base_file_reference` as the primary intra-file dossier key (so `4,578` Bangunan file stems and `644` Perancang file stems are immediately grouped via `base_file_reference` index without polluting `core.development_cases` with 5,200 single-department rows unless desired — or expose both `dossierSiblings` and `developmentCase` siblings cleanly!).
4. **Non-Destructive Punctuation-Duplicate Disposition (`Pattern B`):**
   - Identify **strictly identical JKOSC minute extraction duplicates** in `JKEJ` / `JLAND` (created by Phase 0 where two rows have the same `application_type_id`, same `submission_year`, normalised `base_file_reference` + `file_volume_code` + `plan_enclosure_no` identical after stripping trailing `.` / `( )` / `Bertarikh`, and normalised `title` similarity `100%`, e.g. `PKP/2016/00003` vs `PKP/2016/00005`, `PKP/2018/00005` vs `PKP/2018/00007`, `PKP/2020/00002` vs `PKP/2020/00003`, `PL/2015/00001` vs `PL/2015/00002`):
     - Keep the canonical row (earliest/cleanest `external_reference`), set `canonical_application_id = $canonical->id` and `submission_variant_kind = 'pendua_teknikal'` on the duplicate row, re-point any unlinked `core.osc_minute_decisions` / `core.application_documents` so the canonical row has complete evidence, and record an `AuditLog` (`event = 'duplicate_representation_linked'`) — **never deleting the row or touching `stage_histories`**.

---

### Task 3 — Surface "Rekod Fail Induk & Permohonan Berkaitan" Across All 4 Department Views

Create one shared Blade partial `resources/views/partials/file-dossier-siblings.blade.php` using Calm Intelligence classes (`.content-card .detail-card`, `.detail-grid`, `.data-table`, `.status-badge`, `.reference-link`):

1. **Show Structured File Breakdown in Summary / Dossier Card:**
   - Display `No. Fail Induk` (`base_file_reference`, e.g. `MBSP/70/39-24/61`), `Jilid / Bahagian` (`file_volume_code` ?: `—`), `No. Pelan / Lampiran` (`plan_enclosure_no` ? `({$plan_enclosure_no})` : `—`), and `Kategori Kemasukan` (human-readable Malay label for `submission_variant_kind`: *Permohonan Utama*, *Pelan Pindaan*, *Pembaharuan Kelulusan*, *Rayuan*, *Permit Sementara*, *Fasa Pembangunan*).
2. **If `$application->canonical_application_id` is set (`pendua_teknikal`):**
   - Render a calm `.note-panel` notice at the top with an authorised link to the canonical application record (honouring Rule 3 of `pkm-application-paper-separation-design.md`: original URL remains resolvable, never silently redirected).
3. **If `$dossierSiblings->isNotEmpty()` (other applications sharing `base_file_reference`):**
   - Render a clean table **Sejarah & Permohonan Berkaitan Dalam Fail `{{ $application->base_file_reference }}` (`{{ $dossierSiblings->count() }}` rekod lain)** showing:
     - `Rujukan iNDECS` (clickable `.reference-link` if `auth()->user()->canAccessApplication($sib)`)
     - `Jilid & No. Pelan` (`file_volume_code` + `plan_enclosure_no`, or raw `external_reference`)
     - `Jenis / Peranan` (`application_type_id` + variant badge/label, e.g. *Utama*, *Pindaan*, *Pembaharuan*, *Rayuan*)
     - `Tarikh` (`submission_date`)
     - `Tajuk Ringkas`
     - `Status` (`.status-badge`)
4. **Wire into all 4 departmental controllers & `show` views:**
   - `PkmApplicationController::show()` + `resources/views/pkm/show.blade.php`
   - `BangunanApplicationController::show()` + `resources/views/bangunan/show.blade.php`
   - `KejuruteraanApplicationController::show()` + `resources/views/kejuruteraan/native-show.blade.php`
   - `LandskapApplicationController::show()` + `resources/views/landskap/show.blade.php`
   - Also filter `whereNull('canonical_application_id')` in default departmental index/dashboard queries (if appropriate, verify existing dashboard/index tests stay 100% green!).

---

### Task 4 — Run Against Live PostgreSQL Database & Verify `MBSP/70/39-24/61`

1. Run `php artisan migrate` on local PostgreSQL (`indecs`).
2. Run `php -d memory_limit=2G artisan osc:group-file-dossiers` and verify:
   - `MBSP/70/39-24/61` cleanly links `PKM/2024/06685` (`plan_enclosure_no = '16A'`) and `PKM/2026/08010` (`base_file_reference = 'MBSP/70/39-24/61'`).
   - All `~644` `JPBD` stems and `~4,578` `JBANG` stems resolve their `base_file_reference`, `file_volume_code`, `plan_enclosure_no`, and `submission_variant_kind`.
   - General `JLAND` CSR files (`MBSP/45/100-6/...`, `MBSP/45/200-1/...`) remain ungrouped (`base_file_reference = NULL`).
   - Re-running `php artisan osc:group-file-dossiers` is 100% idempotent (`0` duplicate mutations, `0` append-only trigger errors).

---

### Task 5 — Feature Tests & Full Verification Gate

Create `tests/Feature/Osc/FileDossierGroupingTest.php` covering:
1. Anatomy parsing of `MBSP/70/39-24/61 Jld.1 (61A)` -> `dept=70`, `series=39-24`, `serial=61`, `base=MBSP/70/39-24/61`, `volume=Jld.1`, `plan=61A`, plus `MPSP/70/...` equivalence.
2. Exclusion of DDMS general files (`MPSP/45/100-6/1/2`, `MPSP/45/200-1/4/48`) from project dossier grouping.
3. Rendering of sibling dossier records on `perancang.show` and `bangunan.show`, enforcing `canAccessApplication()` permission checks (an officer scoped to `SPU` sees plain text, not a link, for an out-of-district record if any).
4. Non-destructive `canonical_application_id` disposition for exact punctuation duplicates without violating `stage_histories_append_only_guard` or `audit_logs_append_only_guard`.
5. Idempotency of `php artisan osc:group-file-dossiers`.

Run the final verification gate:
```powershell
php vendor/bin/pint <modified-files>
php scripts/verify-database.php
php artisan test tests/Feature/Osc tests/Feature/Kejuruteraan tests/Feature/Bangunan tests/Feature/Perancang
```


## 6. Execution record — 26 November 2026

Tasks 1–5 implemented locally under ADR-427; see the file dossier grouping runbook.
The additive migration is applied to the existing local database. All 41,071 application
ULIDs, generated/raw references, statuses, stages, titles and descriptions are preserved.
Whole-row count/hash comparisons also preserve all 41,527 stage histories, 23,025
application documents, 16,448 minute decisions and 33,253 imported Bangunan records.

Observed grouping: 658 shared JPBD dossiers (1,679 rows), 4,577 shared JBANG dossiers
(13,455 rows), eight shared JKEJ dossiers (18 rows), and three shared JLAND dossiers
(six rows). These are measured counts rather than the earlier estimated cohort;
Unicode dashes, spacing and compact part markers are normalised. Ambiguous/malformed
references remain untouched and may have no derived dossier key. No DDMS general
administrative reference is grouped as a development dossier.

The requested `PKM/2024/06685` and `PKM/2026/08010` both resolve to
`MBSP/70/39-24/61`; the former retains enclosure `16A`. Exactly four Phase 0
technical duplicates received audited canonical links, covering the documented three
PKP pairs and one PL pair. PL uses immutable import department-reference evidence,
since its displayed OSC references are identical. No PKM identity disposition or
MIDR mapping was changed. Added 1,581 application-to-development-case links across
the two successful backfill passes; no previous case assignment was overwritten.

Preservation refinement: evidence FKs remain on original ULIDs, with independently
authorised source-record links on canonical screens, following the paper separation
design's read-through contract. No document or minute row was reparented. All four
department views share the dossier partial; default departmental lists and dashboards
omit marked duplicates while original URLs remain resolvable.

Final repeat run: `metadata_updated: 0`, `duplicates_linked: 0`,
`case_links_added: 0`. Private baseline, preservation and run logs are in ignored
`output/file-dossiers/`; do not publish source identifiers or source evidence logs.

Verification gate completed: targeted Pint passed; PostgreSQL fresh/seed → rollback →
migrate/seed passed on `indecs_test`; the requested Osc/Kejuruteraan/Bangunan/Perancang
suites plus department dashboards and registration/workspace regressions passed:
**259 tests, 2,093 assertions**. Fourteen of those tests cover dossier anatomy, aliases,
DDMS exclusion, categories, all four show routes, denied access, original duplicate
routes, provenance-only disposition, idempotency, fallback references, explicit lot
cross-references and existing case conflicts. `git diff --check` passed for touched files.

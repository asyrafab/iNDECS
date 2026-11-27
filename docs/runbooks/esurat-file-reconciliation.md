# E-Surat master-file and site reconciliation

ADR-429 adds an explicit source-backed correction command following the read-only review
under ADR-428. Oracle and the attachment share remain read only. iNDECS PostgreSQL remains
the system of record. This command never registers, merges, deletes or rekeys applications.

The private directory `output/esurat-reconciliation-2026-11-27/` holds the read-only Oracle
snapshot, local baseline, application-bound evidence, versioned plans, results and replay
logs. Keep all real IDs, references, excerpts and source data ignored; publish aggregates
only. Credentials are supplied through a hidden in-memory prompt, never saved in scripts,
repository configuration or manifests. The Python Oracle dependency is isolated under
ignored `output/source-access-runtime/`.

The export reads only the relevant file registries, meeting/letter tables and attachment
links in one Oracle READ ONLY transaction. Snapshot files are SHA-256 checked before
planning. `MEETING_FAIL.NO_FAIL` can be a book code, `MEETING_OLD.NFAIL` a category and
`ID_FAIL` opaque; none is guessed into a FILE_INFO foreign key. Attachment copies are
linked through original import manifests and actual Oracle attachment paths/native IDs.

```powershell
python scripts/export-esurat-reconciliation.py
php -d memory_limit=2G scripts/snapshot-esurat-reconciliation.php
python scripts/build-esurat-reconciliation-evidence.py
php -d memory_limit=2G artisan osc:reconcile-esurat-files
```

Inspect the staged plan and run feature tests before applying. Capture the immutable audit
and existing-case baseline before writes. Do not overwrite a baseline during verification:

```powershell
php scripts/verify-esurat-reconciliation.php --before
php -d memory_limit=2G artisan osc:reconcile-esurat-files --apply
php -d memory_limit=2G scripts/verify-esurat-reconciliation.php
php -d memory_limit=2G artisan osc:reconcile-esurat-files --apply
php scripts/export-esurat-reconciliation-result.php
python scripts/package-esurat-reconciliation.py
```

The reconciliation uses expected application/lot snapshots, application row locks and the
same PostgreSQL advisory transaction lock as dossier grouping. Every accepted change and
source lineage is audited. All writes commit together or roll back together. Repeating
apply must report zero reference updates, zero group links and zero case creations.
Accepted metadata is not erased by an older raw-reference grouping replay.

A bare complete `50/10-7/58` can become `MBSP/50/10-7/58`; council spacing, repeated
separators and volume notation are normalised without changing the original string.
A unique application-bound departmental assertion can replace an OSC placeholder.
A different valid existing departmental reference, peer source conflict or missing file
segment is held. Attachment-only corrections require unique source association and
corroborating site evidence; current document ownership and bytes are checked again.
General administrative DDMS series remain outside project dossier grouping.

Site groups require an equal complete valid declared lot set plus shared file, shared OSC
project reference or explicit source cross-reference evidence. Unknown mukim/lot values
are excluded. Existing conflicting case assignments remain held. This is related-site
context, not cadastral certification, an operational application merge or MIDR correction.
Only NULL case assignments are populated; original cases and source/document/site/lot FKs
are never moved or overwritten. A later correction requires another attributed forward
change, not edits to audit or stage history.

## Execution 27 November 2026

The final gate passed 277 feature tests / 2,226 assertions. The applied batch corrected
1,628 master-file references: 1,452 previously missing keys and 176 OSC placeholders
refined to supported departmental files. There were 1,325 registry-corroborated corrections
and 30 attachment-backed corrections; the rest came from original native/source assertions
and deterministic format repair. No file numbers or missing segments were invented.

Linked 11,274 previously unassigned applications through 4,254 evidenced complete-lot
components: 3,856 new development cases and reuse of existing cases where unambiguous.
All 995 original cases were preserved. All 41,071 application IDs and protected fields,
all eight protected source/history/geometry/link tables, and 37,428 original audit rows
passed before/after comparison. No canonical duplicate identity link or MIDR mapping changed.

Repeat apply produced zero changes. There are 867 remaining NULL master keys: 48 excluded
general administrative folders and 819 project records needing additional evidence/review.
The review queue has 803 unsupported references, 96 conflicting source-reference records,
two conflicts with existing valid references and 36 conflicting case components. Some
reference holds already have a valid retained master key. Source-file headers from other
legacy sources were also checked against strict registry/site criteria; no additional
unambiguous candidate passed those criteria for the remaining missing records.

The private `esurat-reconciliation-results.zip` contains the correction ledger, grouped-site
components, review holds, preservation proof and aggregate summary. The original applied
plan remains preserved even when a zero-change replay produces a newer empty plan.

## Remaining-project second pass, 27 November 2026

The fixed cohort of 819 missing project references is preserved in the separate private
`output/esurat-remaining-2026-11-27/cohort.json`. The first batch's source snapshots,
baselines, applied plan and reports are not overwritten. Oracle was refreshed in another
READ ONLY transaction. This pass changes reference metadata only; existing site/case
assignments are preserved, including all 4,851 existing development cases.

Use `ESURAT_REVIEW_DIRECTORY` for the PHP snapshot/verification/result scripts and an
optional directory argument for the Oracle export and general evidence builder. The
scoped command is:

```powershell
php artisan osc:reconcile-esurat-files --directory=output/esurat-remaining-2026-11-27 --cohort=cohort.json --references-only
```

The follow-up scripts `recheck-esurat-remaining-attachments.py` (and its `--ocr` mode)
and `build-esurat-remaining-evidence.py` inspect full original-paper text. A labelled
current header, unique owned source container, exact substantial title fragment and
corroborating stored lot numbers/district support a correction. A historical file citation
in the body is retained as related evidence rather than misclassified as a current header.
Competing current/native references are held. Seven OCR candidates were individually
checked against rendered original headers before acceptance. Council/format spelling
repairs require registry corroboration; lost digits are never reconstructed.

The MJKP stored checksum is a metadata fingerprint, not a content hash. Evidence pins
that unchanged recorded value and the current document path separately from a fresh byte
SHA-256. Apply locks the application and document, rechecks ownership/currentness, source
bytes and expected subject lots, and writes an attributed reconciliation audit row.

Result: **149 references corrected**, all in JPBD, including seven visually checked OCR
headers. **670 remain for review: three competing source-reference cases and 667 without
sufficient evidence.** Remaining departments: JPBD 248, JBANG 60, JKEJ 13, JLAND 349.
The 48 excluded general administrative folders remain separate from this project cohort.

The attachment inventory contains 1,464 registrations / 1,363 unique paths: 509 native
text files, 98 scanned PDFs and 756 image-only files. Local OCR recovered text from 87
scanned PDFs; 11 remain empty. Image-only plans remain for visual file review; neither
the batch nor related-site navigation certifies geometry. Of the remaining projects,
232 have no registered attachment; the CSV records the specific review reason for each.

All 41,071 application identities/protected fields, eight protected tables, 50,330 original
audit rows and 4,851 existing cases passed preservation checks. No case link, source file,
document ownership, status, geometry, canonical link or MIDR mapping changed. A second apply
reported zero changes. The affected gate passed 280 tests / 2,246 assertions.

`remaining-project-reference-results.zip` contains separate correction and manual-review
CSVs, the source manifest, applied plan, preservation proof and aggregate summary. The
original 149-change applied plan is retained after the zero-change replay.

# Bangunan legacy register merge

The command merges the four available local mirrored source groups into the main register. It never connects to SQL Server, deletes source data, changes staff identity, creates financial transactions or activates historical records in a new workflow. See [ADR-418](../adr/ADR-418-merge-building-legacy-register.md).

1. Apply `2026_11_20_000100_add_bangunan_legacy_merge_records.php` and `2026_11_20_000200_allow_missing_serial_in_legacy_unmatched_archive.php` through the normal migration process. The latter preserves real building rows whose source serial is null.
2. Run `php artisan bangunan:merge-legacy --dry-run`. Check the eligible/excluded counts, missing dates and unknown categories. Resolve source/mapping issues before continuing.
3. Run `php artisan bangunan:merge-legacy`. Each progress line follows a committed application batch. Any exception rolls back the current batch and its reference allocations; completed batches remain. Correct the reported problem and rerun to resume safely. The nonblocking advisory lock prevents overlapping imports. A live mirror refresh should not run during the merge; changed-source checks support later reconciliation.
4. Reconcile `eligible` against `merged`, `source_consultants` against `preserved_consultants`, `source_buildings` against `preserved_buildings`, and `ccc_source` against `preserved_ccc`. Inspect `ccc_links` and `unmatched_children` as review work, not lost records.
5. Re-run the command to verify `created = 0`, all applications skipped and zero changed-source counts. Existing records must remain untouched. A changed-source count needs a reviewed amendment/import strategy; do not delete mapping rows to force reimport.
6. In the main Bangunan register, search by file reference, serial, party, lot or location. Verify district/type restrictions, source-detail disclosure and selected Excel columns.

Unmatched consultant/building rows remain in the restricted departmental archive for later reconciliation. CCC matches are file-level associations; `shared_file_review` needs officer confirmation before a single-parent operational relationship is created. No retirement of original mirrors or change to the read-only lookup is part of this merge.

Rollback refuses to drop populated archives. Restore through a separately reviewed data-preserving procedure; never bypass audit/history append-only guards.

## Local verification — 20 November 2026

The local `iNDECS` merge and repeat-run reconciliation completed:

| Source group | Source rows | Preserved rows |
|---|---:|---:|
| Eligible applications | 33,253 | 33,253 main applications and typed extensions |
| Consultants | 43,504 | 43,504 across attached snapshots and unmatched archive |
| Building groups | 48,531 | 48,531 across attached snapshots and unmatched archive |
| CCC | 97,748 | 97,748 file-level archived rows |

There are 33,253 linked sites, 33,253 import history rows and 33,253 import audit rows.
No active workflow templates were assigned. The 1,581 unmatched children comprise
9 consultant rows and 1,572 building rows with missing serials. Of the CCC rows,
69,265 have a unique file reference and 28,483 retain the shared-file review flag.
The final repeat run created zero rows and reported zero changed source snapshots.

Validation: 91 targeted PostgreSQL feature tests passed, including an interrupted
batch/resume test. An independent openpyxl reader opened the generated workbook
with both sheets, 99 Building columns, frozen headers and valid styles. These
results describe the local database and checkout, not a production deployment.

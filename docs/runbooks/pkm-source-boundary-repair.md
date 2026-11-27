# PKM source-backed boundary repair

Owner-requested execution: 27 November 2026. Decision: ADR-430.

The shared extractor in `scripts/osc/extract_phase1_papers.py` now distinguishes a
proposal containing its development site from a form/meeting masthead. It expands final
lot ranges/lists and retains temporary-lot types. Section 21(6) hearing extraction reuses
this function. Source documents, hearing history and objector subjects remain unchanged.

## Target and result

For MBSP/70/30-47/9, the application-owned PKM 2 Word brief explicitly identifies
Lots 2625, 2626, 2627, 2628 and 2629 in Mukim 17, Seberang Perai Tengah. Lot 2753 is
the objector's lot, not the development site. The corrected proposal title replaces the
mistaken masthead. The original compound lot row/ID and its FK are retained as the first
final lot, with four additional individual lot rows. The original string is retained in
the source document and audit before-values.

All five cadastral matches are unique. Their stored union is valid and covers
**4,840.24 m²**. Status remains **Perlu semakan pegawai** (`needs_review`), confidence
65, with an explicit source-repair flag. No officer certification or coordinate was
invented. Apply wrote one attributed audit event and replay changed nothing.

Preservation checks confirmed 41,070 unrelated applications, all other sites/lots/links,
six protected tables and 50,479 original audit rows unchanged. Application identity,
workflow, case assignment, document ownership and all original lot relationships remain.

## Review and application procedure

Private evidence/results live in `output/boundary-extraction-review-2026-11-27/`.
Preserve existing snapshots and baselines; do not rerun the initial snapshot or `--before`
after applying. A later review needs its own snapshot/evidence directory.

1. `php scripts/check-boundary-extraction.php` takes the read-only application/lot/document
   inventory and identifies missing-boundary PKMs whose saved titles supply no final lots.
2. `python scripts/review-boundary-source-extraction.py` reads original briefs locally,
   retaining full text and byte hashes. The MJKP recorded checksum is a metadata fingerprint;
   the report labels this separately from byte SHA-256. No cloud processing or source writes.
3. `php scripts/report-boundary-extraction-review.php` performs exact cadastral checks and
   writes per-record review CSVs/dispositions. Multiple source sites and missing/ambiguous
   parcels remain on hold. Target evidence pins the original expected application/lot state.
4. Run the Python extraction tests and affected PostgreSQL feature suites, then capture
   `php scripts/verify-pkm-source-boundary-repair.php --before` before any production write.
5. Apply the reviewed target with
   `php scripts/repair-pkm-source-boundary.php output/boundary-extraction-review-2026-11-27/target-evidence.json --apply`.
   This uses `PkmSourceBoundaryRepairService`, not the bulk boundary/import commands.
6. Run `php scripts/verify-pkm-source-boundary-repair.php` and replay the apply command.
   Verification checks protected data and exact equality to the five evidenced polygons.

The affected gate passed **283 PostgreSQL feature tests / 2,266 assertions** and
**18 Python tests**. Pint passed for the changed PHP files.

## Other applications

The scan covered all **41,071** application metadata records. There were **328 PKM**
records with missing boundaries and no usable title lots. Local review inspected **348**
source files: 342 had native text; six require OCR/manual review. The source/cadastral
gate identified **22 exact-match candidates**, including the repaired target. **21 other
candidates** remain unchanged, alongside **seven** with missing/ambiguous cadastral
matches and **299** requiring further source/subject review. These are candidates,
not officer-approved extents or duplicate application identities.

The broader lot inventory also found **80 applications with compound lot strings**,
67 without boundaries before this repair. They span PB/PBK/PBS/PKT/PKP/PL/PKM. The
compound-lot CSV records these separately because other departments use different
boundary paths and a range string alone does not establish this same defect. Excluding
the repaired target leaves 79 such inventory records, 66 without boundaries.

## Authorised 21-record follow-up

The owner then requested repair of the 21 other source-supported applications while
preserving conflicts for manual review. A separate immutable plan and preservation
baseline are in `output/pkm-boundary-batch-2026-11-27/`; the earlier review/baselines
remain intact. The operational script accepts `--prepare`, `--before`, `--apply`,
`--verify` and `--replay`, in that order. It preserves the first plan, baseline and
apply result. Use a separate directory/script configuration for a later cohort.

`PkmSourceBoundaryRepairService::repair($evidence, true)` validates the complete proposed
change without writes. It checks current owned source bytes, site/lot snapshots, exclusive
containers/sites, final-lot types and unique cadastral matches. Normalise `Lot 123` to
`123` in its existing row; add missing members only when all existing subjects agree.
Duplicate/shared or contradictory lot registrations remain held. A known point more
than 250 metres from the parcel union is a conflict. The prepared cadastral geometry
hash is checked again under locks at apply. No existing boundary is overwritten.

**Applied: 17 repairs**, with valid exact cadastral unions and `needs_review` status.
All 20 original lot IDs/links were preserved; 53 missing individual lot rows were added,
giving 73 lot associations across the 17 separate applications. Parcel extents can overlap
between different applications; no case/application identity merge is implied.

**Held unchanged: four records.** Three have stored lot subjects that conflict with the
recovered proposal; one has a distant existing coordinate. The manual CSV includes both
the retained and recovered lot values and the source document for each case.

All 41,054 other applications (including the four held cases and the first repaired
target), unrelated sites/lots/links, six protected tables and 50,480 original audit rows
passed preservation checks. Seventeen audit rows record each repair's original title,
site/lot values, source bytes and cadastral provenance. Replay changed zero records.
The gate passed **288 feature tests / 2,283 assertions** and **18 Python tests**, plus Pint.
`pkm-boundary-batch-results.zip` contains the correction ledger, manual review queue,
source-pinned plan, apply/replay results and preservation proof.

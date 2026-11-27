# Department reference and attachment site review

Rujukan Fail Induk is the primary reference in all department lists, dashboards,
application headings and document pages. The generated iNDECS reference remains visible
as the secondary identifier. Existing record URLs and issued document snapshots retain
their original identity. Missing departmental file numbers are labelled explicitly.

Related lot navigation matches the complete lot set, including district, mukim, section,
state and lot type. It does not silently merge sites or applications. Every target link
checks existing permissions. Out-of-scope records expose only the reference. Overlapping
sets and reused coordinates are review candidates, not automatic site matches.

The local review scripts create private manifests and reports under ignored
`output/site-review-2026-11-27/`. Do not commit source identifiers, excerpts or attachment
paths. They make no database writes:

```powershell
php -d memory_limit=2G scripts/review-site-inventory.php --output=full-review
python scripts/review-application-sites.py --dir output/site-review-2026-11-27/full-review --workers 4
```

If the source root is inaccessible, the inventory marks affected registrations unresolved.
On Windows, mapped drives may exist only outside the sandbox. A narrowly scoped approved
read command can access the mounted source without changing global Codex permissions.
`--mjkp-root=<accessible-root>` supports an explicitly supplied source location.

The native review checks accessible document bytes against recorded SHA-256 values, extracts
embedded PDF text and Word XML/legacy Word text, and records unsupported/image/scanned,
encrypted, missing, oversized, bounded and error outcomes. PDF text extraction is not a
visual verification of a plan. Raster image plans are indexed by filename and stored lot
evidence and marked for visual review; their registered checksums are explicitly distinguished
from checksums verified by reading bytes. Attachment containers shared across records never prove
that those records represent the same site. Reports preserve each attachment's source ID.

The optional local OCR script reads scanned PDF pages using installed Malay/English
Tesseract, with a per-page timeout and explicit failures. It journals progress so retries
resume completed files. OCR reference assertions remain provisional and never reparent
records or change workflow:

```powershell
python scripts/review-site-attachment-ocr.py output/site-review-2026-11-27
python scripts/review-application-sites.py --dir output/site-review-2026-11-27 --reuse
```

Outputs include every application's coverage, exact-lot-set candidates, overlapping-lot
candidates, coordinate collisions, attachment-association review and checksum/extraction
coverage. Existing case conflicts are explicit. No finding automatically changes a case,
site, lot, document FK, status, decision or MIDR mapping.

`php scripts/review-site-inventory.php --verify` compares the baseline full application,
document, minute, site, lot and stage-history rows. `--output=full-review --verify`
checks the corresponding full-source snapshot. Never overwrite a baseline before its
preservation comparison. Run feature tests and migration-rebuild checks sequentially
when they share `indecs_test`.

## Local execution 27 November 2026

The four department lists, shared dashboards, application headings, related-record
references and departmental document pages now show the master file reference first
and the generated iNDECS reference second. Search queries include `base_file_reference`.
Related-lot navigation is available on all four native department show screens.

Full-source review covered 41,071 applications, 86,836 lot links, 41,070 site links,
16,448 minute decisions and 23,025 attachment registrations (20,670 distinct paths).
The O: legacy drive was readable using approved elevated read commands; global Codex
permissions were not changed. Native text was read for 8,650 registrations; local OCR
read a further 1,244. Raster plans account for 13,120 registrations and remain visual
review holds; 11 further files remained OCR-empty. No missing source paths remained.

There are 6,179 complete-lot-set candidate groups involving 23,044 application records,
6,665 overlapping-lot groups and 1,393 coordinate-collision groups. Existing case
assignments conflict in 105 candidate groups. There are 172 attachment-reference
associations needing context review and 2,319 records without a parsed master-file key.
None of these proposals changes identity, geometry, workflow or a document parent.

Important source semantics: `PkmMjkpImportService` stores a fingerprint of
`mjkp:<directory>/<lowercase-name>:<size>:<mtime>`, not a byte hash, in the legacy
checksum field. The 18,386 MJKP registrations are classified accordingly, not falsely
reported as corrupted. The other 4,639 attachment registrations matched recorded byte
SHA-256 values. New byte hashes are retained separately wherever bytes were read.

Full-row count/hash comparisons preserved every application, document, minute, site,
lot, link and stage-history row. Database mutations from this review: zero.
Validation passed: 266 feature tests / 2,177 assertions; six Python review tests;
modified PHP files passed Pint; targeted diff whitespace checks passed.

The private `full-review/site-review-pack.zip` bundles CSVs for all applications,
site candidate groups, attachment association review, missing reference review,
summary counts and interpretation notes. Source manifests, excerpts and caches remain
in the ignored output folder. Checkpoint caches and `--reuse` belong to their captured
manifest; use a new output directory/manifest for a fresh-source review.

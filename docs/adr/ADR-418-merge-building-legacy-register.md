# ADR-418: Merge the Building legacy register into the main database

Date: 2026-11-20
Status: Accepted at the owner's request. Extends ADR-308's mirror/lookup baseline.

## Scope

The local database contains the four mirrored source groups, not every entity from the retired WinForms system. Merge eligible `legacy_permohonan` applications into the main `core.applications` register, shared parties/sites/lots, the typed Bangunan extension, immutable stage history and audit. Retain the source mirrors unchanged. This is an additive historical-register merge, not legacy retirement, active workflow cutover, financial reconciliation or public-account claiming.

## Identity and mapping

One PmnID creates one core application. A unique mapping in `bangunan.app_pb_legacy_records` makes reruns idempotent. Neither the shared file reference nor a party name is used to deduplicate applications/people. Atomic standard type/year references are allocated through `ApplicationReferenceGenerator`; original serial and file reference remain indexed and searchable. Full titles are retained as text.

`config/bangunan-legacy.php` explicitly classifies known source categories into the existing PB/PBK/PBS/PMT/TEL register types. Only explicit small-permit categories become PBK; full-plan amendments stay PB. Unknown categories or missing submission dates stop the whole merge before records are written. This register classification grants no template, fee policy or approval power.

Effective status uses the verified legacy branch-date precedence. Rejected, cancelled, withdrawn, approved and deferred states retain the matching coarse core status, with exact legacy status/date fields preserved in provenance. Legacy in-process stages use the coarse document-verification/in-review register state; no AIRS or later assessment completion is inferred. CCC phase codes do not mark the entire case closed. Each new record receives one import snapshot history row and one audit event with PmnID and a source checksum; import time is not represented as the historical decision time.

## Completeness and ambiguity

The immutable application provenance stores all mirrored source fields and exact consultant/building child arrays. Applicant and landowner names become distinct submitted party snapshots; consultant firm, architect, plan type and registration/phone remain preserved. Missing role/type/contact information is not inferred. No public accounts are created or linked. Ambiguous lot tokens/ranges stay as supplied; no range expansion, guessed boundary or generated coordinate is allowed. Missing districts receive a clearly marked unknown value, never a guessed district.

CCC rows are archived once in `bangunan.app_pb_legacy_ccc`, linked by the original file reference and labelled `unique_file`, `shared_file_review` or `unmatched`. A shared reference does not establish a unique application parent. Consultant/building children without an eligible parent serial are retained in `bangunan.app_pb_legacy_unmatched`; no parent is fabricated. Source counts reconcile against attached snapshots plus unmatched archives.

Main register searches cover serial, file reference, applicant/consultant, lots and site addresses. Authorised main detail pages show source particulars, consultant/building details and CCC link warnings. Excel's selectable columns include the same preserved detail. Existing department/type/district guards remain in force.

## Operation

Run `bangunan:merge-legacy --dry-run`, then `bangunan:merge-legacy`. A nonblocking session advisory lock refuses concurrent imports. Applications commit in atomic batches of 200, with a consistent source snapshot per batch; each failed batch rolls back its records, reference allocations, history and audit. Completed batches remain available and a rerun safely resumes. This bounds PostgreSQL lock usage: a single transaction across the real 33,253-record source exhausted shared lock memory during local verification and rolled back entirely. CCC and unmatched archives also use bounded inserts. Reruns preserve every existing core record and audit/history row. Changed application/CCC snapshots are reported for review rather than overwritten. Re-running this command is not a source-sync update strategy.

Imported applications have no active workflow template, so the merge cannot manufacture workflow transitions, fees, payments, letters or decisions. Original fees/deposits/decision labels remain historical source data. The original read-only lookup and source mirrors remain available for comparison.

See [the merge runbook](../runbooks/bangunan-legacy-merge.md). Tests cover dry runs, excluded fixtures, idempotency, rollback on unknown categories, immutable provenance, shared-reference preservation, date precedence, unmatched children, main-register search/detail, scoped access and refusal of workflow advancement.

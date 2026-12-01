# ADR-440: Working together — the other party, document sharing and holding approved outputs

Date: 2026-12-01. Status: accepted for Bengkel URS item PRC-001, Part 2.
Design: `docs/superpowers/specs/2026-11-30-workshop-prc001-companies-and-document-sharing-design.md`.
Plan: `docs/superpowers/plans/2026-12-01-workshop-prc001-part2-working-together.md`.
Builds on ADR-439 (companies, company drafts, `DraftAccess`).

## Decision

### The other party

- **Who registers:** the draft's company (`applicant_drafts.company_id`) is the registering company.
- **Who is assigned:** it assigns one other company by SSM number, which takes the opposite role on that draft
  (PSP ↔ Pemaju; amended 2026-12-01, the role is chosen per draft, see ADR-439). That company is
  recorded in `core.draft_parties`.
- **Lifecycle:**
  - statuses are `invited`, `active`, `declined` and `withdrawn`;
  - a partial unique index allows at most one invited or active row per draft;
  - only the invited company's admin accepts or declines;
  - the registering side (an admin or a handler) invites or withdraws;
  - every step happens **before payment**, and accepting re-checks this;
  - withdrawing removes the assigned company's handler rows on that draft.
- **Not recorded:** there is no `registering` row in `draft_parties`, because `company_id` on the draft already
  records the registering company and a second copy could disagree with it.
- **Handlers:** each handler row carries its company (`draft_handlers.company_id`). Each company's admins manage
  only their own handlers, and leaving or being removed drops only that company's rows. This closes the
  Part 1 deferred minor M-7.

### Access (`DraftAccess`)

| Side | view, upload | edit, pay (incl. extend, amend, submit) | manage parties | manage handlers |
|---|---|---|---|---|
| owner (personal draft) | yes | yes | no | yes |
| registering admin / handler | yes | yes | yes | admins |
| assigned admin / handler | yes | **no** (403) | no | admins (own company) |

- **Tightened checks:** the draft update, delete, type confirmation, payment start and AIRS
  extend/amend/submit now check `edit` or `pay`, not just `view`. This closes the Part 1 deferred minor M-4.
- **Read-only particulars:** the assigned side sees the particulars read only, without the save and delete
  buttons and without the names of the files that filled them.
- **Suspension:** a suspended assigned company loses access. The registering company keeps its own, and the
  reverse holds too.

### Uploads by the assigned company

- **Stamping:** every new draft document records the uploader's company. Uploads default to shared.
- **Single-file items:** the registering side's upload replaces any file. The assigned company replaces only
  its own, and otherwise gets "Dokumen ini telah diisi oleh {company}." The same rule applies to manual
  placement and to automatic sorting.
- **The registering company's files:** the assigned company cannot remove, place or confirm them.
- **Auto-fill:** the assigned company's files never auto-fill the particulars.

### Per-document sharing

- **Who toggles:** only the registering company switches its own files between shared and "Peribadi", at any
  time. The assigned company's files are always shared.
- **What the assigned company sees of a private file:** nothing in the checklist, the live checklist refresh,
  the tray, the download route, the AIRS evidence links or the AMIRA context. An item filled only by private
  files shows "Telah diisi oleh {company}".
- **Carry-over:** at payment each application document copies `draft_document_id`, `portal_company_id` and
  `portal_shared`, and later toggles follow.
- **Audit:** toggles are audited (`draft_document_sharing_changed`), and so are the other party's downloads
  (`draft_document_downloaded_by_party`, `application_document_downloaded_by_party`).
- **Officers:** officers see every file as before. The LJUP plan viewer also names the uploading company.

### Holding approved outputs

- **The holder:** the company in the PSP role on the draft holds issued letters and signed plans, whether it
  registered or was assigned (amended 2026-12-01: the role is chosen per draft, see ADR-439). Without one, the
  registering company holds them; on a personal draft, the owner does.
  A suspended company cannot hold: while one party is suspended, the active party holds them.
- **Notices:** the KEJ-001 issued-letter notice goes to the holding party's admins and handlers.
- **Before release:** the other party sees "Kelulusan telah dikeluarkan — dipegang oleh {PSP}", the reference
  number and the public verify link, with no downloads. The page also says certified copies are available
  at the MBSP counter.
- **Releasing:** "Lepaskan kepada {company}" writes `core.output_releases` for that letter. It is final and
  audited (`output_released`), and it notifies the other party's admins and handlers. A later revised letter
  is held again until it is released.

### Notifications

- **What is sent:** invitations, decisions, withdrawals and releases.
- **How:** they go through the KEJ-001 outbox. The new mails pass names as plain text, never through `e()`.

## Consequences

- **Deferred minors:** the deferred Part 1 minors M-1, M-3, M-5 (in the Part 1 mails), and M-6 remain open.
- **Officer lists:** other officer document lists, beyond the LJUP plan viewer, do not show the uploading
  company yet.
- **Company-level KM access** (PRC-003) stays per account.

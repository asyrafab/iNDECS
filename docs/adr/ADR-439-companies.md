# ADR-439: Portal companies, company drafts and one draft access service

Date: 2026-11-30. Status: accepted for Bengkel URS item PRC-001, Part 1.
Design: `docs/superpowers/specs/2026-11-30-workshop-prc001-companies-and-document-sharing-design.md`.
Plan: `docs/superpowers/plans/2026-11-30-workshop-prc001-part1-companies.md`.

## Decision

### Companies and membership

- **Companies:** portal users register PSP or developer companies (`core.companies`), each with a unique,
  normalised SSM number.
- **Admins and joining:** the first user becomes the admin. Later users request to join, and an active admin
  approves or rejects them (`core.company_members`).
- **Rules:**
  - one pending or active membership per user;
  - a company always keeps an active admin;
  - every change is audited;
  - requesters and admins are notified through the KEJ-001 outbox.

### Company drafts and access

- **Company drafts:** a draft created by an active member belongs to the company (`applicant_drafts.company_id`).
  The creator becomes its first handler (`core.draft_handlers`).
- **Who can open a company draft:** the company's active admins, and the handlers they assign. Other members
  see only the draft titles on the board.
- **Moving a personal draft:** its creator can move it into their company, before payment only.
- **One access check:** `ApplicantDraft::scopeAccessibleBy()` and `App\Services\Portal\DraftAccess` replace
  every portal ownership check. They cover the controllers, the payment and check journey, the
  precheck/drop/type services, AMIRA context and the portal board.
  - `scopeOwnedBy` now serves only the creator's 100-draft quota.
  - Access is derived per request, so removing a member or suspending a company takes effect immediately.
- **Personal drafts** work exactly as before.

### Notices and uploads

- **The KEJ-001 letter notice** goes to `DraftAccess::holders()`:
  - for a personal draft, its owner;
  - for a company draft, the active admins and the handlers who are still members.
- **Uploader of record:** application documents record the user who actually uploaded each file. The
  journey audit and particulars record the paying or acting user.

### Staff register

- **Who:** system administrators at `/pentadbir/syarikat`.
- **What they can do:** list and search companies, suspend and reactivate them, and transfer admin rights
  when a firm disputes who controls it.

## Consequences

- **Part 2** (ADR-440) adds the assigned other party, the per-document sharing (registering company only) and
  the PSP hold and release of approved outputs.
- **KM portal access** (PRC-003) stays per account.
- **Navigation:** there is no menu link to the staff register yet, to avoid colliding with concurrent layout
  work. Add one when the layout settles.

## Amendment 2026-12-01: the role is chosen per draft

Owner decision: a company is just a company. Whether it acts as the PSP or the Pemaju is a fact about one
application, so `core.companies.type` is dropped and `core.applicant_drafts.company_role` (`psp` / `developer`)
records the registering company's role on that draft; the assigned party takes the opposite role. A company
member chooses it when starting a draft from the form; a draft started by dropping files, or moved into the
company, asks for it on its page. It can be changed until payment while no other party is invited or active
(`draft_company_role_set`). Inviting and starting payment need it. Design:
`docs/superpowers/specs/2026-12-01-workshop-prc001-role-per-draft-design.md`.

# PRC-001: Companies, shared applications and document sharing — design

Date: 2026-11-30. Workshop item PRC-001 (Bengkel URS, Wave 4, Jabatan Perancang Bandar; applies to the whole
portal).

## Intent

**The workshop note:** "Semua dokumen yang diserahkan ke dalam sistem boleh dibuat pilihan untuk serah untuk
rujukan bersama dengan group (PSP / Pemaju) atau hanya untuk persendirian."

**What the owner described** (2026-11-30):
- Portal users register themselves into a **company** (the "group"). A company is either a **PSP** firm or a
  **Developer**.
- An application is registered by **one company** (either type), which then **assigns the other party**
  (another company).
- Inside each company, specific **users handle** specific applications.
- Every uploaded document can be **shared with the other party** or **kept private** to the uploader's
  company, chosen per document.
- **Why holding matters:** developers sometimes refuse to pay the PSP once the job is done. So the **PSP holds
  the approved outputs** (approval letter and approved plans) until it releases them to the developer.
  - iNDECS does not track the fee or the payment. It only records the release.
  - The developer's fallback is a **certified true copy from the MBSP counter**, an existing physical
    process outside this feature. There is no officer override in iNDECS.

## The owner's decisions

1. **Who joins a company:**
   - The company's first user registers it with its SSM number and becomes its **admin**.
   - Later users **request to join**; a company admin **approves** them.
   - MBSP can see who each company's admin is.
2. **The registering company:** edits the application, uploads, pays and submits.
3. **The assigned company:** sees what is shared with it and uploads its own documents. It cannot pay or
   submit.
4. **Sharing:** every document has its own "share with the other party / private to my company" choice.
5. **Approved outputs:** the PSP holds them until it releases them to the developer. The developer's
   alternative is the MBSP counter.
6. **Approach:** new company records in the shared core (approach 1 below).

## Goals

1. **Company registration:** a portal user registers a company with:
   - its type (PSP / Pemaju);
   - its name;
   - its SSM number, which is unique and format-checked: 12-digit new format, or the old `1234567-X` format.

   The user becomes the company's active admin.
2. **Joining:** a user finds a company by SSM number and requests to join it. Admins approve or reject.
   Admins can also:
   - remove members;
   - promote members to admin;
   - step down, as long as another active admin remains.
3. **Drafts belong to a company.** A draft created by a company member belongs to that company: it becomes
   the **registering company**.
   - A **company admin** sees all of the company's drafts and assigns **handlers** (members) to each.
   - A **handler** sees and works on the drafts assigned to them.
   - Every member sees the company's list of drafts (titles only). Only admins and handlers open them.
4. **Personal drafts stay possible.** A user with no company works exactly as today: their personal drafts,
   owned by them.
   - A user who joins a company can **move a personal draft into it**, before payment only.
   - Existing drafts stay personal until moved.
5. **Assigning the other party:**
   - The registering company's admin or a handler enters the other company's SSM number. Its type must be
     the opposite one (PSP ↔ Pemaju).
   - The other company's admin **accepts** or declines the assignment.
   - Once it accepts, its admin assigns its own handlers.
   - A draft has at most one assigned company. The assignment can be withdrawn before submission.
6. **Uploads by the assigned company:** its handlers can upload into the draft's checklist items. They can
   never pay, submit, change the draft particulars, or remove the other company's files.
7. **Per-document sharing:**
   - Every draft document records the **uploader's company** and a **`shared` flag**, which defaults to
     shared.
   - The registering company can switch its own documents between shared and private at any time. The
     assigned company's uploads are always shared (see the owner decision below).
   - The other company sees only **shared** documents. Private ones are not listed at all.
   - Every change and every download by the other company is audited.
   - The UI says plainly that unsharing does not recall copies already downloaded.
8. **Holding approved outputs:**
   - An issued approval letter and its signed approved plans are visible to the **holding party**, which is
     the PSP company on the application.
     - If there is no PSP company, the registering company holds them.
     - For a personal draft, the owner holds them.
   - The other party sees "Kelulusan telah dikeluarkan — dipegang oleh {PSP name}" with the reference number
     and the public verify link, but **no downloads**.
   - The holding party's admin or handler clicks **"Lepaskan kepada {other company}"**. The release is final
     and audited, and it notifies the other party's handlers.
   - KEJ-001's issued letters are the first case. Any later department's issued letters use the same rule.
9. **Officers see everything, as now.** Sharing and holding only affect what the two companies see of each
   other. The submitted application's documents and records are unchanged for officers, apart from showing
   which company uploaded each document.
10. **Officer company register:** a page for MBSP staff with system-admin rights lists companies with their
    type, SSM number, admins, member count and status. Staff can:
    - **suspend** a company, which blocks its members' access to its drafts but leaves the drafts intact;
    - **transfer admin** to another member when a firm disputes who controls it.

## Non-goals

- **No company-level KM access yet.** KM portal access (PRC-003) stays per account. Moving it to company level
  is a later step.
- **No fee or payment tracking between PSP and developer.**
- **No in-system record of certified true copies issued at the counter.**
- **No company verification against SSM's systems.** The number is format-checked and unique only.
- **One company per user.** A user has at most one active or pending company membership. Someone working for
  two firms needs two accounts.
- **No change to how officers register applications** (staff registration, OSC imports).

## Anti-goals

These would make it a failure even if it technically works:

- **Leaking documents across companies:** a private document, or an unreleased approved output, reaching the
  other company through any route — list, download, AIRS result page, AMIRA context, export or notification.
- **Strangers joining:** anyone gaining a company's access without an admin's approval.
- **Losing work when people leave:** a removed member's uploads must stay with the company.
- **Blocking the counter:** iNDECS must not stop the developer from obtaining a counter copy, and must not
  claim the developer has no right to the approval.
- **Changing what officers see** because of sharing or holding.
- **Breaking personal applicants:** individuals with no company must work exactly as today.

## Constraints

- **Design rules:** follow AGENTS.md and docs/DESIGN-DIRECTION.md (Archivo, zero radius, 2px rules, tokens
  only) for every portal and staff screen. Bahasa Melayu copy.
- **One access service.** Every portal check that today uses `ApplicantDraft::ownedBy($user)` or
  `draft->user_id === $user->id` moves to a single `DraftAccess` service. That is about 17 files, including:
  - PublicPortalController, PortalDraftDocumentController, PortalCheckPaymentController,
    PortalCheckResultController, PortalLetterController;
  - CheckPaymentService, PaidCheckJourneyService::lockedFor;
  - PortalBoard;
  - the DraftDocument, DraftDrop, DraftType and DraftPrefiller services;
  - AmiraChat, PortalGuidance and the Amira ConversationService.

  `DraftAccess` answers:
  - **view:** the draft and its particulars;
  - **upload;**
  - **edit particulars;**
  - **pay / submit;**
  - **manage parties and handlers;**
  - **see document X** (sharing);
  - **download output Y** (holding).

  No controller decides access itself. Unknown or unauthorised drafts stay 404, as today.
- **AMIRA context** for the assigned company must include only documents that company can see.
- **Concurrency and audit:**
  - membership approvals and assignment acceptance use row locks, with unique partial indexes (one active
    or pending membership per user; one assigned company per draft);
  - every change writes `AuditLog`;
  - notifications go through the KEJ-001 `NotificationOutboxService`.
- **Who gets notified:**
  - a join request → the company admins;
  - an assignment → the other company's admins;
  - a release → the other party's handlers and admins;
  - the KEJ-001 letter-issued notice → the holding party's handlers.
- **No IC numbers** are stored. The SSM number is company data.
- **Migrations:** rollback must work, so drop the new tables and columns cleanly. The `OscSchemaTest` and
  `IdentityConcurrencyTest` rollback lessons apply.

## Approaches considered

| Approach | Trade-off | Outcome |
|---|---|---|
| **1. New company records in core** (companies, members, draft parties, handlers, a document sharing flag, output release) | New tables and screens, but access control stays separate from the application records officers keep | **Chosen** |
| 2. Reuse `core.parties` as companies | Parties are per-application snapshots, often typed or imported with duplicates and no verified identity; access would depend on unreliable records | Rejected |
| 3. A teams package (e.g. Jetstream) | Brings its own UI stack and account model, with no notion of PSP/Developer roles, assignment or holding | Rejected |

## The design

### Records (`core` schema)

- **`companies`**:
  - `id` (ULID), `type` (`psp` | `developer`), `name`, `ssm_number` (unique, normalised: uppercase, no spaces);
  - `status` (`active` | `suspended`), `created_by`, timestamps.
- **`company_members`**:
  - `id`, `company_id`, `user_id`, `role` (`admin` | `member`);
  - `status` (`pending` | `active` | `rejected` | `removed`);
  - `requested_at`, `decided_by`, `decided_at`.
  - Partial unique index: one `pending` or `active` row per user.
- **`applicant_drafts`** gains `company_id` (nullable; null means a personal draft). `user_id` stays as the
  creator.
- **`draft_parties`**:
  - `id`, `draft_id`, `company_id`, `role` (`registering` | `assigned`);
  - `status` (`invited` | `active` | `declined` | `withdrawn`);
  - `invited_by`, `decided_by`, timestamps.
  - Partial unique index: one non-withdrawn, non-declined `assigned` row per draft.
  - The `registering` row is written when a company draft is created or a personal draft is moved in.
- **`draft_handlers`**:
  - `draft_id`, `company_id`, `user_id`, `assigned_by`, `created_at`;
  - unique on (`draft_id`, `user_id`).
- **`applicant_draft_documents`** gains `company_id` (the uploader's company; null for personal uploads) and
  `shared` (boolean, default true).
- **Carry-over to applications:** when the application is created or revised from the draft, each
  `ApplicationDocument` carries the same `company_id` and `shared` values, so post-submission portal views
  respect them. The builder picks the mechanism (columns on `application_documents`, or a lookup through the
  draft document revision).
- **`output_releases`**:
  - `id`, `issued_letter_id`, `released_to_company_id`, `released_by`, `released_at`;
  - unique on (`issued_letter_id`, `released_to_company_id`).
  - A row means "the other party may download this letter and its signed plans".

### Access rules (`DraftAccess`)

**Inputs:** the user, their active membership (if any), the draft, its parties, and its handlers.

**Personal draft** (`company_id` null): the owner can do everything, exactly as today. Nobody else has access.

**A user in the registering company:**
- **admin:** every ability on every company draft, including managing handlers and parties;
- **handler:** every ability except managing handlers. Managing parties is allowed, for convenience;
- **other members:** see the company's draft list only.

**A user in the assigned company** (assignment active):
- **admin or handler:**
  - view the particulars, read-only;
  - see shared documents from the registering company, and every document of their own company;
  - upload (always shared with the registering company);
- **admin:** also manages their company's handlers;
- **never:** edit particulars, pay, submit, or manage the registering company's handlers.

**A suspended company:** its members lose company abilities. The other party keeps its own.

**Removed members:** they lose access immediately. Their uploads stay with the company.

### Approved outputs (holding)

- **Holding party:** the active PSP party on the draft (registering or assigned).
  - If there is none, the registering company holds.
  - For a personal draft, the owner holds.
- **The holding party** sees and downloads issued letters and signed plans, as KEJ-001 already allows the
  draft owner.
- **The other party** sees the status card, and can download only after an `output_releases` row exists for
  its company.
- **Releasing:**
  - a single POST, re-checked and audited;
  - there is no undo in the UI;
  - after release the other party's handlers and admins are notified.
- **KEJ-001's portal download route** (`PortalLetterController`) goes through `DraftAccess::canDownloadOutput()`.

### Screens (portal, Bahasa Melayu)

- **Akaun saya → Syarikat:**
  - register a company, or request to join one by SSM number;
  - see the membership status;
  - for admins: pending requests with Approve / Reject, the member list with role controls.
- **Fail saya (portal board):**
  - lists personal drafts, the company's drafts, and drafts where the company is assigned;
  - a label shows the user's role on each draft ("Didaftar oleh syarikat anda" / "Ditugaskan kepada syarikat
    anda");
  - a pending assignment invitation is a to-do for the invited company's admins.
- **Draft page:**
  - **"Pihak terlibat" section:** the registering and assigned companies, invite / accept / decline /
    withdraw, and handlers per company;
  - **documents:** each row shows the uploader's company and a share toggle on that company's own
    documents ("Dikongsi dengan {other}" / "Peribadi");
  - **issued letters section** (from KEJ-001): the holding state and the "Lepaskan kepada …" button.
- **Staff "Syarikat" register** (system admin): the list, the detail page, Suspend / Reactivate, and Transfer
  admin.

## Delivery in two parts (same approach as PRC-003)

- **Part 1 — Companies:**
  - companies, membership and approvals;
  - company drafts with handlers;
  - moving a personal draft into the company;
  - `DraftAccess` replacing every ownership check, with registering-company and personal rules only;
  - the staff company register.

  Shippable on its own: firms can work as teams on their own drafts.
- **Part 2 — Working together:**
  - assigning the other party, with accept and decline;
  - uploads by the assigned company;
  - per-document sharing, including carry-over to application documents;
  - holding and releasing approved outputs;
  - notifications.

## Left to the builder

- Exact column names and indexes beyond the rules above.
- How SSM numbers are normalised: keep the digits and the trailing letter.
- Board layout details, within the design direction.
- How application documents carry `company_id` and `shared`.

## Owner decision after the builder check (2026-11-30)

- **Only the registering company can mark documents private.** Everything the assigned company uploads is
  always visible to the registering company, because the registering company pays and submits and every
  upload goes to MBSP.
  - The share toggle appears only on the registering company's own documents.
  - Assigned-company uploads are stored with `shared = true` and cannot be changed.
  - AIRS findings and completeness for the registering company therefore cover every file.
  - Private files are hidden only from the assigned company: from its list, downloads, AIRS result page,
    AMIRA context and notifications.
  - This replaces the symmetric rule in Goal 7 and in the access rules.

## Decisions after the builder check (designer's calls)

- **Single-file checklist items:**
  - An upload supersedes an earlier file only when the earlier file belongs to the **same company**.
  - The assigned company cannot upload into a single-file item already filled by the registering company.
    It is told the item is filled.
  - The registering company's upload supersedes either company's file, because the registering company owns
    the submission.
  - Multi-file items accept files from both companies.
- **Rules after payment:**
  - The other party can be invited, accepted or withdrawn only **before payment**.
  - The assigned company may upload **only while the draft is editable**: before payment, and inside the
    single amendment window (`PaidCheckJourneyService::draftEditable`).
  - Extending the window and submitting the amendment are part of **pay / submit**, so the registering
    company only.
- **The draft creator is no longer special once a draft belongs to a company:**
  - `uploaded_by` is always the user who actually uploaded.
  - The KEJ-001 letter-issued notice goes to the **holding party's handlers and admins**. For a personal
    draft it goes to the owner. In Part 1 the registering company holds.
  - `linkParticulars` records the acting user.
  - `draft.user_id` stays as the creator record only and grants nothing by itself.

## Calls the designer made (owner may override)

- **Holding goes to the PSP party,** whichever company registered, because the owner's reason is protecting
  PSP fees. If a developer registers and assigns a PSP, the PSP still holds.
- **New uploads default to shared.**
- **One company per user.**
- **A handler of the registering company may also invite or withdraw the other party,** not only the admin.
- **Members who are not handlers** see the company's draft list but cannot open the drafts.
- **No officer override for releases** (the counter covers the developer).

## Tests (TDD)

**Part 1:**
- **Registration:**
  - registering a company makes its creator the admin;
  - a duplicate or badly formatted SSM number is rejected.
- **Joining:**
  - a join request is pending until an admin approves it;
  - a rejected or removed member has no access;
  - one company per user;
  - the last admin cannot step down.
- **Company drafts:**
  - a member's new draft belongs to the company;
  - a handler can open it;
  - a member who isn't a handler gets 404 opening it but sees it in the list;
  - an admin sees every company draft.
- **Personal drafts:**
  - they behave exactly as today; every existing portal test stays green;
  - a personal draft can be moved into the company before payment, but not after.
- **Suspension:** a suspended company's members get 404 on its drafts.
- **Staff register:**
  - system admin only;
  - Suspend, Reactivate and Transfer admin are audited.
- **Every former `ownedBy` route** gets one test showing that another company's member gets 404.

**Part 2:**
- **Assignment:**
  - invite → accept / decline;
  - the type must be the opposite one;
  - at most one assigned company.
- **Assigned company limits:**
  - it uploads but cannot pay, submit, edit particulars, or remove the other company's files.
- **Private documents:**
  - hidden from the other company in the list, the download route, the AIRS result page, AMIRA context and
    notifications;
  - toggling is audited.
- **Carry-over:** sharing applies to documents after submission too.
- **Holding:**
  - the PSP holds the issued letter, whether it registered or was assigned;
  - the developer sees the status but gets 404 on downloads until released;
  - after release it can download;
  - the release is final, audited and notifies the developer.
- **Personal draft:** the owner holds and nothing changes.
- **Notifications:** sent through the outbox to the right recipients.

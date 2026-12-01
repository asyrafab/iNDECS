# PRC-001 Part 2 — Working together: Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A registering company assigns the other party (PSP ↔ Pemaju). The assigned company sees what is shared with it and uploads its own files. The registering company marks its own files private. The PSP holds issued approval letters until it releases them.

**Architecture:** Part 1's `DraftAccess` stays the one place that decides access; it learns a second "side" (the assigned company) and two new questions:
- **seeing a document:** `canSeeDocument` / `canSeeApplicationDocument`;
- **downloading an output:** `canDownloadOutput`.

New records:
- `core.draft_parties` (the assigned company);
- `core.output_releases`;
- `company_id` and `shared` on draft documents, carried onto application documents;
- `company_id` on handler rows.

Two new services own the writes: `DraftPartyService` (invite, accept, decline, withdraw) and `OutputReleaseService` (release). Every viewer-facing list (checklist, AIRS result, letters) is filtered through `DraftAccess`. No controller decides access itself.

**Tech Stack:** Laravel 12, PHP 8.5, PostgreSQL (`core` schema), Blade, PHPUnit feature tests on `indecs_test`.

**Spec:** `docs/superpowers/specs/2026-11-30-workshop-prc001-companies-and-document-sharing-design.md`. Part 1 decisions are in `docs/adr/ADR-439-companies.md`.

## Global Constraints

- **UI:** follow AGENTS.md and docs/DESIGN-DIRECTION.md: Archivo, zero radius, 2px rules, flush left, tokens from `public/css/tokens.css` only. Never hard-code a colour, font or spacing value. Copy is in Bahasa Melayu.
- **Leave the other session's files alone:** never edit or stage `resources/views/layouts/app.blade.php`, `public/css/indecs.css`, `public/css/tokens.css`, or any file listed as modified or untracked by the other session. Stage by path only.
- **Access errors:** an unknown or unauthorised draft is 404. A draft the user can open but lacks the ability for is 403 (`DraftAccess::authorize`).
- **Writes:** every state change writes `AuditLog`. Notifications are queued through `NotificationOutboxService` inside the transaction, then `sendDue()` runs after commit, with `report()` on failure (the CompanyService pattern).
- **Locks and uniqueness:** concurrent writes take row locks. Uniqueness is enforced by partial unique indexes in the database, not only in PHP.
- **Officers:** sharing and holding change nothing officers see.
- **Personal drafts** (`company_id` null) behave exactly as today. Every existing portal test stays green.
- **Migrations:** `down()` drops every new table and column cleanly, so a full rollback works.
- **Test runs:** run them alone on `indecs_test`. The full suite runs in a clean worktree (detached, `vendor` junction, copied `.env`).
- **Commits:** do not push. Commit messages end with `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.

## Review Focus

1. **Private file reached through a side route.** An assigned-company handler must never get a private registering-company file through:
   - the checklist polling fragment (`portal.drafts.checklist`);
   - the tray (unsorted) list;
   - `portal.drafts.documents.download`;
   - the AIRS evidence link `portal.drafts.check.document`;
   - the AMIRA context;
   - a letter or release notice.

   Every one of these is pinned by a test in Task 5.
2. **Auto-placement displacing the other company's file.** `DraftDocumentPlacer::autoPlace` must never push a registering-company file out of a single-file item to place an assigned-company drop. Pinned in Task 4.
3. **Withdrawal leaving access behind.** After the assignment is withdrawn or declined, or the assigned company is suspended, its handlers get 404 at once. Pinned in Task 2 and Task 3.
4. **Assigned company reaching pay or submit through the AIRS page.** `extend`, `amend` and `submit` must refuse it, and the result partial must not show their buttons to it. Pinned in Task 2.
5. **A developer-registered draft with an assigned PSP.** The PSP holds the letter, not the registering developer. The letter-issued notice goes to the PSP's people only. Pinned in Task 6.

---

### Task 1: Records for parties, handler company, document sharing and releases

**Files:**
- Create: `database/migrations/2026_12_01_000100_create_draft_parties.php`
- Create: `database/migrations/2026_12_01_000200_add_sharing_to_documents.php`
- Create: `database/migrations/2026_12_01_000300_create_output_releases.php`
- Create: `app/Models/DraftParty.php`, `app/Models/OutputRelease.php`
- Modify: `app/Models/ApplicantDraft.php` (relations), `app/Models/DraftHandler.php` (cast), `app/Models/ApplicantDraftDocument.php` (casts)
- Test: `tests/Feature/Portal/DraftPartyRecordsTest.php`

**Interfaces:**
- **Produces:**
  - `DraftParty` (table `core.draft_parties`):
    - `id`, `draft_id` (ULID FK, cascade), `company_id` (ULID FK);
    - `status` (`invited` | `active` | `declined` | `withdrawn`);
    - `invited_by`, `decided_by` (nullable), `decided_at` (nullable), timestamps.
    - `DraftParty::LIVE = ['invited', 'active']`.
    - Relations `draft()`, `company()`.
    - Partial unique index `draft_parties_one_live`: on `(draft_id)` WHERE `status IN ('invited','active')`.
  - `core.draft_handlers.company_id`: ULID FK, not null after backfill. Backfill sets it from `applicant_drafts.company_id`. The old unique pair `(draft_id, user_id)` stays.
  - `core.applicant_draft_documents`:
    - `company_id` (nullable ULID FK);
    - `shared` (boolean, not null, default true).
    - Backfill: `company_id` = the draft's `company_id`.
  - `core.application_documents`:
    - `draft_document_id` (nullable ULID, no FK, because draft documents get deleted);
    - `portal_company_id` (nullable ULID FK);
    - `portal_shared` (boolean, not null, default true).
  - `OutputRelease` (table `core.output_releases`):
    - `id`, `issued_letter_id` (FK), `released_to_company_id` (FK), `released_by` (FK users), `released_at`;
    - unique on `(issued_letter_id, released_to_company_id)`.
  - `ApplicantDraft::parties(): HasMany`.
  - `ApplicantDraft::assignedParty(): HasOne`: the `LIVE` row with status `active`.

Ruling made while planning: no `registering` row in `draft_parties`. `applicant_drafts.company_id` already records the registering company, and a second copy would be a second source of truth. The `role` column is therefore omitted. This is recorded in ADR-440 (Task 7).

- [ ] **Step 1: Write the failing test** `DraftPartyRecordsTest`:
  - **`test_one_live_assignment_per_draft`:** inserting a second `invited` row for the same draft throws `UniqueConstraintViolationException`. A `declined` row plus a new `invited` row is fine.
  - **`test_backfill_sets_handler_and_document_company`:** this runs the three migrations' `down()` then `up()` with `Artisan::call('migrate:rollback', ['--step' => 3])` and `migrate`.
    - A handler row created before the rollback ends with the draft's `company_id`.
    - A draft document ends with the draft's `company_id` and `shared = true`.
  - **`test_rollback_drops_new_tables_and_columns`:** after `migrate:rollback --step=3`, `Schema::hasTable('core.draft_parties')` is false and `Schema::hasColumn('core.applicant_draft_documents', 'shared')` is false. The test re-runs `migrate` at the end.
- [ ] **Step 2: Run and see it fail.** Run `php artisan test tests/Feature/Portal/DraftPartyRecordsTest.php`. Expected: FAIL, because the table `core.draft_parties` does not exist.
- [ ] **Step 3: Write the three migrations and two models.** Add the relations and casts: `shared` boolean, `decided_at` / `released_at` datetime, `$guarded = ['*']` as in `DraftHandler`.
- [ ] **Step 4: Run it, and the dev database.**
  - Run `php artisan test tests/Feature/Portal/DraftPartyRecordsTest.php`. Expected: PASS, 3 tests.
  - Run `php artisan migrate --force` (dev database `iNDECS`). Expected: the 3 migrations run.
- [ ] **Step 5: Commit.**

```bash
git add database/migrations/2026_12_01_0001*.php database/migrations/2026_12_01_0002*.php database/migrations/2026_12_01_0003*.php app/Models/DraftParty.php app/Models/OutputRelease.php app/Models/ApplicantDraft.php app/Models/DraftHandler.php app/Models/ApplicantDraftDocument.php tests/Feature/Portal/DraftPartyRecordsTest.php
git commit -m "feat(portal): draft parties, document sharing and output release records (PRC-001)"
```

---

### Task 2: DraftAccess learns the assigned side; abilities tightened (deferred M-4, M-7)

**Files:**
- Modify: `app/Services/Portal/DraftAccess.php`
- Modify: `app/Models/ApplicantDraft.php` (`scopeAccessibleBy`)
- Modify: `app/Services/Portal/CompanyService.php` (`dropHandlerRows` by `company_id`)
- Modify: `app/Http/Controllers/PublicPortalController.php` (`update` and `destroy` → `edit`)
- Modify: `app/Http/Controllers/PortalCheckResultController.php` (`extend`, `amend`, `submit` → `pay`; `show` passes the viewer)
- Modify: `app/Http/Controllers/PortalDraftDocumentController.php` (`confirmType` → `edit`)
- Modify: `app/Http/Controllers/PortalCheckPaymentController.php` (`start` → `pay`)
- Modify: `app/Services/PaidCheck/ApplicantCheckPresenter.php` (`for()` gains `?User $viewer`; the `can_*` flags are false without `pay`)
- Test: `tests/Feature/Portal/AssignedPartyAccessTest.php`

**Interfaces:**
- **Consumes:** `DraftParty` and `draft_handlers.company_id` (Task 1).
- **Produces:**
  - `DraftAccess::ABILITIES = ['view', 'upload', 'edit', 'pay', 'manage_handlers', 'manage_parties']`.
  - `DraftAccess::side(User $user, ApplicantDraft $draft): ?string`. It returns:
    - `'owner'` for the creator of a personal draft;
    - `'registering'` for an active admin, or an active handler of the active registering company;
    - `'assigned'` for an active admin, or an active handler of the active company whose party row is `active`;
    - `null` otherwise.

    A handler counts only through a `draft_handlers` row whose `company_id` is the user's own company.
  - `DraftAccess::actingCompanyId(User $user, ApplicantDraft $draft): ?string` is the company of the user's side (null for an owner).
  - `DraftAccess::assignedCompanyId(ApplicantDraft $draft): ?string` is the company of the `active` party row.
  - `can()` rules:

    | Ability | Who has it |
    |---|---|
    | `view`, `upload` | any non-null side |
    | `edit`, `pay` | `owner` or `registering` |
    | `manage_parties` | `registering` (admin or handler) |
    | `manage_handlers` | an admin on either side, for their own company's handlers |

  - `assignHandler(User $admin, ApplicantDraft $draft, int $userId)` and `removeHandler(...)` act on the admin's own side's company. They write and delete only rows where `company_id` is that company.
  - `scopeAccessibleBy` also admits drafts where the user is an admin of an active company with an `active` party row, or a handler with a `draft_handlers` row for their own active company. It mirrors `view`.

- [ ] **Step 1: Write the failing tests** in `AssignedPartyAccessTest`. Fixture: PSP "Perunding" registers a draft; developer "Pemaju" gets an `active` `DraftParty` row (inserted directly; Task 3 builds the service); the Pemaju admin assigns a Pemaju handler.
  - **`test_assigned_admin_and_handler_can_view_and_upload`:** `can(...,'view')` and `can(...,'upload')` are true. `GET portal.drafts.edit` is 200.
  - **`test_assigned_side_cannot_edit_pay_or_manage_parties`:**
    - `PUT portal.drafts.update` → 403;
    - `DELETE portal.drafts.destroy` → 403;
    - `POST portal.drafts.payment.start` → 403;
    - `POST portal.drafts.type.confirm` → 403.
  - **`test_assigned_side_cannot_extend_amend_or_submit`:** on a paid LJUP journey (`paidLjup`), `POST portal.drafts.check.extend`, `check.amend` and `check.submit` each → 403. The `check` partial for the Pemaju handler contains none of the strings "Lanjutkan", "Hantar pindaan" or "Hantar permohonan".
  - **`test_assigned_admin_manages_only_own_handlers`:**
    - The Pemaju admin can assign a Pemaju member.
    - Assigning a Perunding member fails with error bag `handlers`.
    - Removing the Perunding handler deletes nothing: the row still exists.
  - **`test_member_not_handler_of_assigned_company_gets_404`.**
  - **`test_withdrawn_or_declined_or_suspended_assignment_loses_access`:**
    - Setting the party row to `withdrawn` → the Pemaju handler gets 404 on edit.
    - The same for `declined`.
    - Suspending Pemaju (with the row back to `active`) → 404.
    - The Perunding handler still gets 200 throughout.
  - **`test_registering_company_suspended_keeps_assigned_access`:** suspend Perunding; the Pemaju handler gets 200 and the Perunding admin gets 404.
  - **`test_leaving_assigned_company_drops_only_its_handler_rows`:** a Pemaju handler leaves; their row goes and the Perunding handler's row stays.
  - **`test_board_lists_assigned_draft`:** `GET portal.home` for the Pemaju handler shows the draft title.
- [ ] **Step 2: Run and see them fail.** Run `php artisan test tests/Feature/Portal/AssignedPartyAccessTest.php`. Expected: FAIL; the assigned handler gets 404 on edit.
- [ ] **Step 3: Implement.**
  - **`DraftAccess`:** rework `can`/`side` around one private loader. It reads the user's active membership once, then checks whether that company is the draft's `company_id` or `assignedCompanyId`.
  - **Old access checks:** replace the `accessibleBy(...)->findOrFail` + implicit-ability uses listed under Files with `findOrFail` followed by `app(DraftAccess::class)->authorize($user, $draft, '<ability>')`. In `update`/`destroy`, authorise before validation, keeping the existing comment's intent.
  - **`CompanyService::dropHandlerRows`:** becomes `DB::table('core.draft_handlers')->where('user_id', $userId)->where('company_id', $company->id)->delete()`.
  - **`DraftAccess::handler()`:** writes `company_id`.
- [ ] **Step 4: Run the tests.**
  - Run `php artisan test tests/Feature/Portal/AssignedPartyAccessTest.php`. Expected: PASS.
  - Run `php artisan test tests/Feature/Portal tests/Feature/PaidCheck tests/Feature/Kejuruteraan`. Expected: PASS. Part 1's tests stay green.
- [ ] **Step 5: Commit** the listed files with the message `feat(portal): assigned company access; edit and pay checks tightened (PRC-001)`.

---

### Task 3: Inviting, accepting, declining and withdrawing the other party

**Files:**
- Create: `app/Services/Portal/DraftPartyService.php`
- Create: `app/Http/Controllers/PortalDraftPartyController.php`
- Create: `app/Notifications/Portal/DraftPartyInvited.php`, `DraftPartyDecided.php`, `DraftPartyWithdrawn.php`
- Create: `resources/views/public/drafts/partials/parties.blade.php`
- Modify: `routes/public.php`
- Modify: `resources/views/public/drafts/edit.blade.php` (include `parties` above `handlers`)
- Modify: `resources/views/public/drafts/partials/handlers.blade.php` (one block per side; each admin manages only their own)
- Modify: `app/Services/Portal/PortalBoard.php` and the board view (role label per draft, pending invitations)
- Test: `tests/Feature/Portal/DraftPartyServiceTest.php`, `tests/Feature/Portal/DraftPartyPagesTest.php`

**Interfaces:**
- **Consumes:** `DraftAccess::authorize/side/assignedCompanyId` (Task 2) and `DraftParty` (Task 1).
- **Produces** — `DraftPartyService` (constructor takes `NotificationOutboxService`; error bag `parties`):
  - **`invite(User $actor, ApplicantDraft $draft, string $ssm): DraftParty`.** Requires `manage_parties`. It locks the draft, then checks, with these messages:
    - payment has started → `abort(409, 'Pihak lain hanya boleh ditugaskan sebelum bayaran.')`;
    - the company is not found or not active → `'Tiada syarikat aktif dengan nombor SSM ini.'`;
    - it is the draft's own company → `'Pilih syarikat lain.'`;
    - its type is the same as the registering company's → `'Syarikat yang ditugaskan mestilah {Pemaju|PSP}.'`;
    - a `LIVE` row exists → `'Draf ini sudah mempunyai pihak yang ditugaskan.'`.

    It inserts a row with status `invited`, writes the audit event `draft_party_invited`, and queues `DraftPartyInvited` to the invited company's active admins.
  - **`accept(User $admin, int $partyId)` / `decline(User $admin, int $partyId)`.** The actor must be an active admin of the invited, active company (otherwise 404). The row must be `invited` (otherwise 409 `'Jemputan ini telah diputuskan.'`). It sets `active`/`declined`, `decided_by` and `decided_at`, and writes the audit event `draft_party_accepted` / `draft_party_declined`. It queues `DraftPartyDecided` to the registering side's people (`DraftAccess::companyPeople($draft, $draft->company_id)`).
    - Accepting also checks again that payment has not started.
  - **`withdraw(User $actor, ApplicantDraft $draft)`.** Requires `manage_parties` and no payment started. The `LIVE` row → `withdrawn`. It deletes the draft's handler rows for that company, writes the audit event `draft_party_withdrawn`, and queues `DraftPartyWithdrawn` to that company's admins.
  - **`pendingFor(User $user): Collection`.** For an active admin, it returns the `invited` rows of their company, with draft title, application type name and registering company name. Otherwise it returns empty.
- **Also produces:** `DraftAccess::companyPeople(ApplicantDraft $draft, string $companyId): Collection<User>` — that company's active admins plus its active handlers on the draft, when the company is active. `holders()` stays until Task 6 and is reimplemented on top of it.
- **Routes** (inside the portal group, throttle `20,1`):
  - `POST /drafts/{draft}/pihak` → `portal.drafts.parties.invite`;
  - `DELETE /drafts/{draft}/pihak` → `portal.drafts.parties.withdraw`;
  - `POST /jemputan-pihak/{party}/terima` → `portal.parties.accept`;
  - `POST /jemputan-pihak/{party}/tolak` → `portal.parties.decline`.
- **Notifications:** mail via the outbox, Bahasa Melayu. They pass names as plain text, never through `e()`, which closes deferred M-5 for these new mails.

- [ ] **Step 1: Write the failing tests** in `DraftPartyServiceTest`:
  - **`test_invite_then_accept_makes_the_party_active`:** the PSP handler invites the Pemaju SSM; the Pemaju admin accepts; `assignedCompanyId` is Pemaju. The audit events `draft_party_invited` and `draft_party_accepted` exist.
  - **`test_invite_requires_the_opposite_type`:** a PSP inviting another PSP → error on `ssm_number` in bag `parties`, with the message "Syarikat yang ditugaskan mestilah Pemaju."
  - **`test_only_one_live_assignment`:** a second invite → "Draf ini sudah mempunyai pihak yang ditugaskan." After a decline, a new invite succeeds.
  - **`test_invite_and_accept_refused_after_payment`:** a paid draft → 409 on invite. An invite made before payment → 409 on accept after payment.
  - **`test_only_invited_company_admin_can_accept`:** a Pemaju member who is not an admin → 404; the Perunding admin → 404.
  - **`test_withdraw_drops_assigned_handlers_and_access`:** after withdrawal, the Pemaju handler gets 404 and their handler row is gone.
  - **`test_personal_draft_cannot_invite`:** the owner of a personal draft → 403.
  - **`test_notifications_go_to_the_right_people`:** the `NotificationOutbox` rows are:
    - invite → the Pemaju admins only;
    - accept → the Perunding admins and handlers;
    - withdraw → the Pemaju admins.
- [ ] **Step 2: Write the failing tests** in `DraftPartyPagesTest`:
  - **`test_draft_page_shows_parties_section_with_invite_form_for_registering_side`:** the page contains "Pihak terlibat" and the invite form.
  - **`test_assigned_side_sees_parties_without_invite_or_withdraw_controls`.**
  - **`test_board_shows_pending_invitation_with_accept_and_decline_to_invited_admin`:** the board contains "Jemputan" and the draft title. Accepting by POST redirects to the draft page with 200.
  - **`test_board_labels_role_per_draft`:** "Didaftar oleh syarikat anda" for Perunding and "Ditugaskan kepada syarikat anda" for Pemaju.
- [ ] **Step 3: Run and see them fail.** Run `php artisan test tests/Feature/Portal/DraftPartyServiceTest.php tests/Feature/Portal/DraftPartyPagesTest.php`. Expected: FAIL, because the class `DraftPartyService` is not found.
- [ ] **Step 4: Implement.**
  - **Service, controller, notifications, routes and views.** The `parties` partial lists the registering and assigned company (name, type label, status). Invite and withdraw show only when `can(..., 'manage_parties')` and no payment has started.
  - **`handlers` partial:** show one block per side. Each block lists that company's handlers. Its add/remove controls show only for that side's admin.
- [ ] **Step 5: Run the tests.** Run the two test files and `tests/Feature/Portal`. Expected: PASS.
- [ ] **Step 6: Commit** with the message `feat(portal): assign the other party with accept, decline and withdraw (PRC-001)`.

---

### Task 4: Uploads by the assigned company

**Files:**
- Modify: `app/Services/Precheck/DraftDocumentService.php` (stamp company; single-file rule; remove rule)
- Modify: `app/Services/Precheck/DraftDropService.php` (stamp company on `store`)
- Modify: `app/Services/Precheck/DraftDocumentPlacer.php` (`autoPlace` and `place` respect the rule)
- Modify: `app/Services/Precheck/DraftPrefiller.php` (ignore assigned-company documents)
- Test: `tests/Feature/Portal/AssignedPartyUploadTest.php`

**Interfaces:**
- **Consumes:** `DraftAccess::actingCompanyId`, `side` (Task 2).
- **Produces:**
  - Every new `ApplicantDraftDocument` stores `company_id = actingCompanyId($user, $draft)` and `shared = true`.
  - `DraftDocumentPlacer::mayReplace(ApplicantDraft $draft, ?string $incomingCompanyId, array $current): bool` is true when either:
    - the incoming file belongs to the registering side (`$incomingCompanyId === $draft->company_id`, which covers personal drafts, where both are null); or
    - every current file has `company_id === $incomingCompanyId`.
  - **Refusal message** for an assigned upload into an item filled by the registering company: `'Dokumen ini telah diisi oleh {registering company name}.'` (ValidationException on `file`).
  - **`remove()`:** the assigned side may remove only documents with its own `company_id`. Otherwise it gets 403 `'Anda hanya boleh membuang fail syarikat anda.'`. The registering side may remove any, because it owns the submission.
  - **`assign()`** (tray → item): the assigned side may place only its own tray files. It goes through `place()`, which applies `mayReplace`.

- [ ] **Step 1: Write the failing tests** in `AssignedPartyUploadTest` (fixture as in Task 2; LJUP draft):
  - **`test_assigned_upload_is_stamped_with_its_company_and_shared`.**
  - **`test_assigned_cannot_replace_registering_file_in_single_file_item`:** the Perunding handler uploads `pelan_lampu`; the Pemaju handler's upload to `pelan_lampu` is a validation error with "telah diisi oleh Perunding". The Perunding file is still current.
  - **`test_registering_upload_supersedes_assigned_file`:** the Pemaju file is uploaded first, then the Perunding file; the Pemaju file has `superseded_at` set.
  - **`test_assigned_replaces_its_own_file`.**
  - **`test_assigned_cannot_remove_registering_file`:** 403, and the file still exists.
  - **`test_auto_place_never_displaces_registering_file_for_assigned_drop`:** call `DraftDocumentPlacer::autoPlace` directly with a winning rank. The Perunding auto-placed file stays, and the Pemaju drop stays in the tray (`item_code` null).
  - **`test_assigned_upload_refused_outside_editable_window`:** after payment, before the amendment window opens → 403 "Draf dikunci semasa semakan AIRS."
  - **`test_prefill_ignores_assigned_company_documents`:** `DraftPrefiller::apply($pemajuDocument, ['title' => 'X'])` returns false, and the draft is unchanged.
- [ ] **Step 2: Run and see them fail.** Run `php artisan test tests/Feature/Portal/AssignedPartyUploadTest.php`. Expected: FAIL; `company_id` is null on the assigned upload.
- [ ] **Step 3: Implement.** Apply `mayReplace` under the draft lock in three places:
  - `DraftDocumentService::upload`: refuse with the message above;
  - `place`: refuse with the same message;
  - `autoPlace`: return false.
- [ ] **Step 4: Run the tests.** Run the test file, then `tests/Feature/Precheck tests/Feature/Portal`. Expected: PASS.
- [ ] **Step 5: Commit** with the message `feat(portal): assigned company uploads with company-aware replacement (PRC-001)`.

---

### Task 5: Per-document sharing, filtered views and carry-over

**Files:**
- Create: `app/Services/Portal/DocumentSharing.php`
- Modify: `app/Services/Portal/DraftAccess.php` (`canSeeDocument`, `canSeeApplicationDocument`)
- Modify: `app/Services/Precheck/DraftChecklist.php` (`forViewer`)
- Modify: `app/Http/Controllers/PublicPortalController.php` (`edit` uses `forViewer`)
- Modify: `app/Http/Controllers/PortalDraftDocumentController.php` (`download`, `checklist`, and a new `sharing` action)
- Modify: `app/Http/Controllers/PortalCheckResultController.php` (`document` checks visibility)
- Modify: `app/Services/PaidCheck/ApplicantCheckPresenter.php` (evidence filtered for the viewer)
- Modify: `app/Services/PaidCheck/PaidCheckJourneyService.php` (`copyUpload` carries `draft_document_id`, `portal_company_id`, `portal_shared`)
- Modify: `app/Services/Amira/ContextBuilder.php` (uses `forViewer` for the conversation's user)
- Modify: `resources/views/public/drafts/partials/item-files.blade.php`, `unsorted.blade.php` (company label, share toggle, private placeholder)
- Modify: `resources/views/kejuruteraan/native-show.blade.php` (the officer document list shows the uploader's company name)
- Modify: `routes/public.php`
- Test: `tests/Feature/Portal/DocumentSharingTest.php`

**Interfaces:**
- **Consumes:** `side`, `actingCompanyId` (Task 2) and the stamped `company_id` (Task 4).
- **Produces:**
  - **`DraftAccess::canSeeDocument(User $user, ApplicantDraftDocument $doc): bool`:** `view` on the draft, and either:
    - the user's side is not `assigned`; or
    - `$doc->shared`; or
    - `$doc->company_id === actingCompanyId`.
  - **`DraftAccess::canSeeApplicationDocument(User $user, ApplicantDraft $draft, ApplicationDocument $doc): bool`:** the same rule, on `portal_shared` and `portal_company_id`.
  - **`DraftChecklist::forViewer(ApplicantDraft $draft, User $viewer): array`:** the same shape as `for()`, with labels and counts computed on every file.
    - Hidden documents are removed from `items[*].documents`, `items[*].document` and `unsorted`.
    - An item whose current files are all hidden gets `'filled_privately' => '{registering company name}'`.
    - The view shows "Telah diisi oleh {name}" with no file name, size or link.
  - **`DocumentSharing::set(User $actor, ApplicantDraftDocument $doc, bool $shared): void`.** The checks:
    - the actor's side must be `registering`;
    - `$doc->company_id` must be the draft's `company_id`;
    - otherwise 403.

    It updates `shared`, and `portal_shared` on every `ApplicationDocument` where `draft_document_id = $doc->id`. It writes the audit event `draft_document_sharing_changed` with before and after values. It may run at any time, including after submission; it is not gated by `draftEditable`.
  - **Route:** `POST /drafts/{draft}/documents/{document}/kongsi` → `portal.drafts.documents.sharing`, with field `shared` (boolean).
  - **Copy** next to the toggle, verbatim: "Dikongsi dengan {other company}" / "Peribadi", plus the note "Menukar kepada peribadi tidak menarik balik salinan yang telah dimuat turun." The toggle shows only on the registering side's own files, and only when an assigned party exists.
  - **Audited download:** a successful download by the assigned side of a registering-company file writes the audit event `draft_document_downloaded_by_party`. The same applies to the AIRS document route, with event `application_document_downloaded_by_party`.

- [ ] **Step 1: Write the failing tests** in `DocumentSharingTest` (fixture: Perunding uploads `pelan_lampu` and marks it private; Pemaju uploads `laporan_fotometrik`):
  - **`test_private_file_hidden_from_assigned_checklist_and_polling_fragment`:**
    - The edit page and `portal.drafts.checklist` for the Pemaju handler do not contain the private file's `original_name`, and do contain "Telah diisi oleh Perunding".
    - The Perunding handler sees both files.
  - **`test_private_file_download_is_404_for_assigned`.**
  - **`test_private_tray_file_hidden_from_assigned`:** a Perunding drop stays in the tray and is marked private; it is absent from the Pemaju view.
  - **`test_assigned_files_are_always_shared_and_cannot_be_toggled`:**
    - Pemaju toggling its own file → 403.
    - Perunding toggling the Pemaju file → 403.
    - The Perunding view shows the Pemaju file.
  - **`test_toggle_is_audited_and_shows_recall_warning`.**
  - **`test_sharing_carries_to_application_documents_and_later_toggles_follow`:**
    - After payment (`paidLjup`), the `ApplicationDocument` copied from the private file has `portal_shared = false`, `portal_company_id` = Perunding, and `draft_document_id` set.
    - Toggling back to shared updates it to true.
  - **`test_airs_result_hides_private_evidence_and_document_route_from_assigned`:**
    - Seed a `GeneratedReport` whose finding has evidence pointing at the private application document.
    - The `portal.drafts.check` partial for Pemaju omits that evidence.
    - `portal.drafts.check.document` → 404 for Pemaju and 200 for Perunding.
  - **`test_amira_context_for_assigned_excludes_private_file`:** `json_encode(app(ContextBuilder::class)->files($pemajuConversation))` does not contain the private `original_name`.
  - **`test_download_by_party_is_audited`.**
  - **`test_officer_view_unchanged_and_shows_uploader_company`:** the Kejuruteraan officer page lists the private file and shows "Perunding".
  - **`test_personal_draft_has_no_sharing_controls`:** a personal draft page has no "Peribadi" toggle.
- [ ] **Step 2: Run and see them fail.** Run `php artisan test tests/Feature/Portal/DocumentSharingTest.php`. Expected: FAIL; the private file name is visible to Pemaju.
- [ ] **Step 3: Implement.**
  - **`ContextBuilder::files`:** keep using `accessibleBy`, and build each draft's list with `forViewer($draft, $user)`. Then check the rest of `ContextBuilder` for any other read of draft document names or text, and route each through `canSeeDocument`.
- [ ] **Step 4: Run the tests.** Run the test file, then `tests/Feature/Portal tests/Feature/PaidCheck tests/Feature/Amira tests/Feature/Precheck`. Expected: PASS.
- [ ] **Step 5: Commit** with the message `feat(portal): per-document sharing with filtered views and carry-over (PRC-001)`.

---

### Task 6: The PSP holds approved outputs until it releases them

**Files:**
- Create: `app/Services/Portal/OutputReleaseService.php`
- Create: `app/Notifications/Portal/OutputReleased.php`
- Modify: `app/Services/Portal/DraftAccess.php` (`holdingCompanyId`, `canDownloadOutput`, `holders` → holding party)
- Modify: `app/Http/Controllers/PortalLetterController.php` (download via `canDownloadOutput`; new `release` action)
- Modify: `resources/views/public/drafts/partials/letters.blade.php`
- Modify: `routes/public.php`
- Test: `tests/Feature/Portal/OutputHoldingTest.php`

**Interfaces:**
- **Consumes:** `side`, `assignedCompanyId`, `companyPeople` (Tasks 2–3); `OutputRelease` (Task 1); `IssuedLetter` and `SignedDocument` (KEJ-001).
- **Produces:**
  - **`DraftAccess::holdingCompanyId(ApplicantDraft $draft): ?string`:**
    - the registering or assigned company whose `type === 'psp'`, if the party is `active`;
    - otherwise the registering company;
    - null for a personal draft, where the owner holds.
  - **`DraftAccess::canDownloadOutput(User $user, ApplicantDraft $draft, IssuedLetter $letter): bool`:** the user can `view` the draft, and either:
    - their side holds (`owner`, or `actingCompanyId === holdingCompanyId`); or
    - an `OutputRelease` exists for `($letter->id, actingCompanyId)`.
  - **`DraftAccess::holders(ApplicantDraft $draft)`:** for a personal draft, the owner; otherwise `companyPeople($draft, holdingCompanyId($draft))`. The KEJ-001 letter notice therefore goes to the holding party only.
  - **`OutputReleaseService::release(User $actor, ApplicantDraft $draft, int $letterId): OutputRelease`.** It locks the letter, which must be `issued` and belong to the draft's application (otherwise 404). Then:
    - the actor must hold → otherwise 403;
    - an active other party must exist → otherwise 409 `'Tiada pihak lain untuk dilepaskan.'`;
    - an existing release → 409 `'Kelulusan ini telah dilepaskan.'`.

    It inserts the release, writes the audit event `output_released`, and queues `OutputReleased` to `companyPeople($draft, otherCompanyId)`. There is no undo.
  - **Route:** `POST /drafts/{draft}/surat/{letter}/lepas` → `portal.drafts.letters.release`.
  - **Letters partial:**
    - **Holder:** downloads as today. While there is an active other party and no release, it shows a button "Lepaskan kepada {other company}" with a confirmation line "Pelepasan adalah muktamad."
    - **Other party before release:** "Kelulusan telah dikeluarkan — dipegang oleh {holding company name}", the reference number and the public verify link, with no download links.
    - **Other party after release:** downloads.
  - The page must not say the developer has no right to the approval. Add the line "Salinan diperakui boleh diperoleh di kaunter MBSP."

- [ ] **Step 1: Write the failing tests** in `OutputHoldingTest` (uses `BuildsIssuableLjup`; issue the letter as in `CompanyDraftRecipientsTest::issueFor`):
  - **`test_psp_registering_holds_and_developer_sees_status_only`:**
    - The Pemaju page shows "dipegang oleh Perunding", the reference number and the verify link, with no download href.
    - `portal.drafts.letters.download` → 404 for Pemaju and 200 for Perunding.
  - **`test_psp_assigned_still_holds_when_developer_registered`:** Pemaju registers and Perunding is assigned. Perunding downloads; Pemaju gets 404; the letter notice outbox rows go to Perunding's people only.
  - **`test_release_lets_developer_download_and_is_final`:**
    - Perunding releases; Pemaju now downloads the letter and an approved plan.
    - A second release → 409.
    - The audit event `output_released` exists.
    - The `OutputReleased` outbox rows go to the Pemaju admins and handlers.
  - **`test_only_holding_side_can_release`:** Pemaju → 403. A member who is not a handler → 404.
  - **`test_release_without_other_party_is_409`.**
  - **`test_personal_draft_owner_holds_and_nothing_changes`:** download is 200 and there is no release button.
  - **`test_new_letter_after_release_is_held_again`:** issue a revised letter; Pemaju gets 404 on the new letter until a new release.
- [ ] **Step 2: Run and see them fail.** Run `php artisan test tests/Feature/Portal/OutputHoldingTest.php`. Expected: FAIL; Pemaju downloads with 200.
- [ ] **Step 3: Implement** the methods, the controller action and the partial.
- [ ] **Step 4: Run the tests.** Run the test file, then `tests/Feature/Portal tests/Feature/Kejuruteraan`. Expected: PASS. `CompanyDraftRecipientsTest` stays green, because for a PSP-registered draft the holding party is the registering company.
- [ ] **Step 5: Commit** with the message `feat(portal): PSP holds approved outputs until release (PRC-001)`.

---

### Task 7: ADR, full suite

**Files:**
- Create: `docs/adr/ADR-440-working-together.md`
- Modify: `docs/adr/ADR-439-companies.md` (Consequences: point to ADR-440)

- [ ] **Step 1: Write ADR-440** in the ADR-439 format, covering:
  - the parties and the lifecycle rules (before payment only);
  - the access table from Task 2;
  - the single-file replacement rule;
  - sharing, carry-over and audited party downloads;
  - holding and release;
  - the planning ruling (no `registering` row);
  - the deferred M-4 and M-7 closed;
  - the M-5 mails added here using plain text.
- [ ] **Step 2: Run the full suite in a clean worktree.** Expected: everything passes apart from the 2 known AMIRA `PublicPortalTest` failures.
- [ ] **Step 3: Commit** with the message `docs(adr): ADR-440 working together (PRC-001 Part 2)`.

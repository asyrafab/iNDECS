# PRC-001 Part 1: Companies Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Portal users register or join PSP and developer companies, approved by a company admin. Drafts
created by members belong to the company, and admins choose which members handle each draft. Every portal
ownership check goes through one access service. Personal applicants are unchanged.

**Architecture:**
- New `core` tables: `companies`, `company_members`, `draft_handlers`, plus `applicant_drafts.company_id`.
- `App\Services\Portal\DraftAccess` and a new `ApplicantDraft::scopeAccessibleBy()` replace every
  `ownedBy` / `user_id ===` check.
- `CompanyService` owns membership changes.
- Notifications use the KEJ-001 `NotificationOutboxService`.

**Tech Stack:** Laravel 12 / PHP 8.5, PostgreSQL (`core` schema), Blade, PHPUnit feature tests.

**Spec:** `docs/superpowers/specs/2026-11-30-workshop-prc001-companies-and-document-sharing-design.md`. This
plan covers Part 1 only. Assigning the other party, sharing and holding are Part 2.

## Global Constraints

- **Design rules:** AGENTS.md and `docs/DESIGN-DIRECTION.md` for every screen. Archivo, zero radius, 2px
  rules, flush left, colours only from `public/css/tokens.css`. Bahasa Melayu copy.
- **Missing or unauthorised drafts stay 404,** exactly as today.
- **Personal drafts** (`company_id` null) behave exactly as today. Every existing portal test must stay green
  unchanged, except for setup that names a creator.
- **One company per user:** at most one membership with status `pending` or `active` (partial unique index).
- **Company admins:** a company always keeps at least one active admin. The last admin cannot step down or be
  removed.
- **A suspended company:** its members lose every company ability. Its drafts are untouched.
- **SSM number:** normalised by uppercasing and stripping spaces and hyphens. Valid forms are 12 digits
  (`^\d{12}$`) or 6–8 digits plus one letter (`^\d{6,8}[A-Z]$`). Unique across companies.
- **Every membership, handler, move, suspend and admin-transfer change** writes `AuditLog`.
- **Notifications** go through `NotificationOutboxService::queue()` inside the transaction, then
  `sendDue()` after commit.
- **No IC numbers.**
- **Migrations roll back cleanly** (drop columns and tables).
- **Tests:** run suites alone (concurrent runs deadlock the shared `indecs_test`). The full-suite baseline
  is 1289/1296, with the 2 known AMIRA `PublicPortalTest` failures and 5 skipped.
- **Do not push.** Another session may have uncommitted files in the working tree: stage only this plan's
  files, by path.

## Review Focus

1. **A member of company B** reaching a company A draft through any former `ownedBy` route (edit, documents,
   checklist, payment, check result, letters, AMIRA context, guidance). Expected: 404. Pinned in Task 3 by one
   test per route.
2. **A member removed or suspended mid-session:** their next request is 404. Access is re-derived per
   request and never cached in the session. Pinned in Task 3.
3. **Two admins approving or removing the same member at once, or removing each other** so that no admin is
   left. Expected: row locks, and the last-admin rule holds. Pinned in Task 1.
4. **A personal draft moved into a company after payment.** Expected: refused (409). The paid journey's owner
   checks must keep working for company drafts. Pinned in Task 3.
5. **The KEJ-001 letter notice** after the creator left the company. Expected: it goes to the current admins
   and handlers, not the former creator. Pinned in Task 4.

---

### Task 1: Company records and membership service

**Files:**
- Create:
  - migration `database/migrations/2026_11_30_001300_create_companies.php`
  - `app/Models/Company.php`, `app/Models/CompanyMember.php`
  - `app/Services/Portal/CompanyService.php`
  - `app/Notifications/Portal/CompanyJoinRequested.php`, `app/Notifications/Portal/CompanyMembershipDecided.php`
- Test: `tests/Feature/Portal/CompanyServiceTest.php`

**Interfaces — produces:**
- **`core.companies`:**
  - `id` ULID, `type` (`psp` | `developer`, check constraint), `name` (string 255);
  - `ssm_number` (string 20, unique), `status` (`active` | `suspended`, default active);
  - `created_by` → users, timestampsTz.
- **`core.company_members`:**
  - `id`, `company_id` → companies, `user_id` → users, `role` (`admin` | `member`);
  - `status` (`pending` | `active` | `rejected` | `removed`);
  - `requested_at`, `decided_by` nullable, `decided_at` nullable, timestampsTz.
  - Partial unique index on `user_id` where status in (`pending`, `active`).
- **`Company`:**
  - `TYPE_LABELS = ['psp' => 'PSP', 'developer' => 'Pemaju']`
  - `static normaliseSsm(string): string`, `static validSsm(string): bool`
  - `members(): HasMany`, `activeAdmins(): HasMany`
- **`CompanyMember`:** `company()`, `user()`.
- **`User::activeMembership(): ?CompanyMember`**: active, in an active company.
- **`CompanyService`** (each method runs in a transaction, locks the affected rows, audits, and throws
  `ValidationException` into error bag `company` for user-facing rule breaks):
  - `register(User $user, string $type, string $name, string $ssm): Company` — the creator becomes an active
    admin. Refused if the user already has a pending or active membership, or the SSM number is taken or
    invalid.
  - `requestJoin(User $user, string $ssm): CompanyMember` — pending. Refused if the company is unknown or
    suspended, or the user already belongs somewhere. Queues `CompanyJoinRequested` to every active admin.
  - `approve(User $admin, int $memberId): void` and `reject(User $admin, int $memberId): void` — the actor
    must be an active admin of the same, active company. Queues `CompanyMembershipDecided` to the requester.
  - `remove(User $admin, int $memberId): void`
  - `setRole(User $admin, int $memberId, string $role): void`
  - `leave(User $user): void` — a member leaves; an admin may leave only if another active admin remains.
  - Removing, demoting or leaving the last active admin → `ValidationException`, message "Syarikat mesti
    mempunyai sekurang-kurangnya seorang pentadbir."

- [ ] **Step 1: Write the failing tests** in `CompanyServiceTest`:
  - `test_register_makes_creator_active_admin_and_normalises_ssm` (`' 2020-0101 2345 '` → `202001012345`)
  - `test_invalid_or_duplicate_ssm_is_rejected`
  - `test_one_company_per_user`
  - `test_join_request_is_pending_and_notifies_admins` (`Notification::fake`, outbox sent)
  - `test_only_an_active_admin_of_that_company_can_approve_or_reject`
  - `test_rejected_and_removed_members_are_not_active`
  - `test_last_admin_cannot_leave_be_removed_or_demoted`
  - `test_cannot_join_a_suspended_company`
  - `test_membership_changes_are_audited`
- [ ] **Step 2: Run them and watch them fail.** `php artisan test tests/Feature/Portal/CompanyServiceTest.php`
  → FAIL (classes missing).
- [ ] **Step 3: Implement** the migration, models, `User::activeMembership()`, the service and the two mail
  notifications. Copy: join request "Permohonan menyertai {company}"; decision "Permohonan anda menyertai
  {company} telah {diluluskan|ditolak}".
- [ ] **Step 4: Run the tests.** Same command → PASS.
- [ ] **Step 5: Commit** `feat(portal): companies and membership approvals (PRC-001)`.

### Task 2: Portal company screens

**Files:**
- Create:
  - `app/Http/Controllers/PortalCompanyController.php`
  - `resources/views/public/company/index.blade.php`
- Modify:
  - `routes/public.php` (inside the `public.access` group)
  - `resources/views/public/account.blade.php` (a link to the company page)
- Test: `tests/Feature/Portal/PortalCompanyPagesTest.php`

**Interfaces — routes** (all `throttle:20,1` on POST):
- `GET /portal/syarikat` → `portal.company`, showing one of three states:
  - no membership: a register form and a join form;
  - pending: "Menunggu kelulusan pentadbir {company}";
  - active: the company details. Admins also see pending requests and the member list with role and remove
    controls. Everyone sees a leave button.
- `POST /portal/syarikat` → `portal.company.register`
- `POST /portal/syarikat/sertai` → `portal.company.join`
- `POST /portal/syarikat/ahli/{member}/lulus` → `.approve`
- `POST …/tolak` → `.reject`
- `POST …/buang` → `.remove`
- `POST …/peranan` → `.role`
- `POST /portal/syarikat/keluar` → `portal.company.leave`

Staff accounts get 403: portal accounts only, using `User::isPublicAccount()`.

- [ ] **Step 1: Write the failing tests:**
  - `test_page_shows_register_and_join_forms_without_membership`
  - `test_register_and_join_flow_through_the_pages`
  - `test_admin_sees_pending_requests_and_can_approve`
  - `test_non_admin_cannot_post_admin_actions` (403)
  - `test_errors_show_in_the_company_bag`
  - `test_staff_accounts_are_refused`
- [ ] **Step 2: Run them and watch them fail.** → FAIL (route not defined).
- [ ] **Step 3: Implement** the controller (thin, calling `CompanyService`) and the view (tokens only, same
  form components as `public/account`).
- [ ] **Step 4: Run the tests.** → PASS.
- [ ] **Step 5: Commit** `feat(portal): company registration and membership pages (PRC-001)`.

### Task 3: Company drafts, handlers and `DraftAccess`

**Files:**
- Create:
  - migration `2026_11_30_001400_add_company_to_applicant_drafts.php` (`applicant_drafts.company_id`
    nullable FK; `core.draft_handlers`)
  - `app/Services/Portal/DraftAccess.php`
  - `app/Models/DraftHandler.php`
  - `resources/views/public/drafts/partials/handlers.blade.php`
- Modify (replace every ownership check):
  - `app/Models/ApplicantDraft.php`: add `scopeAccessibleBy`. Keep `scopeOwnedBy`, but it is used only for
    the creator's 100-draft quota.
  - `PublicPortalController` (lines ~58, 105–109, 123, 144, 160, 180)
  - `PortalDraftDocumentController:161`, `PortalCheckPaymentController:22`, `PortalCheckResultController:66`
  - `PortalLetterController:20`, `PortalGuidanceController:82`, `AmiraChatController:88`
  - `Services/Amira/ContextBuilder.php:92`, `Services/Amira/ConversationService.php:26`
  - `Services/PaidCheck/CheckPaymentService.php:38`, `Services/PaidCheck/PaidCheckJourneyService.php:266`
    (`lockedFor`)
  - `Services/Precheck/DraftDocumentService.php:194`, `DraftDropService.php:44–72`, `DraftTypeService.php:25`
  - `Services/Portal/PortalBoard.php:31`
  - `resources/views/public/drafts/edit.blade.php` (include the handlers partial)
- Test: `tests/Feature/Portal/CompanyDraftAccessTest.php`

**Interfaces — produces:**
- **`core.draft_handlers`:** `id`, `draft_id` → applicant_drafts, `user_id` → users, `assigned_by` → users,
  `created_at`; unique (`draft_id`, `user_id`).
- **`ApplicantDraft::scopeAccessibleBy(Builder $q, User $user): Builder`** — a draft is accessible when either:
  - it is personal and `user_id = user`; or
  - its company is active and the user is an active member who is either an admin of that company or a
    handler of this draft.
- **`ApplicantDraft::company(): BelongsTo`, `handlers(): HasMany`**
- **`DraftAccess`:**
  - `can(User $user, ApplicantDraft $draft, string $ability): bool`, where `$ability` is one of
    `view | upload | edit | pay | manage_handlers`.
    - In Part 1, `view`, `upload`, `edit` and `pay` all equal accessible-by.
    - `manage_handlers` = active admin of the draft's active company.
  - `authorize(User, ApplicantDraft, string): void` — `abort(404)` when not accessible; `abort(403)` when
    accessible but lacking the ability.
  - `holders(ApplicantDraft $draft): Collection<User>` — for a personal draft, the owner; for a company draft,
    its active admins plus handlers who are still active members. Used by Task 4.
  - `companyDraftTitles(User $user): Collection` — the company's drafts (id, title, type, updated_at) for any
    active member. Titles only.
- **`DraftAccess` handler and move operations:**
  - `assignHandler(User $admin, ApplicantDraft $draft, int $userId): void` — the target must be an active
    member of the same company.
  - `removeHandler(User $admin, ApplicantDraft $draft, int $userId): void`
  - `moveToCompany(User $owner, ApplicantDraft $draft): void` — the owner of a personal draft with an active
    membership moves it in. Refused (409) once a payment or journey exists. The owner becomes a handler.
- **Routes:**
  - `POST /portal/drafts/{draft}/pengendali` → `portal.drafts.handlers.store`
  - `DELETE /portal/drafts/{draft}/pengendali/{user}` → `portal.drafts.handlers.destroy`
  - `POST /portal/drafts/{draft}/pindah-syarikat` → `portal.drafts.move`
- **New drafts:** a new draft created by a user with an active membership gets
  `company_id = membership.company_id`, and the creator becomes its first handler. This applies to the
  store, drop and type paths.

- [ ] **Step 1: Write the failing tests** in `CompanyDraftAccessTest`:
  - `test_member_draft_belongs_to_company_and_creator_is_handler`
  - `test_admin_opens_every_company_draft`
  - `test_member_who_is_not_handler_gets_404_but_sees_title_on_board`
  - `test_handler_can_edit_upload_and_pay` (reuse the `BuildsLjupJourney` helpers through the HTTP routes)
  - `test_member_of_another_company_gets_404_on_every_draft_route` (a data provider over the edit, update,
    documents add/remove/download, checklist, type confirm, payment start, check show/document/extend/amend/
    submit, letters download, AMIRA messages and guidance routes)
  - `test_removed_or_suspended_member_loses_access_immediately`
  - `test_personal_drafts_unchanged_and_invisible_to_company_admins`
  - `test_move_personal_draft_into_company_before_payment_only`
  - `test_only_admin_manages_handlers_and_handler_must_be_active_member`
  - `test_paid_journey_works_for_company_handler` (`PaidCheckJourneyService::lockedFor` accepts a handler;
    submitAsIs by a handler hands over)
- [ ] **Step 2: Run them and watch them fail.** → FAIL.
- [ ] **Step 3: Implement** the scope, the service and the routes, and replace each listed ownership check
  with `accessibleBy` / `DraftAccess::authorize`.
  - `CheckPaymentService::start` and `PaidCheckJourneyService::lockedFor` take the acting user and use
    `DraftAccess::can($user, $draft, 'pay')`.
  - The board shows "Draf syarikat" for `companyDraftTitles`, labelling drafts the user can't open.
- [ ] **Step 4: Run the tests,** then `php artisan test tests/Feature/Portal tests/Feature/PaidCheck tests/Feature/Intake tests/Feature/Precheck tests/Feature/Amira tests/Feature/Kejuruteraan`
  → PASS. Existing tests stay green.
- [ ] **Step 5: Commit** `feat(portal): company drafts, handlers and one draft access service (PRC-001)`.

### Task 4: The KEJ-001 notice and the uploader of record

**Files:**
- Modify:
  - `app/Jobs/IssueLjupLetter.php` (applicant lookup → `DraftAccess::holders`)
  - `app/Services/PaidCheck/PaidCheckJourneyService.php:418` (`uploaded_by` = the draft document's
    `uploaded_by`), `:88` (actor = acting user), `:104` (`linkParticulars` actor = acting user)
- Test: `tests/Feature/Portal/CompanyDraftRecipientsTest.php`

- [ ] **Step 1: Write the failing tests:**
  - `test_letter_notice_goes_to_current_admins_and_handlers_not_former_creator` (the creator leaves the
    company before issue; outbox rows exist only for the current holders)
  - `test_personal_draft_notice_still_goes_to_owner`
  - `test_application_documents_record_the_actual_uploader`
- [ ] **Step 2: Run them and watch them fail.**
- [ ] **Step 3: Implement.** The job queues one outbox row per holder.
- [ ] **Step 4: Run the tests,** then `php artisan test tests/Feature/Kejuruteraan tests/Feature/PaidCheck` → PASS.
- [ ] **Step 5: Commit** `feat(portal): company holders receive letter notices; true uploader recorded (PRC-001)`.

### Task 5: Staff company register

**Files:**
- Create:
  - `app/Http/Controllers/Admin/CompanyRegisterController.php`
  - `resources/views/admin/companies/index.blade.php`, `resources/views/admin/companies/show.blade.php`
- Modify:
  - `routes/web.php` (an `auth` group with prefix `pentadbir/syarikat`, name `admin.companies.`)
  - `CompanyService` (add `suspend`, `reactivate`, `transferAdmin`)
- Test: `tests/Feature/Portal/CompanyRegisterTest.php`

**Interfaces:**
- **Routes:**
  - `GET /pentadbir/syarikat` → `admin.companies.index`, with filters for type and status and a search on
    name or SSM number;
  - `GET /pentadbir/syarikat/{company}` → `.show`;
  - `POST …/gantung` → `.suspend`, with a required reason;
  - `POST …/aktifkan` → `.reactivate`;
  - `POST …/pentadbir` → `.transfer`, with `user_id` of an active member.
- **Access:** every action needs `role === 'system_admin'`; anyone else gets 403.
- **`CompanyService` additions** (all audited):
  - `suspend(User $staff, string $companyId, string $reason): void`
  - `reactivate(User $staff, string $companyId): void`
  - `transferAdmin(User $staff, string $companyId, int $userId): void` — promotes the target. The previous
    admins stay admins unless the staff member ticks "turunkan pentadbir lain".

- [ ] **Step 1: Write the failing tests:**
  - `test_only_system_admin_sees_register`
  - `test_suspend_blocks_member_access_and_reactivate_restores_it`
  - `test_transfer_admin_promotes_and_optionally_demotes_others`
  - `test_actions_are_audited`
- [ ] **Step 2: Run them and watch them fail.**
- [ ] **Step 3: Implement** with the staff layout (`layouts.app`) and tokens.
- [ ] **Step 4: Run the tests.** → PASS.
- [ ] **Step 5: Commit** `feat(admin): staff company register with suspend and admin transfer (PRC-001)`.

### Task 6: ADR-439 and full suite

**Files:**
- Create: `docs/adr/ADR-439-companies.md`
- Modify: `docs/adr/README.md`

- [ ] **Step 1: Write ADR-439.** It covers the decisions, the access rules, Part 2 still to come, and the
  calls listed in the spec.
- [ ] **Step 2: Run the full suite:** `php artisan test` → PASS, apart from the 2 known AMIRA failures. If
  another session's uncommitted files are present, run it in a clean worktree of HEAD (KEJ-001 approach:
  `git worktree add --detach`, junction `vendor`, copy `.env`, remove the junction before removing the
  worktree).
- [ ] **Step 3: Commit** `docs(adr): ADR-439 companies (PRC-001 Part 1)`.
